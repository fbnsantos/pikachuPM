<?php
// Teste das regras do Job Manager distribuído (validação, correspondência de requisitos e reconciliação) sem MySQL.
// Uso: php tests/aiimage/test_jobs.php   (código 0 = tudo ok)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$src = file_get_contents(__DIR__ . '/../../api/aiimage.php');
if (!preg_match('/\n(function ai_n\(.*?)\n\$action = \$_GET/s', $src, $m)) { fwrite(STDERR, "bloco não encontrado\n"); exit(1); }
function ai_str($v, int $n): string { return mb_substr((string)$v, 0, $n); }   // (fora do bloco)
eval($m[1]);

$fails = 0;
function ok($c, $msg) { global $fails; echo ($c ? 'OK   ' : 'FAIL ') . $msg . "\n"; if (!$c) $fails++; }

// ── resultados vindos dos agentes ──
$t = ai_norm_tree(['steps' => [['detail' => "pip install transformers>=4.40,<6\nlinha 2\x07"]]], 0, true);
ok($t['steps'][0]['detail'] === "pip install transformers>=4.40,<6\nlinha 2", 'resultado de instalação/tarefa mantém < > e quebras de linha (o browser faz o escape)');
ok(ai_norm_tree(['x' => '<b>a</b>'])['x'] === 'ba/b', 'inventário e o resto continuam sem < >');

// ── UUID ──
$u = ai_uuid4();
ok(preg_match(AI_JOB_UUID, $u) === 1 && $u !== ai_uuid4(), "UUID v4 gerado ($u)");

// ── especificação ──
[$s, $e] = ai_job_spec(['type' => 'imgtools.image_stats', 'params' => '{"path": "/dados"}', 'priority' => '7',
                        'requirements' => ['gpus' => 1, 'vram_mb' => 10000, 'tags' => 'GPU, lab'], 'inputs' => "s3:bucket/in\n\npath:/dados/x",
                        'outputs' => [['kind' => 's3', 'ref' => 'bucket/out', 'name' => 'saída']], 'timeout' => 3600, 'max_attempts' => 3]);
ok($e === null && $s['priority'] === 7 && $s['req'] === ['gpus' => 1, 'vram_mb' => 10000, 'tags' => ['gpu', 'lab']], 'spec válida normalizada (prioridade, requisitos, etiquetas em minúsculas)');
ok($s['params'] === '{"path":"/dados"}' && count($s['inputs']) === 2 && $s['inputs'][0] === ['kind' => 's3', 'ref' => 'bucket/in', 'name' => ''], 'parâmetros e entradas "tipo:ref" (linhas vazias ignoradas)');
ok($s['timeout'] === 3600 && $s['max_attempts'] === 3 && $s['auto_recover'] === false && $s['server_id'] === null && $s['name'] === 'imgtools.image_stats', 'timeout, tentativas, nome por omissão');
[$s] = ai_job_spec(['type' => 'imgtools.image_stats']);
ok($s['priority'] === 5 && $s['timeout'] === 86400 && $s['params'] === '{}' && $s['req'] === [], 'valores por omissão (prioridade 5, 24 h, params {})');
[$s] = ai_job_spec(['type' => 'a1.b', 'requirements' => ['vram_mb' => 8000]]);
ok($s['req']['gpus'] === 1, 'VRAM pedida implica 1 GPU');
foreach ([
    [['type' => 'bash -c "rm -rf /"'], 'Tipo inválido', 'tipo com comando shell recusado'],
    [['type' => '../x.y'], 'Tipo inválido', 'tipo com ../ recusado'],
    [['type' => 'imgtools.image_stats', 'params' => '[1,2]'], 'objecto JSON', 'parâmetros em lista recusados'],
    [['type' => 'imgtools.image_stats', 'params' => '{x'], 'JSON inválido', 'parâmetros mal formados'],
    [['type' => 'imgtools.image_stats', 'params' => ['a' => str_repeat('x', 70000)]], 'demasiado grande', 'parâmetros > 64 KB'],
    [['type' => 'imgtools.image_stats', 'priority' => 12], 'Prioridade', 'prioridade fora de 0–9'],
    [['type' => 'imgtools.image_stats', 'priority' => 2.5], 'Prioridade', 'prioridade não inteira'],
    [['type' => 'imgtools.image_stats', 'timeout' => 5], 'Timeout', 'timeout < 60 s'],
    [['type' => 'imgtools.image_stats', 'max_attempts' => 0], 'Tentativas', '0 tentativas'],
    [['type' => 'imgtools.image_stats', 'requirements' => ['gpus' => -1]], 'gpus', 'GPUs negativas'],
    [['type' => 'imgtools.image_stats', 'requirements' => ['tags' => ['ok', 'x y<']]], 'Etiqueta', 'etiqueta inválida'],
    [['type' => 'imgtools.image_stats', 'inputs' => 'ftp:x'], 'tipo inválido', 'referência com tipo desconhecido'],
    [['type' => 'imgtools.image_stats', 'inputs' => 'semtipo'], 'tipo:referência', 'referência sem tipo'],
    [['type' => 'imgtools.image_stats', 'inputs' => 'job:abc'], 'UUID', 'job: sem UUID'],
    [['type' => 'imgtools.image_stats', 'outputs' => 'url:file:///etc/passwd'], 'http', 'url não http(s)'],
    [['type' => 'imgtools.image_stats', 'outputs' => [['kind' => 's3', 'ref' => "a\nb"]]], 'controlo', 'referência com controlo'],
    [['type' => 'imgtools.image_stats', 'uuid' => 'ABC'], 'UUID', 'UUID do cliente inválido'],
    [['type' => 'imgtools.image_stats', 'server_id' => 'x'], 'Servidor', 'servidor inválido'],
] as [$in, $want, $msg]) {
    [$s, $e] = ai_job_spec($in);
    ok($s === null && $e !== null && str_contains($e, $want), "recusa: $msg" . ($e && !str_contains($e, $want) ? " (deu: $e)" : ''));
}

// ── correspondência servidor ↔ tarefa ──
$srv = ['id' => 3, 'owner_id' => 10, 'maintenance' => false, 'plugins' => ['imgtools.image_stats'], 'gpus' => [['mem_total' => 8192], ['mem_total' => 24576], ['mem_total' => 24576]],
        'mem_kb' => 64 * 1024 * 1024, 'cores' => 16, 'tags' => ['GPU', 'lab'], 'cap' => ['max' => 2, 'running' => 0, 'accepting' => true, 'free_gpus' => [0, 1, 2]]];
$job = ['type' => 'imgtools.image_stats', 'req' => [], 'server_id' => null, 'created_by' => 10, 'creator_admin' => 0];
ok(ai_job_match($job, $srv) === null, 'servidor compatível (dono)');
ok(ai_job_match(['created_by' => 99] + $job, $srv) === 'sem permissão neste servidor', 'outro utilizador não admin: não corre em servidores alheios');
ok(ai_job_match(['created_by' => 99, 'creator_admin' => 1] + $job, $srv) === null, 'admin: corre em qualquer servidor');
ok(ai_job_match(['server_id' => 4] + $job, $srv) === 'fixada noutro servidor', 'fixada noutro servidor');
ok(ai_job_match($job, ['maintenance' => true] + $srv) === 'servidor em manutenção', 'manutenção');
ok(ai_job_match($job, ['cap' => ['max' => 2, 'running' => 2, 'accepting' => true, 'free_gpus' => []]] + $srv) === 'servidor sem capacidade', 'capacidade esgotada');
ok(ai_job_match($job, ['cap' => null] + $srv) === 'servidor sem capacidade', 'agente sem relatório de capacidade');
ok(ai_job_match(['type' => 'outro.plugin'] + $job, $srv) === 'tipo não instalado no servidor', 'tipo não instalado');
ok(ai_job_match(['req' => ['gpus' => 2, 'vram_mb' => 20000]] + $job, $srv) === null, '2 GPUs com 20 GB: as 2 de 24 GB servem');
ok(str_contains((string)ai_job_match(['req' => ['gpus' => 3, 'vram_mb' => 20000]] + $job, $srv), 'GPU'), '3 GPUs com 20 GB: só há 2');
$busy = $srv;
$busy['cap']['free_gpus'] = [0, 2];
ok(str_contains((string)ai_job_match(['req' => ['gpus' => 2, 'vram_mb' => 20000]] + $job, $busy), 'livres'), 'GPU 1 reservada: já não chegam');
ok(ai_job_match(['req' => ['mem_mb' => 128 * 1024]] + $job, $srv) === 'memória insuficiente', 'memória');
ok(ai_job_match(['req' => ['cpus' => 32]] + $job, $srv) === 'CPUs insuficientes', 'CPUs');
ok(ai_job_match(['req' => ['tags' => ['gpu']]] + $job, $srv) === null, 'etiquetas sem distinguir maiúsculas');
ok(str_contains((string)ai_job_match(['req' => ['tags' => ['gpu', 'a100']]] + $job, $srv), 'a100'), 'etiqueta em falta');

// ── reconciliação ──
$R = str_repeat('a', 32);
$R2 = str_repeat('b', 32);
$J = ['id' => 5, 'uuid' => $u, 'status' => 'assigned', 'run_id' => $R, 'last_run' => null, 'cancel_requested' => 0, 'failures' => 0, 'max_attempts' => 1, 'auto_recover' => 0];
$RUN = ['run_id' => $R, 'job_id' => 5, 'server_id' => 3];
$rep = fn($st, $x = []) => ['uuid' => $u, 'run_id' => $R, 'status' => $st] + $x;
$d = ai_job_decide($J, $RUN, $rep('accepted'), 3);
ok($d['set'] === ['status' => 'running'] && $d['lease'] && $d['reply'] === null && $d['run'] === 'running', 'aceite → running e renova o lease');
$d = ai_job_decide(['status' => 'running'] + $J, $RUN, $rep('running'), 3);
ok($d['set'] === ['status' => 'running'] && $d['lease'] && !$d['event'], 'running → renova o lease (sem evento)');
$d = ai_job_decide(['status' => 'interrupted'] + $J, $RUN, $rep('running'), 3);
ok($d['set']['status'] === 'running' && $d['stat'] === 'reconciled' && $d['event'][0] === 'jobreconcile', 'interrupted + a execução continua → reconciliada (running)');
$d = ai_job_decide(['status' => 'interrupted'] + $J, $RUN, $rep('completed'), 3);
ok($d['set']['status'] === 'completed' && $d['reply'] === 'ack', 'interrupted + terminou durante a falha de rede → completed');
$d = ai_job_decide(['status' => 'running'] + $J, $RUN, $rep('completed'), 3);
ok($d['set']['status'] === 'completed' && $d['reply'] === 'ack' && $d['event'][0] === 'jobdone', 'completed → ack');
$d = ai_job_decide(['status' => 'running'] + $J, $RUN, $rep('failed', ['error' => 'código 1']), 3);
ok($d['set']['status'] === 'failed' && $d['set']['failures'] === 1 && $d['reply'] === 'ack', 'falhou sem mais tentativas → failed');
$d = ai_job_decide(['status' => 'running', 'max_attempts' => 3, 'failures' => 1] + $J, $RUN, $rep('failed', ['error' => 'código 1']), 3);
ok($d['set']['status'] === 'queued' && $d['set']['run_id'] === null && $d['set']['failures'] === 2 && $d['event'][0] === 'jobretry', 'falhou com tentativas restantes → volta à fila (retry automático)');
$d = ai_job_decide(['status' => 'running', 'max_attempts' => 3, 'failures' => 2] + $J, $RUN, $rep('failed'), 3);
ok($d['set']['status'] === 'failed', 'última tentativa falhada → failed');
$d = ai_job_decide(['status' => 'running', 'cancel_requested' => 1, 'max_attempts' => 3] + $J, $RUN, $rep('failed'), 3);
ok($d['set']['status'] === 'cancelled', 'cancelamento pedido + o processo terminou com erro → cancelled (sem retry)');
$d = ai_job_decide(['status' => 'running'] + $J, $RUN, $rep('cancelled'), 3);
ok($d['set']['status'] === 'cancelled' && $d['reply'] === 'ack', 'cancelled → ack');
$d = ai_job_decide($J, $RUN, $rep('rejected', ['error' => 'sem capacidade']), 3);
ok($d['set']['status'] === 'queued' && $d['run'] === 'rejected' && $d['reply'] === 'ack' && str_contains($d['set']['error'], 'sem capacidade'), 'recusada pelo agente → volta à fila');
$d = ai_job_decide(['status' => 'running'] + $J, $RUN, $rep('interrupted', ['error' => 'reinício']), 3);
ok($d['set']['status'] === 'interrupted' && $d['stat'] === 'interrupted', 'processo perdido → interrupted');
$d = ai_job_decide(['status' => 'running', 'auto_recover' => 1] + $J, $RUN, $rep('interrupted'), 3);
ok($d['set']['status'] === 'queued' && $d['set']['recover_of'] === $R && $d['event'][0] === 'jobrecover', 'processo perdido + recuperação automática → fila com recover_of');
// execuções que não são a actual
$d = ai_job_decide(['status' => 'running', 'run_id' => $R2] + $J, ['run_id' => $R] + $RUN, $rep('running'), 3);
ok($d['reply'] === 'abort' && $d['run'] === 'superseded' && $d['set'] === null, 'execução antiga a correr depois de um retry → abort (sem duplicar o resultado)');
$d = ai_job_decide(['status' => 'running', 'run_id' => $R2] + $J, $RUN, $rep('completed'), 3);
ok($d['reply'] === 'ack' && $d['set'] === null && $d['run'] === 'completed', 'execução antiga terminada → ack, a tarefa não muda');
$d = ai_job_decide(['status' => 'queued', 'run_id' => null, 'last_run' => $R] + $J, $RUN, $rep('running'), 3);
ok($d['set']['status'] === 'running' && $d['set']['run_id'] === $R && $d['stat'] === 'readopted' && $d['lease'], 'em fila após lease expirado + a execução reaparece viva → retomada (não arranca outra)');
$d = ai_job_decide(['status' => 'queued', 'run_id' => null, 'last_run' => $R, 'cancel_requested' => 1] + $J, $RUN, $rep('running'), 3);
ok($d['reply'] === 'abort', 'retomar não acontece se foi pedido o cancelamento');
$d = ai_job_decide(['status' => 'queued', 'run_id' => null, 'last_run' => null] + $J, $RUN, $rep('running'), 3);
ok($d['reply'] === 'abort', 'em fila depois de um retry (sem last_run) → execução antiga parada');
$d = ai_job_decide(['status' => 'cancelled'] + $J, $RUN, $rep('running'), 3);
ok($d['reply'] === 'abort' && str_contains($d['reason'], 'terminou'), 'cancelada no PK enquanto o servidor estava offline → abort ao voltar');
$d = ai_job_decide(['status' => 'completed'] + $J, $RUN, $rep('completed'), 3);
ok($d['reply'] === 'ack' && $d['set'] === null, 'relatório final repetido (ack perdido) → só ack (idempotente)');
$d = ai_job_decide(null, null, $rep('running'), 3);
ok($d['reply'] === 'abort' && $d['stat'] === 'aborted', 'tarefa desconhecida → abort');
$d = ai_job_decide(null, null, $rep('failed'), 3);
ok($d['reply'] === 'ack', 'tarefa desconhecida já terminada → ack (o agente deixa de a reportar)');
$d = ai_job_decide(['status' => 'running'] + $J, $RUN, $rep('running'), 4);
ok($d['reply'] === 'abort', 'execução reportada por outro servidor → abort');
$d = ai_job_decide(['status' => 'running'] + $J, ['job_id' => 6] + $RUN, $rep('running'), 3);
ok($d['reply'] === 'abort', 'run_id de outra tarefa → abort');
$d = ai_job_decide(['status' => 'running'] + $J, $RUN, $rep('weird'), 3);
ok($d['reply'] === null && $d['set'] === null, 'estado desconhecido ignorado');

// ── no_retry: parâmetros inválidos no agente → falha definitiva (repetir não adianta) ──
$d = ai_job_decide(['status' => 'running', 'max_attempts' => 3, 'failures' => 0] + $J, $RUN, $rep('failed', ['error' => 'parâmetros inválidos: x', 'no_retry' => true]), 3);
ok($d['set']['status'] === 'failed' && $d['event'][0] === 'jobfail', 'falha com no_retry → failed sem nova tentativa');

// ── executor genérico: manifesto dos plugins ──
$pk = json_decode(file_get_contents(__DIR__ . '/../../assets/aiimage/packages/pkdemo/package.json'), true);
foreach ($pk['plugins'] as $id => $p) { [$x, $e] = ai_plugin_spec($p); ok($e === null && $x['runtime'] === ($p['runtime'] ?? 'python'), "pkdemo.$id: manifesto válido ({$x['runtime']})"); }
[$x] = ai_plugin_spec($pk['plugins']['file_process']);
ok($x['venv'] === ['name' => 'pkdemo', 'create' => true, 'system_site' => false] && $x['params']->input['type'] === 'path' && $x['resources'] === ['cpus' => 1.0, 'mem_mb' => 256], 'venv, esquema e recursos normalizados');
[$x] = ai_plugin_spec($pk['plugins']['cpu_burn_docker']);
ok($x['docker'] === ['image' => 'python:3.12-slim', 'python' => 'python3', 'network' => false, 'gpu' => false, 'pull' => 'missing'], 'docker normalizado (sem rede por omissão)');
foreach ([
    [['runtime' => 'shell'], 'runtime', 'runtime shell recusado'],
    [['runtime' => 'docker', 'docker' => ['image' => 'x; rm -rf /']], 'imagem', 'imagem docker com shell recusada'],
    [['runtime' => 'docker', 'docker' => ['image' => 'alpine', 'python' => 'sh -c']], 'python', 'interpretador arbitrário no docker recusado'],
    [['runtime' => 'venv', 'venv' => '../../etc'], 'venv', 'nome de venv com ../ recusado'],
    [['params' => ['a' => ['type' => 'code']]], 'tipo', 'tipo de parâmetro desconhecido'],
    [['params' => ['a' => ['type' => 'int', 'min' => 1, 'default' => 0]]], 'default', 'default fora dos limites'],
    [['params' => ['a' => ['type' => 'path', 'area' => 'etc']]], 'área', 'área de caminho desconhecida'],
    [['params' => ['a' => ['type' => 'enum']]], 'values', 'enum sem valores'],
    [['params' => [1, 2]], 'objecto', 'params em lista'],
    [['resources' => ['gpus' => 1.5]], 'resources.gpus', 'GPUs fraccionárias'],
    [['timeout' => 1], 'timeout', 'timeout de 1 s'],
] as [$p, $want, $msg]) { [$x, $e] = ai_plugin_spec($p); ok($x === null && str_contains((string)$e, $want), "manifesto recusado: $msg" . ($e && !str_contains($e, $want) ? " (deu: $e)" : '')); }

// ── executor genérico: parâmetros contra o esquema ──
[$fp] = ai_plugin_spec($pk['plugins']['file_process']);
[$c, $e] = ai_param_check($fp['params'], ['input' => 'fotos/2024/', 'pattern' => '*.jpg']);
ok($e === null && $c === ['input' => 'fotos/2024', 'pattern' => '*.jpg', 'hash' => 'sha256', 'max_files' => 100000, 'throttle_ms' => 0], 'parâmetros válidos + valores por omissão');
[$c, $e] = ai_param_check($fp['params'], ['input' => 'a/../b', 'max_files' => '10']);
ok($e === null && $c['input'] === 'b' && $c['max_files'] === 10, 'caminho normalizado e número em texto aceite');
foreach ([
    [['pattern' => '*'], 'obrigatório'], [['input' => '../x'], 'dentro da área'], [['input' => 'x', 'hash' => 'crc'], 'um de'],
    [['input' => 'x', 'pattern' => 'a;rm'], 'padrão'], [['input' => 'x', 'max_files' => 0], 'limites'], [['input' => 'x', 'max_files' => 1.5], 'inteiro'],
    [['input' => 'x', 'cmd' => 'ls'], 'desconhecido'], [['input' => ['x']], 'caminho'],
] as [$p, $want]) { [$c, $e] = ai_param_check($fp['params'], $p); ok($c === null && str_contains((string)$e, $want), 'parâmetros recusados: ' . json_encode($p) . " → $e"); }
[$c, $e] = ai_param_check(null, ['qualquer' => 1]);
ok($e === null && $c === ['qualquer' => 1], 'plugin sem esquema: parâmetros aceites como vêm (o agente decide)');
[$c, $e] = ai_param_check(['l' => ['type' => 'list', 'items' => 'int', 'max_items' => 2, 'min' => 0]], ['l' => [1, 2, 3]]);
ok($c === null && str_contains($e, 'lista'), 'lista acima do máximo recusada');
[$c, $e] = ai_param_check(['l' => ['type' => 'list', 'items' => 'int', 'max_items' => 3, 'min' => 0]], ['l' => [1, -2]]);
ok($c === null && str_contains($e, 'limites'), 'elemento da lista fora dos limites recusado');
[$c, $e] = ai_param_check(['b' => ['type' => 'bool']], ['b' => 'true']);
ok($e === null && $c['b'] === true, 'bool em texto');

// ── recursos do plugin na correspondência (agente 2.5+: CPUs e memória livres) ──
ok(ai_plugin_need(['cpus' => 2], ['resources' => ['cpus' => 0.5, 'mem_mb' => 512, 'gpus' => 1]]) === ['cpus' => 2, 'mem_mb' => 512, 'gpus' => 1], 'requisitos = máximo entre o pedido e a reserva do plugin');
$s2 = ['pinfo' => ['imgtools.image_stats' => ['resources' => ['gpus' => 1, 'mem_mb' => 1024]]]] + $srv;
ok(ai_job_match($job, $s2) === null, 'plugin que precisa de 1 GPU: há GPUs livres');
ok(str_contains((string)ai_job_match($job, ['cap' => ['free_gpus' => []] + $srv['cap']] + $s2), 'GPU'), 'plugin que precisa de GPU sem GPUs livres → não atribuído');
ok(ai_job_match($job, ['cap' => ['mem_free_mb' => 512] + $srv['cap']] + $s2) === 'memória livre insuficiente agora', 'memória livre (reportada pelo agente) abaixo da reserva do plugin');
ok(ai_job_match(['req' => ['cpus' => 4]] + $job, ['cap' => ['cpus_free' => 2.5] + $srv['cap']] + $srv) === 'CPUs livres insuficientes agora', 'CPUs livres abaixo do pedido');
ok(ai_job_match(['req' => ['cpus' => 2]] + $job, ['cap' => ['cpus_free' => 2.5] + $srv['cap']] + $srv) === null, 'CPUs livres suficientes');
ok(str_contains((string)ai_job_match($job, ['pinfo' => ['imgtools.image_stats' => ['unavailable' => 'docker não instalado']]] + $srv), 'indisponível'), 'plugin indisponível no servidor (sem Docker) → não atribuído');

// ── progresso estruturado ──
$pg = ai_norm_progress(['pct' => 150, 'msg' => '<b>x', 'step' => 3, 'total' => 10, 'eta' => 12.7, 'metrics' => ['ops/s' => 5, 'ok' => '1.5', 'bad' => 'x', 'img_s' => 2]]);
ok($pg === ['pct' => 100.0, 'msg' => 'bx', 'step' => 3, 'total' => 10, 'eta' => 12, 'metrics' => ['ok' => 1.5, 'img_s' => 2.0]], 'progresso normalizado (limites, métricas numéricas): ' . json_encode($pg));

echo $fails ? "\n$fails falha(s)\n" : "\nTudo ok\n";
exit($fails ? 1 : 0);

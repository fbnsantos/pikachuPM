<?php
// Teste do escalonador leve do PK (plano global, reservas, categorias, limites, preempção de lotes) sem MySQL.
// Uso: php tests/aiimage/test_sched.php   (código 0 = tudo ok)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$src = file_get_contents(__DIR__ . '/../../api/aiimage.php');
if (!preg_match('/\n(function ai_n\(.*?)\n\$action = \$_GET/s', $src, $m)) { fwrite(STDERR, "bloco não encontrado\n"); exit(1); }
function ai_str($v, int $n): string { return mb_substr((string)$v, 0, $n); }   // (fora do bloco)
eval($m[1]);

$fails = 0;
function ok($c, $msg) { global $fails; echo ($c ? 'OK   ' : 'FAIL ') . $msg . "\n"; if (!$c) $fails++; }

$NOW = 1800000000;
$CFG = ai_sched_config([]);
const GB = 1024;
// servidor: GPUs [[total MiB, usada MiB, util %], …]
function srv(int $id, array $gpus = [], array $o = []): array {
    global $NOW;
    $g = array_map(fn($x) => ['name' => 'GPU', 'mem_total' => $x[0], 'mem_used' => $x[1] ?? 0, 'util' => $x[2] ?? 0], $gpus);
    return array_replace_recursive(['id' => $id, 'name' => "s$id", 'owner_id' => 1, 'maintenance' => false, 'plugins' => ['pk.t', 'pk.train'],
        'pinfo' => ['pk.t' => ['id' => 'pk.t'], 'pk.train' => ['id' => 'pk.train', 'kind' => 'train']],
        'gpus' => $g, 'mem_kb' => 64 * 1048576, 'cores' => 16, 'tags' => [],
        'cap' => ['max' => 4, 'running' => 0, 'accepting' => true, 'free_gpus' => array_keys($g), 'cpus_free' => 16, 'mem_free_mb' => 60000],
        'seen_ts' => $NOW - 5, 'cpu_pct' => 10, 'disk_free_mb' => 500000, 'cached' => [], 'models' => []], $o);
}
function job(int $id, array $o = []): array {
    global $NOW;
    return array_replace(['id' => $id, 'uuid' => sprintf('%08d-0000-4000-8000-000000000000', $id), 'type' => 'pk.t', 'category' => 'batch', 'priority' => 5,
        'req' => [], 'inputs' => [], 'server_id' => null, 'created_by' => 1, 'creator_admin' => 1, 'queued_ts' => $NOW - 10], $o);
}
function plan(array $jobs, array $srvs, array $cfg = [], array $counts = []): array {
    global $NOW, $CFG;
    return ai_sched_plan($jobs, $srvs, ai_sched_config(array_replace_recursive($CFG, $cfg)), $NOW, $counts);
}
$at = fn($p, $jid) => $p['place'][$jid][0] ?? null;

// ── VRAM: por GPU de um servidor, nunca agregada ──
$p = plan([job(1, ['req' => ['gpus' => 1, 'vram_mb' => 40 * GB]])], [srv(1, [[24 * GB], [24 * GB]]), srv(2, [[48 * GB]])]);
ok($at($p, 1) === 2, 'VRAM 40 GB: escolhe a GPU de 48 GB, não soma 2×24 GB do mesmo servidor');
$p = plan([job(1, ['req' => ['gpus' => 1, 'vram_mb' => 40 * GB]])], [srv(1, [[24 * GB], [24 * GB]]), srv(2, [[24 * GB]])]);
ok(!isset($p['place'][1]) && strpos($p['wait'][1], 'não se soma') !== false, 'VRAM 40 GB com 24 GB em todo o lado → espera (24+24 entre servidores não conta): ' . $p['wait'][1]);
$p = plan([job(1, ['req' => ['gpus' => 1, 'vram_mb' => 20 * GB]])], [srv(1, [[24 * GB, 10 * GB]]), srv(2, [[24 * GB, 0]])]);
ok($at($p, 1) === 2, 'VRAM livre real (total − usada por outros processos) conta');
$p = plan([job(1, ['req' => ['gpus' => 1, 'vram_mb' => 10 * GB]])], [srv(1, [[80 * GB]]), srv(2, [[16 * GB]])]);
ok($at($p, 1) === 2, 'lote: encaixe justo (GPU de 16 GB, guarda a de 80 GB para tarefas grandes)');
$p = plan([job(1, ['req' => ['gpus' => 2, 'vram_mb' => 20 * GB]])], [srv(1, [[24 * GB]]), srv(2, [[24 * GB], [24 * GB]])]);
ok($at($p, 1) === 2 && $p['place'][1][1] === [0, 1], '2 GPUs: as duas no mesmo servidor');

// ── reservas: duas tarefas nunca contam com a mesma GPU ──
$p = plan([job(1, ['req' => ['gpus' => 1]]), job(2, ['req' => ['gpus' => 1]]), job(3, ['req' => ['gpus' => 1]])], [srv(1, [[24 * GB]]), srv(2, [[24 * GB]])]);
ok($at($p, 1) && $at($p, 2) && $at($p, 1) !== $at($p, 2) && !isset($p['place'][3]), 'reserva: 2 GPUs em 2 servidores → 2 tarefas em servidores diferentes, a 3.ª espera');
$p = plan([job(1, ['req' => ['gpus' => 1]]), job(2, ['req' => ['gpus' => 1]])], [srv(1, [[24 * GB], [24 * GB]])]);
ok($p['place'][1][1] !== $p['place'][2][1] && $at($p, 1) === 1 && $at($p, 2) === 1, 'reserva: GPUs diferentes no mesmo servidor (' . json_encode([$p['place'][1][1], $p['place'][2][1]]) . ')');
$p = plan([job(1, ['req' => ['mem_mb' => 40000]]), job(2, ['req' => ['mem_mb' => 40000]])], [srv(1)]);
ok($at($p, 1) === 1 && !isset($p['place'][2]) && strpos($p['wait'][2], 'memória') !== false, 'reserva de RAM: a 2.ª não cabe na memória livre que sobra');
$p = plan([job(1, ['req' => ['cpus' => 10]]), job(2, ['req' => ['cpus' => 10]])], [srv(1)]);
ok(!isset($p['place'][2]), 'reserva de CPUs');
$p = plan([job(1), job(2)], [srv(1, [], ['cap' => ['max' => 1]])]);
ok($at($p, 1) === 1 && !isset($p['place'][2]), 'limite de tarefas do agente (max) respeitado no plano');

// ── disco, modelos, cache ──
$p = plan([job(1, ['req' => ['disk_mb' => 100000]])], [srv(1, [], ['disk_free_mb' => 50000]), srv(2)]);
ok($at($p, 1) === 2, 'disco livre insuficiente → outro servidor');
$p = plan([job(1, ['req' => ['models' => ['yolo:2']]])], [srv(1, [], ['models' => ['yolo' => ['1']]]), srv(2, [], ['models' => ['yolo' => ['1', '2']]])]);
ok($at($p, 1) === 2, 'modelo com versão: só o servidor que tem yolo:2');
$p = plan([job(1, ['req' => ['models' => ['sam']]])], [srv(1)]);
ok(!isset($p['place'][1]) && strpos($p['wait'][1], 'modelo sam') !== false, 'modelo em falta → espera com o motivo');
$p = plan([job(1, ['inputs' => [['kind' => 'dataset', 'ref' => 'coco/train']]])], [srv(1), srv(2, [], ['cached' => ['dataset:coco' => 1]])]);
ok($at($p, 1) === 2 && strpos(implode(';', $p['place'][1][3]), 'cache') !== false, 'afinidade: dataset em cache no servidor 2');
$p = plan([job(1, ['inputs' => [['kind' => 's3', 'ref' => 'bucket/img/a.png']]])], [srv(1), srv(2, [], ['cached' => ['s3:bucket/img' => 1]])]);
ok($at($p, 1) === 2, 'afinidade: prefixo s3 em cache');
ok(!ai_sched_cached(['kind' => 's3', 'ref' => 'bucket/imgs'], ['s3:bucket/img' => 1]), 'prefixo só em fronteira de pasta (bucket/img ≠ bucket/imgs)');
$p = plan([job(1, ['affinity_servers' => [1]])], [srv(1, [], ['cpu_pct' => 60]), srv(2)]);
ok($at($p, 1) === 1, 'retoma: prefere o servidor com o checkpoint da execução anterior');
$cv = ai_sched_cache_view(ai_sched_norm_cached(['dataset:coco', 'model:yolo:2', 's3:b/x', 'bad', "dataset:a\x01", 7]));
ok(isset($cv['cached']['dataset:coco'], $cv['cached']['model:yolo'], $cv['cached']['s3:b/x']) && $cv['models'] === ['yolo' => ['2']] && count($cv['cached']) === 3, 'relatório de cache normalizado (lixo ignorado)');

// ── disponibilidade, selecção manual ──
$p = plan([job(1)], [srv(1, [], ['seen_ts' => $NOW - 3600]), srv(2, [], ['maintenance' => true])]);
ok(!isset($p['place'][1]), 'servidor sem heartbeat recente / em manutenção fora do plano: ' . $p['wait'][1]);
$p = plan([job(1, ['server_id' => 1])], [srv(1, [], ['cpu_pct' => 90]), srv(2)]);
ok($at($p, 1) === 1, 'selecção manual: fica no servidor escolhido mesmo que outro esteja mais livre');
$p = plan([job(1, ['server_id' => 1])], [srv(1, [], ['cap' => ['running' => 4]]), srv(2)]);
ok(!isset($p['place'][1]), 'selecção manual: espera pelo servidor escolhido (não muda sozinha)');
$p = plan([job(1, ['created_by' => 2, 'creator_admin' => 0])], [srv(1), srv(2, [], ['owner_id' => 2])]);
ok($at($p, 1) === 2, 'sem admin: só servidores do próprio utilizador');
$p = plan([job(1, ['avoid' => [2]])], [srv(1, [], ['cpu_pct' => 90]), srv(2)]);
ok($at($p, 1) === 1, 'servidor que recusou há pouco evitado');
$p = plan([job(1, ['planned_server_id' => 2, 'planned_ts' => $NOW - 600])], [srv(1, [], ['cpu_pct' => 30]), srv(2)]);
ok($at($p, 1) === 1, 'reservada para um servidor que não a recebeu a tempo → re-planeada noutro');
$p = plan([job(1, ['planned_server_id' => 1, 'planned_ts' => $NOW - 5])], [srv(1, [], ['cpu_pct' => 20]), srv(2, [], ['cpu_pct' => 15])]);
ok($at($p, 1) === 1, 'estabilidade: diferença pequena não muda a reserva');

// ── categorias, prioridades, filas ──
$p = plan([job(1, ['priority' => 9, 'req' => ['gpus' => 1]]), job(2, ['category' => 'interactive', 'priority' => 0, 'req' => ['gpus' => 1]])], [srv(1, [[24 * GB]])]);
ok($at($p, 2) === 1 && !isset($p['place'][1]), 'interactiva passa à frente de um lote de prioridade 9');
$p = plan([job(1, ['priority' => 3, 'req' => ['gpus' => 1]]), job(2, ['priority' => 7, 'req' => ['gpus' => 1]])], [srv(1, [[24 * GB]])]);
ok($at($p, 2) === 1, 'prioridade dentro da categoria');
$p = plan([job(1, ['priority' => 5, 'queued_ts' => $NOW - 3 * 3600, 'req' => ['gpus' => 1]]), job(2, ['priority' => 7, 'req' => ['gpus' => 1]])], [srv(1, [[24 * GB]])]);
ok($at($p, 1) === 1, 'envelhecimento: 3 h em fila (+3) passa à frente de prioridade 7');
$p = plan([job(1, ['priority' => 5, 'queued_ts' => $NOW - 3 * 3600, 'req' => ['gpus' => 1]]), job(2, ['priority' => 9, 'req' => ['gpus' => 1]])], [srv(1, [[24 * GB]])]);
ok($at($p, 2) === 1, 'envelhecimento limitado a +3 (prioridade 9 continua à frente)');
$p = plan([job(1, ['category' => 'interactive', 'req' => ['gpus' => 1]])], [srv(1, [[24 * GB, 0, 80], [24 * GB, 0, 5]])]);
ok($p['place'][1][1] === [1], 'interactiva: GPU menos ocupada');
$p = plan([job(1, ['category' => 'interactive'])], [srv(1, [], ['seen_ts' => $NOW - 100]), srv(2, [], ['seen_ts' => $NOW - 2, 'cpu_pct' => 40])]);
ok($at($p, 1) === 2, 'interactiva: prefere o servidor ouvido há menos tempo (latência)');
$p = plan([job(1, ['category' => 'training', 'type' => 'pk.train']), job(2, ['category' => 'training', 'type' => 'pk.train'])], [srv(1), srv(2)]);
ok($at($p, 1) && $at($p, 2) && $at($p, 1) !== $at($p, 2), 'treinos: um por servidor (limite por servidor 1)');
$p = plan([job(1, ['category' => 'training', 'type' => 'pk.train'])], [srv(1, [], ['cat_running' => ['training' => 1]])]);
ok(!isset($p['place'][1]) && strpos($p['wait'][1], 'por servidor') !== false, 'limite por servidor: ' . $p['wait'][1]);
$p = plan([job(1, ['category' => 'training', 'type' => 'pk.train']), job(2, ['category' => 'training', 'type' => 'pk.train']), job(3, ['category' => 'training', 'type' => 'pk.train'])],
          [srv(1), srv(2), srv(3)], ['per_user' => ['training' => 2]]);
ok(count($p['place']) === 2 && strpos($p['wait'][3] ?? '', 'utilizador') !== false, 'limite por utilizador (2 treinos)');
$p = plan([job(1), job(2)], [srv(1)], ['limits' => ['batch' => 3]], ['global' => ['batch' => 2]]);
ok(count($p['place']) === 1 && strpos($p['wait'][2], 'global') !== false, 'limite global (3 lotes, 2 já a correr)');
$p = plan([job(1, ['req' => ['gpus' => 1]]), job(2, ['category' => 'interactive', 'req' => ['gpus' => 1]])], [srv(1, [[24 * GB], [24 * GB]])], ['reserve_gpus' => 1]);
ok($at($p, 2) === 1 && $at($p, 1) === null, 'GPUs guardadas para interactivas: a interactiva fica com uma, o lote não ocupa a última livre');
$p = plan([job(1, ['req' => ['gpus' => 1]])], [srv(1, [[24 * GB], [24 * GB]])], ['reserve_gpus' => 1]);
ok($at($p, 1) === 1, 'GPUs guardadas: com 2 livres o lote fica com uma');
ok(ai_sched_category(null, ['kind' => 'train']) === 'training' && ai_sched_category(null, ['kind' => 'infer']) === 'batch' && ai_sched_category('interactive', ['kind' => 'train']) === 'interactive',
   'categoria por omissão a partir do plugin (treino → training)');

// ── preempção: só lotes interrompíveis, nunca treinos ──
$full = [];
function busy1(array $s, array $running): array { $s['cap']['running'] = 1; $s['cap']['free_gpus'] = []; $s['running_jobs'] = $running; return $s; }
$batchRun = ['uuid' => 'b-1', 'type' => 'pk.t', 'category' => 'batch', 'preemptible' => true, 'req' => ['gpus' => 1], 'gpus' => [0], 'preemptions' => 0];
$ij = job(9, ['category' => 'interactive', 'req' => ['gpus' => 1], 'queued_ts' => $NOW - 60]);
$p = plan([$ij], [busy1(srv(1, [[24 * GB, 20 * GB]]), [$batchRun])]);
ok(($p['preempt'][0] ?? null) === [9, 'b-1', 1] && strpos($p['wait'][9], 'suspender') !== false, 'interactiva à espera há 60 s → suspende o lote interrompível que lhe dá lugar');
$p = plan([job(9, ['category' => 'interactive', 'req' => ['gpus' => 1], 'queued_ts' => $NOW - 5])], [busy1(srv(1, [[24 * GB, 20 * GB]]), [$batchRun])]);
ok(!$p['preempt'], 'antes de preempt_after (30 s) não suspende nada');
$p = plan([$ij], [busy1(srv(1, [[24 * GB, 20 * GB]]), [array_merge($batchRun, ['category' => 'training'])])]);
ok(!$p['preempt'], 'treino nunca é suspenso');
$p = plan([$ij], [busy1(srv(1, [[24 * GB, 20 * GB]]), [array_merge($batchRun, ['preemptible' => false])])]);
ok(!$p['preempt'], 'lote não marcado como interrompível não é suspenso');
$p = plan([$ij], [busy1(srv(1, [[24 * GB, 20 * GB]]), [array_merge($batchRun, ['preemptions' => 3])])]);
ok(!$p['preempt'], 'um lote já suspenso 3 vezes não volta a ser suspenso');
$p = plan([job(9, ['category' => 'interactive', 'req' => ['gpus' => 1, 'vram_mb' => 40 * GB], 'queued_ts' => $NOW - 60])], [busy1(srv(1, [[24 * GB, 20 * GB]]), [$batchRun])]);
ok(!$p['preempt'], 'não suspende se mesmo assim a interactiva não couber (VRAM 40 GB numa GPU de 24 GB)');
$p = plan([job(1, ['req' => ['gpus' => 1], 'queued_ts' => $NOW - 600])], [busy1(srv(1, [[24 * GB, 20 * GB]]), [$batchRun])]);
ok(!$p['preempt'], 'só as interactivas suspendem lotes');
$p = plan([$ij, job(10, ['category' => 'interactive', 'req' => ['gpus' => 1], 'queued_ts' => $NOW - 60])], [busy1(srv(1, [[24 * GB, 20 * GB]]), [$batchRun])]);
ok(count($p['preempt']) === 1, 'o mesmo lote não é suspenso duas vezes no mesmo plano');

// decisão: o relatório final de um lote suspenso volta a pô-lo na fila com checkpoint
$J = ['id' => 5, 'uuid' => 'u', 'status' => 'running', 'run_id' => str_repeat('a', 32), 'cancel_requested' => 0, 'preempt_requested' => 1, 'preemptions' => 1, 'failures' => 0, 'max_attempts' => 1];
$R = ['job_id' => 5, 'server_id' => 1];
$d = ai_job_decide($J, $R, ['run_id' => str_repeat('a', 32), 'status' => 'cancelled'], 1);
ok(($d['set']['status'] ?? '') === 'queued' && $d['set']['recover_of'] === str_repeat('a', 32) && $d['set']['preemptions'] === 2 && $d['set']['preempt_requested'] === 0 && $d['reply'] === 'ack',
   'lote suspenso → em fila com recover_of (retoma do checkpoint), preemptions+1');
$d = ai_job_decide(array_merge($J, ['cancel_requested' => 1]), $R, ['run_id' => str_repeat('a', 32), 'status' => 'cancelled'], 1);
ok(($d['set']['status'] ?? '') === 'cancelled', 'cancelamento do utilizador ganha à suspensão');
$d = ai_job_decide($J, $R, ['run_id' => str_repeat('a', 32), 'status' => 'completed'], 1);
ok(($d['set']['status'] ?? '') === 'completed', 'lote que terminou antes de ser suspenso fica concluído');

// ── especificação e configuração ──
[$s, $e] = ai_job_spec(['type' => 'pk.t', 'category' => 'interactive', 'requirements' => ['disk_mb' => 2048, 'models' => 'yolo:2, sam'], 'preemptible' => true]);
ok($e === null && $s['category'] === 'interactive' && $s['req']['disk_mb'] === 2048 && $s['req']['models'] === ['yolo:2', 'sam'] && $s['preemptible'] === false,
   'spec: categoria, disco, modelos (interrompível só para lotes)');
[$s] = ai_job_spec(['type' => 'pk.t', 'preemptible' => 1]);
ok($s['category'] === null && $s['preemptible'] === true, 'spec: lote interrompível; categoria automática');
foreach ([[['category' => 'gpu'], 'Categoria'], [['requirements' => ['models' => '../x']], 'Modelo inválido'], [['requirements' => ['models' => array_fill(0, 11, 'm')]], 'no máximo 10']] as [$x, $want]) {
    [, $e] = ai_job_spec(['type' => 'pk.t'] + $x);
    ok($e !== null && strpos($e, $want) !== false, "spec recusada: $e");
}
$c = ai_sched_config(['limits' => ['batch' => -3, 'interactive' => '2', 'gpu' => 9], 'reserve_gpus' => 99, 'preempt_after' => 1, 'x' => 1]);
ok($c['limits']['batch'] === 0 && $c['limits']['interactive'] === 2 && !isset($c['limits']['gpu']) && $c['reserve_gpus'] === 16 && $c['preempt_after'] === 5 && !isset($c['x']),
   'configuração limitada aos valores válidos');

// vista de um servidor a partir do heartbeat
$v = ai_sched_server_view(['id' => 3, 'name' => 'g', 'owner_id' => 1, 'maintenance' => 0, 'tags' => '["gpu"]'],
    ['plugins' => [['id' => 'pk.t']], 'storage' => ['disk' => ['free' => 10 * 1048576 * 1024], 'cached' => ['dataset:coco', 'model:yolo:2']], 'models' => ['items' => [['name' => 'sam', 'version' => '1']]]],
    ['cpu_pct' => 12, 'gpus' => [['mem_total' => 24576, 'mem_used' => 0]], 'mem' => ['total' => 1048576], 'cores' => 8],
    ['max' => 2, 'running' => 1, 'accepting' => true, 'free_gpus' => [0, '0', 'x'], 'cpus_free' => 6, 'mem_free_mb' => 900], 1, $NOW);
ok($v['cap']['running'] === 2 && $v['cap']['accepting'] === false && $v['cap']['free_gpus'] === [0] && $v['disk_free_mb'] == 10240
   && $v['models'] === ['yolo' => ['2'], 'sam' => ['1']] && isset($v['cached']['dataset:coco']) && $v['tags'] === ['gpu'], 'vista do servidor (atribuições pendentes contam; modelos do relatório e da cache)');

echo $fails ? "$fails falha(s)\n" : "Tudo ok\n";
exit($fails ? 1 : 0);

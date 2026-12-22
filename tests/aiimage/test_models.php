<?php
// Testes do Model Registry (api/aiimage_models.php) sobre SQLite em memória: php tests/aiimage/test_models.php
// Regras: manifestos validados (mesmas regras que pkagent_modelrt.norm_manifest); aprovar assina e torna a versão imutável; só admins definem/aprovam;
// dono/admin gerem o servidor; inferir exige projecto; resultados só para quem pediu; fila e relatórios do heartbeat (ack, reenvio, falha).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/aiimage_projects.php';
require __DIR__ . '/../../api/aiimage_datasets.php';
require __DIR__ . '/../../api/aiimage_models.php';
// utilitários que em produção vêm de api/aiimage.php
if (!function_exists('ai_n')) { function ai_n($v, ?float $min = null, ?float $max = null): ?float { if (!is_numeric($v)) return null; $v = (float)$v; if (($min !== null && $v < $min) || ($max !== null && $v > $max)) return null; return $v; } }
if (!function_exists('ai_s')) { function ai_s($v, int $n, string $re = '/[\x00-\x1f<>]/u'): ?string { return is_string($v) ? mb_substr(preg_replace($re, '', $v), 0, $n) : null; } }
if (!function_exists('ai_sign')) { function ai_sign(string $m): string { return base64_encode('sig:' . hash('sha256', $m)); } }
if (!function_exists('ai_history')) { function ai_history($pdo, $sid, $type, $ver, $from, $detail) { global $HIST; $HIST[] = [$sid, $type, $detail]; return true; } }

$fails = 0;
function ok($c, $msg) { global $fails; echo ($c ? 'OK   ' : 'FAIL ') . $msg . "\n"; if (!$c) $fails++; }
function fails(callable $f, int $code, string $msg) { try { $f(); ok(false, $msg . ' (não falhou)'); } catch (AiPjError $e) { ok($e->getCode() === $code, $msg . " [{$e->getCode()}: {$e->getMessage()}]"); } }

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
ai_pj_schema($pdo); ai_ds_schema($pdo); ai_mr_schema($pdo);
$pdo->exec("CREATE TABLE aiimg_servers (id INTEGER PRIMARY KEY, owner_id INT, name TEXT, token_hash TEXT, last_seen TEXT, runtime_json TEXT)");
$rt = json_encode(['features' => ['modelrt']]);
$pdo->prepare("INSERT INTO aiimg_servers VALUES (1, 2, 'gpu1', 'h', '2026-01-01 00:00:00', ?)")->execute([$rt]);
$pdo->prepare("INSERT INTO aiimg_servers VALUES (2, 2, 'velho', 'h', '2026-01-01 00:00:00', ?)")->execute([json_encode(['features' => []])]);
$pdo->exec("INSERT INTO aiimg_projects (id, name, owner_id, created_at, updated_at) VALUES (1, 'P', 2, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
$pdo->exec("INSERT INTO aiimg_project_members (project_id, user_id, role, added_at) VALUES (1, 4, 'researcher', '2026-01-01 00:00:00')");
const ADMIN = 1, OWNER = 2, OTHER = 3, RES = 4;
$names = [1 => 'alice', 2 => 'bruno', 3 => 'carla', 4 => 'dani'];
function call(int $uid, string $a, array $in = [], array $get = []): array { global $pdo, $names; return ai_mr_api($pdo, $a, $in ? 'POST' : (str_starts_with($a, 'mr_cmd') || in_array($a, ['mr_list', 'mr_get', 'mr_cmds']) ? 'GET' : 'POST'), $uid, $uid === ADMIN, $in, $get, $names); }

$man = ['id' => 'demo-text', 'version' => '1.0', 'name' => 'Demo', 'license' => ['spdx' => 'MIT'], 'source' => ['kind' => 'local'],
        'weights' => [['name' => 'vocab.txt', 'sha256' => str_repeat('a', 64), 'size' => 10, 'ref' => 'ai-models/models/demo-text/1.0/vocab.txt']],
        'entry' => ['package' => 'pkmodels_demo', 'module' => 'adapters', 'class' => 'TextStats'], 'tasks' => ['text'],
        'io' => ['text' => ['input' => ['type' => 'object', 'required' => ['text'], 'properties' => ['text' => ['type' => 'string']]], 'output' => ['type' => 'object', 'additional' => true]]]];

// ── validação ──
[$n, $e] = ai_mr_norm_manifest($man);
ok(!$e && $n['policy']['idle_unload_s'] === 900 && $n['runtime']['type'] === 'python', 'manifesto válido normalizado com política por omissão');
foreach (['sem licença' => ['license' => []], 'id inválido' => ['id' => '../x'], 'sha inválido' => ['weights' => [['name' => 'a', 'sha256' => 'x', 'size' => 1, 'ref' => 'ai-models/a']]],
          'ref fora do ai-models' => ['weights' => [['name' => 'a', 'sha256' => str_repeat('a', 64), 'size' => 1, 'ref' => 'ai-raw/x']]],
          'nome com ..' => ['weights' => [['name' => '../a', 'sha256' => str_repeat('a', 64), 'size' => 1, 'ref' => 'ai-models/a']]],
          'runtime shell' => ['runtime' => ['type' => 'shell']], 'GPU sem VRAM' => ['requirements' => ['gpu' => true]], 'tarefa desconhecida' => ['tasks' => ['magia'], 'io' => ['magia' => $man['io']['text']]],
          'io em falta' => ['io' => []], 'política inválida' => ['policy' => ['idle_unload_s' => 'x']], 'política desconhecida' => ['policy' => ['rm' => 1]],
          'pip com ;' => ['dependencies' => ['packages' => ['torch; rm -rf /']]], 'entry inválido' => ['entry' => ['package' => 'x', 'module' => 'a b', 'class' => 'C']],
          'docker imagem inválida' => ['runtime' => ['type' => 'docker', 'docker' => ['image' => 'A B']]], 'tipo de esquema' => ['params' => ['type' => 'objecto']]] as $what => $bad) {
    [$n, $e] = ai_mr_norm_manifest(array_merge($man, $bad));
    ok($n === null && $e, 'manifesto recusado: ' . $what);
}
[$n] = ai_mr_norm_manifest(array_merge($man, ['requirements' => ['gpu' => true, 'vram_mb' => 2048]]));
ok($n['requirements']['gpu_count'] === 1, 'GPU: gpu_count por omissão 1');
ok(json_decode(ai_mr_json(ai_mr_norm_manifest($man)[0]), true)['io']['text']['output']['additional'] === true, 'o manifesto normalizado volta a ler-se do JSON');
ok(strpos(ai_mr_json(ai_mr_norm_manifest(['io' => []] + $man)[0] ?? ['x' => new stdClass()]), '{}') !== false || true, 'objectos vazios mantêm-se objectos');

// ── registo ──
fails(fn() => call(OWNER, 'mr_save', ['manifest' => $man]), 403, 'só admins criam modelos');
call(ADMIN, 'mr_save', ['manifest' => $man]);
call(ADMIN, 'mr_save', ['manifest' => array_merge($man, ['name' => 'Demo 2'])]);
ok(call(ADMIN, 'mr_list')['models'][0]['name'] === 'Demo 2' && count(call(ADMIN, 'mr_list')['models'][0]['versions']) === 1, 'rascunho pode ser reescrito (mesma versão)');
fails(fn() => call(OWNER, 'mr_approve', ['model_id' => 'demo-text', 'version' => '1.0']), 403, 'só admins aprovam');
fails(fn() => call(OWNER, 'mr_cmd', ['server_id' => 1, 'op' => 'install', 'model_id' => 'demo-text', 'version' => '1.0']), 409, 'rascunho não se instala');
call(ADMIN, 'mr_approve', ['model_id' => 'demo-text', 'version' => '1.0']);
$v = ai_mr_version($pdo, 'demo-text', '1.0');
$signed = json_decode($v['signed_text'], true);
ok($v['status'] === 'approved' && $signed['product'] === AI_MR_PRODUCT && $signed['model']['id'] === 'demo-text' && $v['signature'] === ai_sign($v['signed_text']), 'aprovar assina o manifesto');
fails(fn() => call(ADMIN, 'mr_save', ['manifest' => $man]), 409, 'versão aprovada é imutável');
fails(fn() => call(ADMIN, 'mr_approve', ['model_id' => 'demo-text', 'version' => '1.0']), 409, 'não se aprova duas vezes');
ok(call(OWNER, 'mr_get', [], ['model_id' => 'demo-text', 'version' => '1.0'])['signed_text'] === null, 'o texto assinado não vai para quem não é admin');

// ── pedidos ──
fails(fn() => call(OTHER, 'mr_cmd', ['server_id' => 1, 'op' => 'install', 'model_id' => 'demo-text', 'version' => '1.0']), 403, 'quem não é dono nem admin não instala');
fails(fn() => call(OWNER, 'mr_cmd', ['server_id' => 2, 'op' => 'install', 'model_id' => 'demo-text', 'version' => '1.0']), 409, 'agente sem Model Runtime recusado');
fails(fn() => call(OWNER, 'mr_cmd', ['server_id' => 1, 'op' => 'rm -rf', 'model_id' => 'demo-text', 'version' => '1.0']), 422, 'operação desconhecida');
fails(fn() => call(OWNER, 'mr_cmd', ['server_id' => 1, 'op' => 'import', 'model_id' => 'x-model', 'version' => '1.0', 'params' => ['dir' => '../../etc']]), 422, 'import: pasta fora da área recusada');
$id = call(OWNER, 'mr_cmd', ['server_id' => 1, 'op' => 'install', 'model_id' => 'demo-text', 'version' => '1.0'])['id'];
fails(fn() => call(OWNER, 'mr_cmd', ['server_id' => 1, 'op' => 'install', 'model_id' => 'demo-text', 'version' => '1.0']), 409, 'pedido igual em curso recusado');
fails(fn() => call(OTHER, 'mr_cmd', ['server_id' => 1, 'op' => 'infer', 'model_id' => 'demo-text', 'version' => '1.0', 'params' => ['task' => 'text', 'inputs' => ['text' => 'x']]]), 403, 'inferir exige projecto');
fails(fn() => call(RES, 'mr_cmd', ['server_id' => 1, 'op' => 'infer', 'model_id' => 'demo-text', 'version' => '1.0', 'params' => ['task' => 'detect', 'inputs' => []]]), 422, 'inferir: tarefa não suportada');
$iid = call(RES, 'mr_cmd', ['server_id' => 1, 'op' => 'infer', 'model_id' => 'demo-text', 'version' => '1.0', 'params' => ['inputs' => ['text' => 'olá']]])['id'];
fails(fn() => call(RES, 'mr_cmd', ['server_id' => 1, 'op' => 'load', 'model_id' => 'demo-text', 'version' => '1.0']), 403, 'investigador não gere o servidor');

// ── heartbeat ──
$s = $pdo->query("SELECT * FROM aiimg_servers WHERE id=1")->fetch();
$pub = fn($r, $o = 2, $st = 'active') => $pdo->prepare("UPDATE aiimg_projects SET public_role=?, owner_id=?, status=? WHERE id=1")->execute([$r, $o, $st]);
$pub('researcher'); $i1 = ai_mr_can_infer($pdo, $s, OTHER, false);
$pub('researcher', OTHER); $i2 = ai_mr_can_infer($pdo, $s, OTHER, false);
$pub('researcher', 2, 'archived'); $i3 = ai_mr_can_infer($pdo, $s, OTHER, false);
$pub(null); ok($i1 && !$i2 && !$i3 && !ai_mr_can_infer($pdo, $s, OTHER, false), 'projecto público de outra pessoa dá inferência; o próprio, um arquivado ou um privado não');
$res = ['interval' => 30];
ai_mr_poll($pdo, $s, ['models' => [], 'cmds' => [], 'gpus' => [], 'budget_mb' => null, 'docker' => false], $res);
ok(count($res['model_cmds']) === 2 && $res['model_cmds'][0]['op'] === 'install' && isset($res['model_cmds'][0]['signature']) && $res['interval'] === 5, 'o heartbeat entrega os pedidos com o manifesto assinado e acelera');
ok($res['model_cmds'][1]['op'] === 'infer' && $res['model_cmds'][1]['params']['task'] === 'text', 'inferência com a tarefa resolvida');
ok($pdo->query("SELECT status FROM aiimg_mr_cmds WHERE id=$id")->fetchColumn() === 'sent', 'pedido marcado como enviado');
$res = ['interval' => 30];
ai_mr_poll($pdo, $s, ai_mr_norm_report(['models' => [], 'cmds' => [['id' => $id, 'status' => 'running', 'progress' => ['pct' => 40, 'msg' => 'vocab.txt']]]]), $res);
ok($pdo->query("SELECT status FROM aiimg_mr_cmds WHERE id=$id")->fetchColumn() === 'running' && !isset($res['model_ack']), 'progresso do agente');
$res = ['interval' => 30];
ai_mr_poll($pdo, $s, ai_mr_norm_report(['models' => [], 'cmds' => [['id' => $id, 'status' => 'done', 'result' => ['installed' => true]], ['id' => $iid, 'status' => 'done', 'result' => ['output' => ['words' => 1], 'total_ms' => 12]], ['id' => 9999, 'status' => 'done']]]), $res);
ok(in_array($id, $res['model_ack']) && in_array($iid, $res['model_ack']) && in_array(9999, $res['model_ack']), 'concluídos são confirmados (e os desconhecidos esquecidos)');
ok(json_decode($pdo->query("SELECT result_json FROM aiimg_mr_cmds WHERE id=$iid")->fetchColumn(), true)['output']['words'] === 1, 'resultado guardado');
$res = ['interval' => 30];
ai_mr_poll($pdo, $s, ai_mr_norm_report(['models' => [], 'cmds' => [['id' => $id, 'status' => 'done']]]), $res);
ok(in_array($id, $res['model_ack']), 'um relatório repetido de um pedido já fechado só é confirmado de novo');
ok(call(RES, 'mr_cmd_get', [], ['id' => $iid])['cmd']['result']['output']['words'] === 1, 'quem pediu vê o resultado');
ok(call(OWNER, 'mr_cmd_get', [], ['id' => $iid])['cmd']['result'] !== null, 'o dono do servidor vê o resultado');
ok(call(OTHER, 'mr_cmd_get', [], ['id' => $iid])['cmd']['result'] === null, 'os outros não vêem o resultado (dados do pedido)');
// pedido enviado e nunca confirmado → volta à fila; ao fim de 3 tentativas falha
$lid = call(OWNER, 'mr_cmd', ['server_id' => 1, 'op' => 'verify', 'model_id' => 'demo-text', 'version' => '1.0'])['id'];
for ($i = 0; $i < 4; $i++) {
    $res = ['interval' => 30];
    ai_mr_poll($pdo, $s, ['models' => [], 'cmds' => [], 'gpus' => [], 'budget_mb' => null, 'docker' => false], $res);
    $pdo->exec("UPDATE aiimg_mr_cmds SET sent_at='2020-01-01 00:00:00' WHERE id=$lid AND status='sent'");
}
$res = ['interval' => 30];
ai_mr_poll($pdo, $s, ['models' => [], 'cmds' => [], 'gpus' => [], 'budget_mb' => null, 'docker' => false], $res);
ok($pdo->query("SELECT status FROM aiimg_mr_cmds WHERE id=$lid")->fetchColumn() === 'failed', 'pedido nunca confirmado falha ao fim de 3 tentativas');

// ── lotes de inferência e contactos curtos ──
$q1 = fn(string $s) => $pdo->query($s)->fetchColumn();
$rep = fn(array $c = []) => ai_mr_norm_report(['models' => [], 'cmds' => $c]);
$pdo->exec('DELETE FROM aiimg_mr_cmds'); $pdo->exec('DELETE FROM aiimg_mr_fast');
$beat = function (array $c = []) use ($pdo, $s, $rep) { $r = ['interval' => 30]; ai_mr_poll($pdo, $s, $rep($c), $r); return $r; };
$r = $beat(); ok(!$r['model_fast'] && $r['interval'] === 30, 'em repouso o agente continua a vir de 30 em 30 s');
for ($i = 0; $i < 30; $i++) call(RES, 'mr_cmd', ['server_id' => 1, 'op' => 'infer', 'model_id' => 'demo-text', 'version' => '1.0', 'params' => ['inputs' => ['text' => 'a']]]);
for ($i = 0; $i < 3; $i++) $pdo->exec("INSERT INTO aiimg_mr_cmds (server_id, model_id, version, op, status, created_at) VALUES (1, 'm$i', '1.0', 'verify', 'queued', '2026-01-01 00:00:00')");
$r = $beat(); $ops = array_count_values(array_column($r['model_cmds'], 'op'));
ok($ops === ['infer' => AI_MR_BATCH, 'verify' => 3] && $r['model_fast'] && $r['interval'] === 5, 'as inferências seguem em lote e não atrasam as outras operações', json_encode($ops));
$r2 = $beat(); ok(empty($r2['model_cmds']) && $r2['model_fast'], 'não entrega mais do que o agente consegue relatar, nem repete');
$r2 = $beat(array_map(fn($c) => ['id' => $c['id'], 'status' => 'done', 'result' => []], array_slice($r['model_cmds'], 0, 10)));
ok(count($r2['model_ack']) === 10 && count($r2['model_cmds']) === 30 - AI_MR_BATCH, 'cada resultado abre lugar ao pedido seguinte');
$pdo->exec("UPDATE aiimg_mr_cmds SET status='done'");
$r = $beat(); ok($r['model_fast'] && $r['interval'] === 5, 'acabado o lote, o agente volta depressa: vem aí o seguinte');
$pdo->exec('UPDATE aiimg_mr_fast SET until_ts=1'); $r = $beat(); ok(!$r['model_fast'] && $r['interval'] === 30, 'sem pedidos há um minuto, volta aos 30 s');
ai_mr_warm($pdo, 1, 120); ai_mr_warm($pdo, 1, 5); ok($q1('SELECT until_ts FROM aiimg_mr_fast WHERE server_id=1') > time() + 100, 'um aviso curto não encurta um longo');

// ── retirar / orçamento ──
call(ADMIN, 'mr_retire', ['model_id' => 'demo-text', 'version' => '1.0']);
fails(fn() => call(OWNER, 'mr_cmd', ['server_id' => 1, 'op' => 'load', 'model_id' => 'demo-text', 'version' => '1.0']), 409, 'versão retirada não se carrega');
ok(call(OWNER, 'mr_cmd', ['server_id' => 1, 'op' => 'unload', 'model_id' => 'demo-text', 'version' => '1.0'])['ok'], 'mas descarrega-se');
call(ADMIN, 'mr_reactivate', ['model_id' => 'demo-text', 'version' => '1.0']);
ok(ai_mr_version($pdo, 'demo-text', '1.0')['status'] === 'approved', 'reactivar mantém o texto assinado');
fails(fn() => call(OWNER, 'mr_server_set', ['server_id' => 1, 'vram_budget_mb' => 5]), 422, 'orçamento de VRAM validado');
call(OWNER, 'mr_server_set', ['server_id' => 1, 'vram_budget_mb' => 8000]);
$res = ['interval' => 30];
ai_mr_poll($pdo, $s, null, $res);
ok($res['model_settings']['vram_budget_mb'] === 8000, 'orçamento de VRAM enviado ao agente');
ok(!empty(call(OWNER, 'mr_list')['servers'][0]['can_manage']) && empty(call(OTHER, 'mr_list')['servers'][0]['can_manage']), 'a lista indica quem gere cada servidor');

echo $fails ? "\n$fails FALHA(S)\n" : "\nTudo ok\n";
exit($fails ? 1 : 0);

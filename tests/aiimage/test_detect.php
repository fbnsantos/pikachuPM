<?php
// Anotar com um modelo guardado (api/aiimage_detect.php) sobre SQLite em memória: php tests/aiimage/test_detect.php
// Regras: só modelos aprovados e servidores a que a pessoa tem acesso; etiqueta → classe explícita; tudo entra como proposta por validar, uma só vez, sem repetir o que já lá está; nada se grava sem dt_commit.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
foreach (['media', 'explorer', 'studio', 'embeddings', 'models', 'sam3', 'grounding', 'workflow', 'active', 'training', 'teacher', 'detect'] as $f) require_once __DIR__ . "/../../api/aiimage_$f.php";
if (!function_exists('ai_history')) { function ai_history(...$a) {} }
$fails = 0;
function ok($c, $msg) { global $fails; echo ($c ? 'OK   ' : 'FAIL ') . $msg . "\n"; if (!$c) $fails++; }
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
foreach (['pj', 'ds', 'an', 'io', 'on', 'md', 'ex', 'as', 'emb', 'mr', 'sam', 'gd', 'wf', 'al', 'tr', 'ts', 'dt'] as $x) ("ai_{$x}_schema")($pdo);
$pdo->exec("CREATE TABLE aiimg_store_objects (bucket TEXT, okey TEXT, key_hash TEXT, sha256 TEXT, size INT, name TEXT)");
$pdo->exec("CREATE TABLE aiimg_servers (id INTEGER PRIMARY KEY, name TEXT, owner_id INT, token_hash TEXT, last_seen TEXT, maintenance INT DEFAULT 0, runtime_json TEXT)");
const ADMIN = 1, OWNER = 2, RES = 4, ANN = 5, VIEW = 6, OUT = 7;
$names = [1 => 'alice', 2 => 'bruno', 4 => 'dani', 5 => 'eva', 6 => 'filipe', 7 => 'gil'];
$deps = ['store' => []];
function call(int $u, string $a, array $p = []): array {
    global $pdo, $names, $deps;
    try {
        $adm = $u === ADMIN;
        if (in_array($a, AI_DT_ACTIONS, true)) { $g = in_array($a, AI_DT_GET, true); return [200, ai_dt_api($pdo, $a, $g ? 'GET' : 'POST', $u, $adm, $names, $g ? [] : $p, $g ? $p : [], $deps)]; }
        if (in_array($a, AI_PJ_ACTIONS, true)) return [200, ai_pj_api($pdo, $a, 'POST', $u, $adm, $names, $p, [])];
        if (in_array($a, AI_DS_ACTIONS, true)) return [200, ai_ds_api($pdo, $a, 'POST', $u, $adm, $names, $p, [], [])];
        return [200, ai_an_api($pdo, $a, 'POST', $u, $adm, $names, $p, [], [])];
    } catch (AiPjError $e) { return [$e->getCode(), $e->getMessage()]; }
}
$n = fn($sql) => (int)$pdo->query($sql)->fetchColumn();
$answer = function (array $out, string $st = 'done') use ($pdo) { $pdo->prepare("UPDATE aiimg_mr_cmds SET status=?, result_json=?, error=? WHERE status='queued'")->execute([$st, $st === 'done' ? json_encode($out) : null, $st === 'done' ? null : 'erro do modelo: CUDA out of memory']); };

// ── regras puras ──
$R = '01234567-89ab-4cde-8f01-23456789abcd';
$c = ai_dt_clean([['label' => 'a', 'score' => 0.4, 'box' => [0, 0, 10, 10]], ['label' => 'b', 'score' => 1.7, 'box' => [1.5, 2, 9, 9]], ['label' => 'a', 'score' => 0.9, 'box' => [5, 5, 5, 9]], ['label' => '', 'score' => 0.9, 'box' => [0, 0, 1, 1]],
    ['label' => 'a', 'score' => '0.9', 'box' => [0, 0, 9, 9]], ['label' => 'a', 'score' => 0.9, 'box' => [0, 0, 'x', 9]], ['label' => 'a', 'score' => 0.9, 'box' => [0, 0, 9]], 'x'], $R);
ok(count($c) === 2 && $c[0]['label'] === 'b' && $c[0]['score'] === 1.0 && $c[0]['id'] === 'dt-0123456789ab-1', 'detecções do agente limpas: sem área, sem etiqueta ou não numéricas saem; ordenadas por confiança');
ok(ai_dt_clean(null, $R) === null && ai_dt_clean(['a' => 1], $R) === null && ai_dt_clean([], $R) === [], 'sem lista de detecções é um erro; lista vazia não');
ok(ai_dt_default_map(['Folha', 'person', 'velha'], [0 => 'folha', 1 => 'mancha']) === ['Folha' => 0, 'person' => null, 'velha' => null], 'sem treino aqui: só o nome igual dá uma classe');
ok(ai_dt_default_map(['velha', 'folha'], [0 => 'folha', 1 => 'nova'], [1 => 'velha', 0 => 'folha', 9 => 'x']) === ['velha' => 1, 'folha' => 0], 'treinado neste dataset: vale o id, mesmo que a classe tenha mudado de nome');
$D = [['id' => 'i1', 'label' => 'a', 'score' => 0.9, 'box' => [-5.0, 10.0, 50.0, 60.0]], ['id' => 'i2', 'label' => 'b', 'score' => 0.8, 'box' => [0.0, 0.0, 9.0, 9.0]], ['id' => 'i3', 'label' => 'a', 'score' => 0.1, 'box' => [0.0, 0.0, 9.0, 9.0]], ['id' => 'i4', 'label' => 'a', 'score' => 0.7, 'box' => [120.0, 0.0, 130.0, 9.0]]];
[$o, $k] = ai_dt_build($D, ['a' => 1], 0.25, null, [], [100, 80], [], 'x', ['name' => 'm', 'version' => '1.0']);
ok(count($o) === 1 && $o[0]['bbox'] === ['x' => 0.0, 'y' => 10.0, 'w' => 50.0, 'h' => 50.0] && $o[0]['status'] === 'pending' && $o[0]['origin'] === 'model' && $k === ['low' => 1, 'unmapped' => 1, 'existing' => 0, 'outside' => 1], 'caixa cortada à imagem; o resto contado por motivo');
foreach ([[1, 1, 'mesma classe'], [null, 1, 'rejeitada sem classe'], [2, 0, 'outra classe não conta']] as [$cl, $ex, $t]) ok(ai_dt_build($D, ['a' => 1], 0.25, ['i1'], [], [100, 80], [['class' => $cl, 'box' => [0, 10, 50, 58]]], 'x', [])[1]['existing'] === $ex, "o que já existe no mesmo sítio: $t");

// ── dados: 5 imagens, 2 classes, um modelo treinado aqui, um base, um por aprovar ──
$P1 = call(OWNER, 'project_save', ['name' => 'Vinhas'])[1]['id'];
foreach ([[RES, 'researcher'], [ANN, 'annotator'], [VIEW, 'viewer']] as [$u, $role]) call(OWNER, 'project_member', ['id' => $P1, 'user_id' => $u, 'role' => $role]);
$sha = fn($i) => hash('sha256', "img$i");
foreach (range(1, 5) as $i) { $k = ai_st_cas_key($sha($i)); $pdo->prepare("INSERT INTO aiimg_store_objects VALUES ('ai-raw', ?, ?, ?, 1000, ?)")->execute([$k, hash('sha256', $k), $sha($i), "voo/$i.jpg"]); }
$C = call(RES, 'collection_save', ['project_id' => $P1, 'name' => 'Voo', 'modality' => 'rgb'])[1]['id'];
call(RES, 'collection_import', ['id' => $C, 'mode' => 'store', 'prefix' => 'voo/']);
$DS = call(RES, 'dataset_save', ['project_id' => $P1, 'name' => 'Folhas', 'ontology' => ['classes' => [['id' => 0, 'name' => 'folha'], ['id' => 1, 'name' => 'mancha']]]])[1]['id'];
$V = $n("SELECT id FROM aiimg_ds_versions WHERE dataset_id=$DS");
call(RES, 'ds_members_add', ['version_id' => $V, 'split' => 'train', 'filter' => ['collection_id' => $C]]);
$man = json_decode(file_get_contents(__DIR__ . '/../../assets/aiimage/packages/pklibre/models/yolox-nano.json'), true);
$gd = json_decode(file_get_contents(__DIR__ . '/../../assets/aiimage/packages/pkgrounding/models/grounding-dino-tiny.json'), true);
$dino = array_merge($man, ['id' => 'dinov3', 'tasks' => ['embed'], 'io' => ['embed' => $man['io']['detect']]]);
foreach ([[$man, 'approved'], [array_merge($man, ['id' => 'folhas-v1', 'name' => 'Folhas nano']), 'approved'], [array_merge($man, ['id' => 'folhas-v2', 'name' => 'Folhas 2']), 'draft'], [$gd, 'approved'], [$dino, 'approved']] as [$m, $st])
    $pdo->prepare("INSERT INTO aiimg_mr_versions (model_id, version, status, manifest, created_at) VALUES (?,'1.0',?,?,'x')")->execute([$m['id'], $st, json_encode($m)]);
$pdo->prepare("INSERT INTO aiimg_tr_runs (uuid, project_id, dataset_id, version_id, name, framework, model_id, model_version, status, request_sha, config_json, created_by, created_at, updated_at) VALUES ('t1',?,?,?,'t','libre','folhas-v1','1.0','completed','s',?,?,'x','x')")
    ->execute([$P1, $DS, $V, json_encode(['classes' => [['id' => 0, 'name' => 'folha'], ['id' => 1, 'name' => 'nódoa']]]), RES]);
$rt = fn($m) => json_encode(['features' => ['modelrt'], 'modelrt' => ['models' => $m]]);
$ins = $pdo->prepare('INSERT INTO aiimg_servers VALUES (?,?,?,?,?,0,?)');
$ins->execute([1, 'gpu', RES, 'h', date('Y-m-d H:i:s'), $rt([['id' => 'folhas-v1', 'version' => '1.0', 'state' => 'loaded', 'installed' => true]])]);
$ins->execute([2, 'antigo', RES, 'h', '2020-01-01 00:00:00', '{}']);

[$h, $r] = call(RES, 'dt_models', ['version_id' => $V]);
ok($h === 200 && array_column($r['models'], 'model_id') === ['folhas-v1', 'folhas-v2', 'yolox-nano'] || array_column($r['models'], 'model_id') === ['folhas-v1', 'yolox-nano', 'folhas-v2'], 'só detectores que devolvem caixas; o treinado neste dataset primeiro');
$m = array_column($r['models'], null, 'model_id');
ok($m['folhas-v1']['here'] && json_encode($m['folhas-v1']['map']) === json_encode(['folha' => 0, 'nódoa' => 1]) && $m['yolox-nano']['labels'] === null && $m['folhas-v2']['status'] === 'draft', 'classes do treino já com correspondência; o por aprovar aparece como tal');
ok($r['tools'] === ['gd'] && count($r['servers']) === 1 && $r['servers'][0]['can_manage'] && $r['servers'][0]['online'] && ((array)$r['servers'][0]['models'])['folhas-v1@1.0']['installed'], 'servidores com Model Runtime e o estado do modelo; Grounding DINO como outra ferramenta');
ok(call(VIEW, 'dt_models', ['version_id' => $V])[0] === 403 && call(OUT, 'dt_models', ['version_id' => $V])[0] >= 403, 'sem «anotar» não se vê nem se corre');

$run = fn(int $u, int $i, string $mid = 'folhas-v1', int $s = 1) => call($u, 'dt_run', ['version_id' => $V, 'sha256' => $sha($i), 'server_id' => $s, 'model_id' => $mid, 'version' => '1.0']);
ok($run(RES, 1, 'folhas-v2')[0] === 409 && $run(RES, 1, 'grounding-dino-tiny')[0] === 422 && $run(RES, 1, 'nada')[0] === 404 && $run(RES, 1, 'folhas-v1', 2)[0] === 409, 'recusados: por aprovar, sem caixas próprias, desconhecido, servidor sem Model Runtime');
ok($run(VIEW, 1)[0] === 403 && $run(ANN, 1)[0] === 403, 'leitor não anota; anotador sem papel de investigador não usa o servidor de outra pessoa');
ok($n('SELECT COUNT(*) FROM aiimg_dt_runs') === 0, 'as recusas não deixam pedidos');
[$h, $r] = $run(RES, 1);
$id = $r['run_id'] ?? '';
$cmd = json_decode($pdo->query('SELECT params_json FROM aiimg_mr_cmds ORDER BY id DESC LIMIT 1')->fetchColumn(), true);
ok($h === 200 && $cmd['task'] === 'detect' && $cmd['inputs'] === ['image' => ['sha256' => $sha(1)], 'conf' => 0.05, 'max_results' => 300], 'pedido ao servidor só com o que o manifesto aceita');
ok(call(RES, 'dt_poll', ['run_id' => $id])[1]['status'] === 'queued' && call(RES, 'dt_commit', ['run_id' => $id, 'map' => ['folha' => 0]])[0] === 409, 'à espera: ainda não se grava');
$dets = [['label' => 'folha', 'score' => 0.9, 'box' => [10, 10, 60, 60]], ['label' => 'nódoa', 'score' => 0.6, 'box' => [100, 20, 140, 50]], ['label' => 'folha', 'score' => 0.1, 'box' => [150, 100, 190, 140]]];
$answer(['output' => ['detections' => $dets], 'total_ms' => 30, 'cold_start' => true]);
$p = call(RES, 'dt_poll', ['run_id' => $id])[1];
ok($p['status'] === 'done' && count($p['detections']) === 3 && (array)$p['map'] === ['folha' => 0, 'nódoa' => 1] && $p['image'] === null && $p['cold_start'], 'resultado com correspondência sugerida; sem dimensões no PK diz-se');
ok($n('SELECT COUNT(*) FROM aiimg_annotations') === 0, 'ver o resultado não grava nada');
ok(call(ANN, 'dt_poll', ['run_id' => $id])[0] === 404, 'o pedido é de quem o fez');
$com = fn(array $x = [], int $u = RES) => call($u, 'dt_commit', $x + ['run_id' => $GLOBALS['id'], 'map' => ['folha' => 0, 'nódoa' => 1], 'min_conf' => 0.25, 'width' => 200, 'height' => 150]);
ok($com(['width' => 0])[0] === 422 && $com(['map' => 'x'])[0] === 422 && $com(['map' => ['folha' => 7]])[0] === 422 && $com(['min_conf' => 'a'])[0] === 422 && $com([], ADMIN)[0] === 403, 'recusados: sem dimensões, correspondência inválida, classe fora da ontologia, limiar inválido, outra pessoa');
[$h, $r] = $com(['map' => ['folha' => 0, 'nódoa' => null, 'outra' => 99]]);
ok($h === 200 && count($r['saved']) === 1 && $r['skipped']['low'] === 1 && $r['skipped']['unmapped'] === 1, 'etiqueta ignorada e confiança baixa ficam de fora', json_encode($r));
$a = json_decode($pdo->query("SELECT data_json FROM aiimg_annotations")->fetchColumn(), true);
ok($a['origin'] === 'model' && $a['status'] === 'pending' && $a['model'] === ['name' => 'folhas-v1', 'version' => '1.0', 'run_id' => $id] && $a['confidence'] === 0.9 && $a['attributes'] === ['dt_label' => 'folha'] && !isset($a['review']), 'proposta por validar, com modelo, execução, confiança e etiqueta original');
$r = $com()[1];
ok(count($r['saved']) === 1 && $n('SELECT COUNT(*) FROM aiimg_annotations WHERE is_current=1') === 2, 'gravar outra vez só acrescenta o que faltava');
$run(RES, 1); $answer(['output' => ['detections' => $dets]]);
$id = $pdo->query('SELECT uuid FROM aiimg_dt_runs ORDER BY id DESC LIMIT 1')->fetchColumn();
$r = $com()[1];
ok($r['saved'] === [] && $r['skipped']['existing'] === 2 && call(RES, 'dt_poll', ['run_id' => $id])[1]['image'] === ['width' => 200, 'height' => 150], 'correr outra vez não repete propostas; as dimensões já se sabem');
$u1 = $pdo->query('SELECT uid, revision FROM aiimg_annotations WHERE class_id=1 AND is_current=1')->fetch();
$rv = call(OWNER, 'an_review', ['dataset_id' => $DS, 'items' => [['id' => $u1['uid'], 'revision' => (int)$u1['revision'], 'decision' => 'reject']]]);
$run(RES, 1); $answer(['output' => ['detections' => $dets]]); $id = $pdo->query('SELECT uuid FROM aiimg_dt_runs ORDER BY id DESC LIMIT 1')->fetchColumn();
ok($rv[0] === 200 && $com()[1]['saved'] === [], 'o que uma pessoa rejeitou não volta');

$run(RES, 2); $answer([], 'failed'); $id = $pdo->query('SELECT uuid FROM aiimg_dt_runs ORDER BY id DESC LIMIT 1')->fetchColumn();
$p = call(RES, 'dt_poll', ['run_id' => $id])[1];
ok($p['status'] === 'failed' && str_contains($p['error'], 'CUDA'), 'o erro do servidor chega à pessoa');
$run(RES, 2); $answer(['truncated' => true]); $id = $pdo->query('SELECT uuid FROM aiimg_dt_runs ORDER BY id DESC LIMIT 1')->fetchColumn();
ok(str_contains((string)call(RES, 'dt_poll', ['run_id' => $id])[1]['error'], 'demasiadas'), 'resultado cortado é um erro, não uma imagem vazia');
$run(RES, 2); $id = $pdo->query('SELECT uuid FROM aiimg_dt_runs ORDER BY id DESC LIMIT 1')->fetchColumn();
ok(call(RES, 'dt_cancel', ['run_id' => $id])[1]['status'] === 'cancelled' && $n("SELECT COUNT(*) FROM aiimg_mr_cmds WHERE status='queued'") === 0, 'cancelar tira o pedido da fila');
$pdo->exec('DELETE FROM aiimg_mr_fast');
ok(call(RES, 'dt_warm', ['version_id' => $V, 'server_id' => 1])[0] === 200 && ai_mr_is_fast($pdo, 1), 'abrir o painel avisa o servidor');
ok(call(RES, 'dt_warm', ['version_id' => $V, 'server_id' => 999])[0] === 403 && call(ANN, 'dt_warm', ['version_id' => $V, 'server_id' => 1])[0] === 403 && call(VIEW, 'dt_warm', ['version_id' => $V, 'server_id' => 1])[0] === 403, 'mas só quem o pode usar');
$ids = array_map(fn($i) => $run(RES, $i)[1]['run_id'], [3, 4]); $answer(['output' => ['detections' => $dets]]); $ids[] = $run(RES, 5)[1]['run_id'];
$p = call(RES, 'dt_poll', ['run_ids' => implode(',', $ids) . ',nada'])[1]['runs'];
ok(array_column($p, 'status') === ['done', 'done', 'queued', 'failed'] && count($p[1]['detections']) === 3 && $p[0]['run_id'] === $ids[0], 'uma só pergunta por várias imagens', json_encode($p));
ok(call(ANN, 'dt_poll', ['run_ids' => $ids[0]])[1]['runs'][0]['status'] === 'failed', 'nem assim se vêem os pedidos dos outros');
call(RES, 'dt_cancel', ['run_id' => $ids[2]]);
foreach (range(1, AI_DT_OPEN_RUNS) as $i) $run(RES, 3);
ok($run(RES, 3)[0] === 429, 'há um limite de pedidos por resolver');
$answer(['output' => ['detections' => []]]);
ok($run(RES, 3)[0] === 200, 'os que já acabaram no servidor deixam de contar, mesmo sem a página aberta');

echo "\n" . ($fails ? "FALHAS: $fails" : 'Tudo ok') . "\n";
exit($fails ? 1 : 0);

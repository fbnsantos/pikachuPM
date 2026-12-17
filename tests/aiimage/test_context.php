<?php
// Testes do contexto de trabalho comum (api/aiimage_context.php) sobre SQLite em memória: php tests/aiimage/test_context.php
// Regras verificadas: o PK valida sempre o contexto (projecto visível, dataset do projecto ou partilhado com ele, versão do
// dataset, servidor emparelhado e do utilizador); o que deixou de ser acessível sai do contexto com o motivo e sem revelar
// nada do recurso; as preferências são por utilizador; um link (URL) tem precedência sobre o guardado.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/aiimage_media.php';
require __DIR__ . '/../../api/aiimage_context.php';

$fails = 0;
function ok($c, $msg) { global $fails; echo ($c ? 'OK   ' : 'FAIL ') . $msg . "\n"; if (!$c) $fails++; }

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
ai_pj_schema($pdo);
ai_ds_schema($pdo);
ai_an_schema($pdo);
ai_on_schema($pdo);
ai_cx_schema($pdo);
ai_cx_schema($pdo);   // idempotente
$pdo->exec("CREATE TABLE aiimg_servers (id INTEGER PRIMARY KEY, name TEXT, owner_id INT, token_hash TEXT, last_seen TEXT, maintenance INT DEFAULT 0, runtime_json TEXT)");
$names = [1 => 'alice', 2 => 'bruno', 3 => 'carla', 4 => 'dani', 7 => 'gil'];
const ADMIN = 1, OWNER = 2, MGR = 3, VIEW = 4, OUT = 7;
$S3 = [];
$store = ['put' => function ($b, $k, $body, $sha, $ct = '') use (&$S3) { $S3["$b/$k"] = $body; return null; },
          'head' => fn($b, $k) => isset($S3["$b/$k"]) ? ['sha256' => hash('sha256', $S3["$b/$k"]), 'size' => strlen($S3["$b/$k"])] : ['sha256' => null, 'size' => -1]];
function call(int $uid, string $action, array $in = [], array $get = [], ?string $method = null): array {
    global $pdo, $names, $store;
    try {
        if (in_array($action, AI_CX_ACTIONS, true)) $r = ai_cx_api($pdo, $action, $method ?? (in_array($action, AI_CX_GET, true) ? 'GET' : 'POST'), $uid, $uid === ADMIN, $in, $get);
        elseif (in_array($action, AI_PJ_ACTIONS, true)) $r = ai_pj_api($pdo, $action, in_array($action, AI_PJ_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get);
        else $r = ai_ds_api($pdo, $action, in_array($action, AI_DS_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get, $store);
        return [200, $r];
    } catch (AiPjError $e) { return [$e->getCode(), $e->getMessage()]; }
}
$fields = fn(array $r) => array_column($r['issues'], 'field');

// ── projectos, datasets e servidores ──
$P1 = call(OWNER, 'project_save', ['name' => 'Vinhas'])[1]['id'];
$P2 = call(OUT, 'project_save', ['name' => 'Outro'])[1]['id'];
call(OWNER, 'project_member', ['id' => $P1, 'user_id' => MGR, 'role' => 'manager']);
call(OWNER, 'project_member', ['id' => $P1, 'user_id' => VIEW, 'role' => 'viewer']);
$D1 = call(OWNER, 'dataset_save', ['project_id' => $P1, 'name' => 'Míldio', 'ontology' => ['classes' => [['id' => 0, 'name' => 'a']]]])[1]['id'];
$DX = call(OUT, 'dataset_save', ['project_id' => $P2, 'name' => 'Partilhado', 'ontology' => ['classes' => [['id' => 0, 'name' => 'a']]]])[1]['id'];
$DY = call(OUT, 'dataset_save', ['project_id' => $P2, 'name' => 'SegredoDY', 'ontology' => ['classes' => [['id' => 0, 'name' => 'a']]]])[1]['id'];
call(OUT, 'project_member', ['id' => $P2, 'user_id' => OWNER, 'role' => 'manager']);
$asset = (int)$pdo->query("SELECT asset_id FROM aiimg_datasets WHERE id=$DX")->fetchColumn();
ok(call(OWNER, 'asset_share', ['asset_id' => $asset, 'project_id' => $P1])[0] === 200, 'dataset de P2 partilhado com P1');
$V1 = (int)$pdo->query("SELECT id FROM aiimg_ds_versions WHERE dataset_id=$D1")->fetchColumn();
$VY = (int)$pdo->query("SELECT id FROM aiimg_ds_versions WHERE dataset_id=$DY")->fetchColumn();
$now = date('Y-m-d H:i:s');
$pdo->exec("INSERT INTO aiimg_servers VALUES (1, 'gpu-carla', " . MGR . ", 'h1', '$now', 0, '{\"plugins\":[{\"id\":\"pkmedia.prepare\"}]}'), (2, 'gpu-gil', " . OUT . ", 'h2', '$now', 0, '{}'),
            (3, 'carla-offline', " . MGR . ", 'h3', '2020-01-01 00:00:00', 0, '{}'), (4, 'carla-manut', " . MGR . ", 'h4', '$now', 1, '{}'), (5, 'carla-novo', " . MGR . ", NULL, NULL, 0, '{}')");

// ── omissão e preferências por utilizador ──
[$c, $r] = call(MGR, 'ctx_get');
ok($c === 200 && $r['source'] === 'default' && $r['context'] === ['project_id' => null, 'dataset_id' => null, 'version_id' => null, 'server' => 'auto'] && !$r['issues'], 'sem preferência: contexto vazio, servidor automático');
ok(array_column($r['options']['projects'], 'id') === [$P1], 'só os projectos que o utilizador vê');
ok(array_column($r['options']['servers'], 'name') === ['carla-manut', 'carla-offline', 'gpu-carla'], 'servidores: só os seus e emparelhados (sem os por emparelhar nem os dos outros)');
[$c, $r] = call(MGR, 'ctx_save', ['context' => ['project_id' => $P1, 'dataset_id' => $D1, 'server' => 1]]);
ok($c === 200 && $r['context'] === ['project_id' => $P1, 'dataset_id' => $D1, 'version_id' => $V1, 'server' => 1] && $r['version']['status'] === 'draft', 'gravar: a versão por omissão é a de trabalho quando não há publicadas');
[, $r] = call(MGR, 'ctx_get');
ok($r['source'] === 'saved' && $r['context']['dataset_id'] === $D1 && $r['server']['name'] === 'gpu-carla' && $r['server']['available'], 'ler: devolve o contexto guardado');
ok(call(VIEW, 'ctx_get')[1]['source'] === 'default', 'as preferências são de cada utilizador');
ok(call(MGR, 'ctx_save', ['context' => []], [], 'GET')[0] === 405, 'gravar exige POST');
ok(array_column($r['options']['datasets'], 'name') === ['Míldio', 'Partilhado'] && $r['options']['datasets'][1]['shared'], 'datasets do projecto e partilhados com ele (assinalados)');

// ── link (URL) ──
[, $r] = call(MGR, 'ctx_get', [], ['dataset_id' => (string)$DX]);
ok($r['source'] === 'url' && $r['context']['project_id'] === $P1 && $r['context']['dataset_id'] === $DX && $r['dataset']['shared'] && !$r['issues'],
   'link só com o dataset partilhado: o projecto é aquele em que o utilizador o vê');
ok(call(MGR, 'ctx_get')[1]['context']['dataset_id'] === $D1, 'abrir um link não muda a preferência guardada (a interface grava se quiser)');
[, $r] = call(MGR, 'ctx_get', [], ['project_id' => (string)$P1, 'dataset_id' => (string)$DY, 'version_id' => (string)$VY]);
ok($r['context']['dataset_id'] === null && $r['context']['version_id'] === null && $fields($r) === ['dataset'] && !str_contains(json_encode($r), 'SegredoDY'),
   'dataset de outro projecto não partilhado: retirado com o motivo e sem revelar o nome');
[, $r] = call(MGR, 'ctx_get', [], ['project_id' => (string)$P1, 'dataset_id' => (string)$D1, 'version_id' => (string)$VY]);
ok($r['context']['dataset_id'] === $D1 && $r['context']['version_id'] === $V1 && $fields($r) === ['version'], 'versão de outro dataset: recusada (fica a versão por omissão)');
[, $r] = call(MGR, 'ctx_get', [], ['project_id' => (string)$P2]);
ok($r['context']['project_id'] === null && $fields($r) === ['project'] && !str_contains(json_encode($r), 'Outro'), 'projecto de que não é membro: recusado sem revelar o nome');
[, $r] = call(MGR, 'ctx_get', [], ['project_id' => 'x', 'dataset_id' => '-3', 'server' => '1; rm']);
ok($r['context'] === ['project_id' => null, 'dataset_id' => null, 'version_id' => null, 'server' => 'auto'], 'valores inválidos no URL são ignorados');
[, $r] = call(MGR, 'ctx_get', [], ['dataset_id' => (string)$DY]);
ok($r['context']['project_id'] === null && $r['issues'][0]['msg'] === 'O dataset indicado não existe ou não tens acesso a ele', 'dataset inacessível sem projecto: mensagem genérica');

// ── servidores ──
foreach ([[2, 'server', 'de outra pessoa'], [5, 'server', 'por emparelhar'], [99, 'server', 'inexistente']] as [$sid, $f, $why]) {
    [, $r] = call(MGR, 'ctx_get', [], ['server' => (string)$sid]);
    ok($r['context']['server'] === 'auto' && $fields($r) === [$f] && $r['server'] === null, "servidor $why: recusado, fica automático");
}
[, $r] = call(MGR, 'ctx_get', [], ['server' => '3']);
ok($r['context']['server'] === 3 && $r['issues'][0]['level'] === 'warning' && str_contains($r['issues'][0]['msg'], 'offline'), 'servidor próprio offline: fica, com aviso');
[, $r] = call(MGR, 'ctx_get', [], ['server' => '4']);
ok($r['context']['server'] === 4 && str_contains($r['issues'][0]['msg'], 'manutenção') && !$r['server']['available'], 'servidor em manutenção: fica, com aviso');
[, $r] = call(ADMIN, 'ctx_get', [], ['server' => '2']);
ok($r['context']['server'] === 2 && count($r['options']['servers']) === 4 && count($r['options']['projects']) === 2, 'administrador: todos os servidores emparelhados e todos os projectos');

// ── gravar valida ──
[, $r] = call(MGR, 'ctx_save', ['context' => ['project_id' => $P2, 'dataset_id' => $DY, 'server' => 2]]);
$saved = json_decode($pdo->query("SELECT v FROM aiimg_user_prefs WHERE user_id=" . MGR . " AND k='context'")->fetchColumn(), true);
ok($saved === ['project_id' => null, 'dataset_id' => null, 'version_id' => null, 'server' => 'auto'] && count($r['issues']) === 3, 'gravar só guarda o que passou a validação');

// ── perder o acesso depois de gravar ──
call(VIEW, 'ctx_save', ['context' => ['project_id' => $P1, 'dataset_id' => $DX]]);
ok(call(VIEW, 'ctx_get')[1]['context']['dataset_id'] === $DX, 'leitor: contexto com o dataset partilhado');
$pdo->exec("DELETE FROM aiimg_project_refs WHERE asset_id=$asset AND project_id=$P1");   // como asset_unshare
[, $r] = call(VIEW, 'ctx_get');
ok($r['context']['project_id'] === $P1 && $r['context']['dataset_id'] === null && $fields($r) === ['dataset'], 'partilha retirada: o dataset sai do contexto guardado');
ok(call(OWNER, 'project_member', ['id' => $P1, 'user_id' => VIEW, 'role' => ''])[0] === 200, 'retirar o leitor do projecto');
[, $r] = call(VIEW, 'ctx_get');
ok($r['context']['project_id'] === null && $r['context']['dataset_id'] === null && in_array('project', $fields($r), true) && !$r['options']['projects'], 'retirado do projecto: o projecto sai do contexto (o PK revalida em cada leitura)');
[, $r] = call(OWNER, 'project_archive', ['id' => $P1, 'archived' => true]);
[, $r] = call(MGR, 'ctx_get', [], ['project_id' => (string)$P1]);
ok($r['context']['project_id'] === $P1 && !$r['issues'], 'projecto arquivado continua a poder ser o contexto (só leitura conforme as permissões)');

echo $fails ? "\n$fails falha(s)\n" : "\nTudo ok\n";
exit($fails ? 1 : 0);

<?php
// Usado por ui_harness.py: corre ai_pj_api (código real de api/aiimage_projects.php) sobre uma BD SQLite, para a página
// Projects ser testada no browser contra o backend verdadeiro (incluindo as recusas de permissões).
// php projects_cli.php <ficheiro.sqlite> <acção> <GET|POST> <user_id> < {"in": {...}, "get": {...}}
// Saída: {"code": 200, "body": {...}}
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/aiimage_projects.php';
[, $db, $action, $method, $uid] = $argv + [null, null, '', 'GET', '2'];
$uid = (int)$uid;
$pdo = new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('PRAGMA busy_timeout = 3000');
$names = [1 => 'admin', 2 => 'ana', 3 => 'rui', 4 => 'marta', 5 => 'joão', 6 => 'sofia'];
$fresh = !$pdo->query("SELECT name FROM sqlite_master WHERE name='aiimg_projects'")->fetchColumn();
ai_pj_schema($pdo);
if ($fresh) {   // dados de exemplo, criados pela própria API
    $pdo->exec("CREATE TABLE aiimg_store_objects (bucket TEXT, okey TEXT, key_hash TEXT, sha256 TEXT, size INT)");
    $pdo->prepare("INSERT INTO aiimg_store_objects VALUES ('ai-datasets', ?, ?, ?, 2100000)")
        ->execute(['vinhas/1/manifest.jsonl', hash('sha256', 'vinhas/1/manifest.jsonl'), '9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08']);
    $api = fn($u, $a, $in) => ai_pj_api($pdo, $a, 'POST', $u, $u === 1, $names, $in, []);
    $p1 = $api(2, 'project_save', ['name' => 'Vinhas', 'description' => "Detecção de doenças em folhas de videira.\nImagens de drone e de telemóvel.", 'tags' => 'agricultura, visão, drone'])['id'];
    $p2 = $api(3, 'project_save', ['name' => 'Robótica móvel', 'tags' => 'robótica'])['id'];
    $p3 = $api(4, 'project_save', ['name' => 'Inspecção industrial', 'tags' => 'indústria'])['id'];
    foreach ([[3, 'manager'], [4, 'researcher'], [5, 'annotator'], [6, 'viewer']] as [$u, $r]) $api(2, 'project_member', ['id' => $p1, 'user_id' => $u, 'role' => $r]);
    $api(3, 'project_member', ['id' => $p2, 'user_id' => 2, 'role' => 'researcher']);
    $d = $api(4, 'asset_save', ['project_id' => $p1, 'kind' => 'dataset', 'name' => 'vinhas-folhas', 'version' => '1', 'key' => 'vinhas/1/manifest.jsonl', 'description' => '12 000 imagens anotadas'])['id'];
    $api(4, 'asset_save', ['project_id' => $p1, 'kind' => 'dataset', 'name' => 'vinhas-folhas', 'version' => '2', 'key' => 'vinhas/2/']);
    $m = $api(4, 'asset_save', ['project_id' => $p1, 'kind' => 'model', 'name' => 'yolo-vinhas', 'version' => '3', 'key' => 'yolo/vinhas/3/best.pt'])['id'];
    $api(4, 'asset_save', ['project_id' => $p1, 'kind' => 'pipeline', 'name' => 'treino base']);
    $api(4, 'asset_save', ['project_id' => $p1, 'kind' => 'experiment', 'name' => 'lr-sweep', 'version' => '2026-12', 'key' => 'vinhas/lr-sweep/']);
    $api(2, 'asset_share', ['asset_id' => $d, 'project_id' => $p2]);
    $r = $api(3, 'asset_save', ['project_id' => $p2, 'kind' => 'model', 'name' => 'nav-seg', 'version' => '1', 'key' => 'nav/seg/1.pt'])['id'];
    $api(3, 'project_member', ['id' => $p2, 'user_id' => 4, 'role' => 'researcher']);
    try { ai_pj_api($pdo, 'project_member', 'POST', 6, false, $names, ['id' => $p1, 'user_id' => 6, 'role' => 'manager'], []); } catch (AiPjError $e) {}   // recusa no histórico
}
$req = json_decode(stream_get_contents(STDIN), true) ?: [];
try { $out = ['code' => 200, 'body' => ai_pj_api($pdo, $action, $method, $uid, $uid === 1, $names, (array)($req['in'] ?? []), (array)($req['get'] ?? []))]; }
catch (AiPjError $e) { $out = ['code' => $e->getCode(), 'body' => ['error' => $e->getMessage()]]; }
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

<?php
// Usado por ui_harness.py: corre ai_pj_api / ai_ds_api (código real de api/aiimage_projects.php e aiimage_datasets.php)
// sobre uma BD SQLite, para as páginas Projects e Datasets serem testadas no browser contra o backend verdadeiro
// (incluindo as recusas de permissões). O MinIO é simulado numa tabela (fake_s3), com If-None-Match.
// php projects_cli.php <ficheiro.sqlite> <acção> <GET|POST> <user_id> < {"in": {...}, "get": {...}}
// Saída: {"code": 200, "body": {...}}
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/aiimage_media.php';   // inclui ontologias, datasets e anotações
require __DIR__ . '/../../api/aiimage_context.php';
require __DIR__ . '/../../api/aiimage_explorer.php';
require __DIR__ . '/../../api/aiimage_studio.php';
foreach (['embeddings', 'models', 'sam3', 'grounding', 'workflow', 'active', 'training', 'experiments', 'teacher', 'detect', 'genimg', 'agentic', 'pipelines'] as $f) require_once __DIR__ . "/../../api/aiimage_$f.php";
if (!function_exists('ai_history')) { function ai_history(...$a) {} }   // vive em api/aiimage.php
[, $db, $action, $method, $uid] = $argv + [null, null, '', 'GET', '2'];
$uid = (int)$uid;
$pdo = new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('PRAGMA busy_timeout = 3000');
$names = [1 => 'admin', 2 => 'ana', 3 => 'rui', 4 => 'marta', 5 => 'joão', 6 => 'sofia'];
$fresh = !$pdo->query("SELECT name FROM sqlite_master WHERE name='aiimg_projects'")->fetchColumn();
ai_pj_schema($pdo);
ai_ds_schema($pdo);
ai_an_schema($pdo);
ai_io_schema($pdo);
$pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_jobs (uuid TEXT, status TEXT)");
ai_on_schema($pdo);
ai_md_schema($pdo);
ai_cx_schema($pdo);
ai_ex_schema($pdo);
ai_as_schema($pdo);
foreach (['emb', 'mr', 'sam', 'gd', 'wf', 'ag', 'al', 'tr', 'xp', 'ts', 'dt', 'gi', 'pl'] as $s) ("ai_{$s}_schema")($pdo);
// servidores emparelhados (só as colunas que o contexto lê): dois online, um offline, um em manutenção
$pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_servers (id INTEGER PRIMARY KEY, name TEXT, owner_id INT, token_hash TEXT, last_seen TEXT, maintenance INT DEFAULT 0, runtime_json TEXT)");
$pdo->exec("INSERT OR IGNORE INTO aiimg_servers VALUES (1, 'gpu-lab-01', 1, 'h1', NULL, 0, '{\"plugins\":[{\"id\":\"pkmedia.prepare\"},{\"id\":\"pkio.ds_import\"}]}'),
            (2, 'ada6000', 3, 'h2', NULL, 0, '{\"plugins\":[{\"id\":\"pkmedia.prepare\"}]}'), (3, 'portatil-rui', 3, 'h3', '2020-01-01 00:00:00', 0, '{}'),
            (4, 'gpu-lab-02', 1, 'h4', NULL, 1, '{}'), (5, 'por-emparelhar', 3, NULL, NULL, 0, '{}')");
$pdo->prepare("UPDATE aiimg_servers SET last_seen=? WHERE id IN (1, 2, 4)")->execute([date('Y-m-d H:i:s')]);
$pdo->exec("CREATE TABLE IF NOT EXISTS fake_kv (k TEXT PRIMARY KEY, v TEXT)");
$pdo->exec("CREATE TABLE IF NOT EXISTS fake_s3 (k TEXT PRIMARY KEY, body BLOB)");
$store = [
    'put' => function ($b, $k, $body, $sha) use ($pdo) {
        $old = $pdo->prepare("SELECT body FROM fake_s3 WHERE k=?"); $old->execute(["$b/$k"]); $old = $old->fetchColumn();
        if ($old !== false) return hash('sha256', $old) === $sha ? null : 'exists';
        $pdo->prepare("INSERT INTO fake_s3 VALUES (?, ?)")->execute(["$b/$k", $body]);
        return null;
    },
    'head' => function ($b, $k) use ($pdo) {
        $o = $pdo->prepare("SELECT body FROM fake_s3 WHERE k=?"); $o->execute(["$b/$k"]); $o = $o->fetchColumn();
        return $o === false ? ['sha256' => null, 'size' => -1] : ['sha256' => hash('sha256', $o), 'size' => strlen($o)];
    },
    'get' => function ($b, $k) use ($pdo) {
        $o = $pdo->prepare("SELECT body FROM fake_s3 WHERE k=?"); $o->execute(["$b/$k"]); $o = $o->fetchColumn();
        return $o === false ? null : $o;
    },
];
if ($fresh) {   // dados de exemplo, criados pela própria API
    $pdo->exec("CREATE TABLE aiimg_store_objects (bucket TEXT, okey TEXT, key_hash TEXT, sha256 TEXT, size INT, name TEXT, created_by INT)");
    $pdo->prepare("INSERT INTO aiimg_store_objects (bucket, okey, key_hash, sha256, size, name) VALUES ('ai-datasets', ?, ?, ?, 2100000, NULL)")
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
    // Dataset Manager: 240 originais no ai-raw (2 campanhas × 3 quintas × 4 dias + 2 vídeos), uma colecção, um dataset publicado
    $raw = $pdo->prepare("INSERT INTO aiimg_store_objects (bucket, okey, key_hash, sha256, size, name) VALUES ('ai-raw', ?, ?, ?, ?, ?)");
    foreach (range(1, 240) as $i) {
        $sha = hash('sha256', "foto$i");
        $camp = $i <= 120 ? '2025-vindima' : '2026-poda';
        $name = $i > 216 ? sprintf('%s/drone/voo-%d/frame_%04d.jpg', $camp, 1 + $i % 2, $i) : sprintf('%s/quinta-%s/2025%02d%02d/IMG_%04d.jpg', $camp, chr(97 + $i % 3), $i <= 120 ? 9 : 3, 10 + $i % 4, $i);
        $k = ai_st_cas_key($sha);
        $raw->execute([$k, hash('sha256', $k), $sha, 2000000 + $i * 997, $name]);
    }
    $ds = fn($u, $a, $in) => ai_ds_api($pdo, $a, 'POST', $u, $u === 1, $names, $in, [], $store);
    $c = $ds(4, 'collection_save', ['project_id' => $p1, 'name' => 'Vinhas — drone e telemóvel', 'modality' => 'rgb', 'description' => 'Originais das campanhas de 2025 e 2026.',
                                    'provenance' => ['source' => 'DJI Mavic 3 + telemóveis', 'license' => 'interna', 'acquired_by' => 'equipa de campo']])['id'];
    $ds(4, 'collection_import', ['id' => $c, 'mode' => 'store', 'prefix' => '', 'template' => '{campaign}/{site}/{date}/{*}']);
    $ds(4, 'collection_import', ['id' => $c, 'mode' => 'store', 'prefix' => '2026-poda/drone/', 'template' => '{campaign}/{site}/{video}/{*}', 'defaults' => ['acq_date' => '2026-03-20']]);
    $pdo->exec("UPDATE aiimg_items SET frame=CAST(substr(name, -8, 4) AS INT) WHERE video IS NOT NULL");
    $d = $ds(4, 'dataset_save', ['project_id' => $p1, 'name' => 'Míldio — folhas', 'description' => 'Detecção de míldio em folhas de videira.', 'modality' => 'rgb', 'tags' => 'míldio, detecção',
                                 'provenance' => ['source' => 'colecção Vinhas — drone e telemóvel'],
                                 'ontology' => ['classes' => [['name' => 'folha sã', 'color' => '#2e7d32', 'attributes' => [['name' => 'oclusao', 'type' => 'enum', 'values' => ['nenhuma', 'parcial', 'forte']]]], ['name' => 'míldio', 'color' => '#c62828'], ['name' => 'míldio inicial', 'parent' => 1, 'color' => '#ef6c00']]]])['id'];
    $v = (int)$pdo->query("SELECT id FROM aiimg_ds_versions WHERE dataset_id=$d")->fetchColumn();
    $ds(4, 'ds_members_add', ['version_id' => $v, 'filter' => ['collection_id' => $c, 'campaign' => '2025-vindima']]);
    $ds(4, 'ds_split_auto', ['version_id' => $v, 'ratios' => ['train' => 70, 'val' => 15, 'test' => 15], 'group_by' => ['site', 'acq_date'], 'seed' => 'pk']);
    $nd = $ds(3, 'ds_publish', ['version_id' => $v, 'notes' => 'Primeira versão: campanha 2025.'])['draft_id'];
    $ds(4, 'ds_members_add', ['version_id' => $nd, 'filter' => ['collection_id' => $c, 'campaign' => '2026-poda']]);
    // anotações de exemplo (Data Explorer): caixas, caixa orientada, polígono com buraco, pontos-chave, máscara RLE, proposta de modelo
    $an = fn($u, $a, $in) => $a === 'cov_set' ? ai_on_api($pdo, $a, 'POST', $u, $u === 1, $names, $in, []) : ai_an_api($pdo, $a, 'POST', $u, $u === 1, $names, $in, [], $store);
    $sh = $pdo->query("SELECT i.sha256 FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=$v ORDER BY i.id LIMIT 6")->fetchAll(PDO::FETCH_COLUMN);
    $doc = fn($img, $anns) => ['format' => AI_AN_FORMAT, 'schema_version' => '1.0', 'image' => ['sha256' => $img, 'width' => 6000, 'height' => 4000], 'annotations' => $anns];
    $A = fn($id, $img, $t, $cid, $g, $o = 'human') => ['id' => $id, 'image' => $img, 'type' => $t, 'class' => ['id' => $cid], 'origin' => $o] + $g + ($o === 'model' ? ['model' => ['name' => 'yolo-mildio', 'version' => '3'], 'confidence' => 0.74] : []);
    $rle = [];   // um rectângulo 800×600 em (3000, 2000) numa imagem 4000×6000 (linha a linha)
    $rle[] = 2000 * 6000 + 3000;
    for ($y = 0; $y < 600; $y++) { $rle[] = 800; $rle[] = $y < 599 ? 6000 - 800 : 6000 * (4000 - 2600) + 6000 - 3800; }
    $an(5, 'an_put', ['dataset_id' => $d, 'document' => $doc($sh[0], [
        $A('f1', $sh[0], 'bbox', 0, ['bbox' => ['x' => 400, 'y' => 300, 'w' => 1600, 'h' => 1200]]),
        $A('f2', $sh[0], 'polygon', 1, ['polygons' => [['outer' => [[2500, 500], [4200, 700], [4600, 1900], [3000, 2400], [2300, 1500]], 'holes' => [[[3200, 1200], [3700, 1200], [3500, 1600]]]]]]),
        $A('f3', $sh[0], 'obbox', 2, ['obbox' => ['cx' => 1500, 'cy' => 3000, 'w' => 1400, 'h' => 500, 'angle' => 25]]),
        $A('f4', $sh[0], 'mask', 1, ['mask' => ['encoding' => 'rle', 'size' => [4000, 6000], 'counts' => $rle]]),
        $A('f5', $sh[0], 'keypoints', 0, ['keypoints' => [['name' => 'pecíolo', 'x' => 5000, 'y' => 3500, 'v' => 2], ['name' => 'ápice', 'x' => 5600, 'y' => 2600, 'v' => 2], ['name' => 'nervura', 'x' => 5300, 'y' => 3000, 'v' => 1]]])])]);
    $an(5, 'an_put', ['dataset_id' => $d, 'document' => $doc($sh[1], [$A('g1', $sh[1], 'bbox', 1, ['bbox' => ['x' => 2000, 'y' => 1000, 'w' => 900, 'h' => 700]], 'model')])]);
    $an(5, 'an_put', ['dataset_id' => $d, 'document' => $doc($sh[2], [$A('h1', $sh[2], 'bbox', 0, ['bbox' => ['x' => 100, 'y' => 100, 'w' => 3000, 'h' => 2000]])])]);
    $an(5, 'cov_set', ['dataset_id' => $d, 'images' => [$sh[0]], 'coverage' => ['status' => 'complete']]);
    $an(5, 'cov_set', ['dataset_id' => $d, 'images' => [$sh[3]], 'coverage' => ['status' => 'empty']]);
}
if ($fresh) {   // modelos aprovados para o AI Assistant
    foreach (['pkgrounding/models/grounding-dino-tiny', 'pksam3/models/sam3', 'pkvlm/models/qwen2.5-vl-7b-instruct'] as $f) {
        $m = json_decode(file_get_contents(__DIR__ . "/../../assets/aiimage/packages/$f.json"), true);
        $pdo->prepare("INSERT INTO aiimg_mr_versions (model_id, version, status, manifest, created_at) VALUES (?,?,'approved',?,?)")->execute([$m['id'], $m['version'], json_encode($m), ai_pj_now()]);
    }
}
if ($fresh) {   // derivados de exemplo (Data Explorer): o ui_harness.py gera as imagens; a tarefa "a correr" nunca termina
    $now = ai_pj_now();
    $ins = $pdo->prepare("INSERT INTO aiimg_media (src_sha256, variant, recipe, status, job_uuid, obj_key, sha256, size, ctype, width, height, info_json, error, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
    $lv = [];
    for ($w = 6000, $h = 4000; ; $w = intdiv($w + 1, 2), $h = intdiv($h + 1, 2)) { array_unshift($lv, ['w' => $w, 'h' => $h, 'cols' => (int)ceil($w / 512), 'rows' => (int)ceil($h / 512), 'offsets' => array_fill(0, (int)(ceil($w / 512) * ceil($h / 512)), [0, 1])]); if (max($w, $h) <= 512) break; }
    foreach ($pdo->query("SELECT DISTINCT sha256 FROM aiimg_items ORDER BY id")->fetchAll(PDO::FETCH_COLUMN) as $k => $s) {
        if ($k >= 180) break;
        $st = $k < 150 ? 'ready' : ($k < 178 ? 'queued' : 'failed');
        $job = $st === 'queued' ? '00000000-0000-4000-8000-00000000c0de' : null;
        foreach (['thumb' => [256, 171], 'preview' => [1024, 683], 'meta' => [6000, 4000]] as $v => [$w, $h])
            $ins->execute([$s, $v, ai_md_recipe($v), $st, $job, $st === 'ready' ? "media/demo/$s/$v" : null, $st === 'ready' ? hash('sha256', "$s$v") : null, 1000, $v === 'meta' ? 'application/json' : 'image/webp',
                           $w, $h, $v === 'meta' ? ai_ds_json(['format' => 'jpeg', 'width' => 6000, 'height' => 4000, 'exif' => ['make' => 'DJI', 'model' => 'Mavic 3', 'datetime_original' => '2025:09:12 10:31:05', 'gps' => ['lat' => 41.1579, 'lon' => -8.6291]]]) : null,
                           $st === 'failed' ? 'não foi possível ler a imagem: cannot identify image file' : null, $now, $now]);
        if ($k < 3) $ins->execute([$s, 'tiles', ai_md_recipe('tiles'), 'ready', null, "media/demo/$s/tiles", hash('sha256', "{$s}tiles"), 1, 'application/octet-stream', 6000, 4000,
                                   ai_ds_json(['tile' => 512, 'width' => 6000, 'height' => 4000, 'format' => 'webp', 'levels' => $lv]), null, $now, $now]);
    }
}
$req = json_decode(stream_get_contents(STDIN), true) ?: [];
try {
    $in = (array)($req['in'] ?? []); $get = (array)($req['get'] ?? []);
    $kv = function ($k) use ($pdo) { $st = $pdo->prepare("SELECT v FROM fake_kv WHERE k=?"); $st->execute([$k]); return $st->fetchColumn() ?: null; };
    $mdDeps = ['store' => $store, 'job' => fn(array $s) => ['uuid' => $s['uuid'], 'warning' => 'Nenhum servidor emparelhado tem o plugin pkmedia.prepare (página de teste)'],
               'job_status' => fn($u) => 'running', 'lines' => fn() => false, 'setting' => $kv,
               'set_setting' => function ($k, $v) use ($pdo) { $pdo->prepare("REPLACE INTO fake_kv VALUES (?, ?)")->execute([$k, $v]); }, 'encrypt' => fn($v) => 'enc', 'pk_access_key' => 'PKKEY', 'browser_presign' => fn() => null];
    $jdone = function ($u) use ($pdo) { $st = $pdo->prepare('SELECT 1 FROM fake_kv WHERE k=?'); $st->execute(["done:$u"]); return $st->fetchColumn() ? 'completed' : 'running'; };
    $agDeps = ['job_status' => $jdone, 'job_info' => fn($uu) => array_combine($uu, array_map(fn($u) => ['status' => $jdone($u), 'progress' => $jdone($u) === 'running' ? ['pct' => 40, 'msg' => '2 de 5 imagens'] : null, 'server' => 'gpu-lab-01', 'started_at' => null], $uu)),
               'lines' => function ($b, $k, $fn) use ($store) { $t = ($store['get'])($b, $k); if (!is_string($t)) return false; foreach (explode("\n", $t) as $l) if (is_array($d = json_decode($l, true))) $fn($d); return true; }] + $mdDeps;
    if (in_array($action, AI_XP_ACTIONS, true)) {   // as análises acabam quando o teste o diz (test_tr) e grava o resultado
        $xpDeps = ['job_info' => function ($uu) use ($kv) { $o = []; foreach ($uu as $u) $o[$u] = json_decode((string)$kv("tr:$u"), true) ?: ['status' => 'queued', 'progress' => null, 'server' => null, 'run_id' => null, 'error' => null]; return $o; },
                   'job_status' => fn($u) => 'completed', 'lines' => $agDeps['lines']] + $mdDeps;
        $body = ai_xp_api($pdo, $action, $method, $uid, $uid === 1, $names, $in, $get, $xpDeps, fn($u) => $xpDeps);
    } else if (in_array($action, AI_AL_ACTIONS, true)) {   // as tarefas de Active Learning acabam quando o teste grava o resultado (test_al_result)
        $done = function ($u) use ($pdo) { $st = $pdo->prepare('SELECT 1 FROM fake_kv WHERE k=?'); $st->execute(["done:$u"]); return $st->fetchColumn() ? 'completed' : 'running'; };
        $body = ai_al_api($pdo, $action, $method, $uid, $uid === 1, $names, $in, $get, ['job_status' => $done] + $mdDeps, fn($u) => ['job_status' => $done] + $mdDeps, fn($u) => $u === 1);
    } else if (in_array($action, AI_TR_ACTIONS, true)) {   // o estado das tarefas de treino é o que o teste escrever (test_tr)
        $trDeps = ['job_info' => function ($uu) use ($kv) { $o = []; foreach ($uu as $u) $o[$u] = json_decode((string)$kv("tr:$u"), true) ?: ['status' => 'queued', 'progress' => null, 'server' => null, 'run_id' => null, 'error' => null]; return $o; },
                   'job_cancel' => function ($u) use ($pdo) { $pdo->prepare('REPLACE INTO fake_kv VALUES (?, ?)')->execute(["tr:$u", '{"status":"cancelled","error":"cancelada"}']); }] + $mdDeps;
        $trDeps['store']['copy'] = fn($sb, $sk, $b, $k, $sha, $size) => ($t = ($store['get'])($sb, $sk)) !== null && hash('sha256', $t) === $sha ? ($store['put'])($b, $k, $t, $sha) : 'a origem não corresponde';
        $body = ai_tr_api($pdo, $action, $method, $uid, $uid === 1, $names, $in, $get, $trDeps, fn($u) => $trDeps, fn($u) => $u === 1);
    } else if (in_array($action, AI_TS_ACTIONS, true)) {
        $tsDeps = ['job_info' => function ($uu) use ($kv) { $o = []; foreach ($uu as $u) $o[$u] = json_decode((string)$kv("tr:$u"), true) ?: ['status' => 'queued', 'progress' => null, 'server' => null, 'run_id' => null, 'error' => null]; return $o; },
                   'job_cancel' => function ($u) use ($pdo) { $pdo->prepare('REPLACE INTO fake_kv VALUES (?, ?)')->execute(["tr:$u", '{"status":"cancelled","error":"cancelada"}']); }, 'lines' => $agDeps['lines']] + $mdDeps;
        $tsDeps['store']['copy'] = fn($sb, $sk, $b, $k, $sha, $size) => ($t = ($store['get'])($sb, $sk)) !== null && hash('sha256', $t) === $sha ? ($store['put'])($b, $k, $t, $sha) : 'a origem não corresponde';
        $body = ai_ts_api($pdo, $action, $method, $uid, $uid === 1, $names, $in, $get, $tsDeps, fn($u) => $tsDeps, fn($u) => $u === 1);
    } else if (in_array($action, AI_PL_ACTIONS, true)) {   // o estado das tarefas é o que o teste escrever (test_tr)
        $st0 = fn($u) => json_decode((string)$kv("tr:$u"), true) ?: ['status' => 'queued', 'progress' => null, 'server' => null, 'run_id' => null, 'error' => null];
        $plDeps = ['job_info' => function ($uu) use ($st0) { $o = []; foreach ($uu as $u) $o[$u] = $st0($u); return $o; }, 'job_status' => fn($u) => $st0($u)['status'],
                   'job_cancel' => function ($u) use ($pdo) { $pdo->prepare('REPLACE INTO fake_kv VALUES (?, ?)')->execute(["tr:$u", '{"status":"cancelled","error":"cancelada"}']); }, 'lines' => $agDeps['lines']] + $mdDeps;
        $body = ai_pl_api($pdo, $action, $method, $uid, $uid === 1, $names, $in, $get, fn($u) => $plDeps, fn($u) => $u === 1);
    } else if (in_array($action, AI_DT_ACTIONS, true)) {
        $body = ai_dt_api($pdo, $action, $method, $uid, $uid === 1, $names, $in, $get, $mdDeps);
    } else if (in_array($action, AI_GI_ACTIONS, true)) {   // o estado das tarefas é o que o teste escrever (test_gi)
        $giDeps = ['job_info' => function ($uu) use ($kv) { $o = []; foreach ($uu as $u) $o[$u] = json_decode((string)$kv("tr:$u"), true) ?: ['status' => 'queued', 'progress' => null, 'server' => null, 'error' => null]; return $o; },
                   'job_status' => fn($u) => (json_decode((string)$kv("tr:$u"), true) ?: [])['status'] ?? 'queued', 'lines' => $agDeps['lines']] + $mdDeps;
        $giDeps['store']['copy'] = function ($sb, $sk, $b, $k, $sha, $size) use ($store, $pdo) {
            if (($t = ($store['get'])($sb, $sk)) === null || hash('sha256', $t) !== $sha) return 'a origem não corresponde';
            ($store['put'])($b, $k, $t, $sha);
            $pdo->prepare('INSERT INTO aiimg_store_objects (bucket, okey, key_hash, sha256, size, name) VALUES (?,?,?,?,?,?)')->execute([$b, $k, hash('sha256', $k), $sha, $size, basename($k)]);
            return null;
        };
        $body = ai_gi_api($pdo, $action, $method, $uid, $uid === 1, $names, $in, $get, $giDeps);
    } else if ($action === 'test_gi') {   // faz de servidor: {approve} aprova e instala o FLUX; {uuid, status, make} acaba um pedido com uma imagem por original e variante
        if (isset($in['approve'])) {
            $m = json_decode(file_get_contents(__DIR__ . '/../../assets/aiimage/packages/pkgenimg/models/flux2-klein-4b.json'), true);
            $pdo->prepare("INSERT INTO aiimg_mr_versions (model_id, version, status, manifest, created_at) VALUES (?,'1.0','approved',?,?)")->execute([$m['id'], json_encode($m), ai_pj_now()]);
            if ($in['approve'] === 'install') $pdo->prepare('REPLACE INTO aiimg_servers VALUES (8, ?, 4, ?, ?, 0, ?)')->execute(['gpu-<b>x</b>', 'h8', date('Y-m-d H:i:s'), json_encode(['models' => ['items' => [['name' => $m['id'], 'version' => '1.0']]]])]);
        }
        if (isset($in['install'])) $pdo->prepare('REPLACE INTO aiimg_servers VALUES (8, ?, 4, ?, ?, 0, ?)')->execute(['gpu-<b>x</b>', 'h8', date('Y-m-d H:i:s'), json_encode(['models' => ['items' => [['name' => 'flux2-klein-4b', 'version' => '1.0']]]])]);
        $spec = null;
        if (isset($in['uuid'])) {
            $pre = "genimg/{$in['uuid']}"; $spec = json_decode((string)($store['get'])('ai-derived', "$pre/request/spec.json"), true);
            $items = array_map(fn($l) => json_decode($l, true)['sha256'], explode("\n", trim((string)($store['get'])('ai-derived', "$pre/request/items.jsonl"))));
            if (!empty($in['make'])) {
                $l = '';
                foreach ($items as $s) for ($v = 0; $v < $spec['variants']; $v++) { $t = "gerada $s $v {$in['uuid']}"; $h = hash('sha256', $t); ($store['put'])('ai-derived', "$pre/out/images/$h.jpg", $t, $h); $l .= json_encode(['src' => $s, 'variant' => $v, 'seed' => 1, 'sha256' => $h, 'width' => 1184, 'height' => 880, 'size' => strlen($t)]) . "\n"; }
                ($store['put'])('ai-derived', "$pre/out/results-00000.jsonl", $l, hash('sha256', $l));
                $r = json_encode(['format' => 'pkgenimg-batch/1', 'shards' => [0], 'images' => count($items), 'failed' => 1, 'seconds' => 12.4]); ($store['put'])('ai-derived', "$pre/out/run.json", $r, hash('sha256', $r));
            }
            $pdo->prepare('REPLACE INTO fake_kv VALUES (?, ?)')->execute(["tr:{$in['uuid']}", json_encode($in['job'])]);
        }
        $body = ['ok' => true, 'spec' => $spec, 'items' => $items ?? null];
    } else if ($action === 'gd_models') {
        $body = ai_gd_api($pdo, $action, $method, $uid, $uid === 1, $names, $in, $get, $mdDeps);
    } else if (in_array($action, ['mr_cmd', 'mr_cmd_get'], true)) {
        $body = ai_mr_api($pdo, $action, $method, $uid, $uid === 1, $in, $get, $names);
    } else if ($action === 'test_dt') {   // faz de servidor GPU: {runtime} = o que o agente relata; {answer: detecções} ou {fail} responde aos pedidos em fila; {draft} põe um modelo por aprovar
        if (isset($in['runtime'])) $pdo->prepare('REPLACE INTO aiimg_servers VALUES (7, ?, ?, ?, ?, 0, ?)')->execute(['gpu-estufa', $in['owner'] ?? 1, 'h7', date('Y-m-d H:i:s'), json_encode($in['runtime'])]);
        if (isset($in['draft'])) $pdo->prepare("UPDATE aiimg_mr_versions SET status='draft' WHERE model_id=?")->execute([$in['draft']]);
        $cm = $pdo->query("SELECT * FROM aiimg_mr_cmds WHERE status='queued' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        if (isset($in['answer']) || isset($in['fail'])) foreach ($cm as $c)
            $pdo->prepare('UPDATE aiimg_mr_cmds SET status=?, result_json=?, error=? WHERE id=?')->execute(isset($in['fail']) ? ['failed', null, $in['fail'], $c['id']]
                : ['done', json_encode($c['op'] === 'infer' ? ['output' => ['detections' => $in['answer']], 'total_ms' => 41.5, 'cold_start' => false] : (object)[]), null, $c['id']]);
        $body = ['ok' => true, 'cmds' => array_map(fn($c) => ['op' => $c['op'], 'model' => $c['model_id'], 'server' => (int)$c['server_id'], 'params' => json_decode((string)$c['params_json'], true)], $cm)];
    } else if ($action === 'test_tr') {   // {jobs{uuid: estado}, files{chave: texto}, model, publish, annotate} — faz de servidor de treino e de administrador
        foreach ($in['jobs'] ?? [] as $u => $j) $pdo->prepare('REPLACE INTO fake_kv VALUES (?, ?)')->execute(["tr:$u", json_encode($j)]);
        foreach ($in['files'] ?? [] as $k => $t) { ($store['put'])('ai-experiments', $k, $t, hash('sha256', $t)); $pdo->prepare("INSERT INTO aiimg_store_objects VALUES ('ai-experiments', ?, ?, ?, ?, ?, 4)")->execute([$k, hash('sha256', $k), hash('sha256', $t), strlen($t), basename($k)]); }
        if (isset($in['model'])) {
            foreach ($in['model']['weights'] as &$w) $w = ['sha256' => str_repeat('a', 64), 'size' => 10] + $w;
            unset($w); [$m, $e] = ai_mr_norm_manifest($in['model']); if ($e) ai_pj_fail(422, implode('; ', $e));
            $pdo->prepare("INSERT INTO aiimg_mr_versions (model_id, version, status, manifest, created_at) VALUES (?,?,'approved',?,?)")->execute([$m['id'], $m['version'], ai_mr_json($m), ai_pj_now()]);
        }
        if (isset($in['plugins'])) $pdo->prepare("REPLACE INTO aiimg_servers VALUES (6, 'pi-vinha', 4, 'h6', ?, 0, ?)")->execute([date('Y-m-d H:i:s'), json_encode(['plugins' => array_map(fn($p) => ['id' => $p], $in['plugins'])])]);
        if (isset($in['publish'])) $pdo->prepare("UPDATE aiimg_ds_versions SET status='published', manifest_sha256=? WHERE id=?")->execute([str_repeat('c', 64), (int)$in['publish']]);
        if (isset($in['split'])) foreach ($in['split'] as $sha => $sp) $pdo->prepare("UPDATE aiimg_ds_members SET split=? WHERE version_id=? AND item_id IN (SELECT id FROM aiimg_items WHERE sha256=?)")->execute([$sp, (int)$in['version_id'], $sha]);
        $r = isset($in['uuid']) ? ai_pj_row($pdo, 'SELECT request_sha, config_json FROM aiimg_tr_runs WHERE uuid=?', [$in['uuid']]) : null;
        $body = ['ok' => true, 'text' => isset($in['read']) ? ($store['get'])('ai-experiments', $in['read']) : null, 'request_sha' => $r['request_sha'] ?? null, 'truth' => $r ? json_decode($r['config_json'], true)['truth'] : null];
    } else if ($action === 'test_al_result') {   // {jobs[], files{chave: texto}} — faz de servidor de processamento
        foreach ($in['files'] ?? [] as $k => $t) ($store['put'])('ai-derived', $k, $t, hash('sha256', $t));
        foreach ($in['jobs'] ?? [] as $u) $pdo->prepare('REPLACE INTO fake_kv VALUES (?, ?)')->execute(["done:$u", '1']);
        $body = ['ok' => true, 'request' => isset($in['read']) ? ($store['get'])('ai-derived', $in['read']) : null];
    } else
    if (in_array($action, AI_AG_ACTIONS, true)) $body = ai_ag_api($pdo, $action, $method, $uid, $uid === 1, $names, $in, $get, $agDeps, fn($u) => $agDeps); else
    if ($action === 'test_ag_engine') {   // o teste da interface faz de motor (pkagentic): o protocolo é o verdadeiro
        $j = ai_pj_row($pdo, "SELECT job_uuid, created_by FROM aiimg_ag_runs WHERE uuid=?", [$in['uuid'] ?? '']);
        $body = ai_ag_engine($pdo, $j['job_uuid'], (int)$j['created_by'], false, $names, $in, $agDeps);
    } else
    if (in_array($action, AI_WF_ACTIONS, true)) $body = ai_wf_api($pdo, $action, $method, $uid, $uid === 1, $names, $in, $get, $mdDeps); else
    if (in_array($action, AI_AS_ACTIONS, true)) $body = ai_as_api($pdo, $action, $method, $uid, $uid === 1, $names, $in, $get, $mdDeps); else
    if (in_array($action, AI_EX_ACTIONS, true)) $body = ai_ex_api($pdo, $action, $method, $uid, $uid === 1, $names, $in, $get, $mdDeps); else
    if (in_array($action, AI_CX_ACTIONS, true)) $body = ai_cx_api($pdo, $action, $method, $uid, $uid === 1, $in, $get); else
    if (in_array($action, AI_MD_ACTIONS, true)) $body = ai_md_api($pdo, $action, $method, $uid, $uid === 1, $in, $get, $mdDeps); else
    $body = in_array($action, AI_ON_ACTIONS, true) ? ai_on_api($pdo, $action, $method, $uid, $uid === 1, $names, $in, $get)
          : (in_array($action, AI_AN_ACTIONS, true) ? ai_an_api($pdo, $action, $method, $uid, $uid === 1, $names, $in, $get, $store)
          : (in_array($action, AI_DS_ACTIONS, true) ? ai_ds_api($pdo, $action, $method, $uid, $uid === 1, $names, $in, $get, $store) : ai_pj_api($pdo, $action, $method, $uid, $uid === 1, $names, $in, $get)));
    $out = isset($body['__raw']) ? ['code' => 200, 'raw' => $body['__raw'], 'filename' => $body['filename']] : ['code' => 200, 'body' => $body];
}
catch (AiPjError $e) { $out = ['code' => $e->getCode(), 'body' => ['error' => $e->getMessage()]]; }
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

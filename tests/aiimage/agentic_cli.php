<?php
// Usado por test_agentic.py e test_active.py: o PK real (api/aiimage_agentic.php e o que ele chama) sobre SQLite em memória, com o MinIO numa pasta e o Job Manager numa tabela.
// Um pedido JSON por linha no stdin → uma resposta JSON por linha. php agentic_cli.php <pasta do S3>
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
foreach (['media', 'explorer', 'studio', 'embeddings', 'models', 'sam3', 'grounding', 'workflow', 'active', 'agentic'] as $f) require_once __DIR__ . "/../../api/aiimage_$f.php";
$dir = $argv[1];
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
foreach (['pj', 'ds', 'an', 'io', 'on', 'md', 'ex', 'as', 'emb', 'mr', 'sam', 'gd', 'wf', 'ag', 'al'] as $s) ("ai_{$s}_schema")($pdo);
ai_ag_schema($pdo);   // idempotente
$pdo->exec("CREATE TABLE aiimg_store_objects (bucket TEXT, okey TEXT, key_hash TEXT, sha256 TEXT, size INT, name TEXT)");
$pdo->exec("CREATE TABLE aiimg_servers (id INTEGER PRIMARY KEY, name TEXT, owner_id INT, token_hash TEXT, last_seen TEXT, maintenance INT DEFAULT 0, runtime_json TEXT)");
$pdo->exec("CREATE TABLE jobs (uuid TEXT PRIMARY KEY, uid INT, status TEXT, spec TEXT)");
$names = [1 => 'admin', 2 => 'dona', 4 => 'inv', 5 => 'anot', 6 => 'leitor', 7 => 'fora'];
$path = fn($b, $k) => "$dir/$b/$k";
$store = [
    'put' => function ($b, $k, $body, $sha) use ($path) {
        if (hash('sha256', $body) !== $sha) return 'checksum';
        if (is_file($p = $path($b, $k))) return hash_file('sha256', $p) === $sha ? null : 'exists';
        @mkdir(dirname($p), 0777, true); file_put_contents($p, $body);
        return null;
    },
    'head' => fn($b, $k) => is_file($p = $path($b, $k)) ? ['sha256' => hash_file('sha256', $p), 'size' => filesize($p)] : ['sha256' => null, 'size' => -1],
    'get' => fn($b, $k) => is_file($p = $path($b, $k)) ? file_get_contents($p) : null,
];
$depsFor = fn(int $u) => ['admin' => $u === 1, 'store' => $store,
    'job' => function (array $s) use ($pdo, $u) { $pdo->prepare("INSERT INTO jobs VALUES (?,?,'queued',?)")->execute([$s['uuid'], $u, json_encode($s)]); return ['ok' => true, 'uuid' => $s['uuid']]; },
    'job_status' => function (string $j) use ($pdo) { return ai_pj_row($pdo, "SELECT status FROM jobs WHERE uuid=?", [$j])['status'] ?? null; },
    'job_cancel' => function (string $j) use ($pdo, $u) { $pdo->prepare("UPDATE jobs SET status='cancelled' WHERE uuid=? AND uid=? AND status IN ('queued','running')")->execute([$j, $u]); },
    'lines' => function ($b, $k, callable $fn) use ($path) {
        if (!is_file($p = $path($b, $k))) return false;
        foreach (file($p) as $l) if (trim($l) !== '' && is_array($d = json_decode($l, true))) $fn($d);
        return true;
    }];
$apis = [['AI_AG', null], ['AI_AL', fn($pdo, $a, $m, $uid, $adm, $names, $in, $get, $deps) => ai_al_api($pdo, $a, $m, $uid, $adm, $names, $in, $get, $deps, $depsFor, fn(int $u) => $u === 1)], ['AI_ON', fn($pdo, $a, $m, $uid, $adm, $names, $in, $get) => ai_on_api($pdo, $a, $m, $uid, $adm, $names, $in, $get)], ['AI_WF', 'ai_wf_api'], ['AI_PJ', 'ai_pj_api'], ['AI_DS', 'ai_ds_api'], ['AI_AN', 'ai_an_api'], ['AI_GD', 'ai_gd_api'], ['AI_SAM', 'ai_sam_api'], ['AI_EMB', 'ai_emb_api']];
while (($l = fgets(STDIN)) !== false) {
    $q = json_decode($l, true); $uid = (int)($q['uid'] ?? 0); $adm = $uid === 1; $in = $q['in'] ?? [];
    try {
        if ($q['do'] === 'sql') { $st = $pdo->query($q['sql']); $r = $st->columnCount() ? $st->fetchAll() : []; }
        elseif ($q['do'] === 'model') {   // manifesto real do pacote, pelo validador real
            [$m, $e] = ai_mr_norm_manifest($q['manifest']);
            if ($m) $pdo->prepare("INSERT INTO aiimg_mr_versions (model_id, version, status, manifest, created_at) VALUES (?,?,?,?,?)")->execute([$m['id'], $m['version'], $q['status'] ?? 'approved', ai_mr_json($m), ai_pj_now()]);
            $r = ['errors' => $e];
        } elseif ($q['do'] === 'engine') {
            $j = ai_pj_row($pdo, "SELECT * FROM jobs WHERE uuid=?", [$q['job']]);
            if (!in_array($j['status'] ?? '', ['queued', 'running'], true)) ai_pj_fail(403, 'Execução desconhecida ou terminada');   // como agent_agentic em api/aiimage.php
            $r = ai_ag_engine($pdo, $q['job'], (int)$j['uid'], (int)$j['uid'] === 1, $names, $in, $depsFor((int)$j['uid']));
        } else {
            $r = null; $get = $q['get'] ?? [];
            foreach ($apis as [$p, $fn]) if (in_array($q['action'], constant($p . '_ACTIONS'), true)) {
                $m = in_array($q['action'], constant($p . '_GET'), true) ? 'GET' : 'POST';
                $r = !$fn ? ai_ag_api($pdo, $q['action'], $m, $uid, $adm, $names, $in, $get, $depsFor($uid), $depsFor) : $fn($pdo, $q['action'], $m, $uid, $adm, $names, $in, $get, in_array($p, ['AI_DS', 'AI_AN'], true) ? $store : $depsFor($uid));
                break;
            }
        }
        $o = ['code' => 200, 'body' => $r];
    } catch (AiAnInvalid $e) { $o = ['code' => 422, 'body' => $e->errors]; }
    catch (AiPjError $e) { $o = ['code' => $e->getCode(), 'body' => $e->getMessage()]; }
    catch (Throwable $e) { $o = ['code' => 500, 'body' => get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine()]; }
    echo json_encode($o, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
}

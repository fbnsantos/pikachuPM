<?php
// Importação/exportação de datasets no PK (api/aiimage_io.php) sobre SQLite, com MinIO e Job Manager simulados e o
// plugin pkio real (python3 tests/aiimage/pkio_cli.py): tarefas criadas com os parâmetros certos, permissões,
// relatório, classes nunca alteradas sozinhas (conflitos → 409, correspondência explícita, acrescentar só a pedido),
// aplicar por páginas (colecção, versão de trabalho, anotações origin import), reimportar sem duplicar, exportar
// uma versão publicada (anotações filtradas por estado) e o plugin a ler o pedido escrito pelo PK.
// Uso: php tests/aiimage/test_io.php   (código 0 = tudo ok)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/aiimage_datasets.php';
require __DIR__ . '/../../api/aiimage_annotations.php';
require __DIR__ . '/../../api/aiimage_io.php';

$fails = 0;
function ok($c, $msg) { global $fails; echo ($c ? 'OK   ' : 'FAIL ') . $msg . "\n"; if (!$c) $fails++; }

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
ai_pj_schema($pdo);
ai_ds_schema($pdo);
ai_an_schema($pdo);
ai_io_schema($pdo);
ai_io_schema($pdo);   // idempotente
ai_on_schema($pdo);
$pdo->exec("CREATE TABLE aiimg_store_objects (bucket TEXT, okey TEXT, key_hash TEXT, sha256 TEXT, size INT, name TEXT)");
$pdo->exec("CREATE TABLE aiimg_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT, type TEXT, name TEXT, params_json TEXT, inputs_json TEXT, outputs_json TEXT, server_id INT,
            status TEXT DEFAULT 'queued', progress_json TEXT, error TEXT, result_json TEXT, created_by INT, created_at TEXT, started_at TEXT, ended_at TEXT)");
$names = [1 => 'alice', 2 => 'bruno', 3 => 'carla', 4 => 'dani', 5 => 'eva', 6 => 'filipe', 7 => 'gil'];
const ADMIN = 1, OWNER = 2, MGR = 3, RES = 4, ANN = 5, VIEW = 6, OUT = 7;
$S3 = [];
$jobs = [];
$store = [
    'put' => function ($b, $k, $body, $sha, $ctype = '') use (&$S3) {
        if (hash('sha256', $body) !== $sha) return 'checksum';
        if (isset($S3["$b/$k"])) return hash('sha256', $S3["$b/$k"]) === $sha ? null : 'exists';
        $S3["$b/$k"] = $body;
        return null;
    },
    'get' => function ($b, $k) use (&$S3) { return $S3["$b/$k"] ?? null; },
    'head' => function ($b, $k) use (&$S3) { return isset($S3["$b/$k"]) ? ['sha256' => hash('sha256', $S3["$b/$k"]), 'size' => strlen($S3["$b/$k"])] : ['sha256' => null, 'size' => -1]; },
];
$deps = ['store' => $store,
         'job' => function (array $spec) use (&$jobs, $pdo) {
             global $curUid;
             $jobs[] = $spec;
             $pdo->prepare("INSERT INTO aiimg_jobs (uuid, type, name, params_json, inputs_json, outputs_json, created_by, created_at) VALUES (?,?,?,?,?,?,?,?)")
                 ->execute([$spec['uuid'], $spec['type'], $spec['name'], json_encode($spec['params']), json_encode($spec['inputs']), json_encode($spec['outputs']), $curUid, date('Y-m-d H:i:s')]);
             return ['ok' => true, 'uuid' => $spec['uuid'], 'warning' => null];
         },
         's3list' => function (int $cid, string $b, string $pre, int $max) {
             if ($cid !== 5) return ['error' => 'Ligação S3 não encontrada', 'code' => 404];
             return ['connection' => 'NAS', 'bucket' => $b, 'prefix' => $pre, 'verify_tls' => true, 'expires_at' => 'x',
                     'objects' => [['key' => 'a.png', 'size' => 10, 'url' => 'https://nas/b/p/a.png?X-Amz-Signature=abc']]];
         },
         // multipart simulado (o PK envia cada parte ao MinIO; o browser nunca fala com o MinIO)
         'upload' => ['key' => 'k-teste', 'part_max' => 6 << 20,
             'start' => function ($b, $k, $name) use (&$MPU) { $u = 'up' . count($MPU ?? []); $MPU[$u] = ['b' => $b, 'k' => $k, 'parts' => []]; return $u; },
             'part' => function ($b, $k, $u, $n, $body, $b64) use (&$MPU) {
                 if (!isset($MPU[$u]) || base64_encode(hash('sha256', $body, true)) !== $b64) return ['error' => 'checksum'];
                 $MPU[$u]['parts'][$n] = $body; return md5($body);
             },
             'done' => function ($b, $k, $u, $parts) use (&$MPU, &$S3) {
                 $body = '';
                 foreach ($parts as $p) { if (md5($MPU[$u]['parts'][$p['n']] ?? '') !== $p['etag']) return 'etag'; $body .= $MPU[$u]['parts'][$p['n']]; }
                 $S3["$b/$k"] = $body; return null;
             }]];
$MPU = [];
$curUid = 0;
function call(int $uid, string $action, array $in = [], array $get = []): array {
    global $pdo, $names, $deps, $curUid;
    $curUid = $uid;
    try {
        if (in_array($action, AI_PJ_ACTIONS, true)) $r = ai_pj_api($pdo, $action, in_array($action, AI_PJ_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get);
        elseif (in_array($action, AI_DS_ACTIONS, true)) $r = ai_ds_api($pdo, $action, in_array($action, AI_DS_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get, $deps['store']);
        elseif (in_array($action, AI_AN_ACTIONS, true)) $r = ai_an_api($pdo, $action, in_array($action, AI_AN_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get, $deps['store']);
        else $r = ai_io_api($pdo, $action, in_array($action, AI_IO_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get, $deps);
        return [200, $r];
    } catch (AiIoConflict $e) { return [409, ['conflicts' => $e->conflicts, 'error' => $e->getMessage()]]; }
    catch (AiAnInvalid $e) { return [$e->getCode(), $e->errors]; }
    catch (AiPjError $e) { return [$e->getCode(), $e->getMessage()]; }
}
$n = fn($sql) => (int)$pdo->query($sql)->fetchColumn();
$T = sys_get_temp_dir() . '/pkio-php-' . getmypid();
@mkdir($T, 0700, true);
$py = function (string ...$args) {
    $cmd = 'PYTHONDONTWRITEBYTECODE=1 python3 -I ' . escapeshellarg(__DIR__ . '/pkio_cli.py') . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
    exec($cmd, $out, $rc);
    return [$rc, implode("\n", $out)];
};
// a tarefa terminou no servidor: os resultados vão para ai-derived/imports/<uuid>/ e os originais para o ai-raw
$finish = function (string $uuid, string $src) use ($py, $T, &$S3, $pdo) {
    $out = "$T/out-$uuid";
    $params = $pdo->query("SELECT params_json FROM aiimg_jobs WHERE uuid=" . $pdo->quote($uuid))->fetchColumn();
    $upload = json_decode($params, true)['upload'] ?? true;
    [$rc, $o] = $py('import', $src, $out, $params);
    if ($rc !== 0) { echo $o, "\n"; return null; }
    foreach (scandir($out) as $f) if ($f[0] !== '.') $S3["ai-derived/imports/$uuid/$f"] = file_get_contents("$out/$f");
    if ($upload) foreach (ai_io_jsonl(file_get_contents("$out/images.jsonl")) as $i) {
        $k = ai_st_cas_key($i['sha256']);
        if (!$pdo->query("SELECT 1 FROM aiimg_store_objects WHERE okey=" . $pdo->quote($k))->fetchColumn())
            $pdo->prepare("INSERT INTO aiimg_store_objects VALUES ('ai-raw', ?, ?, ?, ?, ?)")->execute([$k, hash('sha256', $k), $i['sha256'], $i['size'], $i['name']]);
    }
    $pdo->prepare("UPDATE aiimg_jobs SET status='completed', result_json=?, ended_at=? WHERE uuid=?")->execute([$o, date('Y-m-d H:i:s'), $uuid]);
    return json_decode($o, true);
};

[, $r] = call(OWNER, 'project_save', ['name' => 'Vinhas']);
$P1 = $r['id'];
[, $r] = call(OUT, 'project_save', ['name' => 'Outro']);
$P2 = $r['id'];
foreach ([[MGR, 'manager'], [RES, 'researcher'], [ANN, 'annotator'], [VIEW, 'viewer']] as [$u, $role]) call(OWNER, 'project_member', ['id' => $P1, 'user_id' => $u, 'role' => $role]);
call(OUT, 'project_member', ['id' => $P2, 'user_id' => VIEW, 'role' => 'researcher']);
call(OUT, 'project_member', ['id' => $P2, 'user_id' => MGR, 'role' => 'manager']);
$ont = ['classes' => [['id' => 0, 'name' => 'fundo'], ['id' => 1, 'name' => 'míldio'], ['id' => 2, 'name' => 'oídio']]];
[, $r] = call(RES, 'dataset_save', ['project_id' => $P1, 'name' => 'Míldio', 'ontology' => $ont]);
$D = $r['id'];

// ── criar importações (tarefas do Job Manager) ──
$imp = fn(int $u, array $kw) => call($u, 'io_import', $kw + ['project_id' => $P1, 'dataset_id' => $D, 'collection_name' => 'Voo COCO', 'format' => 'auto', 'source' => ['kind' => 'path', 'path' => 'campo/coco']]);
ok($imp(ANN, [])[0] === 403 && $imp(VIEW, [])[0] === 403 && $imp(OUT, [])[0] === 404, 'importar exige run + edit_refs no projecto (anotador e consulta: 403; de fora: 404)');
ok($imp(RES, ['source' => ['kind' => 'path', 'path' => '../etc']])[0] === 422 && $imp(RES, ['source' => ['kind' => 'minio', 'ref' => 'outro/x']])[0] === 422
   && $imp(RES, ['source' => ['kind' => 'git', 'url' => 'https://u:p@github.com/x/y']])[0] === 422 && $imp(RES, ['source' => ['kind' => 'git', 'url' => 'ssh://github.com/x']])[0] === 422
   && $imp(RES, ['format' => 'xml'])[0] === 422 && $imp(RES, ['source' => ['kind' => 'shell']])[0] === 422, 'origens inválidas recusadas (.., bucket fora do AI Image, credenciais no URL, ssh, formato, tipo)');
ok(!$jobs, 'nenhuma tarefa criada pelos pedidos recusados');
[$c, $r] = $imp(RES, ['name_prefix' => 'voo-2025', 'clip_px' => 1]);
$I1 = $r['id'];
$U1 = $r['job_uuid'];
$j = end($jobs);
ok($c === 200 && $j['type'] === 'pkio.ds_import' && $j['params'] === ['source' => 'path', 'format' => 'auto', 'upload' => true, 'path' => 'campo/coco', 'clip_px' => 1.0, 'name_prefix' => 'voo-2025']
   && $j['outputs'] === [['kind' => 's3', 'ref' => "ai-derived/imports/$U1/", 'name' => 'relatório']] && $j['inputs'] === [] && $j['category'] === 'batch',
   'tarefa pkio.ds_import com os parâmetros validados e o resultado em ai-derived/imports/<tarefa>/');
[$c, $r] = $imp(RES, ['collection_name' => 'De S3', 'source' => ['kind' => 's3', 'connection_id' => 5, 'bucket' => 'fotos', 'prefix' => 'voo/']]);
$j = end($jobs);
$urls = json_decode($S3["ai-derived/imports/{$r['job_uuid']}/request/urls.json"] ?? 'null', true);
ok($c === 200 && $j['inputs'] === [['kind' => 's3', 'ref' => "ai-derived/imports/{$r['job_uuid']}/request/", 'name' => 'lista']] && $urls['connection'] === 'NAS' && count($urls['objects']) === 1
   && !str_contains(json_encode($j), 'Signature'), 'S3 externo: o PK lista e pré-assina; os URLs ficam no MinIO (não nos parâmetros da tarefa nem no browser)');
ok($imp(RES, ['collection_name' => 'X', 'source' => ['kind' => 's3', 'connection_id' => 9, 'bucket' => 'b']])[0] === 404, 'ligação S3 desconhecida → 404');
[$c, $r] = $imp(RES, ['collection_name' => 'Do MinIO', 'source' => ['kind' => 'minio', 'ref' => 'ai-experiments/lotes/l1']]);
ok($c === 200 && end($jobs)['inputs'][0]['ref'] === 'ai-experiments/lotes/l1/', 'MinIO: prefixo como entrada da tarefa (transferido pelo monitor do agente)');
[$c, $r] = $imp(RES, ['collection_name' => 'Do Git', 'source' => ['kind' => 'git', 'url' => 'https://github.com/org/vinhas-ds.git', 'git_ref' => 'v2', 'lfs' => true]]);
ok($c === 200 && end($jobs)['params']['url'] === 'https://github.com/org/vinhas-ds.git' && end($jobs)['params']['git_ref'] === 'v2' && end($jobs)['params']['lfs'] === true, 'Git (https) com ramo e LFS');
ok(call(RES, 'io_import', ['project_id' => $P1, 'collection_name' => 'voo coco', 'source' => ['kind' => 'path', 'path' => 'x']])[0] === 200
   && call(RES, 'collection_save', ['project_id' => $P1, 'name' => 'Existente'])[0] === 200
   && call(RES, 'io_import', ['project_id' => $P1, 'collection_name' => 'Existente', 'source' => ['kind' => 'path', 'path' => 'x']])[0] === 409, 'colecção nova com o nome de uma existente → 409');

// ── relatório ──
[$c, $g] = call(VIEW, 'io_get', [], ['id' => $I1]);
ok($c === 200 && $g['job']['status'] === 'queued' && !isset($g['report']) && !$g['can_apply'], 'antes de terminar: estado da tarefa, sem relatório; consulta não aplica');
ok(call(RES, 'io_apply', ['id' => $I1])[0] === 409, 'aplicar antes de a tarefa terminar → 409');
$src = "$T/coco";
$py('fixture', $src);
$res = $finish($U1, $src);
ok($res && $res['summary']['images'] === 3 && $res['summary']['duplicates'] === 1, 'plugin real: 3 imagens únicas, 1 duplicado');
[$c, $g] = call(RES, 'io_get', [], ['id' => $I1]);
ok($c === 200 && $g['report']['summary']['format'] === 'coco' && $g['report']['summary']['annotations'] === 3 && $g['report']['summary']['annotations_rejected'] === 1 && $g['can_apply'],
   'relatório no PK: formato, anotações importáveis e recusadas');
ok(array_column($g['report']['classes'], 'name') === ['míldio', 'Oidio', 'praga'], 'classes da origem mostradas tal como estão');
ok($g['class_plan']['matched'] === 1 && array_column($g['class_plan']['missing'], 'name') === ['praga'] && $g['class_plan']['conflicts'][0]['id'] === 2
   && str_contains($g['class_plan']['conflicts'][0]['why'], 'oídio'), 'plano das classes: 1 coincide, 1 em falta (praga), 1 em conflito (Oidio ≠ oídio)');
[$c, $pp] = call(RES, 'io_problems', [], ['id' => $I1, 'severity' => 'error']);
ok($c === 200 && $pp['total'] >= 1 && $pp['problems'][0]['code'] === 'invalid_annotation' && call(RES, 'io_problems', [], ['id' => $I1, 'code' => 'duplicate'])[1]['total'] === 1, 'problemas filtrados por gravidade e código');
ok((bool)$pdo->query("SELECT report_json FROM aiimg_io WHERE id=$I1")->fetchColumn(), 'relatório guardado na BD depois de lido do MinIO');

// ── aplicar: classes nunca alteradas sozinhas ──
$before = $pdo->query("SELECT ontology_json FROM aiimg_datasets WHERE id=$D")->fetchColumn();
[$c, $e] = call(RES, 'io_apply', ['id' => $I1]);
ok($c === 409 && array_column($e['conflicts'], 'id') === [2, 9] && $pdo->query("SELECT ontology_json FROM aiimg_datasets WHERE id=$D")->fetchColumn() === $before
   && !$n("SELECT COUNT(*) FROM aiimg_collections WHERE name='Voo COCO'"), 'conflitos → 409 e nada muda (nem ontologia, nem colecção)');
[$c, $e] = call(RES, 'io_apply', ['id' => $I1, 'add_missing_classes' => true]);
ok($c === 409 && array_column($e['conflicts'], 'id') === [2], 'acrescentar as em falta não resolve um nome diferente (Oidio) — não há fusão automática');
ok(call(RES, 'io_apply', ['id' => $I1, 'add_missing_classes' => true, 'class_map' => ['2' => 7]])[0] === 409, 'correspondência para uma classe inexistente → 409');
ok(call(ANN, 'io_apply', ['id' => $I1])[0] === 403 && call(VIEW, 'io_apply', ['id' => $I1])[0] === 403, 'anotador e consulta não aplicam');
[$c, $r] = call(RES, 'io_apply', ['id' => $I1, 'add_missing_classes' => true, 'class_map' => ['2' => 2], 'split' => 'train']);
$o2 = json_decode($pdo->query("SELECT ontology_json FROM aiimg_datasets WHERE id=$D")->fetchColumn(), true)['classes'];
ok($c === 200 && $r['done'] && $r['total'] === 3, 'aplicado com correspondência explícita e classes em falta acrescentadas a pedido');
ok($o2 === [['id' => 0, 'name' => 'fundo'], ['id' => 1, 'name' => 'míldio'], ['id' => 2, 'name' => 'oídio'], ['id' => 9, 'name' => 'praga']], 'ontologia: só +praga (oídio mantém o nome do dataset)');
$col = (int)$pdo->query("SELECT collection_id FROM aiimg_io WHERE id=$I1")->fetchColumn();
ok($n("SELECT COUNT(*) FROM aiimg_items WHERE collection_id=$col") === 3 && $pdo->query("SELECT name FROM aiimg_collections WHERE id=$col")->fetchColumn() === 'Voo COCO'
   && str_contains((string)$pdo->query("SELECT meta_json FROM aiimg_items WHERE collection_id=$col AND name='voo-2025/img/a.png'")->fetchColumn(), 'a_copia.png'),
   'colecção nova com 3 originais (o duplicado fica nos metadados do item)');
$V = (int)$pdo->query("SELECT id FROM aiimg_ds_versions WHERE dataset_id=$D AND status='draft'")->fetchColumn();
ok($n("SELECT COUNT(*) FROM aiimg_ds_members WHERE version_id=$V") === 3, 'as 3 imagens na versão de trabalho do dataset');
$rows = $pdo->query("SELECT data_json, origin, category, status FROM aiimg_annotations WHERE dataset_id=$D")->fetchAll();
$anns = array_map(fn($x) => json_decode($x['data_json'], true), $rows);
ok(count($rows) === 3 && array_unique(array_column($rows, 'origin')) === ['import'] && array_unique(array_column($rows, 'category')) === ['human'] && array_unique(array_column($rows, 'status')) === ['pending'],
   '3 anotações gravadas: origem importação, por rever');
$poly = current(array_filter($anns, fn($a) => $a['type'] === 'polygon'));
ok($poly['class'] === ['id' => 2] && $poly['ext']['source']['class'] === ['id' => 2, 'name' => 'Oidio'] && $poly['ext']['source']['file'] === 'coco.json' && $poly['ext']['source']['format'] === 'coco',
   'proveniência por anotação: classe e ficheiro de origem guardados');
ok(current(array_filter($anns, fn($a) => ($a['confidence'] ?? null) === 0.5))['class'] === ['id' => 9], 'classe nova (praga) e confiança da origem');
ok(call(RES, 'io_apply', ['id' => $I1])[0] === 409, 'aplicar duas vezes → 409');
// reimportar a mesma origem: os mesmos ids → sem revisões novas
[, $r] = $imp(RES, ['collection_id' => $col, 'name_prefix' => 'voo-2025']);
$finish($r['job_uuid'], $src);
[$c, $r2] = call(RES, 'io_apply', ['id' => $r['id']]);
ok($c === 409, 'reimportar: o conflito Oidio volta a precisar de correspondência explícita');
[$c, $r2] = call(RES, 'io_apply', ['id' => $r['id'], 'class_map' => ['2' => 2]]);
ok($c === 200 && $r2['state']['added'] === 0 && $r2['state']['existing'] === 3 && $r2['state']['annotations']['unchanged'] === 3 && $n("SELECT COUNT(*) FROM aiimg_annotations WHERE dataset_id=$D") === 3,
   'reimportar: nada duplicado (originais existentes, anotações iguais = sem revisão)');
// origem exaustiva (explícito): as classes da origem verificadas em todas as imagens
[, $r] = $imp(RES, ['collection_id' => $col, 'name_prefix' => 'voo-2025']);
$finish($r['job_uuid'], $src);
ok(call(ANN, 'io_apply', ['id' => $r['id'], 'class_map' => ['2' => 2], 'exhaustive' => true])[0] === 403, 'origem exaustiva: anotador não aplica');
[$c, $r4] = call(RES, 'io_apply', ['id' => $r['id'], 'class_map' => ['2' => 2], 'exhaustive' => true]);
$covs = $pdo->query("SELECT c.status, c.data_json, c.origin, i.name FROM aiimg_an_coverage c JOIN aiimg_items i ON i.sha256=c.image_sha256 AND i.collection_id=$col WHERE c.dataset_id=$D AND c.is_current=1 ORDER BY i.name")->fetchAll();
$cv = array_column(array_map(fn($x) => json_decode($x['data_json'], true) + ['origin' => $x['origin'], 'name' => $x['name']], $covs), null, 'name');
ok($c === 200 && $r4['state']['coverage'] === ['set' => 2, 'unchanged' => 0, 'skipped' => 1, 'refused' => 0] && $r4['state']['exhaustive']['classes'] === [1, 2, 9]
   && $cv['voo-2025/img/a.png']['complete'] === [1, 2] && $cv['voo-2025/img/a.png']['absent'] === [9] && $cv['voo-2025/img/c.png']['absent'] === [1, 2, 9] && $cv['voo-2025/img/c.png']['origin'] === 'import'
   && !isset($cv['voo-2025/img/b.png']) && $cv['voo-2025/img/c.png']['status'] === 'partial',
   'origem exaustiva: classes da origem completas ou verificadas ausentes; "fundo" (não está na origem) por saber; a imagem com uma anotação recusada fica sem cobertura');
[$c, $r5] = call(RES, 'io_apply', ['id' => $r['id']]);
ok($c === 409, 'aplicar duas vezes → 409 (também exaustiva)');
// só análise → não se aplica
[, $r] = $imp(RES, ['collection_name' => 'Analise', 'upload' => false]);
$finish($r['job_uuid'], $src);
ok(call(RES, 'io_apply', ['id' => $r['id'], 'class_map' => ['2' => 2], 'add_missing_classes' => true])[0] === 409, 'importação só de análise (sem envio) não se aplica');
// split pelas pastas da origem
$fs = fn(string ...$p) => ai_io_folder_split(['paths' => $p]);
ok($fs('git/train/Original_photos/a.jpg') === ['train', false] && $fs('Valid/a.jpg') === ['val', false] && $fs('test/x/treino/a.jpg') === ['train', false] && $fs('contest/test.jpg') === ['none', false]
   && $fs('train/a.jpg', 'test/b.jpg') === ['test', true] && ai_io_folder_split(['name' => 'val/a.png']) === ['val', false], 'split pelas pastas: a mais próxima do ficheiro, sinónimos, conteúdo repetido fica no teste');
[, $dr] = call(RES, 'dataset_save', ['project_id' => $P1, 'name' => 'Com pastas', 'ontology' => ['classes' => [['id' => 1, 'name' => 'míldio'], ['id' => 2, 'name' => 'Oidio'], ['id' => 9, 'name' => 'praga']]]]);
$DF = $dr['id'];
$reimp = function (?int $cid) use ($imp, $finish, $src, $DF, &$S3) {
    [, $r] = $imp(RES, ['dataset_id' => $DF] + ($cid ? ['collection_id' => $cid] : ['collection_name' => 'Pastas']));
    $finish($r['job_uuid'], $src);
    $k = "ai-derived/imports/{$r['job_uuid']}/images.jsonl";
    $L = array_map(fn($l) => json_decode($l, true), explode("\n", trim($S3[$k])));
    foreach ($L as $i => &$x) $x['paths'] = [['train/a.png', 'valid/b.png', 'soltas/c.png'][$i]];
    unset($x);
    $S3[$k] = implode("\n", array_map(fn($x) => json_encode($x), $L)) . "\n";
    return $r['id'];
};
$spl = fn() => $pdo->query("SELECT i.name, m.split FROM aiimg_ds_members m JOIN aiimg_ds_versions v ON v.id=m.version_id JOIN aiimg_items i ON i.id=m.item_id WHERE v.dataset_id=$DF ORDER BY i.name")->fetchAll(PDO::FETCH_KEY_PAIR);
$iF = $reimp(null);
ok(call(RES, 'io_get', [], ['id' => $iF])[1]['folder_splits'] === ['train' => 1, 'val' => 1, 'test' => 0, 'none' => 1, 'conflicts' => 0], 'relatório: contagens do split pelas pastas');
ok(!isset(call(VIEW, 'io_get', [], ['id' => $iF])[1]['folder_splits']) && call(RES, 'io_apply', ['id' => $iF, 'split' => 'pastas'])[0] === 422, 'split desconhecido → 422');
[$c, $rf] = call(RES, 'io_apply', ['id' => $iF, 'split' => 'folders']);
ok($c === 200 && $rf['state']['members'] === 3 && array_values($spl()) === ['train', 'val', 'none'] && $rf['state']['split_filled'] === 0, 'aplicar pelas pastas: treino, validação e sem split');
$pdo->exec("UPDATE aiimg_ds_members SET split='none' WHERE split='train' AND version_id IN (SELECT id FROM aiimg_ds_versions WHERE dataset_id=$DF)");
$pdo->exec("UPDATE aiimg_ds_members SET split='test' WHERE split='val' AND version_id IN (SELECT id FROM aiimg_ds_versions WHERE dataset_id=$DF)");
[$c, $rf] = call(RES, 'io_apply', ['id' => $reimp((int)$pdo->query("SELECT collection_id FROM aiimg_io WHERE id=$iF")->fetchColumn()), 'split' => 'folders']);
ok($c === 200 && $rf['state']['members'] === 0 && $rf['state']['split_filled'] === 1 && $rf['state']['split_kept'] === 1 && array_values($spl()) === ['train', 'test', 'none'], 'reimportar: preenche só as que não tinham split; o split já escolhido mantém-se');
// sem dataset: só a colecção
[, $r] = call(RES, 'io_import', ['project_id' => $P1, 'collection_name' => 'Só originais', 'source' => ['kind' => 'path', 'path' => 'x']]);
$finish($r['job_uuid'], $src);
[$c, $r3] = call(RES, 'io_apply', ['id' => $r['id']]);
ok($c === 200 && $r3['done'] && $r3['state']['added'] === 3, 'sem dataset: só a colecção (sem classes nem anotações)');

// ── exportar ──
$ex = fn(int $u, array $kw) => call($u, 'io_export', $kw + ['version_id' => $V, 'format' => 'coco']);
ok($ex(RES, [])[0] === 409, 'versão de trabalho não se exporta (só publicadas)');
[$c, $pub] = call(MGR, 'ds_publish', ['version_id' => $V]);
ok($c === 200, 'versão publicada (manifesto no MinIO simulado) ' . ($c === 200 ? '' : json_encode($pub)));
$aid = $anns[array_key_first(array_filter($anns, fn($a) => $a['type'] === 'bbox' && $a['class']['id'] === 1))]['id'];
call(RES, 'an_review', ['dataset_id' => $D, 'items' => [['id' => $aid, 'revision' => 1, 'decision' => 'reject']]]);
ok($ex(ANN, [])[0] === 403 && $ex(OUT, [])[0] === 404 && $ex(RES, ['format' => 'tfrecord'])[0] === 422 && $ex(RES, ['statuses' => ['x']])[0] === 422, 'exportar: run (anotador 403, de fora 404), formato e estados validados');
[$c, $r] = $ex(RES, ['format' => 'coco', 'archive' => 'zip']);
$UE = $r['job_uuid'];
$j = end($jobs);
$vrow = $pdo->query("SELECT * FROM aiimg_ds_versions WHERE id=$V")->fetch();
$spec = json_decode($S3["ai-derived/exports/$UE/request/spec.json"], true);
ok($c === 200 && $r['annotations'] === 2 && $j['type'] === 'pkio.ds_export' && $j['inputs'][0]['ref'] === 'ai-datasets/' . $vrow['manifest_key'] && $j['inputs'][1]['ref'] === "ai-derived/exports/$UE/request/"
   && $j['outputs'][0]['ref'] === "ai-derived/exports/$UE/out/", 'tarefa pkio.ds_export: manifesto + pedido; a rejeitada fica de fora por omissão (2 de 3)');
ok($spec['classes'] === array_map(fn($k) => ['id' => $k['id'], 'name' => $k['name']], $o2) && $spec['version'] === 1 && $spec['statuses'] === ['pending', 'validated'], 'pedido: ontologia do dataset, versão e estados');
ok($ex(RES, ['statuses' => ['pending', 'validated', 'rejected']])[1]['annotations'] === 3, 'exportar também as rejeitadas, se pedido');
// o plugin real lê o pedido escrito pelo PK
$imgs = "$T/imgs";
@mkdir($imgs);
foreach (glob("$src/img/*.png") as $f) copy($f, "$imgs/" . hash_file('sha256', $f));
file_put_contents("$T/manifest.jsonl", $S3['ai-datasets/' . $vrow['manifest_key']]);
@mkdir("$T/req");
file_put_contents("$T/req/spec.json", $S3["ai-derived/exports/$UE/request/spec.json"]);
file_put_contents("$T/req/annotations.jsonl", $S3["ai-derived/exports/$UE/request/annotations.jsonl"]);
[$rc, $o] = $py('export', "$T/manifest.jsonl", $imgs, "$T/req", "$T/exp", 'coco');
$er = json_decode($o, true);
$inst = $er ? json_decode($py('zipcat', "$T/exp/" . $er['file'], '/annotations/instances_train.json')[1], true) : null;
ok($rc === 0 && $er['images'] === 3 && $er['annotations'] === 2 && is_array($inst) && array_column($inst['categories'], 'name') === ['fundo', 'míldio', 'oídio', 'praga'],
   'plugin real exporta o pedido do PK: COCO com as classes do dataset ' . ($rc ? $o : ''));
$S3["ai-derived/exports/$UE/out/" . $er['file']] = 'zip';
$pdo->prepare("UPDATE aiimg_jobs SET status='completed', result_json=? WHERE uuid=?")->execute([$o, $UE]);
[$c, $l] = call(RES, 'io_list', [], ['dataset_id' => $D]);
$e1 = current(array_filter($l['items'], fn($x) => $x['job_uuid'] === $UE));
ok($c === 200 && $e1['kind'] === 'export' && $e1['output'] === "ai-derived/exports/$UE/out/" . $er['file'] && $e1['result']['annotations'] === 2, 'lista: exportação com o ficheiro de saída no MinIO');
$dl = function (int $u, int $id) use ($pdo) { try { return ai_io_download_target($pdo, $id, $u, false); } catch (AiPjError $e) { return $e->getCode(); } };
$pend = (int)$pdo->query("SELECT id FROM aiimg_io WHERE kind='export' AND job_uuid<>'$UE' ORDER BY id LIMIT 1")->fetchColumn();
$imp1 = (int)$pdo->query("SELECT id FROM aiimg_io WHERE kind='import' ORDER BY id LIMIT 1")->fetchColumn();
ok($dl(RES, $e1['id']) === ['ai-derived', "exports/$UE/out/" . $er['file'], $er['file']] && $dl(ANN, $e1['id'])[0] === 'ai-derived' && $dl(OUT, $e1['id']) === 404
   && $dl(RES, $pend) === 409 && $dl(RES, $imp1) === 404, 'transferir a exportação: quem vê o dataset; de fora 404; por terminar 409; importação não');
// dataset partilhado: exporta-se a partir do projecto de destino; não se importa para ele
$asset = (int)$pdo->query("SELECT asset_id FROM aiimg_datasets WHERE id=$D")->fetchColumn();
ok(call(MGR, 'asset_share', ['asset_id' => $asset, 'project_id' => $P2])[0] === 200, 'dataset partilhado com outro projecto');
ok($ex(OUT, [])[0] === 200, 'proprietário do projecto de destino exporta a versão partilhada (run no seu projecto)');
[$c, $r] = $ex(VIEW, []);
ok($c === 200 && (int)$pdo->query("SELECT project_id FROM aiimg_io WHERE id={$r['id']}")->fetchColumn() === $P2, 'consulta na origem mas investigador no destino: exporta pelo projecto de destino');
ok(call(VIEW, 'io_import', ['project_id' => $P2, 'dataset_id' => $D, 'collection_name' => 'Z', 'source' => ['kind' => 'path', 'path' => 'x']])[0] === 422, 'não se importa para um dataset partilhado');
[$c, $l] = call(OUT, 'io_list', [], ['dataset_id' => $D]);
ok($c === 200 && !array_filter($l['items'], fn($x) => $x['kind'] === 'import'), 'no projecto de destino só se vêem as exportações');
// auditoria
ok($n("SELECT COUNT(*) FROM aiimg_audit WHERE action='io.import'") >= 8 && $n("SELECT COUNT(*) FROM aiimg_audit WHERE action='io.apply'") === 6 && $n("SELECT COUNT(*) FROM aiimg_audit WHERE action='io.export'") === 4
   && $n("SELECT COUNT(*) FROM aiimg_audit WHERE action='dataset.update' AND detail LIKE '%praga%'") === 1 && $n("SELECT COUNT(*) FROM aiimg_audit WHERE action='denied' AND target IN ('io_import','io_apply','io_export')") >= 4,
   'auditoria: importações, aplicações, exportações, classe acrescentada e recusas');

ok(ai_io_s3_rel('voos/lote1', 'voos/lote1/images/a.jpg') === 'images/a.jpg' && ai_io_s3_rel('voos/lote1/', 'voos/lote1/images/a.jpg') === 'images/a.jpg'
   && ai_io_s3_rel('voos/a.jpg', 'voos/a.jpg') === 'a.jpg' && ai_io_s3_rel('', 'x/y.txt') === 'x/y.txt', 'S3: chaves relativas ao prefixo com ou sem / no fim (nunca começam por /)');

// ── enviar um arquivo do computador (partes pelo PK) e importá-lo ──
$zip = random_bytes(13 << 20);   // 13 MB com um PHP que aceita 6 MB por pedido → partes de 6 + 6 + 1 MB
ok(call(VIEW, 'io_upload_start', ['project_id' => $P1, 'name' => 'lote.zip', 'size' => strlen($zip)])[0] === 403
   && call(OUT, 'io_upload_start', ['project_id' => $P1, 'name' => 'lote.zip', 'size' => strlen($zip)])[0] === 404, 'enviar: o leitor não pode; quem não é do projecto nem o vê');
ok(call(RES, 'io_upload_start', ['project_id' => $P1, 'name' => 'lote.exe', 'size' => 10])[0] === 422 && call(RES, 'io_upload_start', ['project_id' => $P1, 'name' => 'x.zip', 'size' => 60 << 30])[0] === 413
   && call(RES, 'io_upload_start', ['project_id' => $P1, 'name' => 'x.zip', 'size' => '10'])[0] === 422, 'enviar: só arquivos, até 50 GB, tamanho inteiro');
[$c, $u] = call(RES, 'io_upload_start', ['project_id' => $P1, 'name' => '../../lote 3.zip', 'size' => strlen($zip)]);
ok($c === 200 && $u['parts'] === 3 && $u['part_size'] === 6 << 20 && preg_match('~^ai-derived/uploads/[0-9a-f-]{36}/lote 3\.zip$~', $u['ref']), 'enviar: 3 partes de 6 MB (limite do PHP), nome sem caminho, em ai-derived/uploads ' . json_encode($c === 200 ? array_diff_key($u, ['ticket' => 1]) : $u));
$part = fn(int $n) => substr($zip, ($n - 1) * $u['part_size'], $u['part_size']);
$sendP = fn(int $who, int $n, ?string $body = null, ?string $sha = null) => call($who, 'io_upload_part', ['_raw' => $body ?? $part($n)], ['ticket' => $u['ticket'], 'n' => $n, 'sha' => $sha ?? base64_encode(hash('sha256', $body ?? $part($n), true))]);
ok($sendP(RES, 1, null, base64_encode(hash('sha256', 'x', true)))[0] === 422 && $sendP(RES, 1, substr($part(1), 1))[0] === 422 && $sendP(RES, 4)[0] === 422,
   'parte: SHA-256 diferente, tamanho errado ou fora do intervalo → 422');
ok($sendP(MGR, 1)[0] === 400 && call(RES, 'io_upload_part', ['_raw' => $part(1)], ['ticket' => $u['ticket'] . '0', 'n' => 1, 'sha' => base64_encode(hash('sha256', $part(1), true))])[0] === 400,
   'parte: o envio é de quem o começou; ticket alterado → 400');
$ps = [];
foreach ([3, 1, 2] as $n) { [$c, $r] = $sendP(RES, $n); if ($c === 200) $ps[] = $r; }
ok(count($ps) === 3, 'as 3 partes enviadas (em qualquer ordem)');
ok(call(RES, 'io_upload_done', ['ticket' => $u['ticket'], 'parts' => array_slice($ps, 0, 2)])[0] === 422, 'concluir sem todas as partes → 422');
[$c, $d] = call(RES, 'io_upload_done', ['ticket' => $u['ticket'], 'parts' => $ps]);
ok($c === 200 && $d['ref'] === $u['ref'] && $d['size'] === strlen($zip) && ($S3[$u['ref']] ?? '') === $zip, 'concluído: o MinIO tem o arquivo inteiro, igual byte a byte');
$nj = count($jobs);
[$c, $r] = call(RES, 'io_import', ['project_id' => $P1, 'collection_name' => 'Do computador', 'format' => 'auto', 'source' => ['kind' => 'archive', 'ref' => $u['ref']]]);
ok($c === 200 && count($jobs) === $nj + 1 && end($jobs)['inputs'][0]['ref'] === $u['ref'] && end($jobs)['params']['source'] === 'archive', 'importar o arquivo enviado (entrada da tarefa = o objecto no MinIO)');
$deps['upload']['part_max'] = 2 << 20;
ok(call(RES, 'io_upload_start', ['project_id' => $P1, 'name' => 'y.zip', 'size' => 100])[0] === 409, 'PHP com post_max_size < 5 MB → 409 a dizer o que mudar');
$deps['upload']['part_max'] = 6 << 20;

exec('rm -rf ' . escapeshellarg($T));
echo $fails ? "$fails falha(s)\n" : "Tudo ok\n";
exit($fails ? 1 : 0);

<?php
// Anotações do AI Image: formato interno (api/aiimage_annotation_format.php) e API (api/aiimage_annotations.php) sobre
// SQLite em memória com um MinIO simulado — revisões imutáveis, propostas/correcções/validação, autoria decidida no servidor,
// máscaras e RLE grandes gravados no MinIO, referenciais e permissões do projecto. A compatibilidade PHP ↔ Python está
// em test_annotation_compat.py. Uso: php tests/aiimage/test_annotations.php   (código 0 = tudo ok)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/aiimage_datasets.php';
require __DIR__ . '/../../api/aiimage_annotations.php';

$fails = 0;
function ok($c, $msg) { global $fails; echo ($c ? 'OK   ' : 'FAIL ') . $msg . "\n"; if (!$c) $fails++; }

// ── validador: casos partilhados ──
$FX = __DIR__ . '/fixtures/annotations';
$bad = [];
foreach (json_decode(file_get_contents("$FX/cases.json"), true)['cases'] as $c) {
    $o = $c['options'];
    $r = ai_an_validate_doc($c['document'], ['classes' => $o['classes'] ?? null, 'mode' => $o['mode'] ?? 'stored', 'known_ids' => $o['known_ids'] ?? [], 'require_meta' => $o['require_meta'] ?? true]);
    $pairs = fn($l) => (function ($x) { sort($x); return $x; })(array_map(fn($e) => [$e['path'], $e['code']], $l));
    if ($r['ok'] !== $c['expect']['ok'] || $pairs($r['errors']) !== $c['expect']['errors'] || $pairs($r['warnings']) !== $c['expect']['warnings']) $bad[] = $c['name'];
}
ok(!$bad, 'validador PHP: os ' . count(json_decode(file_get_contents("$FX/cases.json"), true)['cases']) . ' casos partilhados ' . ($bad ? '— diferem: ' . implode(', ', array_slice($bad, 0, 4)) : ''));
$g = ai_an_validate_doc(json_decode(file_get_contents("$FX/golden-1.0.json"), true), ['classes' => [0 => 'fundo', 1 => 'míldio', 2 => 'oídio', 3 => 'folha']]);
ok($g['ok'] && ai_an_doc_json($g['doc']) === rtrim(file_get_contents("$FX/golden-1.0.canonical.json"), "\n"), 'documento de referência: bytes canónicos congelados');
ok(array_map('ai_an_category', $g['doc']['annotations']) === ['human', 'proposal', 'validated', 'corrected', 'proposal', 'human', 'proposal', 'human', 'human', 'human', 'rejected'], 'categorias derivadas');
$empty = ['format' => AI_AN_FORMAT, 'schema_version' => '1.0', 'image' => ['sha256' => str_repeat('a', 64), 'width' => 4, 'height' => 2], 'annotations' => [
    ['id' => 's', 'revision' => 1, 'image' => str_repeat('a', 64), 'type' => 'semantic', 'origin' => 'import', 'status' => 'pending', 'created_at' => '2026-12-17T10:00:00Z',
     'mask' => ['encoding' => 'png', 'size' => [2, 4], 'ref' => 'ai-derived/x.png', 'sha256' => str_repeat('b', 64)], 'labels' => ['0' => null, '1' => 1], 'attributes' => [], 'ext' => []]]];
$j = ai_an_doc_json(ai_an_validate_doc($empty)['doc']);
ok(str_contains($j, '"labels":{"0":null,"1":1}') && str_contains($j, '"attributes":{}') && str_contains($j, '"ext":{}'), 'labels/attributes/ext continuam objectos JSON (o PHP lê-os como listas)');

// ── base de dados, projectos, dataset ──
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
ai_pj_schema($pdo);
ai_ds_schema($pdo);
ai_an_schema($pdo);
ai_an_schema($pdo);   // idempotente
$pdo->exec("CREATE TABLE aiimg_store_objects (bucket TEXT, okey TEXT, key_hash TEXT, sha256 TEXT, size INT, name TEXT)");
$names = [1 => 'alice', 2 => 'bruno', 3 => 'carla', 4 => 'dani', 5 => 'eva', 6 => 'filipe', 7 => 'gil'];
const ADMIN = 1, OWNER = 2, MGR = 3, RES = 4, ANN = 5, VIEW = 6, OUT = 7;
$S3 = [];
$puts = [];
$store = [
    'put' => function ($b, $k, $body, $sha, $ctype = '') use (&$S3, &$puts) {
        if (hash('sha256', $body) !== $sha) return 'checksum';
        if (isset($S3["$b/$k"])) return hash('sha256', $S3["$b/$k"]) === $sha ? null : 'exists';
        $S3["$b/$k"] = $body; $puts[] = ["$b/$k", $ctype];
        return null;
    },
    'head' => function ($b, $k) use (&$S3) { return isset($S3["$b/$k"]) ? ['sha256' => hash('sha256', $S3["$b/$k"]), 'size' => strlen($S3["$b/$k"])] : ['sha256' => null, 'size' => -1]; },
];
function call(int $uid, string $action, array $in = [], array $get = [], ?array $st = null): array {
    global $pdo, $names, $store;
    try {
        if (in_array($action, AI_PJ_ACTIONS, true)) $r = ai_pj_api($pdo, $action, in_array($action, AI_PJ_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get);
        elseif (in_array($action, AI_DS_ACTIONS, true)) $r = ai_ds_api($pdo, $action, in_array($action, AI_DS_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get, $st ?? $store);
        else $r = ai_an_api($pdo, $action, in_array($action, AI_AN_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get, $st ?? $store);
        return [200, $r];
    } catch (AiAnInvalid $e) { return [$e->getCode(), $e->errors]; }
    catch (AiPjError $e) { return [$e->getCode(), $e->getMessage()]; }
}
$n = fn($sql) => (int)$pdo->query($sql)->fetchColumn();

[, $r] = call(OWNER, 'project_save', ['name' => 'Vinhas']);
$P1 = $r['id'];
[, $r] = call(OUT, 'project_save', ['name' => 'Outro']);
$P2 = $r['id'];
foreach ([[MGR, 'manager'], [RES, 'researcher'], [ANN, 'annotator'], [VIEW, 'viewer']] as [$u, $role]) call(OWNER, 'project_member', ['id' => $P1, 'user_id' => $u, 'role' => $role]);
call(OUT, 'project_member', ['id' => $P2, 'user_id' => MGR, 'role' => 'manager']);
ok(in_array('review', ai_pj_caps('researcher', AI_PJ_DEFAULT_PERMS, false), true) && !in_array('review', ai_pj_caps('annotator', AI_PJ_DEFAULT_PERMS, false), true)
   && in_array('review', AI_PJ_TUNABLE, true) && !in_array('review', AI_PJ_ARCHIVED_CAPS, true), 'rever anotações: gestor e investigador por omissão; ajustável; não num projecto arquivado');
$sha = fn($i) => hash('sha256', "img$i");
$raw = $pdo->prepare("INSERT INTO aiimg_store_objects VALUES ('ai-raw', ?, ?, ?, ?, ?)");
foreach (range(1, 4) as $i) { $k = ai_st_cas_key($sha($i)); $raw->execute([$k, hash('sha256', $k), $sha($i), 1000 + $i, "voo/IMG_$i.jpg"]); }
[, $r] = call(RES, 'collection_save', ['project_id' => $P1, 'name' => 'Voo']);
$C = $r['id'];
call(RES, 'collection_import', ['id' => $C, 'mode' => 'store', 'prefix' => 'voo/']);
$ont = ['classes' => [['id' => 0, 'name' => 'fundo'], ['id' => 1, 'name' => 'míldio'], ['id' => 2, 'name' => 'oídio'], ['id' => 3, 'name' => 'folha']]];
[, $r] = call(RES, 'dataset_save', ['project_id' => $P1, 'name' => 'Míldio', 'ontology' => $ont]);
$D = $r['id'];
$V = (int)$pdo->query("SELECT id FROM aiimg_ds_versions WHERE dataset_id=$D")->fetchColumn();
$pdo->exec("DELETE FROM aiimg_items WHERE name='voo/IMG_4.jpg'");   // IMG_4 fica fora do dataset
call(RES, 'ds_members_add', ['version_id' => $V, 'filter' => ['collection_id' => $C]]);

$T = '2026-12-17T10:00:00Z';
$W = 200; $H = 150;
$doc = fn(string $img, array $anns, array $extra = []) => ['format' => AI_AN_FORMAT, 'schema_version' => '1.0', 'image' => ['sha256' => $img, 'width' => $W, 'height' => $H], 'annotations' => $anns] + $extra;
$box = fn(string $id, string $img, array $kw = []) => $kw + ['id' => $id, 'image' => $img, 'type' => 'bbox', 'class' => ['id' => 1], 'origin' => 'human', 'bbox' => ['x' => 10, 'y' => 10, 'w' => 30, 'h' => 20]];
$I1 = $sha(1); $I2 = $sha(2); $I3 = $sha(3);

// ── criar: autoria e estado decididos no servidor ──
[$c, $r] = call(ANN, 'an_put', ['dataset_id' => $D, 'document' => $doc($I1, [$box('b1', $I1, ['author' => ['id' => 2, 'name' => 'outro']])])]);
ok($c === 200 && $r['annotations'][0] === ['id' => 'b1', 'revision' => 1, 'category' => 'human', 'status' => 'created'], 'anotador cria uma bbox humana (revisão 1)');
$a = json_decode($pdo->query("SELECT data_json FROM aiimg_annotations WHERE uid='b1'")->fetchColumn(), true);
ok($a['author'] === ['id' => ANN, 'name' => 'eva'] && $a['status'] === 'pending' && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $a['created_at']) && $a['class'] === ['id' => 1, 'name' => 'míldio'] || $a['class'] === ['id' => 1],
   'autor = quem envia (não o que o documento diz), por rever, data UTC');
ok(call(VIEW, 'an_put', ['dataset_id' => $D, 'document' => $doc($I1, [$box('b9', $I1)])])[0] === 403 && call(OUT, 'an_put', ['dataset_id' => $D, 'document' => $doc($I1, [$box('b9', $I1)])])[0] === 404,
   'consulta não anota (403); quem não é do projecto não vê o dataset (404)');
[$c, $e] = call(ANN, 'an_put', ['dataset_id' => $D, 'document' => $doc($sha(4), [$box('b4', $sha(4))])]);
ok($c === 422 && $e[0]['code'] === 'dataset', 'imagem fora do dataset recusada');
[$c, $e] = call(ANN, 'an_put', ['dataset_id' => $D, 'document' => ['image' => ['width' => 300] + $doc($I1, [])['image']] + $doc($I1, [$box('b5', $I1)])]);
ok($c === 422 && $e[0]['code'] === 'dimension', 'dimensões diferentes das da primeira anotação recusadas (referencial da imagem original)');
[$c, $e] = call(ANN, 'an_put', ['dataset_id' => $D, 'document' => $doc($I1, [$box('b6', $I1, ['class' => ['id' => 9]])])]);
ok($c === 422 && $e[0]['path'] === 'documents[0].annotations[0].class.id' && $e[0]['code'] === 'ontology', 'classe fora da ontologia do dataset (erro com caminho e código)');
[$c, $e] = call(ANN, 'an_put', ['dataset_id' => $D, 'document' => $doc($I1, [$box('b7', $I1, ['bbox' => ['x' => 190, 'y' => 10, 'w' => 30, 'h' => 20]])])]);
ok($c === 422 && $e[0]['code'] === 'bounds' && !$n("SELECT COUNT(*) FROM aiimg_annotations WHERE uid='b7'"), 'fora da imagem recusado; nada gravado');
ok(call(ANN, 'an_put', ['dataset_id' => $D, 'document' => $doc($I1, [$box('b1', $I1, ['revision' => 1])])])[0] === 409, 'revisão errada (já existe a 1) → 409');
ok(call(ANN, 'an_put', ['dataset_id' => $D, 'document' => $doc($I2, [$box('b1', $I2)])])[0] === 409, 'o mesmo id noutra imagem → 409');

// ── propostas automáticas, máscara PNG e RLE grande no MinIO ──
function png(int $w, int $h): string {
    $chunk = fn($t, $d) => pack('N', strlen($d)) . $t . $d . pack('N', crc32($t . $d));
    $rows = str_repeat("\0" . str_repeat("\1", $w), $h);
    return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 0, 0, 0, 0)) . $chunk('IDAT', gzcompress($rows)) . $chunk('IEND', '');
}
$yolo = ['name' => 'yolov8', 'version' => '3', 'run_id' => 'r-1'];
$prop = fn(string $id, array $kw) => $kw + ['id' => $id, 'image' => $I1, 'origin' => 'model', 'model' => $yolo, 'confidence' => 0.8];
$big = array_merge([0], array_fill(0, AI_AN_RLE_INLINE, 1));
$big[] = $W * $H - AI_AN_RLE_INLINE;
[$c, $r] = call(RES, 'an_put', ['dataset_id' => $D, 'document' => $doc($I1, [
    $prop('p1', ['type' => 'bbox', 'class' => ['id' => 2], 'bbox' => ['x' => 50, 'y' => 50, 'w' => 40, 'h' => 30]]),
    $prop('m1', ['type' => 'mask', 'class' => ['id' => 1], 'mask' => ['encoding' => 'png', 'size' => [$H, $W], 'data' => base64_encode(png($W, $H))]]),
    $prop('m2', ['type' => 'mask', 'class' => ['id' => 1], 'mask' => ['encoding' => 'rle', 'size' => [$H, $W], 'counts' => $big]]),
    ['id' => 's1', 'image' => $I1, 'type' => 'semantic', 'origin' => 'model', 'model' => $yolo, 'labels' => ['0' => null, '1' => 1, '2' => 2],
     'mask' => ['encoding' => 'png', 'size' => [$H, $W], 'data' => base64_encode(png($W, $H))]],
])]);
ok($c === 200 && array_column($r['annotations'], 'category') === ['proposal', 'proposal', 'proposal', 'proposal'], 'propostas automáticas (bbox, máscara PNG, máscara RLE grande, semântica)');
$m1 = json_decode($pdo->query("SELECT data_json FROM aiimg_annotations WHERE uid='m1'")->fetchColumn(), true)['mask'];
$m2 = json_decode($pdo->query("SELECT data_json FROM aiimg_annotations WHERE uid='m2'")->fetchColumn(), true)['mask'];
$psha = hash('sha256', png($W, $H));
ok($m1 === ['encoding' => 'png', 'size' => [$H, $W], 'ref' => "ai-datasets/annotations/masks/sha256/" . substr($psha, 0, 2) . '/' . substr($psha, 2, 2) . "/$psha.png", 'sha256' => $psha, 'bytes' => strlen(png($W, $H))]
   && isset($S3[$m1['ref']]), 'PNG gravado no MinIO (endereçado pelo conteúdo); no MySQL só a referência');
ok(isset($S3[$m2['ref']]) && str_ends_with($m2['ref'], '.rle.json') && !isset($m2['counts']) && json_decode($S3[$m2['ref']], true)['counts'] === $big, 'RLE grande gravado no MinIO como JSON; no MySQL só a referência');
ok(count(array_filter(array_keys($S3), fn($k) => str_ends_with($k, '.png'))) === 1, 'a máscara PNG da semântica é igual à outra: um só objecto (mesmo SHA-256)');
ok(!str_contains($pdo->query("SELECT GROUP_CONCAT(data_json) FROM aiimg_annotations")->fetchColumn(), '"data"'), 'nenhum PNG em base64 fica na base de dados');
[$c, $e] = call(RES, 'an_put', ['dataset_id' => $D, 'document' => $doc($I1, [$prop('m3', ['type' => 'mask', 'class' => ['id' => 1], 'mask' => ['encoding' => 'png', 'size' => [$H, $W], 'data' => base64_encode(png(10, 10))]])])]);
ok($c === 422 && $e[0]['code'] === 'size', 'PNG com outro tamanho que a imagem recusado');
$ref = 'ai-derived/seg/run-1/x.png';
$mk = fn($s) => ['type' => 'mask', 'class' => ['id' => 1], 'mask' => ['encoding' => 'png', 'size' => [$H, $W], 'ref' => $ref, 'sha256' => $s]];
[$c, $e] = call(RES, 'an_put', ['dataset_id' => $D, 'document' => $doc($I1, [$prop('m4', $mk(hash('sha256', 'x')))])]);
ok($c === 422 && $e[0]['code'] === 'missing', 'referência a um objecto que não está no MinIO recusada');
$S3[$ref] = 'conteudo';
ok(call(RES, 'an_put', ['dataset_id' => $D, 'document' => $doc($I1, [$prop('m4', $mk(hash('sha256', 'outro')))])])[1][0]['code'] === 'sha256', 'referência com outro SHA-256 recusada');
[$c, $r] = call(RES, 'an_put', ['dataset_id' => $D, 'document' => $doc($I1, [$prop('m4', $mk(hash('sha256', 'conteudo')))])]);
ok($c === 200 && json_decode($pdo->query("SELECT data_json FROM aiimg_annotations WHERE uid='m4'")->fetchColumn(), true)['mask']['bytes'] === 8, 'referência confirmada no MinIO (agente enviou a máscara directamente)');
ok(call(RES, 'an_put', ['dataset_id' => $D, 'document' => $doc($I1, [$prop('m5', ['type' => 'mask', 'class' => ['id' => 1], 'mask' => ['encoding' => 'png', 'size' => [$H, $W], 'data' => base64_encode(png($W, $H))]])])], [], [])[0] === 409,
   'sem MinIO configurado: máscaras volumosas recusadas (409)');

// ── correcção humana de uma proposta ──
$pa = json_decode($pdo->query("SELECT data_json FROM aiimg_annotations WHERE uid='p1'")->fetchColumn(), true);
$fix = ['revision' => 2, 'origin' => 'human', 'bbox' => ['x' => 52, 'y' => 48, 'w' => 41, 'h' => 33]] + array_diff_key($pa, array_flip(['model', 'confidence', 'author', 'revision', 'created_at', 'origin', 'bbox']));
[$c, $r] = call(ANN, 'an_put', ['dataset_id' => $D, 'document' => $doc($I1, [$fix])]);
$p2 = json_decode($pdo->query("SELECT data_json FROM aiimg_annotations WHERE uid='p1' AND is_current=1")->fetchColumn(), true);
ok($c === 200 && $r['annotations'][0]['category'] === 'corrected' && $p2['derived_from'] === ['revision' => 1, 'origin' => 'model', 'model' => $yolo, 'confidence' => 0.8]
   && $p2['author']['id'] === ANN && !isset($p2['model']), 'correcção humana → corrigida, com derived_from (revisão, modelo e confiança da proposta) calculado no servidor');
ok(call(ANN, 'an_put', ['dataset_id' => $D, 'document' => $doc($I1, [$fix])])[0] === 409, 'reenviar a mesma revisão 2 (já existe) → 409');
unset($fix['revision']);
[$c, $r] = call(ANN, 'an_put', ['dataset_id' => $D, 'document' => $doc($I1, [$fix])]);
ok($c === 200 && $r['annotations'][0]['status'] === 'unchanged' && $n("SELECT COUNT(*) FROM aiimg_annotations WHERE uid='p1'") === 2, 'reenvio igual sem revision: não cria revisão');
$fix['bbox']['w'] = 42;
call(ANN, 'an_put', ['dataset_id' => $D, 'document' => $doc($I1, [$fix])]);
$p3 = json_decode($pdo->query("SELECT data_json FROM aiimg_annotations WHERE uid='p1' AND is_current=1")->fetchColumn(), true);
ok($p3['revision'] === 3 && $p3['derived_from']['revision'] === 1, 'uma segunda correcção mantém a origem (proposta da revisão 1)');

// ── validação / rejeição (capacidade review) ──
ok(call(ANN, 'an_put', ['dataset_id' => $D, 'document' => $doc($I1, [$box('b2', $I1, ['status' => 'validated'])])])[0] === 403, 'anotador não valida (sem review)');
ok(call(ANN, 'an_review', ['dataset_id' => $D, 'items' => [['id' => 'p1', 'revision' => 3, 'decision' => 'validate']]])[0] === 403, 'anotador não usa an_review');
ok(call(RES, 'an_review', ['dataset_id' => $D, 'items' => [['id' => 'p1', 'revision' => 2, 'decision' => 'validate']]])[0] === 409, 'rever uma revisão antiga → 409');
[$c, $r] = call(RES, 'an_review', ['dataset_id' => $D, 'items' => [['id' => 'p1', 'revision' => 3, 'decision' => 'validate', 'note' => 'confere'], ['id' => 'm1', 'revision' => 1, 'decision' => 'reject']]]);
$p4 = json_decode($pdo->query("SELECT data_json FROM aiimg_annotations WHERE uid='p1' AND is_current=1")->fetchColumn(), true);
ok($c === 200 && array_column($r['annotations'], 'category') === ['validated', 'rejected'] && $p4['revision'] === 4 && $p4['review']['by'] === ['id' => RES, 'name' => 'dani']
   && $p4['review']['note'] === 'confere' && $p4['bbox'] === $p3['bbox'] && $p4['derived_from'] === $p3['derived_from'], 'investigador valida (revisão 4, review by/at/note) e rejeita uma proposta');
ok($n("SELECT COUNT(*) FROM aiimg_annotations WHERE uid='m1'") === 2 && $n("SELECT COUNT(*) FROM aiimg_annotations WHERE uid='m1' AND is_current=1 AND status='rejected'") === 1, 'rejeitar não apaga: é uma revisão com status rejected');
[$c, $r] = call(RES, 'an_review', ['dataset_id' => $D, 'items' => [['id' => 'm1', 'revision' => 2, 'decision' => 'reopen']]]);
ok($c === 200 && $r['annotations'][0]['category'] === 'proposal' && !isset(json_decode($pdo->query("SELECT data_json FROM aiimg_annotations WHERE uid='m1' AND is_current=1")->fetchColumn(), true)['review']), 'reabrir → volta a proposta por rever');
[$c, $r] = call(MGR, 'an_put', ['dataset_id' => $D, 'document' => $doc($I2, [$box('b2', $I2, ['status' => 'validated', 'review' => ['note' => 'ok']])])]);
ok($c === 200 && $r['annotations'][0]['category'] === 'validated' && json_decode($pdo->query("SELECT data_json FROM aiimg_annotations WHERE uid='b2'")->fetchColumn(), true)['review']['by']['id'] === MGR, 'gestor cria já validada (review escrito pelo servidor)');

// ── relações, contagens, atributos, versão 1.1 ──
[$c, $r] = call(ANN, 'an_put', ['dataset_id' => $D, 'document' => $doc($I1, [
    ['id' => 'r1', 'image' => $I1, 'type' => 'relation', 'origin' => 'human', 'relation' => ['subject' => 'p1', 'object' => 'b1', 'predicate' => 'part_of']],
    ['id' => 'c1', 'image' => $I1, 'type' => 'count', 'origin' => 'human', 'class' => ['id' => 3], 'count' => 12],
    ['id' => 'at1', 'image' => $I1, 'type' => 'attributes', 'origin' => 'human', 'attributes' => ['tempo' => 'sol', 'altitude_m' => 30]]])]);
ok($c === 200 && count($r['annotations']) === 3, 'relação com anotações já gravadas, contagem e atributos');
ok(call(ANN, 'an_put', ['dataset_id' => $D, 'document' => $doc($I1, [['id' => 'r2', 'image' => $I1, 'type' => 'relation', 'origin' => 'human', 'relation' => ['subject' => 'p1', 'object' => 'zz', 'predicate' => 'near']]])])[1][0]['code'] === 'reference',
   'relação com uma anotação inexistente recusada');
[$c, $r] = call(ANN, 'an_put', ['dataset_id' => $D, 'document' => ['schema_version' => '1.2'] + $doc($I3, [$box('f1', $I3, ['quality' => 0.7])], ['producer' => 'x'])]);
$f1 = json_decode($pdo->query("SELECT data_json FROM aiimg_annotations WHERE uid='f1'")->fetchColumn(), true);
ok($c === 200 && count($r['warnings']) === 2 && $f1['quality'] === 0.7 && $n("SELECT schema_minor FROM aiimg_annotations WHERE uid='f1'") === 2, 'documento 1.2 aceite com avisos; campos desconhecidos preservados');
[, $d3] = call(VIEW, 'an_doc', [], ['dataset_id' => $D, 'image' => $I3]);
ok($d3['document']['schema_version'] === '1.2', 'exportado como 1.2 (não perde os campos de um produtor mais recente)');
ok(call(ANN, 'an_put', ['dataset_id' => $D, 'document' => ['schema_version' => '2.0'] + $doc($I3, [$box('f2', $I3)])])[1][0]['code'] === 'version_major', 'documento 2.0 recusado');

// ── leitura: lista, documento, histórico ──
[$c, $r] = call(VIEW, 'an_list', [], ['dataset_id' => $D, 'image' => $I1]);
ok($c === 200 && $r['counts']['category'] === ['human' => 4, 'proposal' => 4, 'corrected' => 0, 'rejected' => 0, 'validated' => 1] && !$r['can_annotate'] && !$r['can_review'], 'consulta lista as anotações actuais com contagens por categoria');
ok(count(call(VIEW, 'an_list', [], ['dataset_id' => $D, 'category' => 'proposal'])[1]['annotations']) === 4 && call(VIEW, 'an_list', [], ['dataset_id' => $D, 'category' => 'x'])[0] === 422, 'filtro por categoria');
[$c, $r] = call(VIEW, 'an_doc', [], ['dataset_id' => $D, 'image' => $I1]);
$chk = ai_an_validate_doc($r['document'], ['classes' => ai_an_classes($pdo->query("SELECT * FROM aiimg_datasets WHERE id=$D")->fetch())]);
ok($c === 200 && $chk['ok'] && count($r['document']['annotations']) === 9 && $r['document']['image'] === ['sha256' => $I1, 'width' => $W, 'height' => $H, 'name' => 'voo/IMG_1.jpg'],
   'documento exportado (9 anotações actuais) é válido no schema 1.0 ' . json_encode(array_slice($chk['errors'], 0, 2)));
ok(call(VIEW, 'an_doc', [], ['dataset_id' => $D, 'image' => $I1])[1]['sha256'] === $r['sha256'], 'exportação estável (mesmo SHA-256)');
[$c, $h] = call(VIEW, 'an_history', [], ['dataset_id' => $D, 'id' => 'p1']);
ok($c === 200 && array_column($h['revisions'], 'category') === ['proposal', 'corrected', 'corrected', 'validated'] && array_column($h['revisions'], 'current') === [false, false, false, true]
   && $h['revisions'][0]['annotation']['bbox'] === ['x' => 50, 'y' => 50, 'w' => 40, 'h' => 30], 'histórico: as 4 revisões intactas (a proposta original incluída)');
ok($n("SELECT COUNT(*) FROM aiimg_annotations a WHERE data_sha256 <> '' AND is_current IN (0,1)") === $n("SELECT COUNT(*) FROM aiimg_annotations")
   && $n("SELECT COUNT(*) FROM (SELECT uid FROM aiimg_annotations WHERE is_current=1 GROUP BY dataset_id, uid HAVING COUNT(*) > 1)") === 0, 'uma só revisão actual por anotação');

// ── dataset partilhado: só leitura ──
$asset = (int)$pdo->query("SELECT asset_id FROM aiimg_datasets WHERE id=$D")->fetchColumn();
ok(call(MGR, 'asset_share', ['asset_id' => $asset, 'project_id' => $P2])[0] === 200, 'dataset partilhado com outro projecto');
ok(call(OUT, 'an_list', [], ['dataset_id' => $D])[0] === 200 && call(OUT, 'an_put', ['dataset_id' => $D, 'document' => $doc($I2, [$box('o1', $I2)])])[0] === 403
   && call(OUT, 'an_review', ['dataset_id' => $D, 'items' => [['id' => 'b1', 'revision' => 1, 'decision' => 'validate']]])[0] === 403, 'no projecto de destino lê-se, não se anota nem se revê');

// ── auditoria ──
ok($n("SELECT COUNT(*) FROM aiimg_audit WHERE action='annotation.put'") >= 8 && $n("SELECT COUNT(*) FROM aiimg_audit WHERE action='annotation.review'") === 2
   && $n("SELECT COUNT(*) FROM aiimg_audit WHERE action='denied' AND target IN ('an_put','an_review')") >= 4, 'gravações, revisões e recusas no histórico de auditoria');
ok(json_decode($pdo->query("SELECT detail FROM aiimg_audit WHERE action='annotation.review' ORDER BY id LIMIT 1")->fetchColumn(), true) === ['name' => 'Míldio', 'validate' => 1, 'reject' => 1], 'detalhe da revisão (validadas/rejeitadas)');
[$c, $r] = call(VIEW, 'an_validate', ['dataset_id' => $D, 'input' => 1, 'document' => $doc($I1, [$box('v1', $I1, ['class' => ['id' => 7]])])]);
ok($c === 200 && !$r['ok'] && $r['errors'][0]['code'] === 'ontology' && !$n("SELECT COUNT(*) FROM aiimg_annotations WHERE uid='v1'"), 'an_validate: valida contra a ontologia sem gravar');
ok(call(VIEW, 'an_schema')[1]['schema_version'] === '1.0', 'an_schema descreve o formato');

echo $fails ? "$fails falha(s)\n" : "Tudo ok\n";
exit($fails ? 1 : 0);

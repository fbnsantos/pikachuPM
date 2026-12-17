<?php
// Testes do Annotation Studio (api/aiimage_studio.php) sobre SQLite em memória: php tests/aiimage/test_studio.php
// Regras: coordenadas no referencial da imagem original; concorrência pelo estado da imagem (conflito em vez de sobrescrever) e pela
// revisão de cada anotação; retirar = revisão "rejected" (as próprias sem permissão de rever; as dos outros só com ela, autoria mantida);
// imagens vazias anotadas pela cobertura "verificada sem objectos" (recusada com objectos desenhados); histórico; permissões no servidor.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/aiimage_media.php';
require __DIR__ . '/../../api/aiimage_explorer.php';
require __DIR__ . '/../../api/aiimage_studio.php';

$fails = 0;
function ok($c, $msg) { global $fails; echo ($c ? 'OK   ' : 'FAIL ') . $msg . "\n"; if (!$c) $fails++; }

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
foreach (['ai_pj_schema', 'ai_ds_schema', 'ai_an_schema', 'ai_io_schema', 'ai_on_schema', 'ai_md_schema', 'ai_ex_schema', 'ai_as_schema'] as $fn) $fn($pdo);
$pdo->exec("CREATE TABLE aiimg_store_objects (bucket TEXT, okey TEXT, key_hash TEXT, sha256 TEXT, size INT, name TEXT)");
$names = [1 => 'alice', 2 => 'bruno', 3 => 'carla', 4 => 'dani', 5 => 'eva', 6 => 'filipe', 7 => 'gil'];
const ADMIN = 1, OWNER = 2, MGR = 3, RES = 4, ANN = 5, VIEW = 6, OUT = 7;
$S3 = [];
$store = [
    'put' => function ($b, $k, $body, $sha, $ctype = '') use (&$S3) {
        if (hash('sha256', $body) !== $sha) return 'checksum';
        if (isset($S3["$b/$k"])) return hash('sha256', $S3["$b/$k"]) === $sha ? null : 'exists';
        $S3["$b/$k"] = $body;
        return null;
    },
    // por referência (uma arrow function copiaria o $S3 vazio do momento em que foi criada)
    'head' => function ($b, $k) use (&$S3) { return isset($S3["$b/$k"]) ? ['sha256' => hash('sha256', $S3["$b/$k"]), 'size' => strlen($S3["$b/$k"])] : ['sha256' => null, 'size' => -1]; },
    'get' => function ($b, $k) use (&$S3) { return $S3["$b/$k"] ?? null; },
];
$jobs = $jobStatus = [];
$deps = ['store' => $store, 'job' => function (array $spec) use (&$jobs, &$jobStatus) { $jobs[] = $spec; $jobStatus[$spec['uuid']] = 'queued'; return ['ok' => true, 'uuid' => $spec['uuid']]; },
         'job_status' => function ($u) use (&$jobStatus) { return $jobStatus[$u] ?? null; },
         'lines' => function ($b, $k, callable $fn) use (&$S3) {
             if (!isset($S3["$b/$k"])) return false;
             foreach (explode("\n", $S3["$b/$k"]) as $l) if (trim($l) !== '' && is_array($d = json_decode($l, true))) $fn($d);
             return true;
         }];
function call(int $uid, string $action, array $in = [], array $get = []): array {
    global $pdo, $names, $store, $deps;
    try {
        if (in_array($action, AI_AS_ACTIONS, true)) $r = ai_as_api($pdo, $action, in_array($action, AI_AS_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get, $deps);
        elseif (in_array($action, AI_EX_ACTIONS, true)) $r = ai_ex_api($pdo, $action, in_array($action, AI_EX_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get, $deps);
        elseif (in_array($action, AI_PJ_ACTIONS, true)) $r = ai_pj_api($pdo, $action, in_array($action, AI_PJ_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get);
        elseif (in_array($action, AI_DS_ACTIONS, true)) $r = ai_ds_api($pdo, $action, in_array($action, AI_DS_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get, $store);
        elseif (in_array($action, AI_AN_ACTIONS, true)) $r = ai_an_api($pdo, $action, in_array($action, AI_AN_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get, $store);
        elseif (in_array($action, AI_MD_ACTIONS, true)) $r = ai_md_api($pdo, $action, in_array($action, AI_MD_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $in, $get, $deps);
        else $r = ai_on_api($pdo, $action, in_array($action, AI_ON_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get);
        return [200, $r];
    } catch (AiAnInvalid $e) { return [$e->getCode(), $e->errors]; }
    catch (AiPjError $e) { return [$e->getCode(), $e->getMessage()]; }
}
$n = fn($sql) => (int)$pdo->query($sql)->fetchColumn();
$q = fn(int $uid, array $scope, array $f = [], array $more = []) => call($uid, 'ex_query', [], $scope + ['f' => json_encode((object)$f)] + $more);
$shasOf = fn(array $r) => array_column($r['items'] ?? [], 'sha256');

// ── dados: 12 imagens, dataset com 2 classes, anotações humanas e de modelo, cobertura ──
$P1 = call(OWNER, 'project_save', ['name' => 'Vinhas'])[1]['id'];
$P2 = call(OUT, 'project_save', ['name' => 'Outro'])[1]['id'];
foreach ([[MGR, 'manager'], [RES, 'researcher'], [ANN, 'annotator'], [VIEW, 'viewer']] as [$u, $role]) call(OWNER, 'project_member', ['id' => $P1, 'user_id' => $u, 'role' => $role]);
$sha = fn($i) => hash('sha256', "img$i");
$raw = $pdo->prepare("INSERT INTO aiimg_store_objects VALUES ('ai-raw', ?, ?, ?, ?, ?)");
foreach (range(1, 12) as $i) { $k = ai_st_cas_key($sha($i)); $raw->execute([$k, hash('sha256', $k), $sha($i), 1000 + $i, sprintf('voo/%s_%02d.jpg', $i <= 6 ? 'norte' : 'sul', $i)]); }
$C = call(RES, 'collection_save', ['project_id' => $P1, 'name' => 'Voo', 'modality' => 'rgb'])[1]['id'];
call(RES, 'collection_import', ['id' => $C, 'mode' => 'store', 'prefix' => 'voo/']);
ok($n("SELECT COUNT(*) FROM aiimg_items WHERE collection_id=$C") === 12, 'colecção com 12 imagens');
$item = fn($i) => $n("SELECT id FROM aiimg_items WHERE sha256='" . $sha($i) . "'");

$D = call(RES, 'dataset_save', ['project_id' => $P1, 'name' => 'Folhas', 'ontology' => ['classes' => [['id' => 0, 'name' => 'folha', 'attributes' => [['name' => 'oclusao', 'type' => 'enum', 'values' => ['nenhuma', 'parcial']]]], ['id' => 1, 'name' => 'mancha'], ['id' => 2, 'name' => 'noite']]]])[1]['id'];
$V = $n("SELECT id FROM aiimg_ds_versions WHERE dataset_id=$D");
call(RES, 'ds_members_add', ['version_id' => $V, 'split' => 'train', 'filter' => ['collection_id' => $C, 'item_ids' => array_map($item, range(1, 6))]]);
$pdo->exec("INSERT INTO aiimg_media (src_sha256, variant, recipe, status, width, height, info_json, created_at, updated_at) VALUES ('" . $sha(1) . "', 'meta', '" . ai_md_recipe('meta') . "', 'ready', 200, 150, '{\"format\":\"JPEG\"}', 'x', 'x')");
$img = fn(int $u, int $i) => call($u, 'as_image', [], ['version_id' => $V, 'sha256' => $sha($i)]);
$box = fn(string $id, int $cid, array $b, array $extra = []) => ['id' => $id, 'type' => 'bbox', 'class' => ['id' => $cid], 'bbox' => $b] + $extra;
$save = fn(int $u, int $i, string $base, array $up = [], array $rm = [], $cov = null, bool $force = false) =>
    call($u, 'as_save', ['version_id' => $V, 'sha256' => $sha($i), 'base' => $base, 'width' => 200, 'height' => 150, 'upsert' => $up, 'remove' => $rm, 'force' => $force] + ($cov !== null ? ['coverage' => $cov] : []));

// ── abrir ──
[$c, $r] = $img(ANN, 1);
ok($c === 200 && $r['image']['width'] === 200 && $r['image']['dims_from'] === 'metadata' && $r['annotations'] === [] && $r['coverage'] === null && strlen($r['state']) === 64,
   'abrir: dimensões originais (dos metadados preparados), sem anotações, estado');
ok($r['caps'] === ['annotate'] && $r['dataset']['classes'][0]['attributes'][0]['name'] === 'oclusao' && $r['image']['v']['preview']['status'] === 'missing', 'abrir: capacidades, classes com atributos da ontologia, variantes');
ok($img(OUT, 1)[0] === 404 && $img(VIEW, 12)[0] === 404 && call(VIEW, 'as_image', [], ['collection_id' => $C, 'sha256' => $sha(1)])[0] === 422, 'abrir: fora do projecto 404, imagem fora da versão 404, colecção 422');
ok($img(VIEW, 3)[1]['image']['width'] === null, 'dimensões desconhecidas → null (o browser lê-as do original)');
$s0 = $r['state'];

// ── gravar: caixa com atributos + classificação da imagem ──
[$c, $r] = $save(VIEW, 1, $s0, [$box('a1', 0, ['x' => 10, 'y' => 10, 'w' => 50, 'h' => 40])]);
ok($c === 403, 'leitor não grava (403 no servidor)');
[$c, $r] = $save(ANN, 1, $s0, [$box('a1', 0, ['x' => 10, 'y' => 10, 'w' => 50, 'h' => 40], ['attributes' => ['oclusao' => 'parcial']]), ['id' => 'c1', 'type' => 'classification', 'class' => ['id' => 2]]]);
ok($c === 200 && $r['ok'] && $r['summary']['created'] === 2 && count($r['annotations']) === 2 && $r['state'] !== $s0, 'gravar: caixa com atributos e classificação da imagem (2 revisões novas, estado novo) ' . json_encode($c === 200 ? $r['summary'] : $r));
$a1 = array_values(array_filter($r['annotations'], fn($a) => $a['id'] === 'a1'))[0];
ok($a1['bbox'] == ['x' => 10, 'y' => 10, 'w' => 50, 'h' => 40] && $a1['origin'] === 'human' && $a1['author']['id'] === ANN && $a1['status'] === 'pending' && $a1['attributes']['oclusao'] === 'parcial',
   'a caixa fica em píxeis da imagem original, humana, do autor, por rever');
$s1 = $r['state'];
ok($n("SELECT COUNT(*) FROM aiimg_an_images WHERE sha256='" . $sha(1) . "' AND width=200 AND height=150") === 1, 'dimensões da imagem registadas');
ok(call(ANN, 'as_save', ['version_id' => $V, 'sha256' => $sha(1), 'base' => $s1, 'width' => 400, 'height' => 300, 'upsert' => [$box('a2', 0, ['x' => 1, 'y' => 1, 'w' => 2, 'h' => 2])]])[0] === 422,
   'outro referencial (400×300 numa imagem 200×150) → 422');
[$c, $r] = $save(ANN, 1, $s1, [['id' => 'z', 'type' => 'bbox', 'class' => ['id' => 9], 'bbox' => ['x' => 1, 'y' => 1, 'w' => 2, 'h' => 2]]]);
ok($c === 422, 'classe fora da ontologia → 422');
[$c, $r] = $save(ANN, 1, $s1, [['id' => 'm1', 'type' => 'bbox', 'class' => ['id' => 1], 'origin' => 'model', 'model' => ['name' => 'x'], 'confidence' => 0.9, 'bbox' => ['x' => 100, 'y' => 50, 'w' => 20, 'h' => 20]]]);
ok($c === 200 && array_values(array_filter($r['annotations'], fn($a) => $a['id'] === 'm1'))[0]['origin'] === 'human', 'o que se grava no estúdio é sempre humano (não se fingem propostas de modelo)');
$s1 = $r['state'];

// ── concorrência ──
[, $A] = $img(ANN, 1); [, $B] = $img(RES, 1);   // dois abrem a mesma imagem
[$c, $r] = $save(ANN, 1, $A['state'], [$box('a1', 0, ['x' => 12, 'y' => 10, 'w' => 50, 'h' => 40]) + ['revision' => 2]]);
ok($c === 200 && $r['summary']['revised'] === 1, 'A edita a caixa (revisão 2)');
[$c, $r] = $save(RES, 1, $B['state'], [$box('a1', 0, ['x' => 99, 'y' => 10, 'w' => 50, 'h' => 40]) + ['revision' => 2]]);
ok($c === 200 && $r['ok'] === false && $r['conflict'] && str_contains($r['message'], 'eva') && array_values(array_filter($r['annotations'], fn($a) => $a['id'] === 'a1'))[0]['bbox']['x'] === 12,
   'B com o estado antigo → conflito (não sobrescreve), com o estado actual e quem mudou');
ok(array_values(array_filter($img(VIEW, 1)[1]['annotations'], fn($a) => $a['id'] === 'a1'))[0]['bbox']['x'] === 12, 'a alteração de A ficou');
[$c, $r] = $save(RES, 1, $r['state'], [$box('a1', 0, ['x' => 99, 'y' => 10, 'w' => 50, 'h' => 40]) + ['revision' => 2]]);
ok($c === 409, 'mesmo com o estado novo, a revisão antiga da anotação é recusada pelo an_put (409)');
[$c, $r] = $save(RES, 1, 'velho', [$box('b1', 1, ['x' => 150, 'y' => 100, 'w' => 10, 'h' => 10])], [], null, true);
ok($c === 200 && $r['ok'] && $r['summary']['created'] === 1, '"reaplicar por cima" (force, depois de ver o conflito): acrescenta a caixa de B');
ok($n("SELECT forced FROM aiimg_as_saves ORDER BY id DESC LIMIT 1") === 1, 'gravação forçada fica marcada no histórico');
$st = $r['state'];

// ── retirar ──
[$c, $r] = $save(ANN, 1, $st, [], [['id' => 'b1', 'revision' => 1]]);
ok($c === 403, 'anotador não retira a anotação de outra pessoa (403)');
[$c, $r] = $save(ANN, 1, $st, [], [['id' => 'm1', 'revision' => 1]]);
ok($c === 200 && $r['summary']['removed'] === 1 && !in_array('m1', array_column($r['annotations'], 'id'), true) && $r['rejected'] === 1, 'o autor retira a própria anotação por rever sem a permissão de rever');
ok($n("SELECT COUNT(*) FROM aiimg_annotations WHERE uid='m1'") === 2 && $pdo->query("SELECT status FROM aiimg_annotations WHERE uid='m1' AND is_current=1")->fetchColumn() === 'rejected', 'nada se apaga: revisão nova "rejected"');
$st = $r['state'];
[$c, $r] = $save(MGR, 1, $st, [], [['id' => 'b1', 'revision' => 1]]);
ok($c === 200 && $r['summary']['removed'] === 1, 'quem revê retira a de outra pessoa (an_review)');
$b1 = json_decode($pdo->query("SELECT data_json FROM aiimg_annotations WHERE uid='b1' AND is_current=1")->fetchColumn(), true);
ok($b1['status'] === 'rejected' && $b1['author']['id'] === RES && $b1['review']['by']['id'] === MGR, 'a autoria mantém-se; a revisão regista quem retirou');
$st = $r['state'];
ok($save(ANN, 1, $st, [$box('m1', 1, ['x' => 1, 'y' => 1, 'w' => 2, 'h' => 2])])[0] === 409, 'editar uma anotação retirada → 409');

// ── imagem vazia (sem modelos) ──
[, $r] = $img(ANN, 2);
[$c, $r] = $save(ANN, 2, $r['state'], [], [], ['status' => 'empty']);
ok($c === 200 && $r['coverage']['status'] === 'empty' && $r['summary']['coverage'] === 'empty', 'imagem completamente vazia: «verificada sem objectos», sem anotações nem modelos');
ok(($q = call(VIEW, 'ex_query', [], ['version_id' => $V, 'f' => json_encode(['cov' => ['empty']])]))[1]['total'] === 1, 'o Data Explorer vê-a como verificada sem objectos');
[$c, $r] = $save(ANN, 2, $r['state'], [$box('e1', 0, ['x' => 1, 'y' => 1, 'w' => 5, 'h' => 5])], [], ['status' => 'empty']);
ok($c === 422 && $n("SELECT COUNT(*) FROM aiimg_annotations WHERE uid='e1'") === 1, '«sem objectos» com uma caixa → 422 (a caixa grava-se; a cobertura contraditória não)');
[, $r] = $img(ANN, 1);
[$c, $r] = $save(ANN, 1, $r['state'], [], [], ['status' => 'complete']);
ok($c === 200 && $r['coverage']['status'] === 'complete', 'cobertura completa');
$s9 = $r['state'];
[$c, $r] = $save(ANN, 1, $s9, [], [], ['status' => 'complete']);
ok($c === 200 && $r['summary']['coverage'] === null && $r['state'] === $s9, 'cobertura igual: não cria revisão');
ok($save(ANN, 1, $s9)[0] === 422, 'gravação vazia → 422');

// ── quem está a editar e histórico ──
[$c, $r] = call(ANN, 'as_lock', ['version_id' => $V, 'sha256' => $sha(1)]);
ok($c === 200 && $r['editors'] === [], 'sinal "a editar"');
[, $r] = call(RES, 'as_lock', ['version_id' => $V, 'sha256' => $sha(1)]);
ok(array_column($r['editors'], 'name') === ['eva'] && array_column($img(MGR, 1)[1]['editors'], 'name') === ['dani', 'eva'], 'cada um vê os outros que estão a editar');
call(ANN, 'as_lock', ['version_id' => $V, 'sha256' => $sha(1), 'release' => true]);
ok(array_column($img(MGR, 1)[1]['editors'], 'name') === ['dani'] && call(VIEW, 'as_lock', ['version_id' => $V, 'sha256' => $sha(1)])[0] === 403, 'libertar; o leitor não sinaliza (não edita)');
[$c, $h] = call(VIEW, 'as_history', [], ['version_id' => $V, 'sha256' => $sha(1)]);
ok($c === 200 && count($h['saves']) === 7 && $h['saves'][0]['by'] === 'eva' && count(array_filter($h['revisions'], fn($x) => $x['id'] === 'a1')) === 2 && $h['coverage'][0]['status'] === 'complete',
   'histórico: gravações (quem, quando, o quê), todas as revisões e a cobertura ' . json_encode(array_column($h['saves'] ?? [], 'by')));

// ── tipos da 2.ª versão: polígonos com buracos, caixas orientadas, pontos-chave, máscaras (no documento e no MinIO), mapa semântico ──
$rle = function (int $w, int $h, callable $on): array {   // RLE do PK: fundo/objecto alternados, linha a linha, a começar pelo fundo
    $c = []; $cur = 0; $len = 0;
    for ($y = 0; $y < $h; $y++) for ($x = 0; $x < $w; $x++) { $v = $on($x, $y) ? 1 : 0; if ($v !== $cur) { $c[] = $len; $len = 0; $cur = $v; } $len++; }
    $c[] = $len;
    return $c;
};
$png = function (int $w, int $h, callable $px, int $ct = 0): string {
    $raw = '';
    for ($y = 0; $y < $h; $y++) { $raw .= "\0"; for ($x = 0; $x < $w; $x++) { $v = $px($x, $y); $raw .= $ct === 0 ? chr($v) : str_repeat(chr($v), 3); } }
    $ch = fn($t, $d) => pack('N', strlen($d)) . $t . $d . pack('N', crc32($t . $d));
    return "\x89PNG\r\n\x1a\n" . $ch('IHDR', pack('NNCCCCC', $w, $h, 8, $ct, 0, 0, 0)) . $ch('IDAT', gzcompress($raw)) . $ch('IEND', '');
};
[, $r] = $img(ANN, 3);
$up = [['id' => 'pg1', 'type' => 'polygon', 'class' => ['id' => 0], 'polygons' => [['outer' => [[10, 10], [120, 10], [120, 100], [10, 100]], 'holes' => [[[40, 40], [60, 40], [50, 60]]]], ['outer' => [[150, 20], [190, 20], [170, 60]]]]],
       ['id' => 'ob1', 'type' => 'obbox', 'class' => ['id' => 1], 'obbox' => ['cx' => 100, 'cy' => 75, 'w' => 60, 'h' => 20, 'angle' => -35.5]],
       ['id' => 'kp1', 'type' => 'keypoints', 'class' => ['id' => 0], 'keypoints' => [['name' => 'base', 'x' => 20, 'y' => 30, 'v' => 2], ['name' => 'ponta', 'x' => 80, 'y' => 35, 'v' => 1], ['name' => 'meio', 'x' => null, 'y' => null, 'v' => 0]]],
       ['id' => 'mk1', 'type' => 'mask', 'class' => ['id' => 1], 'bbox' => ['x' => 20, 'y' => 10, 'w' => 30, 'h' => 10], 'mask' => ['encoding' => 'rle', 'size' => [150, 200], 'counts' => $rle(200, 150, fn($x, $y) => $x >= 20 && $x < 50 && $y >= 10 && $y < 20)]]];
[$c, $r] = $save(ANN, 3, $r['state'], $up);
$by = fn($r) => array_column($r['annotations'] ?? [], null, 'id');
ok($c === 200 && $r['summary']['created'] === 4 && count($by($r)['pg1']['polygons'][0]['holes']) === 1 && $by($r)['ob1']['obbox']['angle'] == -35.5 && $by($r)['kp1']['keypoints'][2]['v'] === 0
   && $by($r)['mk1']['mask']['counts'][0] === 10 * 200 + 20, 'polígono com buraco e 2 partes, caixa orientada, pontos-chave (oculto e não marcado) e máscara RLE no documento ' . json_encode($c === 200 ? $r['summary'] : $r));
[$c, $m] = call(VIEW, 'as_mask', [], ['version_id' => $V, 'sha256' => $sha(3), 'id' => 'mk1']);
ok($c === 200 && $m['encoding'] === 'rle' && $m['size'] === [150, 200] && array_sum($m['counts']) === 30000 && $m['counts'][1] === 30, 'as_mask: RLE do documento (o leitor pode ver)');
// RLE com mais de 20 000 números → o PK grava-o no MinIO e a anotação fica com ref
$big = $rle(200, 150, fn($x, $y) => ($x + $y) % 2 === 0);
ok(count($big) > AI_AN_RLE_INLINE, 'máscara de teste com ' . count($big) . ' números (> ' . AI_AN_RLE_INLINE . ')');
[$c, $r] = $save(ANN, 3, $r['state'], [['id' => 'mk2', 'type' => 'mask', 'class' => ['id' => 0], 'mask' => ['encoding' => 'rle', 'size' => [150, 200], 'counts' => $big]]]);
$ref = $c === 200 ? ($by($r)['mk2']['mask'] ?? []) : [];
ok($c === 200 && isset($ref['ref'], $ref['sha256']) && !isset($ref['counts']) && isset($S3[$ref['ref']]), 'RLE grande: vai para o MinIO (ref + sha256), não para a BD ' . json_encode($c === 200 ? $ref : $r));
[$c, $m] = call(ANN, 'as_mask', [], ['version_id' => $V, 'sha256' => $sha(3), 'id' => 'mk2']);
ok($c === 200 && $m['counts'] === $big, 'as_mask: o PK lê o RLE do MinIO e devolve os mesmos números ' . ($c === 200 ? '' : json_encode($m)));
$mk2 = $by($r)['mk2'];
[$c, $r] = $save(ANN, 3, $r['state'], [['id' => 'mk2', 'type' => 'mask', 'class' => ['id' => 1], 'mask' => $mk2['mask'], 'revision' => 2]]);
ok($c === 200 && $by($r)['mk2']['class']['id'] === 1 && $by($r)['mk2']['revision'] === 2 && $by($r)['mk2']['mask']['ref'] === $ref['ref'], 'mudar a classe de uma máscara do MinIO: a referência confirma-se (head) e não se reenvia ' . ($c === 200 ? '' : json_encode($r)));
// mapa semântico: PNG em tons de cinzento, valor do píxel → classe
$sem = $png(200, 150, fn($x, $y) => $y < 50 ? 0 : ($x < 100 ? 1 : 2));
[$c, $r] = $save(ANN, 3, $r['state'], [['id' => 'sm1', 'type' => 'semantic', 'labels' => ['0' => null, '1' => 0, '2' => 1], 'mask' => ['encoding' => 'png', 'size' => [150, 200], 'data' => base64_encode($sem)]]]);
$sm = $c === 200 ? $by($r)['sm1'] : null;
ok($c === 200 && isset($sm['mask']['ref']) && !isset($sm['mask']['data']) && !isset($sm['class']) && $sm['labels'] == ['0' => null, '1' => 0, '2' => 1], 'segmentação semântica: o PNG vai para o MinIO, labels guardadas ' . json_encode($c === 200 ? $sm : $r));
[$c, $m] = call(ANN, 'as_mask', [], ['version_id' => $V, 'sha256' => $sha(3), 'id' => 'sm1']);
ok($c === 200 && $m['encoding'] === 'png' && base64_decode($m['data']) === $sem && $m['type'] === 'semantic', 'as_mask: devolve o PNG tal como foi gravado');
$st = $r['state'];
ok($save(ANN, 3, $st, [['id' => 'sm2', 'type' => 'semantic', 'labels' => ['1' => 0], 'mask' => ['encoding' => 'png', 'size' => [150, 200], 'data' => base64_encode($png(200, 150, fn() => 1, 2))]]])[0] === 422,
   'semântica em PNG a cores (RGB) → 422');
ok($save(ANN, 3, $st, [['id' => 'mk3', 'type' => 'mask', 'class' => ['id' => 0], 'mask' => ['encoding' => 'rle', 'size' => [100, 100], 'counts' => [10000]]]])[0] === 422, 'máscara com outras dimensões → 422 (referencial da imagem original)');
ok($save(ANN, 3, $st, [['id' => 'pg2', 'type' => 'polygon', 'class' => ['id' => 0], 'polygons' => [['outer' => [[10, 10], [250, 10], [100, 100]]]]]])[0] === 422, 'polígono fora da imagem → 422');
ok(call(ANN, 'as_mask', [], ['version_id' => $V, 'sha256' => $sha(1), 'id' => 'mk1'])[0] === 404 && call(ANN, 'as_mask', [], ['version_id' => $V, 'sha256' => $sha(3), 'id' => 'pg1'])[0] === 404
   && call(OUT, 'as_mask', [], ['version_id' => $V, 'sha256' => $sha(3), 'id' => 'mk1'])[0] === 404, 'as_mask: só máscaras da própria imagem, só quem vê o projecto');
$S3[$ref['ref']] .= ' ';
ok(call(ANN, 'as_mask', [], ['version_id' => $V, 'sha256' => $sha(3), 'id' => 'mk2'])[0] === 409, 'as_mask: ficheiro adulterado no MinIO (SHA-256 diferente) → 409');
[$c, $r] = $save(ANN, 3, $st, [], [['id' => 'mk1', 'revision' => 1]]);
ok($c === 200 && call(ANN, 'as_mask', [], ['version_id' => $V, 'sha256' => $sha(3), 'id' => 'mk1'])[0] === 404, 'máscara retirada: já não se lê');

// ── agregados ──
call(MGR, 'ds_publish', ['version_id' => $V]);
[$c, $r] = call(MGR, 'ex_subset', ['version_id' => $V, 'shas' => [$sha(1)], 'name' => 'Sub']);
ok(call(ANN, 'as_image', [], ['version_id' => $r['version_id'], 'sha256' => $sha(1)])[0] === 422, 'agregado → 422 (anota-se na origem)');

echo $fails ? "\n$fails falha(s)\n" : "\nTudo ok\n";
exit($fails ? 1 : 0);

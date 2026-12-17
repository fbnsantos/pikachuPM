<?php
// Testes da preparação e entrega de imagens (api/aiimage_media.php) sobre SQLite em memória: php tests/aiimage/test_media.php
// Regras verificadas: a cache é do PK (um derivado pronto nunca se volta a pedir; mudar parâmetros ou anotações cria outro);
// permissões no servidor (listar/ver exige ver a imagem num projecto; preparar exige "correr"); a entrega nunca expõe a
// chave do PK; os tiles servem-se por intervalos de um só objecto; URLs imutáveis com ETag e 304.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/aiimage_media.php';

$fails = 0;
function ok($c, $msg) { global $fails; echo ($c ? 'OK   ' : 'FAIL ') . $msg . "\n"; if (!$c) $fails++; }

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
ai_pj_schema($pdo);
ai_ds_schema($pdo);
ai_an_schema($pdo);
ai_io_schema($pdo);
ai_on_schema($pdo);
ai_md_schema($pdo);
ai_md_schema($pdo);   // idempotente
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
    'head' => fn($b, $k) => isset($S3["$b/$k"]) ? ['sha256' => hash('sha256', $S3["$b/$k"]), 'size' => strlen($S3["$b/$k"])] : ['sha256' => null, 'size' => -1],
];
$jobs = $jobStatus = $settings = [];
$deps = ['store' => $store, 'job' => function (array $spec) use (&$jobs, &$jobStatus) { $jobs[] = $spec; $jobStatus[$spec['uuid']] = 'queued'; return ['ok' => true, 'uuid' => $spec['uuid']]; },
         'job_status' => function ($u) use (&$jobStatus) { return $jobStatus[$u] ?? null; },
         'lines' => function ($b, $k, callable $fn) use (&$S3) {
             if (!isset($S3["$b/$k"])) return false;
             foreach (explode("\n", $S3["$b/$k"]) as $l) if (trim($l) !== '' && is_array($d = json_decode($l, true))) $fn($d);
             return true;
         },
         'setting' => function ($k) use (&$settings) { return $settings[$k] ?? null; }, 'set_setting' => function ($k, $v) use (&$settings) { $settings[$k] = $v; },
         'encrypt' => fn($v) => 'enc:' . $v, 'pk_access_key' => 'PKKEY', 'browser_presign' => fn() => null];
function call(int $uid, string $action, array $in = [], array $get = []): array {
    global $pdo, $names, $store, $deps;
    try {
        if (in_array($action, AI_PJ_ACTIONS, true)) $r = ai_pj_api($pdo, $action, in_array($action, AI_PJ_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get);
        elseif (in_array($action, AI_DS_ACTIONS, true)) $r = ai_ds_api($pdo, $action, in_array($action, AI_DS_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get, $store);
        elseif (in_array($action, AI_AN_ACTIONS, true)) $r = ai_an_api($pdo, $action, in_array($action, AI_AN_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get, $store);
        elseif (in_array($action, AI_MD_ACTIONS, true)) $r = ai_md_api($pdo, $action, in_array($action, AI_MD_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $in, $get, $deps);
        else $r = ai_on_api($pdo, $action, in_array($action, AI_ON_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get);
        return [200, $r];
    } catch (AiAnInvalid $e) { return [$e->getCode(), $e->errors]; }
    catch (AiPjError $e) { return [$e->getCode(), $e->getMessage()]; }
}
$n = fn($sql) => (int)$pdo->query($sql)->fetchColumn();
$plan = function (int $uid, array $get, array $server = [], array $cfg = []) use ($pdo) {
    try { return ai_md_plan($pdo, $get, $server, $uid, $uid === ADMIN, ai_md_config($cfg)); } catch (AiPjError $e) { return ['code' => $e->getCode(), 'error' => $e->getMessage()]; }
};
// o plugin terminou: grava o índice como o pkmedia faria e marca a tarefa
$finish = function (string $uuid, array $lines, string $st = 'completed') use (&$S3, &$jobStatus) {
    $S3["ai-derived/media/$uuid/out/index.jsonl"] = implode("\n", array_map(fn($l) => json_encode($l), $lines)) . "\n";
    $jobStatus[$uuid] = $st;
};

// ── receitas ──
ok(ai_md_recipe('thumb') === ai_md_recipe('thumb') && strlen(ai_md_recipe('thumb')) === 12 && ai_md_recipe('thumb') !== ai_md_recipe('preview'), 'receita: determinística e diferente por variante');
ok(ai_md_recipe('msi') !== ai_md_recipe('msi', ['bands' => [4, 3, 2]]) && ai_md_recipe('msi', ['bands' => [4, 3, 2]]) === ai_md_recipe('msi', ai_md_msi_extra(ai_md_bands('4,3,2'))), 'receita msi depende das bandas');
foreach (['0,1,2', '1,2', 'a,b,c', '1,2,3,4'] as $bad) { try { ai_md_bands($bad); ok(false, "bandas $bad recusadas"); } catch (AiPjError $e) { ok($e->getCode() === 422, "bandas recusadas: $bad"); } }
$g1 = ['image' => ['sha256' => str_repeat('a', 64), 'width' => 10, 'height' => 10], 'annotations' => [
    ['id' => 'p', 'type' => 'polygon', 'class' => ['id' => 1, 'name' => 'x'], 'polygons' => [['outer' => [[1, 1], [5, 1], [5, 5]]]], 'origin' => 'human', 'review' => ['status' => 'pending']],
    ['id' => 'b', 'type' => 'bbox', 'class' => ['id' => 0], 'bbox' => ['x' => 0, 'y' => 0, 'w' => 2, 'h' => 2]]]];
$g2 = $g1; $g2['annotations'][0]['review'] = ['status' => 'validated']; $g2['annotations'][0]['class']['name'] = 'y'; $g2['annotations'][1]['bbox']['w'] = 3;
$g3 = $g1; $g3['annotations'][0]['polygons'][0]['outer'][2] = [5, 6];
ok(ai_md_mask_doc($g1) === ai_md_mask_doc($g2) && ai_md_mask_doc($g1) !== ai_md_mask_doc($g3) && count(ai_md_mask_doc($g1)['annotations']) === 1,
   'máscara: o hash só depende da geometria e da classe das anotações rasterizáveis (revisões, nomes e caixas não contam)');
ok(ai_md_mask_doc(['image' => $g1['image'], 'annotations' => [$g1['annotations'][1]]]) === null, 'sem polígonos/máscaras: nada a rasterizar');

// ── projectos, colecção, dataset ──
[, $r] = call(OWNER, 'project_save', ['name' => 'Vinhas']);
$P1 = $r['id'];
[, $r] = call(OUT, 'project_save', ['name' => 'Outro']);
$P2 = $r['id'];
foreach ([[MGR, 'manager'], [RES, 'researcher'], [ANN, 'annotator'], [VIEW, 'viewer']] as [$u, $role]) call(OWNER, 'project_member', ['id' => $P1, 'user_id' => $u, 'role' => $role]);
$sha = fn($i) => hash('sha256', "img$i");
$raw = $pdo->prepare("INSERT INTO aiimg_store_objects VALUES ('ai-raw', ?, ?, ?, ?, ?)");
foreach (range(1, 7) as $i) { $k = ai_st_cas_key($sha($i)); $raw->execute([$k, hash('sha256', $k), $sha($i), 1000 + $i, $i === 7 ? "voo/IMG_$i.tif" : "voo/IMG_$i.jpg"]); }
foreach (range(20, 21) as $i) { $k = ai_st_cas_key($sha($i)); $raw->execute([$k, hash('sha256', $k), $sha($i), 50, "fora/IMG_$i.jpg"]); }
[, $r] = call(RES, 'collection_save', ['project_id' => $P1, 'name' => 'Voo', 'modality' => 'multispectral']);
$C = $r['id'];
call(RES, 'collection_import', ['id' => $C, 'mode' => 'store', 'prefix' => 'voo/']);
[, $r] = call(OUT, 'collection_save', ['project_id' => $P2, 'name' => 'Fora']);
$C2 = $r['id'];
call(OUT, 'collection_import', ['id' => $C2, 'mode' => 'store', 'prefix' => 'fora/']);
ok($n("SELECT COUNT(*) FROM aiimg_items WHERE collection_id=$C") === 7, 'colecção com 7 imagens');

// ── listagem paginada ──
[$c, $L] = call(VIEW, 'md_list', [], ['collection_id' => $C, 'limit' => 3]);
ok($c === 200 && count($L['items']) === 3 && $L['total'] === 7 && $L['next'] !== null && !$L['scope']['can_run'], 'md_list: 1.ª página (3 de 7), cursor seguinte; o leitor não pode preparar');
[, $L2] = call(VIEW, 'md_list', [], ['collection_id' => $C, 'limit' => 3, 'after' => $L['next']]);
[, $L3] = call(VIEW, 'md_list', [], ['collection_id' => $C, 'limit' => 3, 'after' => $L2['next']]);
$all = array_merge($L['items'], $L2['items'], $L3['items']);
ok($L2['total'] === null && count($L3['items']) === 1 && $L3['next'] === null && count(array_unique(array_column($all, 'sha256'))) === 7, 'páginas por cursor: sem repetidos, total só na 1.ª, fim com next = null');
$it0 = $L['items'][0];
ok($it0['v']['thumb']['status'] === 'missing' && $it0['v']['mask']['status'] === 'n/a' && $it0['browser_native'] && str_contains($it0['original'], 'v=orig'), 'antes de preparar: variantes por preparar; original disponível; máscaras não se aplicam a colecções');
ok(call(OUT, 'md_list', [], ['collection_id' => $C])[0] === 404 && call(VIEW, 'md_list', [], [])[0] === 422, 'md_list: quem não é do projecto não vê (404); sem âmbito → 422');
ok(call(RES, 'md_list', [], ['collection_id' => $C, 'limit' => 5000])[1]['limit'] === AI_MD_PAGE_MAX, 'limite de página no máximo ' . AI_MD_PAGE_MAX);

// ── preparar ──
ok(call(VIEW, 'md_prepare', ['collection_id' => $C])[0] === 403 && call(ANN, 'md_prepare', ['collection_id' => $C])[0] === 403 && call(OUT, 'md_prepare', ['collection_id' => $C])[0] === 404,
   'preparar exige a capacidade "correr" (leitor e anotador: 403; fora do projecto: 404)');
ok(call(RES, 'md_prepare', ['collection_id' => $C, 'variants' => ['mask']])[0] === 422 && call(RES, 'md_prepare', ['collection_id' => $C, 'variants' => ['gif']])[0] === 422, 'máscaras só em versões de dataset; variante desconhecida → 422');
[$c, $p1] = call(RES, 'md_prepare', ['collection_id' => $C, 'variants' => ['thumb', 'meta']]);
$U1 = $p1['job_uuid'] ?? '';
$J = end($jobs);
ok($c === 200 && $p1['images'] === 7 && $p1['items'] === 14 && $J['type'] === 'pkmedia.prepare' && $J['inputs'][0]['ref'] === "ai-datasets/media/requests/$U1.jsonl"
   && $J['inputs'][1]['ref'] === "ai-derived/media/$U1/request/" && $J['outputs'][0]['ref'] === "ai-derived/media/$U1/out/", 'md_prepare: uma tarefa pkmedia.prepare com manifesto dos originais, pedido e saída no ai-derived');
$man = array_map(fn($l) => json_decode($l, true), array_filter(explode("\n", $S3["ai-datasets/media/requests/$U1.jsonl"])));
$tasks = array_map(fn($l) => json_decode($l, true), array_filter(explode("\n", $S3["ai-derived/media/$U1/request/tasks.jsonl"])));
ok(count($man) === 7 && $man[0]['path'] === $man[0]['sha256'] && count($tasks) === 7 && count($tasks[0]['items']) === 2 && json_decode($S3["ai-derived/media/$U1/request/spec.json"], true)['format'] === AI_MD_FORMAT,
   'pedido: manifesto (7 originais por sha256) e tarefas (2 variantes por imagem, com receita e parâmetros)');
ok($n("SELECT COUNT(*) FROM aiimg_media WHERE status='queued' AND job_uuid='$U1'") === 14 && $n("SELECT COUNT(*) FROM aiimg_audit WHERE action='media.prepare'") === 1, '14 derivados em fila; auditoria');
[, $p2] = call(MGR, 'md_prepare', ['collection_id' => $C, 'variants' => ['thumb', 'meta']]);
ok($p2['job_uuid'] === null && $p2['existing'] === 14 && count($jobs) === 1, 'cache: o que já está em fila não se volta a pedir (nenhuma tarefa nova)');
call(RES, 'md_prepare', ['collection_id' => $C, 'variants' => ['thumb'], 'only' => [$sha(1), 'x']]);
ok(count($jobs) === 1, 'only: só as imagens indicadas (já em fila → nada)');

// tarefa ainda a correr: nada muda
$jobStatus[$U1] = 'running';
call(VIEW, 'md_list', [], ['collection_id' => $C]);
ok($n("SELECT COUNT(*) FROM aiimg_media WHERE status='queued'") === 14, 'tarefa a correr: os derivados continuam em fila');

// ── resultados ──
$rc = ai_md_recipe('thumb'); $rm = ai_md_recipe('meta');
$lines = [];
foreach (range(1, 7) as $i) {
    $s = $sha($i);
    if ($i === 3) $lines[] = ['sha256' => $s, 'variant' => 'thumb', 'recipe' => $rc, 'status' => 'failed', 'error' => 'não foi possível ler a imagem'];
    elseif ($i === 4) $lines[] = ['sha256' => $s, 'variant' => 'thumb', 'recipe' => $rc, 'status' => 'ready', 'key' => '../../ai-raw/x', 'sha' => hash('sha256', 'x'), 'size' => 9];
    else $lines[] = ['sha256' => $s, 'variant' => 'thumb', 'recipe' => $rc, 'status' => 'ready', 'key' => substr($s, 0, 2) . "/$s/thumb-$rc.webp", 'sha' => hash('sha256', "t$i"), 'size' => 900 + $i,
                     'ctype' => 'image/webp', 'width' => 256, 'height' => 192];
    if ($i !== 6) $lines[] = ['sha256' => $s, 'variant' => 'meta', 'recipe' => $rm, 'status' => 'ready', 'key' => substr($s, 0, 2) . "/$s/meta-$rm.json", 'sha' => hash('sha256', "m$i"), 'size' => 80,
                              'ctype' => 'application/json', 'width' => 4000, 'height' => 3000, 'info' => ['format' => 'jpeg', 'width' => 4000, 'height' => 3000, 'exif' => ['make' => 'DJI']]];
}
$lines[] = ['sha256' => $sha(1), 'variant' => 'thumb', 'recipe' => 'ffffffffffff', 'status' => 'ready', 'key' => 'x.webp', 'sha' => hash('sha256', 'z')];   // não pedido: ignorado
$finish($U1, $lines);
[, $L] = call(VIEW, 'md_list', [], ['collection_id' => $C, 'limit' => 10]);
$by = array_column($L['items'], null, 'sha256');
$t1 = $by[$sha(1)]['v']['thumb'];
ok($t1['status'] === 'ready' && str_contains($t1['url'], 'v=thumb') && str_contains($t1['url'], "r=$rc") && $t1['width'] === 256 && $by[$sha(1)]['width'] === 4000 && $by[$sha(1)]['v']['meta']['meta']['exif']['make'] === 'DJI',
   'sincronização: miniatura pronta com URL estável (sha + variante + receita); metadados e dimensões');
ok($by[$sha(3)]['v']['thumb']['status'] === 'failed' && $by[$sha(3)]['v']['thumb']['error'] === 'não foi possível ler a imagem' && $by[$sha(4)]['v']['thumb']['status'] === 'failed'
   && $by[$sha(6)]['v']['meta']['status'] === 'failed' && str_contains($by[$sha(6)]['v']['meta']['error'], 'sem este derivado'),
   'falhas: erro do plugin; chave fora da pasta da tarefa recusada; derivado em falta no índice → falhou');
ok($n("SELECT COUNT(*) FROM aiimg_media WHERE recipe='ffffffffffff'") === 0 && $n("SELECT COUNT(*) FROM aiimg_media WHERE status='queued'") === 0, 'linhas não pedidas não entram; nada fica em fila');
[, $p3] = call(RES, 'md_prepare', ['collection_id' => $C, 'variants' => ['thumb', 'meta']]);
ok($p3['job_uuid'] === null, 'sem "retry": as falhas não se repetem sozinhas');
[, $p4] = call(RES, 'md_prepare', ['collection_id' => $C, 'variants' => ['thumb', 'meta'], 'retry' => true]);
$U4 = $p4['job_uuid'];
ok($p4['images'] === 3 && $p4['items'] === 3 && $n("SELECT COUNT(*) FROM aiimg_media WHERE status='queued' AND job_uuid='$U4'") === 3, 'retry: só as 3 que falharam, numa tarefa nova');
$jobStatus[$U4] = 'failed';   // terminou sem índice
call(VIEW, 'md_status', [], ['collection_id' => $C]);
ok($n("SELECT COUNT(*) FROM aiimg_media WHERE job_uuid='$U4' AND status='failed' AND error LIKE '%sem índice%'") === 3, 'tarefa falhada sem índice: os derivados ficam com o motivo');
[, $St] = call(VIEW, 'md_status', [], ['collection_id' => $C]);
ok($St['counts']['thumb']['ready'] === 5 && $St['counts']['thumb']['failed'] === 2 && $St['counts']['meta']['ready'] === 6 && $St['images'] === 7 && $St['counts']['preview']['ready'] === 0, 'md_status: contagens por variante e estado');

// ── entrega ──
$p = $plan(VIEW, ['s' => $sha(1), 'v' => 'thumb', 'r' => $rc]);
ok($p['code'] === 200 && $p['bucket'] === 'ai-derived' && str_starts_with($p['key'], "media/$U1/out/") && $p['headers']['ETag'] === '"' . hash('sha256', 't1') . '"'
   && str_contains($p['headers']['Cache-Control'], 'immutable') && $p['headers']['Content-Type'] === 'image/webp' && $p['mode'] === 'stream', 'md_get: miniatura do ai-derived, ETag do conteúdo, cache imutável, stream pelo PK');
$p = $plan(VIEW, ['s' => $sha(1), 'v' => 'thumb'], ['HTTP_IF_NONE_MATCH' => '"' . hash('sha256', 't1') . '"']);
ok($p['code'] === 304 && !isset($p['bucket']), 'If-None-Match igual → 304 sem ir ao MinIO (receita omissa = actual)');
ok($plan(OUT, ['s' => $sha(1), 'v' => 'thumb'])['code'] === 404 && $plan(VIEW, ['s' => $sha(20), 'v' => 'orig'])['code'] === 404 && $plan(VIEW, ['s' => 'zz', 'v' => 'thumb'])['code'] === 400,
   'md_get: fora do projecto 404 (nem confirma que existe); sha inválido 400');
$p = $plan(VIEW, ['s' => $sha(2), 'v' => 'orig'], ['HTTP_RANGE' => 'bytes=0-99']);
ok($p['code'] === 200 && $p['bucket'] === 'ai-raw' && $p['key'] === ai_st_cas_key($sha(2)) && $p['range'] === 'bytes=0-99' && $p['headers']['Content-Type'] === 'image/jpeg' && !isset($p['headers']['Content-Disposition']),
   'original: ai-raw por conteúdo, Range passado ao MinIO, JPEG mostrado no browser');
$p = $plan(VIEW, ['s' => $sha(7), 'v' => 'orig'], ['HTTP_RANGE' => 'bytes=0-1;rm -rf']);
ok($p['headers']['Content-Type'] === 'application/octet-stream' && str_contains($p['headers']['Content-Disposition'], 'attachment') && $p['range'] === null && str_contains($p['headers']['Content-Security-Policy'], 'sandbox'),
   'original TIFF: transferência (não inline); Range inválido ignorado; CSP sandbox');
$p = $plan(VIEW, ['s' => $sha(3), 'v' => 'thumb']);
ok($p['code'] === 404 && $p['media_status'] === 'failed' && $p['headers']['Cache-Control'] === 'no-store', 'derivado que falhou → 404 sem cache (pode ficar pronto depois)');
ok($plan(VIEW, ['s' => $sha(1), 'v' => 'preview'])['error'] === 'Ainda não preparado', 'variante por preparar → 404 "ainda não preparado"');
ok($plan(VIEW, ['s' => $sha(1), 'v' => 'thumb'], [], ['delivery' => 'accel'])['mode'] === 'accel' && $plan(VIEW, ['s' => $sha(1), 'v' => 'thumb'], [], ['delivery' => 'nada'])['mode'] === 'stream', 'modo de entrega da configuração (inválido → stream)');

// partilha: dataset de outro projecto partilhado com P1 → os membros de P1 vêem as imagens dele
[, $r] = call(OUT, 'dataset_save', ['project_id' => $P2, 'name' => 'Partilhado', 'ontology' => ['classes' => [['id' => 0, 'name' => 'a']]]]);
$DX = $r['id'];
$VX = $n("SELECT id FROM aiimg_ds_versions WHERE dataset_id=$DX");
call(OUT, 'ds_members_add', ['version_id' => $VX, 'split' => 'train', 'filter' => ['collection_id' => $C2]]);
ok($plan(VIEW, ['s' => $sha(20), 'v' => 'orig'])['code'] === 404, 'antes da partilha: 404');
call(OUT, 'project_member', ['id' => $P2, 'user_id' => OWNER, 'role' => 'manager']);
$assetX = $n("SELECT asset_id FROM aiimg_datasets WHERE id=$DX");
ok(call(OWNER, 'asset_share', ['asset_id' => $assetX, 'project_id' => $P1])[0] === 200 && $plan(VIEW, ['s' => $sha(20), 'v' => 'orig'])['code'] === 200, 'dataset partilhado com o projecto: os membros vêem as imagens dele');
ok($plan(ADMIN, ['s' => $sha(21), 'v' => 'orig'])['code'] === 200 && $plan(ADMIN, ['s' => hash('sha256', 'nada'), 'v' => 'orig'])['code'] === 404, 'administrador vê qualquer imagem conhecida (desconhecida → 404)');

// ── tiles: um objecto, cada tile é um intervalo ──
[, $pt] = call(RES, 'md_prepare', ['collection_id' => $C, 'variants' => ['tiles'], 'only' => [$sha(1), $sha(2)]]);
$UT = $pt['job_uuid'];
$rt = ai_md_recipe('tiles');
$lv = [['w' => 300, 'h' => 200, 'cols' => 1, 'rows' => 1, 'offsets' => [[0, 100]]], ['w' => 600, 'h' => 400, 'cols' => 2, 'rows' => 1, 'offsets' => [[100, 150], [250, 120]]]];
$finish($UT, [['sha256' => $sha(1), 'variant' => 'tiles', 'recipe' => $rt, 'status' => 'ready', 'key' => "t/{$sha(1)}.pack", 'sha' => hash('sha256', 'pack'), 'size' => 370, 'ctype' => 'application/octet-stream',
               'width' => 600, 'height' => 400, 'info' => ['tile' => 512, 'width' => 600, 'height' => 400, 'format' => 'webp', 'levels' => $lv]],
              ['sha256' => $sha(2), 'variant' => 'tiles', 'recipe' => $rt, 'status' => 'skipped', 'error' => 'imagem pequena: não precisa de tiles']]);
[, $L] = call(VIEW, 'md_list', [], ['collection_id' => $C, 'limit' => 10]);
$by = array_column($L['items'], null, 'sha256');
$T = $by[$sha(1)]['v']['tiles'];
ok($T['status'] === 'ready' && $T['tiles']['levels'][1]['cols'] === 2 && !isset($T['tiles']['levels'][0]['offsets']) && $by[$sha(2)]['v']['tiles']['status'] === 'skipped',
   'tiles: pirâmide anunciada sem a tabela de deslocamentos; imagem pequena "não aplicável" (fica em cache)');
$p = $plan(VIEW, ['s' => $sha(1), 'v' => 'tiles', 'z' => 1, 'x' => 1, 'y' => 0], [], ['delivery' => 'presign']);
ok($p['code'] === 200 && $p['range'] === 'bytes=250-369' && !empty($p['slice']) && $p['size'] === 120 && $p['mode'] === 'stream' && $p['headers']['ETag'] === '"' . hash('sha256', 'pack') . '-1-1-0"',
   'tile: intervalo do tiles.pack (sempre pelo PK, mesmo com URLs assinados), ETag por tile');
ok($plan(VIEW, ['s' => $sha(1), 'v' => 'tiles', 'z' => 1, 'x' => 2, 'y' => 0])['code'] === 404 && $plan(VIEW, ['s' => $sha(1), 'v' => 'tiles', 'z' => 5, 'x' => 0, 'y' => 0])['code'] === 404, 'tile fora da pirâmide → 404');
call(RES, 'md_prepare', ['collection_id' => $C, 'variants' => ['tiles'], 'only' => [$sha(2)]]);
ok(end($jobs)['uuid'] === $UT, '"não aplicável" não se volta a pedir');

// ── máscaras numa versão de dataset ──
[, $r] = call(RES, 'dataset_save', ['project_id' => $P1, 'name' => 'Folhas', 'ontology' => ['classes' => [['id' => 0, 'name' => 'folha', 'color' => '#00ff00'], ['id' => 1, 'name' => 'mancha']]]]);
$D = $r['id'];
$V = $n("SELECT id FROM aiimg_ds_versions WHERE dataset_id=$D");
$item = fn($i) => $n("SELECT id FROM aiimg_items WHERE sha256='" . $sha($i) . "'");
call(RES, 'ds_members_add', ['version_id' => $V, 'split' => 'train', 'filter' => ['collection_id' => $C, 'item_ids' => [$item(1), $item(2), $item(5)]]]);
$doc = fn(string $img, array $anns) => ['format' => AI_AN_FORMAT, 'schema_version' => '1.0', 'image' => ['sha256' => $img, 'width' => 200, 'height' => 150], 'annotations' => $anns];
$poly = fn(string $id, string $img, int $cid, int $x2 = 60) => ['id' => $id, 'image' => $img, 'type' => 'polygon', 'class' => ['id' => $cid], 'origin' => 'human',
                                                                'polygons' => [['outer' => [[10, 10], [$x2, 10], [$x2, 40], [10, 40]]]]];
ok(call(ANN, 'an_put', ['dataset_id' => $D, 'document' => $doc($sha(1), [$poly('p1', $sha(1), 0), $poly('p2', $sha(1), 1, 30)])])[0] === 200, 'anotações com polígonos');
call(ANN, 'an_put', ['dataset_id' => $D, 'document' => $doc($sha(2), [['id' => 'b1', 'image' => $sha(2), 'type' => 'bbox', 'class' => ['id' => 0], 'origin' => 'human', 'bbox' => ['x' => 1, 'y' => 1, 'w' => 5, 'h' => 5]]])]);
[, $L] = call(VIEW, 'md_list', [], ['version_id' => $V]);
$by = array_column($L['items'], null, 'sha256');
ok($by[$sha(1)]['v']['mask']['status'] === 'missing' && $by[$sha(2)]['v']['mask']['status'] === 'none' && $by[$sha(5)]['v']['mask']['status'] === 'none' && $by[$sha(1)]['split'] === 'train',
   'versão: máscara por preparar só onde há polígonos/máscaras (caixas e imagens sem anotação: nada a rasterizar)');
[, $pm] = call(RES, 'md_prepare', ['version_id' => $V, 'variants' => ['mask', 'thumb']]);
$UM = $pm['job_uuid'];
$tk = array_column(array_map(fn($l) => json_decode($l, true), array_filter(explode("\n", $S3["ai-derived/media/$UM/request/tasks.jsonl"]))), null, 'sha256');
$mi = array_values(array_filter($tk[$sha(1)]['items'], fn($x) => $x['variant'] === 'mask'))[0] ?? null;
ok($pm['images'] === 1 && isset($tk[$sha(1)]['doc']) && count($tk[$sha(1)]['doc']['annotations']) === 2 && !isset($tk[$sha(5)]) && $mi && $mi['params']['dataset_id'] === $D && (array)$mi['params']['palette'] === ['0' => '#00ff00'] && str_contains($S3["ai-derived/media/$UM/request/tasks.jsonl"], '"palette":{"0":"#00ff00"}'),
   'md_prepare com máscaras: documento das anotações no pedido, paleta da ontologia; miniaturas já prontas não se repetem');
$rmk = $mi['recipe'];
$finish($UM, [['sha256' => $sha(1), 'variant' => 'mask', 'recipe' => $rmk, 'status' => 'ready', 'key' => "m/{$sha(1)}/mask.png", 'sha' => hash('sha256', 'mask'), 'size' => 300, 'ctype' => 'image/png',
               'width' => 200, 'height' => 150, 'info' => ['pixels' => ['0' => 1200, '1' => 600], 'overlay' => ['key' => "m/{$sha(1)}/mask-overlay.png", 'sha' => hash('sha256', 'ovl'), 'size' => 77]]],
              ['sha256' => $sha(2), 'variant' => 'thumb', 'recipe' => $rc, 'status' => 'ready', 'key' => "x/{$sha(2)}.webp", 'sha' => hash('sha256', 't2'), 'size' => 1]]);
[, $L] = call(VIEW, 'md_list', [], ['version_id' => $V]);
$by = array_column($L['items'], null, 'sha256');
$M = $by[$sha(1)]['v']['mask'];
ok($M['status'] === 'ready' && $M['pixels']['1'] === 600 && str_contains($M['overlay'], 'o=1'), 'máscara pronta: píxeis por classe e sobreposição');
$p = $plan(VIEW, ['s' => $sha(1), 'v' => 'mask', 'r' => $rmk, 'o' => 1]);
ok($p['code'] === 200 && $p['key'] === "media/$UM/out/m/{$sha(1)}/mask-overlay.png" && $p['headers']['Content-Type'] === 'image/png' && $p['headers']['ETag'] === '"' . hash('sha256', 'ovl') . '"', 'md_get: sobreposição da máscara');
// as anotações mudam → outra receita (a máscara antiga continua no MinIO, mas deixa de ser a actual)
call(ANN, 'an_put', ['dataset_id' => $D, 'document' => $doc($sha(1), [$poly('p1', $sha(1), 0, 90), $poly('p2', $sha(1), 1, 30)])]);
[, $L] = call(VIEW, 'md_list', [], ['version_id' => $V]);
$by = array_column($L['items'], null, 'sha256');
ok($by[$sha(1)]['v']['mask']['status'] === 'missing' && $plan(VIEW, ['s' => $sha(1), 'v' => 'mask', 'r' => $rmk])['code'] === 200, 'anotações alteradas: a máscara actual fica por preparar (a anterior continua acessível pela sua receita)');
// um utilizador que vê a imagem mas não o dataset não vê a máscara
call(OWNER, 'project_member', ['id' => $P2, 'user_id' => ANN, 'role' => 'viewer']);
[, $r] = call(OUT, 'project_save', ['name' => 'Terceiro']);
$sec = $n("SELECT id FROM aiimg_projects WHERE name='Terceiro'");
$pdo->exec("UPDATE aiimg_datasets SET project_id=$sec WHERE id=$D");   // o dataset passa para um projecto onde VIEW não está
ok($plan(VIEW, ['s' => $sha(1), 'v' => 'mask', 'r' => $rmk])['code'] === 404 && $plan(VIEW, ['s' => $sha(1), 'v' => 'thumb'])['code'] === 200, 'máscara exige ver o dataset (a imagem sozinha não chega)');
$pdo->exec("UPDATE aiimg_datasets SET project_id=$P1 WHERE id=$D");

// ── configuração da entrega ──
ok(call(VIEW, 'md_config')[0] === 403 && call(MGR, 'md_config_save', ['config' => ['delivery' => 'accel']])[0] === 403, 'configuração: só administradores');
ok(call(ADMIN, 'md_config_save', ['config' => ['delivery' => 'presign', 'browser_endpoint' => 'https://minio.lab.pt']])[0] === 422, 'URL assinado sem chave só de leitura → 422');
ok(call(ADMIN, 'md_config_save', ['config' => ['delivery' => 'presign', 'browser_endpoint' => 'https://minio.lab.pt', 'ro_access_key' => 'PKKEY'], 'ro_secret' => 'segredo-123'])[0] === 422, 'a chave do PK não serve de chave só de leitura → 422');
[$c, $r] = call(ADMIN, 'md_config_save', ['config' => ['delivery' => 'presign', 'browser_endpoint' => 'https://minio.lab.pt/', 'ro_access_key' => 'LEITOR', 'presign_ttl' => 99999], 'ro_secret' => 'segredo-123']);
ok($c === 200 && $r['config']['browser_endpoint'] === 'https://minio.lab.pt' && $r['config']['presign_ttl'] === 3600 && $settings['media_ro_secret'] === 'enc:segredo-123' && $r['has_ro_secret'], 'presign com chave só de leitura: guardado (segredo cifrado, validade limitada)');
[, $r] = call(ADMIN, 'md_config');
ok(!isset($r['config']['ro_secret']) && $r['has_ro_secret'] && !str_contains(json_encode($r), 'segredo'), 'md_config nunca devolve o segredo');
$cfgA = ['endpoint' => 'http://minio:9000', 'agent_endpoint' => '', 'region' => 'us-east-1', 'access_key' => 'PKKEY', 'path_style' => 1, 'verify_tls' => 1, 'bucket' => '', 'prefix' => ''];
$bc = ai_md_browser_client($cfgA, ai_md_config(['browser_endpoint' => 'https://minio.lab.pt', 'ro_access_key' => 'LEITOR']), 'segredo-123');
$u = $bc ? ai_st_presign($bc, 'GET', 'ai-derived', 'media/x/a.webp', 300) : '';
ok($bc && str_starts_with($u, 'https://minio.lab.pt/ai-derived/media/x/a.webp?') && str_contains($u, 'LEITOR') && !str_contains($u, 'PKKEY'), 'URL assinado: endereço público e chave só de leitura (nunca a do PK)');
ok(ai_md_browser_client($cfgA, ai_md_config(['browser_endpoint' => 'https://m', 'ro_access_key' => 'PKKEY']), 's') === null && ai_md_browser_client($cfgA, ai_md_config([]), 's') === null, 'sem configuração completa ou com a chave do PK: sem URLs assinados');
[$c, $r] = call(ADMIN, 'md_probe', []);
ok($c === 200 && isset($S3['ai-derived/' . AI_MD_PROBE_KEY]) && str_contains($r['pk'], 'probe=stream') && $r['presign'] === null && call(VIEW, 'md_probe', [])[0] === 403, 'teste de acessibilidade: objecto de teste no ai-derived; URLs para o browser testar');

echo $fails ? "$fails falha(s)\n" : "Tudo ok\n";
exit($fails ? 1 : 0);

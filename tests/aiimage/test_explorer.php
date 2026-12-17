<?php
// Testes do Data Explorer (api/aiimage_explorer.php) sobre SQLite em memória: php tests/aiimage/test_explorer.php
// Regras verificadas: filtros e facetas no servidor (texto, split, tags, classes, revisão, origem, cobertura implícita vs explícita,
// metadados, presença noutra versão); páginas por cursor sem repetidos; permissões (ver, tags = anotar, enviar = anotar/rever/correr,
// subconjuntos = edit_refs); subconjuntos por referência (sem copiar anotações; só de versões publicadas ou colecções);
// comparação de versões; selecções gravadas no MinIO; semelhança só com vizinhos calculados num servidor.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/aiimage_media.php';
require __DIR__ . '/../../api/aiimage_explorer.php';

$fails = 0;
function ok($c, $msg) { global $fails; echo ($c ? 'OK   ' : 'FAIL ') . $msg . "\n"; if (!$c) $fails++; }

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
foreach (['ai_pj_schema', 'ai_ds_schema', 'ai_an_schema', 'ai_io_schema', 'ai_on_schema', 'ai_md_schema', 'ai_ex_schema', 'ai_ex_schema'] as $fn) $fn($pdo);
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
        if (in_array($action, AI_EX_ACTIONS, true)) $r = ai_ex_api($pdo, $action, in_array($action, AI_EX_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get, $deps);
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
$D = call(RES, 'dataset_save', ['project_id' => $P1, 'name' => 'Folhas', 'ontology' => ['classes' => [['id' => 0, 'name' => 'folha', 'color' => '#00ff00'], ['id' => 1, 'name' => 'mancha']]]])[1]['id'];
$V1 = $n("SELECT id FROM aiimg_ds_versions WHERE dataset_id=$D");
call(RES, 'ds_members_add', ['version_id' => $V1, 'split' => 'train', 'filter' => ['collection_id' => $C, 'item_ids' => array_map($item, range(1, 8))]]);
call(RES, 'ds_members_add', ['version_id' => $V1, 'split' => 'val', 'filter' => ['collection_id' => $C, 'item_ids' => array_map($item, [9, 10])]]);
$doc = fn(string $img, array $anns) => ['format' => AI_AN_FORMAT, 'schema_version' => '1.0', 'image' => ['sha256' => $img, 'width' => 200, 'height' => 150], 'annotations' => $anns];
$bb = fn(string $id, string $img, int $cid, string $origin = 'human') => ['id' => $id, 'image' => $img, 'type' => 'bbox', 'class' => ['id' => $cid], 'origin' => $origin,
                                                                          'bbox' => ['x' => 10, 'y' => 10, 'w' => 20, 'h' => 20]] + ($origin === 'model' ? ['model' => ['name' => 'yolo', 'version' => '8'], 'confidence' => 0.7] : []);
ok(call(ANN, 'an_put', ['dataset_id' => $D, 'document' => $doc($sha(1), [$bb('a1', $sha(1), 0), $bb('a2', $sha(1), 1)])])[0] === 200, 'anotações humanas (imagem 1: folha + mancha)');
call(ANN, 'an_put', ['dataset_id' => $D, 'document' => $doc($sha(2), [$bb('b1', $sha(2), 0)])]);
[$c, $r] = call(RES, 'an_put', ['dataset_id' => $D, 'document' => $doc($sha(3), [$bb('m1', $sha(3), 1, 'model')])]);
ok($c === 200, 'proposta de um modelo (imagem 3) ' . ($c === 200 ? '' : json_encode($r)));
[$c, $r] = call(ANN, 'cov_set', ['dataset_id' => $D, 'images' => [$sha(4)], 'coverage' => ['status' => 'empty']]);
ok($c === 200, 'imagem 4 verificada sem objectos ' . ($c === 200 ? '' : json_encode($r)));
call(ANN, 'cov_set', ['dataset_id' => $D, 'images' => [$sha(1)], 'coverage' => ['status' => 'complete']]);
$VS = ['version_id' => $V1];

// ── consulta, páginas e facetas ──
[$c, $r] = $q(VIEW, $VS, [], ['limit' => 4]);
ok($c === 200 && count($r['items']) === 4 && $r['total'] === 10 && $r['next'] !== null && $r['scope']['caps'] === [], 'consulta: 1.ª página (4 de 10), total, sem capacidades de escrita para o leitor');
$all = $shasOf($r);
for ($after = $r['next']; $after !== null; $after = $p['next']) { [, $p] = $q(VIEW, $VS, [], ['limit' => 4, 'after' => $after]); $all = array_merge($all, $shasOf($p)); }
ok(count($all) === 10 && count(array_unique($all)) === 10, 'cursor: as 10 imagens, sem repetidos');
$F = $r['facets'];
ok($F['split'] == ['train' => 8, 'val' => 2] && $F['collections'][0]['n'] === 10, 'facetas: splits e colecção');
ok(array_column($F['classes'], 'images', 'id') == [0 => 2, 1 => 2] && ($F['origin']['model'] ?? 0) === 1 && ($F['review']['pending'] ?? 0) >= 1, 'facetas: imagens por classe (inclui a proposta do modelo), origem e revisão');
ok($F['cov'] == ['unlabeled' => 6, 'partial' => 2, 'complete' => 1, 'empty' => 1], 'facetas: cobertura — sem registo e sem anotações é "não anotada" (nunca "sem objectos"); ' . json_encode($F['cov']));
$it1 = array_values(array_filter($r['items'], fn($x) => $x['sha256'] === $sha(1)))[0];
ok($it1['ann']['n'] === 2 && $it1['ann']['cov'] === 'complete' && $it1['ann']['cov_explicit'] && isset($it1['v']['thumb']) && !isset($it1['v']['mask']), 'cartão: anotações, cobertura explícita, miniatura (sem máscara na grelha)');
ok($r['scope']['classes'][1]['name'] === 'mancha' && count($r['scope']['versions']) === 1, 'âmbito: classes da ontologia e versões do dataset');

// ── filtros ──
$cnt = fn(array $f, int $u = VIEW) => ($q($u, $VS, $f)[1]['total'] ?? -1);
ok($cnt(['q' => 'sul']) === 4 && $cnt(['q' => substr($sha(2), 0, 10)]) === 1, 'pesquisa: nome e prefixo do sha256');
ok($cnt(['split' => ['val']]) === 2 && $cnt(['classes' => [1]]) === 2 && $cnt(['classes' => [0], 'split' => ['train']]) === 2, 'filtros: split, classe e combinação');
ok($cnt(['origin' => ['model']]) === 1 && $cnt(['review' => ['pending']]) >= 1 && $cnt(['annotated' => false]) === 7 && $cnt(['types' => ['bbox']]) === 3, 'filtros: origem, estado de revisão, sem anotações, tipo');
ok($cnt(['cov' => ['unlabeled']]) === 6 && $cnt(['cov' => ['empty']]) === 1 && $cnt(['cov' => ['complete', 'partial']]) === 3, 'filtros: cobertura implícita e explícita');
ok($cnt(['shas' => [$sha(1), $sha(11)]]) === 1, 'lista explícita: só as do âmbito (a 11 não está na versão)');
ok($q(VIEW, $VS, ['shas' => array_fill(0, AI_EX_SHAS_MAX + 1, $sha(1))])[0] === 422, 'lista explícita grande demais → 422');
ok($q(VIEW, ['collection_id' => $C], ['classes' => [0]])[0] === 422, 'filtros por anotação numa colecção → 422 (não tem anotações)');
$pdo->exec("INSERT INTO aiimg_media (src_sha256, variant, recipe, status, width, height, info_json, created_at, updated_at) VALUES ('" . $sha(5) . "', 'meta', '" . ai_md_recipe('meta') . "', 'ready', 6000, 4000, '{\"format\":\"JPEG\"}', 'x', 'x')");
ok($cnt(['min_w' => 5000]) === 1 && $cnt(['format' => ['jpeg']]) === 1 && $cnt(['format' => ['png']]) === 0, 'metadados preparados nos servidores: largura mínima e formato');
ok($q(OUT, $VS)[0] === 404 && $q(VIEW, [])[0] === 422, 'quem não é do projecto não vê (404); sem âmbito → 422');

// ── tags ──
ok(call(VIEW, 'ex_tag', $VS + ['shas' => [$sha(1)], 'add' => ['rever']])[0] === 403, 'tags exigem "anotar" (leitor: 403)');
ok(call(ANN, 'ex_tag', $VS + ['shas' => [$sha(1)], 'add' => ['<b>']])[0] === 422, 'tag com caracteres inválidos → 422');
[$c, $r] = call(ANN, 'ex_tag', $VS + ['all' => true, 'filter' => ['q' => 'sul'], 'add' => ['sul', 'rever']]);
ok($c === 200 && $r['images'] === 4 && $r['added'] === 8, 'tags em todas as que correspondem ao filtro (4 imagens × 2 tags)');
call(ANN, 'ex_tag', $VS + ['shas' => [$sha(7)], 'remove' => ['rever']]);
ok($cnt(['tags' => ['rever']]) === 3 && $cnt(['untagged' => true]) === 6 && ($q(VIEW, $VS)[1]['facets']['tags'] ?? []) == ['sul' => 4, 'rever' => 3], 'filtro e faceta por tags; retirar uma tag');
ok($n("SELECT COUNT(*) FROM aiimg_ex_tags WHERE owner_kind='dataset' AND owner_id=$D") === 7, 'as tags são do dataset (seguem a imagem em todas as versões)');
ok($n("SELECT COUNT(*) FROM aiimg_annotations WHERE dataset_id=$D") === 4, 'tags não mexem nas anotações');

// ── "seleccionar todas" e imagem ──
[$c, $r] = call(VIEW, 'ex_ids', [], $VS + ['f' => json_encode(['split' => ['train']])]);
ok($c === 200 && $r['count'] === 8 && count($r['shas']) === 8, 'ex_ids: as 8 do filtro');
[$c, $r] = call(VIEW, 'ex_item', [], $VS + ['sha256' => $sha(1)]);
ok($c === 200 && count($r['annotations']) === 2 && $r['annotations'][0]['type'] === 'bbox' && $r['tags'] === [] && isset($r['v']['mask']) && $r['collection']['name'] === 'Voo',
   'imagem: anotações como a versão as vê, variantes (incluindo máscara), origem');
ok(call(VIEW, 'ex_item', [], $VS + ['sha256' => $sha(12)])[0] === 404, 'imagem fora do âmbito → 404');

// ── publicar, nova versão, comparar ──
ok(call(MGR, 'ds_publish', ['version_id' => $V1])[0] === 200, 'publicar v1');
$V2 = $n("SELECT id FROM aiimg_ds_versions WHERE dataset_id=$D AND status='draft'");   // publicar abre a versão de trabalho seguinte (com os mesmos membros)
ok($V2 > 0 && $V2 !== $V1, 'versão de trabalho seguinte');
call(RES, 'ds_members_add', ['version_id' => $V2, 'split' => 'test', 'filter' => ['collection_id' => $C, 'item_ids' => [$item(11), $item(12)]]]);
call(RES, 'ds_members_remove', ['version_id' => $V2, 'filter' => ['item_ids' => [$item(10)]]]);
$pdo->exec("UPDATE aiimg_ds_members SET split='val' WHERE version_id=$V2 AND item_id=" . $item(8));
[$c, $r] = call(VIEW, 'ex_compare', [], ['a' => $V1, 'b' => $V2]);
ok($c === 200 && $r['counts']['added'] === 2 && $r['counts']['removed'] === 1 && $r['counts']['split_changed'] === 1 && $r['split_moves'] == ['train→val' => 1] && $r['counts']['ann_changed'] === null && $r['ann_note'],
   'comparação: acrescentadas, retiradas, mudanças de split; anotações do mesmo dataset são as mesmas (com nota) ' . json_encode($r['counts'] ?? $r));
ok(in_array($sha(10), $r['shas']['removed'], true) && in_array($sha(8), $r['shas']['split_changed'], true), 'comparação: listas de imagens de cada categoria');
ok(($q(VIEW, ['version_id' => $V2], ['not_in_version' => $V1])[1]['total'] ?? -1) === 2 && ($q(VIEW, ['version_id' => $V2], ['in_version' => $V1])[1]['total'] ?? -1) === 9, 'filtro: presença noutra versão');
ok(call(OUT, 'ex_compare', [], ['a' => $V1, 'b' => $V2])[0] === 404, 'comparar exige ver as duas versões');
ok(($r = $q(VIEW, $VS, ['tags' => ['rever']])[1]) && $r['total'] === 3 && ($q(VIEW, ['version_id' => $V2], ['tags' => ['rever']])[1]['total'] ?? -1) === 2, 'as tags são do dataset: valem nas duas versões (na v2 falta a imagem 10, retirada)');

// ── subconjunto (dataset agregado por referência) ──
ok(call(MGR, 'ex_subset', ['version_id' => $V2, 'shas' => [$sha(1)], 'name' => 'Sub'])[0] === 409, 'subconjunto de uma versão de trabalho → 409 (só publicadas ou colecções)');
ok(call(ANN, 'ex_subset', ['version_id' => $V1, 'shas' => [$sha(1)], 'name' => 'Sub'])[0] === 403, 'subconjunto exige edit_refs no projecto de destino (anotador: 403)');
$before = $n("SELECT COUNT(*) FROM aiimg_annotations");
[$c, $r] = call(MGR, 'ex_subset', ['version_id' => $V1, 'all' => true, 'filter' => ['classes' => [1]], 'name' => 'Com mancha']);
ok($c === 200 && $r['images'] === 2 && $r['added'] === 2 && ai_agg_is($pdo, $r['dataset_id']), 'subconjunto: agregado com as 2 imagens da classe "mancha" ' . json_encode($r));
ok($n("SELECT COUNT(*) FROM aiimg_annotations") === $before && $n("SELECT COUNT(*) FROM aiimg_agg_members WHERE version_id=" . (int)$r['version_id']) === 2, 'subconjunto por referência: nenhuma anotação copiada');
$ont = json_decode($pdo->query("SELECT ontology_json FROM aiimg_datasets WHERE id=" . (int)$r['dataset_id'])->fetchColumn(), true);
ok(array_column($ont['classes'] ?? [], 'name') === ['folha', 'mancha'], 'subconjunto: com a ontologia da origem');
[$c, $r] = call(MGR, 'ex_subset', ['collection_id' => $C, 'shas' => [$sha(11), $sha(12)], 'name' => 'Só sul']);
ok($c === 200 && $r['images'] === 2, 'subconjunto de uma colecção (imagens sem anotação)');

// ── enviar: anotação, revisão, lote ──
ok(call(VIEW, 'ex_send', $VS + ['shas' => [$sha(5)], 'purpose' => 'annotate'])[0] === 403 && call(ANN, 'ex_send', $VS + ['shas' => [$sha(5)], 'purpose' => 'review'])[0] === 403,
   'enviar exige a capacidade de cada fim (leitor não anota; anotador não revê)');
[$c, $r] = call(ANN, 'ex_send', ['version_id' => $V2, 'all' => true, 'filter' => ['annotated' => false], 'purpose' => 'annotate', 'note' => 'por anotar']);
ok($c === 200 && $r['selection']['count'] === 8 && $r['selection']['purpose'] === 'annotate' && isset($S3[$r['selection']['manifest']]), 'enviar para anotação: selecção gravada (8 imagens) e manifesto no MinIO ' . json_encode($c === 200 ? $r['selection']['count'] : $r));
$man = $S3[$r['selection']['manifest']] ?? '';
ok(substr_count($man, "\n") === 8 && str_contains($man, '"sha256"'), 'manifesto: uma linha por imagem (como os outros pedidos ao agente)');
[$c, $L] = call(VIEW, 'ex_selections', [], ['project_id' => $P1]);
ok($c === 200 && count($L['selections']) === 1 && call(VIEW, 'ex_selection', [], ['id' => $r['selection']['id']])[1]['shas'] !== [], 'selecções do projecto (para o Annotation Studio)');
ok(call(OUT, 'ex_selection', [], ['id' => $r['selection']['id']])[0] === 404, 'selecção de outro projecto → 404');
ok(($q(VIEW, ['version_id' => $V2], ['selection' => $r['selection']['id']])[1]['total'] ?? -1) === 8 && $q(OUT, ['version_id' => $V2], ['selection' => $r['selection']['id']])[0] === 404,
   'filtro por selecção (abrir no Explorer o que foi enviado); quem não vê o projecto: 404');
$nj = count($jobs);
[$c, $r] = call(RES, 'ex_send', $VS + ['shas' => [$sha(1), $sha(2)], 'purpose' => 'batch', 'plugin' => 'pkmedia.prepare', 'params' => ['variants' => ['thumb']]]);
ok($c === 200 && count($jobs) === $nj + 1 && end($jobs)['type'] === 'pkmedia.prepare' && $r['job_uuid'], 'lote: preparar derivados pelo caminho do pkmedia (cache incluída)');
[$c, $r] = call(RES, 'ex_send', $VS + ['shas' => [$sha(1)], 'purpose' => 'batch', 'plugin' => 'pkdemo.count']);
ok($c === 200 && end($jobs)['type'] === 'pkdemo.count' && end($jobs)['inputs'][0]['ref'] === $r['selection']['manifest'], 'lote: qualquer plugin assinado recebe o manifesto da selecção');
ok(call(RES, 'ex_send', $VS + ['shas' => [$sha(1)], 'purpose' => 'batch', 'plugin' => 'rm -rf'])[0] === 422, 'lote: nome de plugin inválido → 422 (nunca comandos)');
ok(call(ANN, 'ex_send', $VS + ['shas' => [$sha(1)], 'purpose' => 'batch', 'plugin' => 'pkdemo.count'])[0] === 403, 'lote exige "correr"');

// ── semelhança (embeddings): o servidor calcula, o PK guarda os vizinhos ──
ok(call(ANN, 'ex_embed_create', $VS + ['model' => 'clip-vit-b32'])[0] === 403 && call(RES, 'ex_embed_create', $VS + ['model' => 'a b'])[0] === 422, 'índice exige "correr" e um nome de modelo válido');
[$c, $r] = call(RES, 'ex_embed_create', $VS + ['model' => 'clip-vit-b32', 'k' => 5]);
ok($c === 200 && end($jobs)['type'] === AI_EX_EMBED_PLUGIN && $r['images'] === 10 && $r['index']['status'] === 'queued', 'índice: tarefa pkembed.index com o manifesto das 10 imagens');
$E = $r['index']['id']; $U = end($jobs)['uuid'];
ok(call(VIEW, 'ex_similar', [], $VS + ['index_id' => $E, 'sha256' => $sha(1)])[0] === 409, 'semelhança antes de o índice estar pronto → 409');
$S3["ai-derived/embeddings/$U/out/neighbors.jsonl"] = json_encode(['format' => AI_EX_EMBED_FORMAT, 'model' => 'clip-vit-b32', 'dims' => 512]) . "\n"
    . json_encode(['sha256' => $sha(1), 'nn' => [[$sha(2), 0.93], [$sha(5), 0.81], ['mau', 1]]]) . "\n" . json_encode(['sha256' => $sha(2), 'nn' => [[$sha(1), 0.93]]]) . "\n";
$jobStatus[$U] = 'completed';
[$c, $r] = call(VIEW, 'ex_embed_list', [], $VS);
ok($c === 200 && $r['indexes'][0]['status'] === 'ready' && $r['indexes'][0]['count'] === 2 && $r['indexes'][0]['dims'] === 512, 'índice pronto: vizinhos importados do resultado (em stream)');
[$c, $r] = call(VIEW, 'ex_similar', [], $VS + ['index_id' => $E, 'sha256' => $sha(1)]);
ok($c === 200 && array_column($r['neighbors'], 'sha256') === [$sha(2), $sha(5)], 'semelhança: vizinhos ordenados (entradas inválidas ignoradas)');
ok(($q(VIEW, $VS, ['similar' => ['index_id' => $E, 'sha256' => $sha(1)]])[1]['total'] ?? -1) === 2, 'filtro "semelhantes a": combina com os outros filtros');
ok(call(VIEW, 'ex_similar', [], ['version_id' => $V2, 'index_id' => $E, 'sha256' => $sha(1)])[0] === 404, 'índice de outro âmbito → 404');

echo $fails ? "\n$fails falha(s)\n" : "\nTudo ok\n";
exit($fails ? 1 : 0);

<?php
// Dataset Manager do AI Image: colecções de originais vs datasets lógicos, versões de trabalho e publicadas (manifesto
// imutável no MinIO, simulado), splits sem duplicar imagens, reutilização entre datasets, divisão por grupos (fugas de
// dados), permissões do projecto no servidor e auditoria. Código real (api/aiimage_datasets.php) sobre SQLite em memória.
// Uso: php tests/aiimage/test_datasets.php   (código 0 = tudo ok)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/aiimage_datasets.php';

$fails = 0;
function ok($c, $msg) { global $fails; echo ($c ? 'OK   ' : 'FAIL ') . $msg . "\n"; if (!$c) $fails++; }

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
ai_pj_schema($pdo);
ai_ds_schema($pdo);
ai_ds_schema($pdo);   // idempotente
$pdo->exec("CREATE TABLE aiimg_store_objects (bucket TEXT, okey TEXT, key_hash TEXT, sha256 TEXT, size INT, name TEXT)");
$names = [1 => 'alice', 2 => 'bruno', 3 => 'carla', 4 => 'dani', 5 => 'eva', 6 => 'filipe', 7 => 'gil'];
const ADMIN = 1, OWNER = 2, MGR = 3, RES = 4, ANN = 5, VIEW = 6, OUT = 7;

// MinIO simulado: If-None-Match (nunca substitui), checksum conferido
$S3 = [];
$store = [
    'put' => function ($b, $k, $body, $sha) use (&$S3) {
        if (hash('sha256', $body) !== $sha) return 'checksum';
        if (isset($S3["$b/$k"])) return hash('sha256', $S3["$b/$k"]) === $sha ? null : 'exists';
        $S3["$b/$k"] = $body;
        return null;
    },
    'head' => function ($b, $k) use (&$S3) { return isset($S3["$b/$k"]) ? ['sha256' => hash('sha256', $S3["$b/$k"]), 'size' => strlen($S3["$b/$k"])] : null; },
];
function call(int $uid, string $action, array $in = [], array $get = [], ?string $method = null, ?array $st = null): array {
    global $pdo, $names, $store;
    $m = $method ?? (in_array($action, AI_DS_GET, true) || in_array($action, AI_PJ_GET, true) ? 'GET' : 'POST');
    try {
        $r = in_array($action, AI_PJ_ACTIONS, true) ? ai_pj_api($pdo, $action, $m, $uid, $uid === ADMIN, $names, $in, $get)
                                                    : ai_ds_api($pdo, $action, $m, $uid, $uid === ADMIN, $names, $in, $get, $st ?? $store);
        return [200, $r];
    } catch (AiPjError $e) { return [$e->getCode(), $e->getMessage()]; }
}
$n = fn($sql) => (int)$pdo->query($sql)->fetchColumn();
$audit = fn($a) => $n("SELECT COUNT(*) FROM aiimg_audit WHERE action='$a'");

// ── funções puras ──
ok(ai_ds_template('{campaign}/{site}/{date}/{*}', '2025-vindima/quinta-a/20250912/IMG_1.jpg') === ['campaign' => '2025-vindima', 'site' => 'quinta-a', 'acq_date' => '20250912'], 'modelo de caminho → campanha/local/data');
ok(ai_ds_template_ok('{campaign}/{*}/{video}') && !ai_ds_template_ok('{campanha}/x') && !ai_ds_template_ok('{campaign}/../x'), 'modelo de caminho: campos válidos');
ok(ai_ds_date('20250912') === ['2025-09-12', null] && ai_ds_date('2025/02/30')[1] !== null && ai_ds_date('') === [null, null], 'datas normalizadas e validadas');
[$l, $e] = ai_ds_item_line(['sha256' => str_repeat('A', 64), 'name' => 'x.jpg', 'date' => '2025-01-02', 'frame' => '7', 'video' => "v\x011"]);
ok($e === null && $l['sha256'] === str_repeat('a', 64) && $l['acq_date'] === '2025-01-02' && $l['frame'] === 7 && $l['video'] === 'v1', 'linha de importação normalizada');
foreach ([['sha256' => 'abc'], ['sha256' => str_repeat('a', 64), 'frame' => -1], ['sha256' => str_repeat('a', 64), 'date' => 'ontem'], 'texto',
          ['sha256' => str_repeat('a', 64), 'meta' => ['x' => str_repeat('y', 5000)]]] as $bad)
    ok(ai_ds_item_line($bad)[1] !== null, 'linha recusada: ' . substr(json_encode($bad), 0, 50));
[$o, $e] = ai_ds_ontology(['classes' => [['name' => 'videira', 'color' => '#22AA44'], ['name' => 'cacho', 'parent' => 0], 'folha']]);
ok($e === null && $o['classes'][0] === ['id' => 0, 'name' => 'videira', 'color' => '#22aa44'] && $o['classes'][1]['parent'] === 0 && $o['classes'][2]['id'] === 2, 'ontologia: ids atribuídos, cor, classe-mãe');
foreach ([[['name' => 'a'], ['name' => 'A']], [['name' => 'a', 'parent' => 9]], [['name' => 'a', 'color' => 'red']], [['id' => 1, 'name' => 'a'], ['id' => 1, 'name' => 'b']], [['name' => '']]] as $bad)
    ok(ai_ds_ontology(['classes' => $bad])[1] !== null, 'ontologia recusada: ' . json_encode($bad));
ok(ai_ds_ratios(['train' => 70, 'val' => 15, 'test' => 15])[0]['train'] == 0.7 && ai_ds_ratios(['train' => 0])[1] !== null && ai_ds_ratios(['train' => -1])[1] !== null, 'proporções normalizadas');
ok(ai_ds_group_by('campaign,site')[0] === ['campaign', 'site'] && ai_ds_group_by(['x'])[1] !== null, 'agrupamentos');
$items = [];
foreach (range(1, 100) as $i) $items[$i] = 'g' . intdiv($i - 1, 5);   // 20 grupos de 5
$sp = ai_ds_auto_split($items, ['train' => 0.7, 'val' => 0.15, 'test' => 0.15], 'x');
$byG = [];
foreach ($sp as $id => $s) $byG[$items[$id]][$s] = true;
$cnt = array_count_values($sp);
ok(max(array_map('count', $byG)) === 1, 'divisão automática: cada grupo inteiro num só split');
ok($cnt['train'] === 70 && $cnt['val'] === 15 && $cnt['test'] === 15, 'divisão automática: proporções respeitadas (70/15/15)');
ok(ai_ds_auto_split($items, ['train' => 0.7, 'val' => 0.15, 'test' => 0.15], 'x') === $sp && ai_ds_auto_split($items, ['train' => 0.7, 'val' => 0.15, 'test' => 0.15], 'y') !== $sp, 'determinística pela semente');

// ── projectos e papéis (Projects) ──
[, $r] = call(OWNER, 'project_save', ['name' => 'Vinhas']);
$P1 = $r['id'];
[, $r] = call(MGR, 'project_save', ['name' => 'Olival']);
$P2 = $r['id'];
foreach ([[MGR, 'manager'], [RES, 'researcher'], [ANN, 'annotator'], [VIEW, 'viewer']] as [$u, $role]) call(OWNER, 'project_member', ['id' => $P1, 'user_id' => $u, 'role' => $role]);
ok(in_array('publish', ai_pj_caps('manager', AI_PJ_DEFAULT_PERMS, false), true) && !in_array('publish', ai_pj_caps('researcher', AI_PJ_DEFAULT_PERMS, false), true), 'publicar: gestor sim, investigador não (por omissão)');
ok(!in_array('publish', AI_PJ_ARCHIVED_CAPS, true), 'publicar não existe num projecto arquivado');

// ── originais no ai-raw (índice do Storage) ──
$sha = fn($i) => hash('sha256', "img$i");
$raw = $pdo->prepare("INSERT INTO aiimg_store_objects VALUES ('ai-raw', ?, ?, ?, ?, ?)");
foreach (range(1, 60) as $i) {
    $camp = $i <= 30 ? '2025-vindima' : '2026-poda';
    $site = 'quinta-' . chr(97 + ($i % 3));
    $date = sprintf('202%d09%02d', $i <= 30 ? 5 : 6, 1 + $i % 4);
    $k = ai_st_cas_key($sha($i));
    $raw->execute([$k, hash('sha256', $k), $sha($i), 1000 + $i, "$camp/$site/$date/IMG_$i.jpg"]);
}

// ── colecções ──
ok(call(VIEW, 'collection_save', ['project_id' => $P1, 'name' => 'Vindima'])[0] === 403 && call(ANN, 'collection_save', ['project_id' => $P1, 'name' => 'Vindima'])[0] === 403, 'consulta/anotador não criam colecções');
ok(call(OUT, 'collection_save', ['project_id' => $P1, 'name' => 'X'])[0] === 404, 'quem não é do projecto: 404');
[$c, $r] = call(RES, 'collection_save', ['project_id' => $P1, 'name' => 'Vindima 2025', 'modality' => 'rgb', 'provenance' => ['source' => 'drone DJI', 'license' => 'CC-BY', 'lixo' => 'x']]);
ok($c === 200, 'investigador cria uma colecção');
$C1 = $r['id'];
ok(json_decode($pdo->query("SELECT provenance_json FROM aiimg_collections WHERE id=$C1")->fetchColumn(), true) === ['source' => 'drone DJI', 'license' => 'CC-BY'], 'proveniência: só campos conhecidos');
ok(call(RES, 'collection_save', ['project_id' => $P1, 'name' => 'vindima 2025'])[0] === 409 && call(RES, 'collection_save', ['project_id' => $P1, 'name' => 'Y', 'modality' => 'raio-x'])[0] === 422, 'nome repetido / modalidade desconhecida');
[$c, $r] = call(RES, 'collection_import', ['id' => $C1, 'mode' => 'store', 'prefix' => '2025-vindima/', 'template' => '{campaign}/{site}/{date}/{*}']);
ok($c === 200 && $r['added'] === 30 && $r['rejected'] === 0, 'importar do índice do Storage por prefixo (30 originais)');
$it = $pdo->query("SELECT * FROM aiimg_items WHERE collection_id=$C1 AND name LIKE '%/IMG_1.jpg'")->fetch();
ok($it['campaign'] === '2025-vindima' && str_starts_with($it['site'], 'quinta-') && preg_match('/^2025-09-0\d$/', $it['acq_date']) && $it['size'] == 1001 && str_ends_with($it['name'], 'IMG_1.jpg'), 'campanha/local/data do caminho; tamanho e nome do índice');
ok(call(RES, 'collection_import', ['id' => $C1, 'mode' => 'store', 'prefix' => '2025-vindima/'])[1]['added'] === 0, 'importar outra vez não duplica');
$lines = [json_encode(['type' => 'pk-aiimage-dataset']), json_encode(['sha256' => $sha(31), 'video' => 'voo-1', 'frame' => 1]), json_encode(['sha256' => $sha(32), 'video' => 'voo-1', 'frame' => 2]),
          json_encode(['sha256' => hash('sha256', 'nao-existe')]), '{mau', json_encode(['sha256' => $sha(33)])];
[$c, $r] = call(RES, 'collection_import', ['id' => $C1, 'lines' => implode("\n", $lines), 'defaults' => ['campaign' => '2026-poda', 'site' => 'quinta-z']]);
ok($c === 200 && $r['added'] === 3 && $r['rejected'] === 2 && count($r['errors']) === 2 && str_contains(implode(' ', $r['errors']), 'ai-raw'), 'importar JSONL: só originais que existem no ai-raw; cabeçalho ignorado; erros por linha');
ok($n("SELECT COUNT(*) FROM aiimg_items WHERE collection_id=$C1 AND campaign='2026-poda' AND site='quinta-z'") === 3 && $n("SELECT COUNT(*) FROM aiimg_items WHERE video='voo-1'") === 2, 'valores por omissão e vídeo/frame');
ok(call(RES, 'collection_import', ['id' => $C1, 'mode' => 'store', 'prefix' => '', 'template' => '{pasta}'])[0] === 422, 'modelo inválido recusado');
[, $r] = call(MGR, 'collection_save', ['project_id' => $P2, 'name' => 'Olival 2026']);
$C2 = $r['id'];
[$c, $r] = call(MGR, 'collection_import', ['id' => $C2, 'mode' => 'store', 'prefix' => '2026-poda/', 'template' => '{campaign}/{site}/{date}']);
ok($c === 200 && $r['added'] === 30, 'a mesma imagem pode estar noutra colecção (outro projecto) — referência, sem cópia');
ok($n("SELECT COUNT(DISTINCT sha256) FROM aiimg_items") === 60 && $n("SELECT COUNT(*) FROM aiimg_items") === 63, '63 referências para 60 originais');
[$c, $r] = call(VIEW, 'collection_get', [], ['id' => $C1, 'filter' => json_encode(['site' => 'quinta-a'])]);
ok($c === 200 && $r['total'] === 10 && !$r['collection']['can_edit'] && count($r['facets']['campaign']) === 2, 'consulta vê a colecção, com filtro e facetas');
ok(call(VIEW, 'collection_get', [], ['id' => $C2])[0] === 404, 'colecção de outro projecto: 404');
[$c, $r] = call(RES, 'collection_items_meta', ['id' => $C1, 'filter' => ['q' => 'IMG_3'], 'set' => ['sequence' => 'seq-3']]);
ok($c === 200 && $r['updated'] === 5 /* IMG_3, IMG_30..33 */, 'alterar o agrupamento de vários itens');
ok(call(RES, 'collection_items_meta', ['id' => $C1, 'set' => ['acq_date' => 'x']])[0] === 422 && call(RES, 'collection_items_meta', ['id' => $C1, 'set' => ['sha256' => 'x']])[0] === 422, 'campos/valores inválidos recusados');

// ── datasets lógicos ──
$ont = ['classes' => [['name' => 'videira'], ['name' => 'cacho', 'parent' => 0, 'color' => '#aa0044']]];
ok(call(ANN, 'dataset_save', ['project_id' => $P1, 'name' => 'Cachos'])[0] === 403, 'anotador não cria datasets');
[$c, $r] = call(RES, 'dataset_save', ['project_id' => $P1, 'name' => 'Cachos', 'description' => 'detecção', 'modality' => 'rgb', 'tags' => 'uva, deteção',
                                      'provenance' => ['source' => 'Vindima 2025'], 'ontology' => $ont]);
ok($c === 200, 'investigador cria um dataset (nome, descrição, projecto, modalidade, etiquetas, proveniência, ontologia)');
$D1 = $r['id'];
$d = $pdo->query("SELECT * FROM aiimg_datasets WHERE id=$D1")->fetch();
ok((int)$d['owner_id'] === RES && json_decode($d['ontology_json'], true)['classes'][1]['parent'] === 0, 'proprietário = quem cria; ontologia guardada');
$asset = $pdo->query("SELECT * FROM aiimg_assets WHERE id=" . (int)$d['asset_id'])->fetch();
ok($asset && $asset['kind'] === 'dataset' && $asset['bucket'] === 'ai-datasets' && $asset['okey'] === "datasets/$D1/" && $n("SELECT COUNT(*) FROM aiimg_project_refs WHERE asset_id={$asset['id']} AND mode='home'") === 1, 'registado no Projects (referência do projecto)');
$drafts = $pdo->query("SELECT * FROM aiimg_ds_versions WHERE dataset_id=$D1")->fetchAll();
ok(count($drafts) === 1 && $drafts[0]['status'] === 'draft' && $drafts[0]['number'] === null, 'nasce com uma versão de trabalho');
$V = (int)$drafts[0]['id'];
ok(call(RES, 'dataset_save', ['project_id' => $P1, 'name' => 'cachos'])[0] === 409 && call(RES, 'dataset_save', ['project_id' => $P1, 'name' => 'Z', 'ontology' => ['classes' => [['name' => 'a'], ['name' => 'a']]]])[0] === 422, 'nome repetido / ontologia inválida');
ok(call(RES, 'dataset_save', ['id' => $D1, 'name' => 'Cachos', 'owner_id' => ANN])[0] === 403, 'mudar o proprietário exige editar o projecto (gestor)');
ok(call(MGR, 'dataset_save', ['id' => $D1, 'name' => 'Cachos', 'description' => 'detecção', 'modality' => 'rgb', 'tags' => 'uva, deteção', 'provenance' => ['source' => 'Vindima 2025'], 'ontology' => $ont, 'owner_id' => MGR])[0] === 200
   && (int)$pdo->query("SELECT owner_id FROM aiimg_datasets WHERE id=$D1")->fetchColumn() === MGR, 'gestor muda o proprietário');
ok(call(VIEW, 'ds_draft_create', ['dataset_id' => $D1])[0] === 403, 'consulta não cria versões');
ok(call(RES, 'ds_draft_create', ['dataset_id' => $D1])[0] === 409, 'só uma versão de trabalho de cada vez');

// ── versão de trabalho: membros e splits (sem duplicar imagens) ──
[$c, $r] = call(RES, 'ds_members_add', ['version_id' => $V, 'filter' => ['collection_id' => $C1, 'campaign' => '2025-vindima']]);
ok($c === 200 && $r['added'] === 30 && $r['counts']['none'] === 30, 'acrescentar imagens de uma colecção por filtro (campanha)');
ok(call(RES, 'ds_members_add', ['version_id' => $V, 'filter' => ['collection_id' => $C1, 'campaign' => '2025-vindima']])[1]['added'] === 0, 'acrescentar outra vez não duplica');
ok(call(RES, 'ds_members_add', ['version_id' => $V, 'filter' => ['collection_id' => $C2]])[0] === 404, 'colecção de um projecto onde não está: 404');
ok(call(ANN, 'ds_members_add', ['version_id' => $V, 'filter' => ['collection_id' => $C1]])[0] === 403, 'anotador não altera a versão');
call(RES, 'ds_members_add', ['version_id' => $V, 'filter' => ['collection_id' => $C1, 'video' => 'voo-1'], 'split' => 'train']);
$before = $n("SELECT COUNT(*) FROM aiimg_items");
[$c, $r] = call(RES, 'ds_split_auto', ['version_id' => $V, 'ratios' => ['train' => 70, 'val' => 15, 'test' => 15], 'group_by' => ['site', 'acq_date'], 'seed' => 's1']);
ok($c === 200 && $r['assigned'] === 32 && $r['counts']['none'] === 0 && $r['counts']['total'] === 32, 'divisão automática por local+data');
ok($r['leakage']['combo']['groups'] === 0 && !$r['leakage']['blocking'], 'sem fugas pelo agrupamento escolhido');
ok($n("SELECT COUNT(*) FROM aiimg_items") === $before && $n("SELECT COUNT(*) FROM aiimg_ds_members WHERE version_id=$V") === 32, 'splits são atributos das referências — nenhuma imagem duplicada');
$g = $pdo->query("SELECT i.site, i.acq_date, COUNT(DISTINCT m.split) AS n FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=$V GROUP BY i.site, i.acq_date")->fetchAll();
ok(max(array_column($g, 'n')) == 1, 'cada (local, data) só num split');
$one = (int)$pdo->query("SELECT m.item_id FROM aiimg_ds_members m WHERE m.version_id=$V AND m.split='train' LIMIT 1")->fetchColumn();
[$c, $r] = call(RES, 'ds_split_set', ['version_id' => $V, 'filter' => ['item_ids' => [$one]], 'to' => 'test']);
[, $vg] = call(RES, 'ds_version_get', [], ['id' => $V]);
ok($c === 200 && $r['changed'] === 1 && $vg['leakage']['blocking'] && $vg['leakage']['combo']['groups'] >= 1, 'mover uma imagem cria uma fuga (o mesmo local+data em dois splits)');
ok(call(MGR, 'ds_publish', ['version_id' => $V])[0] === 409, 'publicar recusado com fugas de dados');
call(RES, 'ds_split_auto', ['version_id' => $V, 'ratios' => ['train' => 70, 'val' => 15, 'test' => 15], 'group_by' => ['site', 'acq_date'], 'seed' => 's1']);
[, $vg] = call(VIEW, 'ds_version_get', [], ['id' => $V, 'filter' => json_encode(['split' => 'val'])]);
ok(!$vg['leakage']['blocking'] && $vg['total'] === $vg['counts']['val'] && $vg['items'][0]['split'] === 'val' && $vg['items'][0]['collection'] === 'Vindima 2025', 'consulta vê a versão, filtrada por split');
ok(call(RES, 'ds_publish', ['version_id' => $V])[0] === 403, 'investigador não publica (por omissão)');
ok(call(MGR, 'ds_publish', ['version_id' => $V], [], null, [])[0] === 409, 'sem MinIO configurado não publica');
ok(empty($S3), 'nada escrito no MinIO');

// ── publicar: manifesto imutável ──
[$c, $r] = call(MGR, 'ds_publish', ['version_id' => $V, 'notes' => 'primeira']);
ok($c === 200 && $r['number'] === 1 && $r['manifest_key'] === "datasets/$D1/v1/manifest.jsonl" && $r['ref'] === "s3:ai-datasets/datasets/$D1/v1/manifest.jsonl", 'gestor publica a v1');
$body = $S3["ai-datasets/datasets/$D1/v1/manifest.jsonl"] ?? '';
$ls = array_values(array_filter(explode("\n", $body)));
$h = json_decode($ls[0], true);
ok($h['type'] === 'pk-aiimage-dataset' && $h['version'] === 1 && $h['items'] === 32 && $h['dataset']['name'] === 'Cachos' && $h['ontology']['classes'][1]['name'] === 'cacho'
   && $h['group_by'] === ['site', 'acq_date'] && !isset($h['sha256']), 'cabeçalho: dataset, versão, ontologia, proveniência, agrupamento (sem sha256 → o agente ignora-o)');
$rows = array_map(fn($l) => json_decode($l, true), array_slice($ls, 1));
$shas = array_column($rows, 'sha256');
$sorted = $shas; sort($sorted);
ok(count($rows) === 32 && $shas === $sorted, 'uma linha por imagem, ordenada por SHA-256');
ok($rows[0]['path'] === $rows[0]['split'] . '/' . $rows[0]['sha256'] . '.jpg' && isset($rows[0]['size'], $rows[0]['site'], $rows[0]['acq_date'], $rows[0]['collection']), 'linha: path <split>/<sha>.jpg, size, split e agrupamento (formato do agente)');
ok(hash('sha256', $body) === $r['manifest_sha256'], 'SHA-256 do manifesto guardado');
$v1 = $pdo->query("SELECT * FROM aiimg_ds_versions WHERE id=$V")->fetch();
ok($v1['status'] === 'published' && (int)$v1['item_count'] === 32 && $v1['published_by'] == MGR, 'versão publicada (estado, contagem, quem)');
$V2 = (int)$r['draft_id'];
ok($n("SELECT COUNT(*) FROM aiimg_ds_members WHERE version_id=$V2") === 32 && $n("SELECT COUNT(*) FROM aiimg_ds_versions WHERE dataset_id=$D1 AND status='draft'") === 1, 'nova versão de trabalho criada a partir da publicada');
ok($pdo->query("SELECT version FROM aiimg_assets WHERE id={$asset['id']}")->fetchColumn() === 'v1', 'registo do Projects aponta para o manifesto da última versão');
foreach ([['ds_members_add', ['filter' => ['collection_id' => $C1]]], ['ds_members_remove', []], ['ds_split_set', ['to' => 'val']], ['ds_split_auto', ['ratios' => ['train' => 1]]],
          ['ds_publish', []], ['ds_draft_discard', []]] as [$a, $x])
    ok(call(ADMIN, $a, ['version_id' => $V] + $x)[0] === 409, "versão publicada imutável: $a recusado (até ao administrador)");
ok($n("SELECT COUNT(*) FROM aiimg_ds_members WHERE version_id=$V") === 32, 'membros da v1 intactos');
[$c, $r] = call(RES, 'collection_items_meta', ['id' => $C1, 'set' => ['site' => 'outro']]);
ok($c === 200 && $r['locked'] === 32 && $r['updated'] === 1 && $n("SELECT COUNT(*) FROM aiimg_items WHERE site='outro'") === 1, 'agrupamento de itens em versões publicadas fica fixo (só o que não está publicado muda)');
call(RES, 'collection_items_meta', ['id' => $C1, 'set' => ['site' => 'quinta-z'], 'filter' => ['site' => 'outro']]);
[$c, $r] = call(RES, 'collection_items_remove', ['id' => $C1]);
ok($c === 200 && $r['locked'] === 32 && $r['removed'] === 1 && $n("SELECT COUNT(*) FROM aiimg_items WHERE collection_id=$C1") === 32, 'itens em versões publicadas não se retiram da colecção');
[$c, $r] = call(VIEW, 'ds_verify', ['version_id' => $V]);
ok($c === 200 && $r['ok'] && $r['db'] && $r['store'], 'verificar: BD e MinIO correspondem ao manifesto');
[$c, $r] = call(VIEW, 'ds_manifest', [], ['version_id' => $V]);
ok($c === 200 && $r['__raw'] === $body && str_ends_with($r['filename'], '-v1-manifest.jsonl'), 'descarregar o manifesto (regenerado = publicado, byte a byte)');
$S3["ai-datasets/datasets/$D1/v1/manifest.jsonl"] .= "x";
ok(call(VIEW, 'ds_verify', ['version_id' => $V])[1]['store'] === false, 'verificar detecta um manifesto alterado no MinIO');
$S3["ai-datasets/datasets/$D1/v1/manifest.jsonl"] = $body;
$pdo->exec("UPDATE aiimg_ds_members SET split='val' WHERE version_id=$V AND item_id=(SELECT MIN(item_id) FROM aiimg_ds_members WHERE version_id=$V AND split='train')");
ok(call(VIEW, 'ds_verify', ['version_id' => $V])[1]['db'] === false && call(VIEW, 'ds_manifest', [], ['version_id' => $V])[0] === 409, 'verificar detecta a BD alterada por fora');
$pdo->exec("UPDATE aiimg_ds_members SET split='train' WHERE version_id=$V AND item_id=(SELECT MIN(item_id) FROM aiimg_ds_members WHERE version_id=$V AND split='val' AND item_id NOT IN (SELECT item_id FROM aiimg_ds_members WHERE version_id=$V2 AND split='val'))");
ok(call(VIEW, 'ds_verify', ['version_id' => $V])[1]['ok'], 'reposto');

// ── v2: retirar imagens; chave já existente no MinIO avança o número; sem split não publica ──
call(RES, 'ds_members_remove', ['version_id' => $V2, 'filter' => ['split' => 'test']]);
call(RES, 'ds_members_add', ['version_id' => $V2, 'filter' => ['collection_id' => $C1, 'campaign' => '2025-vindima']]);
ok(call(MGR, 'ds_publish', ['version_id' => $V2])[0] === 409, 'imagens sem split: publicar recusado');
call(RES, 'ds_split_auto', ['version_id' => $V2, 'ratios' => ['train' => 80, 'val' => 20, 'test' => 0], 'group_by' => ['video'], 'only_unassigned' => true]);
[, $vg] = call(RES, 'ds_version_get', [], ['id' => $V2]);
ok($vg['counts']['none'] === 0 && $vg['counts']['test'] === 0, 'divisão só dos que faltam (os já atribuídos ficam)');
$S3["ai-datasets/datasets/$D1/v2/manifest.jsonl"] = 'lixo de uma publicação interrompida';
[$c, $r] = call(MGR, 'ds_publish', ['version_id' => $V2]);
ok($c === 200 && $r['number'] === 3 && $S3["ai-datasets/datasets/$D1/v2/manifest.jsonl"] === 'lixo de uma publicação interrompida', 'If-None-Match: o objecto existente não é substituído; publica como v3');
$V3d = (int)$r['draft_id'];

// ── fuga aceite explicitamente ──
$one = (int)$pdo->query("SELECT item_id FROM aiimg_ds_members WHERE version_id=$V3d AND split='train' LIMIT 1")->fetchColumn();
$site = $pdo->query("SELECT site FROM aiimg_items WHERE id=$one")->fetchColumn();
call(RES, 'ds_split_set', ['version_id' => $V3d, 'filter' => ['item_ids' => [$one]], 'to' => 'val']);
[, $vg] = call(RES, 'ds_version_get', [], ['id' => $V3d]);
if (!$vg['leakage']['blocking']) { call(RES, 'ds_split_auto', ['version_id' => $V3d, 'ratios' => ['train' => 50, 'val' => 50], 'group_by' => [], 'seed' => 'q']); }
$pdo->exec("UPDATE aiimg_ds_versions SET group_by='site' WHERE id=$V3d");
[, $vg] = call(RES, 'ds_version_get', [], ['id' => $V3d]);
ok($vg['leakage']['blocking'], 'fuga por local detectada');
ok(call(MGR, 'ds_publish', ['version_id' => $V3d])[0] === 409, 'recusado sem aceitação');
[$c, $r] = call(MGR, 'ds_publish', ['version_id' => $V3d, 'accept_leakage' => true, 'notes' => 'fuga conhecida']);
$hdr = json_decode(explode("\n", $S3["ai-datasets/" . $r['manifest_key']])[0], true);
ok($c === 200 && $hdr['leakage_accepted'] === true && str_contains($pdo->query("SELECT detail FROM aiimg_audit WHERE action='dataset.publish' ORDER BY id DESC LIMIT 1")->fetchColumn(), 'leakage_accepted'), 'publicar aceitando a fuga: fica no manifesto e na auditoria');

// ── reutilizar imagens noutro dataset; o mesmo original em dois splits (imagem igual) ──
[, $r] = call(RES, 'dataset_save', ['project_id' => $P1, 'name' => 'Videiras']);
$D2 = $r['id'];
$V4 = (int)$pdo->query("SELECT id FROM aiimg_ds_versions WHERE dataset_id=$D2")->fetchColumn();
[$c, $r] = call(RES, 'ds_members_add', ['version_id' => $V4, 'from_version_id' => $V, 'keep_split' => true]);
ok($c === 200 && $r['added'] === 32 && $r['counts']['train'] > 0, 'reutilizar as imagens (e splits) de uma versão publicada noutro dataset');
ok(call(RES, 'ds_members_add', ['version_id' => $V4, 'from_version_id' => (int)$pdo->query("SELECT id FROM aiimg_ds_versions WHERE dataset_id=$D1 AND status='draft'")->fetchColumn()])[0] === 409, 'só de versões publicadas');
[$c, $r] = call(RES, 'ds_split_auto', ['version_id' => $V4, 'ratios' => ['train' => 60, 'val' => 20, 'test' => 20], 'group_by' => ['site', 'video']]);
$g = $pdo->query("SELECT i.site, COUNT(DISTINCT m.split) AS n FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=$V4 GROUP BY i.site, i.video")->fetchAll();
ok($c === 200 && $r['without_group'] === 0 && $r['leakage']['combo']['ungrouped'] === 0 && max(array_column($g, 'n')) == 1 && count($g) >= 3,
   'agrupar por local+vídeo: imagens sem vídeo agrupam-se pelo local (campo vazio = mais um valor, não imagens soltas)');
ok($n("SELECT COUNT(DISTINCT item_id) FROM aiimg_ds_members") === $n("SELECT COUNT(DISTINCT item_id) FROM aiimg_ds_members WHERE version_id=$V"), 'mesmos itens, nenhuma imagem nova');

// ── partilhar com outro projecto (Projects): só leitura ──
ok(call(MGR, 'ds_overview')[1]['datasets'][0]['shared'] === false, 'gestor vê os datasets do projecto');
ok(call(OWNER, 'asset_share', ['asset_id' => (int)$asset['id'], 'project_id' => $P2])[0] === 404, 'partilhar exige estar nos dois projectos');
call(MGR, 'project_member', ['id' => $P2, 'user_id' => OWNER, 'role' => 'researcher']);
call(MGR, 'project_member', ['id' => $P2, 'user_id' => OUT, 'role' => 'viewer']);
ok(call(OWNER, 'asset_share', ['asset_id' => (int)$asset['id'], 'project_id' => $P2])[0] === 200, 'partilhado pelo Projects com o Olival');
[$c, $r] = call(OUT, 'ds_overview');
$sh = array_values(array_filter($r['datasets'], fn($x) => $x['id'] === $D1));
ok($sh && $sh[0]['shared'] && $sh[0]['via'] === 'Olival' && $sh[0]['latest']['number'] === 4, 'membro do Olival vê o dataset partilhado (última v4)');
[$c, $r] = call(OUT, 'dataset_get', [], ['id' => $D1]);
ok($c === 200 && $r['dataset']['caps'] === ['view'] && $r['dataset']['via'] === 'Olival', 'só leitura via partilha');
ok(call(OUT, 'ds_manifest', [], ['version_id' => $V])[0] === 200 && call(OUT, 'collection_get', [], ['id' => $C1])[0] === 404, 'lê os manifestos, não as colecções do projecto de origem');
ok(call(OUT, 'ds_split_set', ['version_id' => (int)$pdo->query("SELECT id FROM aiimg_ds_versions WHERE dataset_id=$D1 AND status='draft'")->fetchColumn(), 'to' => 'val'])[0] === 403, 'alterar via partilha: 403');
ok(call(OUT, 'dataset_get', [], ['id' => $D2])[0] === 404, 'dataset não partilhado: 404');
[, $r] = call(VIEW, 'dataset_get', [], ['id' => $D1]);
ok($r['dataset']['shared_with'] === ['Olival'] && count($r['versions']) === 4 && $r['versions'][0]['status'] === 'draft', 'origem: com quem está partilhado e histórico de versões');

// ── apagar ──
ok(call(MGR, 'dataset_delete', ['id' => $D1, 'confirm' => 'Cachos'])[0] === 409, 'dataset com versões publicadas não se apaga');
ok(call(RES, 'dataset_delete', ['id' => $D2, 'confirm' => 'Videiras'])[0] === 403, 'investigador não apaga datasets');
ok(call(MGR, 'dataset_delete', ['id' => $D2, 'confirm' => 'x'])[0] === 422, 'confirmação pelo nome');
$items0 = $n("SELECT COUNT(*) FROM aiimg_items");
ok(call(MGR, 'dataset_delete', ['id' => $D2, 'confirm' => 'Videiras'])[0] === 200 && $n("SELECT COUNT(*) FROM aiimg_datasets WHERE id=$D2") === 0
   && $n("SELECT COUNT(*) FROM aiimg_ds_members WHERE version_id=$V4") === 0 && $n("SELECT COUNT(*) FROM aiimg_items") === $items0, 'apagar dataset sem publicações: só registos (imagens e colecções ficam)');
// colecções: só registos, nunca as de versões publicadas
[$c, $r] = call(MGR, 'collection_delete', ['id' => $C1, 'confirm' => $pdo->query("SELECT name FROM aiimg_collections WHERE id=$C1")->fetchColumn()]);
ok($c === 409 && str_contains($r, 'publicadas') && str_contains($r, 'Cachos') && $n("SELECT COUNT(*) FROM aiimg_collections WHERE id=$C1") === 1, 'colecção com imagens em versões publicadas não se apaga (diz quais)');
[, $r] = call(MGR, 'collection_save', ['project_id' => $P1, 'name' => 'Para apagar']);
$CX = $r['id'];
$pdo->exec("INSERT INTO aiimg_items (collection_id, sha256, size, name, created_at) VALUES ($CX, '" . str_repeat('ab', 32) . "', 10, 'x.jpg', '2026-01-01 00:00:00')");
$dv = (int)$pdo->query("SELECT id FROM aiimg_ds_versions WHERE dataset_id=$D1 AND status='draft'")->fetchColumn();
$m0 = $n("SELECT COUNT(*) FROM aiimg_ds_members WHERE version_id=$dv");
call(MGR, 'ds_members_add', ['version_id' => $dv, 'filter' => ['collection_id' => $CX]]);
ok(call(RES, 'collection_delete', ['id' => $CX, 'confirm' => 'Para apagar'])[0] === 403 && call(OUT, 'collection_delete', ['id' => $CX, 'check' => true])[0] === 404
   && !call(RES, 'collection_get', [], ['id' => $CX])[1]['collection']['can_delete'], 'colecção: o investigador não apaga; de fora nem a vê');
[$c, $r] = call(MGR, 'collection_delete', ['id' => $CX, 'check' => true]);
ok($c === 200 && $r === ['blocks' => [], 'drafts' => [['name' => '«Cachos»', 'items' => 1]], 'items' => 1] && $n("SELECT COUNT(*) FROM aiimg_items WHERE collection_id=$CX") === 1, 'colecção: ver o que implica não apaga nada');
ok(call(MGR, 'collection_delete', ['id' => $CX, 'confirm' => 'x'])[0] === 422, 'colecção: confirmação pelo nome');
$files = count($S3);
ok(call(MGR, 'collection_delete', ['id' => $CX, 'confirm' => 'Para apagar'])[0] === 200 && $n("SELECT COUNT(*) FROM aiimg_collections WHERE id=$CX") === 0 && $n("SELECT COUNT(*) FROM aiimg_items") === $items0
   && $n("SELECT COUNT(*) FROM aiimg_ds_members WHERE version_id=$dv") === $m0 && count($S3) === $files && $n("SELECT COUNT(*) FROM aiimg_audit WHERE action='collection.delete'") === 1,
   'colecção apagada: saem os registos e as entradas da versão de trabalho; ficheiros intactos; fica no histórico');
call(OWNER, 'project_archive', ['id' => $P1, 'archived' => true]);
ok(call(MGR, 'ds_split_set', ['version_id' => (int)$pdo->query("SELECT id FROM aiimg_ds_versions WHERE dataset_id=$D1 AND status='draft'")->fetchColumn(), 'to' => 'val'])[0] === 403
   && call(MGR, 'collection_save', ['id' => $C1, 'name' => 'x'])[0] === 403 && call(VIEW, 'dataset_get', [], ['id' => $D1])[0] === 200, 'projecto arquivado: só leitura');
call(OWNER, 'project_archive', ['id' => $P1, 'archived' => false]);

// ── auditoria ──
foreach (['collection.create', 'collection.import', 'collection.meta', 'collection.remove', 'dataset.create', 'dataset.update', 'dataset.add', 'dataset.autosplit', 'dataset.split',
          'dataset.remove', 'dataset.publish', 'dataset.delete'] as $a)
    ok($audit($a) > 0, "auditoria: $a");
ok($n("SELECT COUNT(*) FROM aiimg_audit WHERE action='denied' AND ok=0") >= 8, 'recusas registadas na auditoria');
ok(call(VIEW, 'ds_publish', ['version_id' => $V], [], 'GET')[0] === 405, 'alterações só por POST');
ok(count(array_intersect(AI_DS_ACTIONS, AI_PJ_ACTIONS)) === 0, 'acções do Dataset Manager não colidem com as do Projects');

echo $fails ? "\n$fails FALHA(S)\n" : "\nTudo ok\n";
exit($fails ? 1 : 0);

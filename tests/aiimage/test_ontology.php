<?php
// Testes do gestor de ontologias, correspondências, cobertura das anotações e datasets agregados (api/aiimage_ontology.php)
// sobre SQLite em memória: php tests/aiimage/test_ontology.php
// Regras verificadas: as propostas nunca se aplicam sem decisão humana (nem por ids iguais); a ausência de anotação nunca
// é ausência de objectos; as anotações e classes originais não mudam; um agregado referencia imagens sem as copiar.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/aiimage_ontology.php';
require __DIR__ . '/../../api/aiimage_io.php';

$fails = 0;
function ok($c, $msg) { global $fails; echo ($c ? 'OK   ' : 'FAIL ') . $msg . "\n"; if (!$c) $fails++; }

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
ai_pj_schema($pdo);
ai_ds_schema($pdo);
ai_an_schema($pdo);
ai_io_schema($pdo);
ai_on_schema($pdo);
ai_on_schema($pdo);   // idempotente
$pdo->exec("CREATE TABLE aiimg_store_objects (bucket TEXT, okey TEXT, key_hash TEXT, sha256 TEXT, size INT, name TEXT)");
$pdo->exec("CREATE TABLE aiimg_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT, type TEXT, name TEXT, params_json TEXT, inputs_json TEXT, outputs_json TEXT, server_id INT,
            status TEXT DEFAULT 'queued', progress_json TEXT, error TEXT, result_json TEXT, created_by INT, created_at TEXT, started_at TEXT, ended_at TEXT)");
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
    'get' => function ($b, $k) use (&$S3) { return $S3["$b/$k"] ?? null; },
    'head' => function ($b, $k) use (&$S3) { return isset($S3["$b/$k"]) ? ['sha256' => hash('sha256', $S3["$b/$k"]), 'size' => strlen($S3["$b/$k"])] : ['sha256' => null, 'size' => -1]; },
];
$jobs = [];
$deps = ['store' => $store, 'job' => function (array $spec) use (&$jobs) { $jobs[] = $spec; return ['ok' => true, 'uuid' => $spec['uuid'], 'warning' => null]; }, 's3list' => fn() => ['error' => 'x', 'code' => 404]];
function call(int $uid, string $action, array $in = [], array $get = []): array {
    global $pdo, $names, $store, $deps;
    try {
        if (in_array($action, AI_PJ_ACTIONS, true)) $r = ai_pj_api($pdo, $action, in_array($action, AI_PJ_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get);
        elseif (in_array($action, AI_DS_ACTIONS, true)) $r = ai_ds_api($pdo, $action, in_array($action, AI_DS_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get, $store);
        elseif (in_array($action, AI_AN_ACTIONS, true)) $r = ai_an_api($pdo, $action, in_array($action, AI_AN_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get, $store);
        elseif (in_array($action, AI_IO_ACTIONS, true)) $r = ai_io_api($pdo, $action, in_array($action, AI_IO_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get, $deps);
        else $r = ai_on_api($pdo, $action, in_array($action, AI_ON_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get);
        return [200, $r];
    } catch (AiAnInvalid $e) { return [$e->getCode(), $e->errors]; }
    catch (AiPjError $e) { return [$e->getCode(), $e->getMessage()]; }
}
$n = fn($sql) => (int)$pdo->query($sql)->fetchColumn();
$cls = fn(array $doc) => array_column($doc['classes'], null, 'id');

// ── validador da ontologia ──
$V = fn($o) => ai_ds_ontology($o);
[$o, $e] = $V(['classes' => [['id' => 0, 'name' => 'planta'], ['id' => 1, 'name' => 'folha', 'parent' => 0, 'aliases' => ['leaf', 'Leaf'], 'synonyms' => ['folíolo'],
                              'attributes' => [['name' => 'estado', 'type' => 'enum', 'values' => ['sã', 'doente']], ['name' => 'area_cm2', 'type' => 'float'], ['name' => 'visivel', 'type' => 'bool', 'required' => true]]],
                             ['id' => 2, 'name' => 'objeto desconhecido', 'role' => 'unknown'], ['id' => 3, 'name' => 'não avaliar', 'role' => 'ignore']],
               'relations' => [['from' => 1, 'type' => 'part_of', 'to' => 0], ['from' => 1, 'type' => 'excludes', 'to' => 3, 'note' => 'x']]]);
$c1 = $o ? $cls($o) : [];
ok(!$e && $c1[1]['parent'] === 0 && $c1[1]['aliases'] === ['leaf'] && $c1[1]['synonyms'] === ['folíolo'] && count($c1[1]['attributes']) === 3 && $c1[1]['attributes'][0]['values'] === ['sã', 'doente']
   && $c1[2]['role'] === 'unknown' && !isset($c1[0]['role']) && count($o['relations']) === 2, 'ontologia: hierarquia, aliases (sem repetidos), sinónimos, atributos tipados, papéis e relações ' . $e);
foreach ([
    'ciclo' => ['classes' => [['id' => 0, 'name' => 'a', 'parent' => 1], ['id' => 1, 'name' => 'b', 'parent' => 0]]],
    'alias = nome de outra' => ['classes' => [['id' => 0, 'name' => 'a', 'aliases' => ['B']], ['id' => 1, 'name' => 'b']]],
    'alias repetido' => ['classes' => [['id' => 0, 'name' => 'a', 'aliases' => ['x']], ['id' => 1, 'name' => 'b', 'aliases' => ['x']]]],
    'sinónimo = alias de outra' => ['classes' => [['id' => 0, 'name' => 'a', 'synonyms' => ['x']], ['id' => 1, 'name' => 'b', 'aliases' => ['x']]]],
    'enum sem valores' => ['classes' => [['id' => 0, 'name' => 'a', 'attributes' => [['name' => 'e', 'type' => 'enum']]]]],
    'tipo de atributo' => ['classes' => [['id' => 0, 'name' => 'a', 'attributes' => [['name' => 'e', 'type' => 'date']]]]],
    'papel' => ['classes' => [['id' => 0, 'name' => 'a', 'role' => 'background']]],
    'relação com classe inexistente' => ['classes' => [['id' => 0, 'name' => 'a']], 'relations' => [['from' => 0, 'type' => 'part_of', 'to' => 9]]],
    'tipo de relação' => ['classes' => [['id' => 0, 'name' => 'a'], ['id' => 1, 'name' => 'b']], 'relations' => [['from' => 0, 'type' => 'eats', 'to' => 1]]],
    'mãe inexistente' => ['classes' => [['id' => 0, 'name' => 'a', 'parent' => 7]]],
] as $why => $bad) ok($V($bad)[1] !== null, "ontologia recusada: $why");
ok($V(['classes' => [['id' => 0, 'name' => 'a']]])[0] === ['classes' => [['id' => 0, 'name' => 'a']]], 'ontologia simples continua igual (sem campos acrescentados)');

// ── normalização e propostas ──
ok(ai_on_norm('Míldios-Iniciais') === 'mildio inicial' && ai_on_norm('Leaves') === 'leave' && ai_on_norm('Limões') === 'limao' && ai_on_norm('ÓCULOS 3D') === 'oculo 3d', 'normalização: minúsculas, sem acentos nem pontuação, singular aproximado');
$P = ai_on_propose([0 => ['id' => 0, 'name' => 'Míldio'], 1 => ['id' => 1, 'name' => 'grape leaf'], 2 => ['id' => 2, 'name' => 'xyz'], 3 => ['id' => 3, 'name' => 'Oidium']],
                   [0 => ['id' => 0, 'name' => 'folha', 'aliases' => ['leaf']], 1 => ['id' => 1, 'name' => 'mildio'], 2 => ['id' => 2, 'name' => 'oídio', 'synonyms' => ['oidium']]]);
ok($P[0]['target'] === 1 && $P[0]['relation'] === 'exact' && $P[0]['score'] === 1.0 && $P[1]['target'] === 0 && $P[1]['relation'] === 'narrower' && $P[2]['target'] === null && $P[2]['relation'] === 'unknown'
   && $P[3]['target'] === 2 && $P[3]['reasons'] === ['sinónimo'], 'propostas por nome, alias, sinónimo e palavras (mais específica); id igual não conta (Míldio id 0 → mildio id 1); sem candidata → desconhecida');

// ── projectos, colecção, datasets de origem ──
[, $r] = call(OWNER, 'project_save', ['name' => 'Vinhas']);
$P1 = $r['id'];
[, $r] = call(OUT, 'project_save', ['name' => 'Outro']);
$P2 = $r['id'];
foreach ([[MGR, 'manager'], [RES, 'researcher'], [ANN, 'annotator'], [VIEW, 'viewer']] as [$u, $role]) call(OWNER, 'project_member', ['id' => $P1, 'user_id' => $u, 'role' => $role]);
$sha = fn($i) => hash('sha256', "img$i");
$raw = $pdo->prepare("INSERT INTO aiimg_store_objects VALUES ('ai-raw', ?, ?, ?, ?, ?)");
foreach (range(1, 7) as $i) { $k = ai_st_cas_key($sha($i)); $raw->execute([$k, hash('sha256', $k), $sha($i), 1000 + $i, "voo/IMG_$i.jpg"]); }
[, $r] = call(RES, 'collection_save', ['project_id' => $P1, 'name' => 'Voo']);
$C = $r['id'];
call(RES, 'collection_import', ['id' => $C, 'mode' => 'store', 'prefix' => 'voo/']);
$item = fn($i) => (int)$pdo->query("SELECT id FROM aiimg_items WHERE sha256='" . $sha($i) . "'")->fetchColumn();
$mkds = function (string $name, array $ont, array $imgs) use ($P1, $item, $pdo, $C) {
    [, $r] = call(RES, 'dataset_save', ['project_id' => $P1, 'name' => $name, 'ontology' => $ont]);
    $v = (int)$pdo->query("SELECT id FROM aiimg_ds_versions WHERE dataset_id={$r['id']}")->fetchColumn();
    call(RES, 'ds_members_add', ['version_id' => $v, 'split' => 'train', 'filter' => ['collection_id' => $C, 'item_ids' => array_map($item, $imgs)]]);
    return [$r['id'], $v];
};
[$A, $VA] = $mkds('Origem A', ['classes' => [['id' => 0, 'name' => 'Míldio'], ['id' => 1, 'name' => 'Oídio'], ['id' => 2, 'name' => 'Folha', 'attributes' => ['lado']], ['id' => 3, 'name' => 'praga']]], [1, 2, 3, 4]);
[$B, $VB] = $mkds('Origem B', ['classes' => [['id' => 0, 'name' => 'leaf'], ['id' => 1, 'name' => 'mildio'], ['id' => 2, 'name' => 'powdery mildew', 'synonyms' => ['oídio']],
                                             ['id' => 3, 'name' => 'míldio inicial', 'parent' => 1]]], [3, 4, 5, 6]);
ok($n("SELECT COUNT(*) FROM aiimg_ds_members WHERE version_id=$VA") === 4 && $n("SELECT COUNT(*) FROM aiimg_ds_members WHERE version_id=$VB") === 4, 'datasets de origem com 4 imagens cada (2 em comum)');
$W = 200; $H = 150;
$doc = fn(string $img, array $anns) => ['format' => AI_AN_FORMAT, 'schema_version' => '1.0', 'image' => ['sha256' => $img, 'width' => $W, 'height' => $H], 'annotations' => $anns];
$box = fn(string $id, string $img, int $cid, array $kw = []) => $kw + ['id' => $id, 'image' => $img, 'type' => 'bbox', 'class' => ['id' => $cid], 'origin' => 'human', 'bbox' => ['x' => 10, 'y' => 10, 'w' => 30, 'h' => 20]];
$put = fn(int $d, string $img, array $anns) => call(ANN, 'an_put', ['dataset_id' => $d, 'document' => $doc($img, $anns)]);
ok($put($A, $sha(1), [$box('a1', $sha(1), 0), $box('a1r', $sha(1), 0, ['type' => 'relation', 'relation' => ['subject' => 'a1', 'predicate' => 'em', 'object' => 'a1']])])[0] !== 0, 'anotações em A');
$put($A, $sha(1), [$box('a1', $sha(1), 0)]);
$put($A, $sha(2), [$box('a2', $sha(2), 3)]);
$put($A, $sha(3), [$box('a3', $sha(3), 1)]);
$put($B, $sha(3), [$box('b3', $sha(3), 0)]);
$put($B, $sha(4), [$box('b4', $sha(4), 1)]);
$put($B, $sha(5), [$box('b5', $sha(5), 3)]);

// ── cobertura ──
$cov = fn(int $u, int $d, array $imgs, array $c) => call($u, 'cov_set', ['dataset_id' => $d, 'images' => $imgs, 'coverage' => $c]);
[$c, $r] = call(VIEW, 'cov_get', [], ['dataset_id' => $A, 'image' => $sha(4)]);
ok($c === 200 && $r['coverage']['status'] === 'unlabeled' && !$r['coverage']['explicit'] && $r['coverage']['absent'] === [], 'sem registo e sem anotações: "não anotada" — nunca "sem objectos"');
[$c, $r] = call(VIEW, 'cov_get', [], ['dataset_id' => $A, 'image' => $sha(3)]);
ok($r['coverage']['status'] === 'partial' && !$r['coverage']['explicit'] && $r['coverage']['partial'] === [1], 'sem registo mas com anotações: parcial implícita (as outras classes por saber)');
ok($cov(VIEW, $A, [$sha(4)], ['status' => 'empty'])[0] === 403 && $cov(OUT, $A, [$sha(4)], ['status' => 'empty'])[0] === 404, 'marcar cobertura exige annotate (consulta 403, de fora 404)');
[$c, $r] = $cov(ANN, $A, [$sha(4), $sha(2), $sha(6)], ['status' => 'empty']);
ok($c === 200 && $r['set'] === 1 && $r['refused_total'] === 2 && str_contains(json_encode($r['refused'], JSON_UNESCAPED_UNICODE), 'tem anotações') && str_contains(json_encode($r['refused'], JSON_UNESCAPED_UNICODE), 'não faz parte'),
   '"verificada sem objectos": recusada numa imagem com anotações e numa fora do dataset; aceite na outra');
[$c, $r] = $cov(ANN, $A, [$sha(1)], ['status' => 'complete']);
[, $g] = call(VIEW, 'cov_get', [], ['dataset_id' => $A, 'image' => $sha(1)]);
ok($c === 200 && $g['coverage']['status'] === 'complete' && $g['coverage']['complete'] === [0, 1, 2, 3] && $g['coverage']['origin'] === 'human' && $g['coverage']['set_by'] === 'eva', 'anotação completa: todas as classes de objectos (completa sem lista = todas)');
ok($cov(ANN, $A, [$sha(1)], ['status' => 'complete'])[1]['unchanged'] === 1 && $n("SELECT COUNT(*) FROM aiimg_an_coverage WHERE dataset_id=$A AND image_sha256='" . $sha(1) . "'") === 1, 'a mesma cobertura não cria revisão');
[$c, $r] = $cov(ANN, $A, [$sha(3)], ['status' => 'partial', 'complete' => [1], 'absent' => [1]]);
ok($c === 422, 'uma classe não pode estar completa e ausente ao mesmo tempo');
[$c, $r] = $cov(ANN, $A, [$sha(3)], ['status' => 'partial', 'absent' => [1]]);
ok($c === 200 && $r['set'] === 0 && $r['refused_total'] === 1, 'classe marcada ausente mas anotada: recusada');
ok($cov(ANN, $A, [$sha(3)], ['status' => 'complete', 'complete' => [1]])[0] === 422, 'completa com classes por indicar (nem completas nem ausentes): recusada');
ok($cov(ANN, $A, [$sha(3)], ['status' => 'partial', 'complete' => [1], 'absent' => [3], 'types' => ['bbox']])[1]['set'] === 1, 'parcial: oídio completo (só caixas), praga ausente, o resto por saber');
$cov(ANN, $A, [$sha(3)], ['status' => 'partial', 'complete' => [1], 'absent' => [3, 0], 'types' => ['bbox']]);
[, $g] = call(VIEW, 'cov_get', [], ['dataset_id' => $A, 'image' => $sha(3)]);
ok(count($g['history']) === 2 && $g['history'][0]['revision'] === 2 && $g['history'][1]['data']['absent'] === [3] && $n("SELECT COUNT(*) FROM aiimg_an_coverage WHERE dataset_id=$A AND image_sha256='" . $sha(3) . "' AND is_current=1") === 1,
   'cobertura com revisões imutáveis (histórico)');
ok($put($A, $sha(4), [$box('a4', $sha(4), 0)])[0] === 200, 'uma anotação nova numa imagem "sem objectos" é aceite (o anotador viu algo)');
[, $g] = call(VIEW, 'cov_get', [], ['dataset_id' => $A, 'image' => $sha(4)]);
ok($g['coverage']['status'] === 'empty' && $g['coverage']['contradicts'] === [0], '…e a contradição fica visível: "sem objectos" com uma classe anotada');
$pdo->exec("UPDATE aiimg_annotations SET status='rejected' WHERE dataset_id=$A AND uid='a4'");
$origA = $pdo->query("SELECT uid, revision, class_id, status, data_json FROM aiimg_annotations WHERE dataset_id=$A ORDER BY id")->fetchAll();
$cov(ANN, $B, [$sha(5)], ['status' => 'partial', 'partial' => [3]]);
[$c, $r] = call(ANN, 'cov_set', ['dataset_id' => $B, 'version_id' => $VB, 'filter' => ['split' => 'val'], 'coverage' => ['status' => 'complete']]);
ok($c === 422 && str_contains($r, 'Nenhuma'), 'marcar por filtro respeita o split (nenhuma imagem em validação)');
[$c, $r] = call(VIEW, 'cov_items', [], ['dataset_id' => $A, 'images' => implode(',', [$sha(1), $sha(2), $sha(4)])]);
ok($c === 200 && $r['items']->{$sha(1)}['status'] === 'complete' && $r['items']->{$sha(2)}['status'] === 'partial' && !$r['items']->{$sha(2)}['explicit'] && $r['items']->{$sha(4)}['status'] === 'empty', 'cobertura por imagem para as listas');

// ── as classes originais preservam-se ──
ok(call(RES, 'dataset_save', ['id' => $A, 'name' => 'Origem A', 'ontology' => ['classes' => [['id' => 0, 'name' => 'Míldio'], ['id' => 1, 'name' => 'Oídio'], ['id' => 2, 'name' => 'Folha']]]])[0] === 409,
   'retirar uma classe com anotações (praga) é recusado');
[$c, $r] = call(RES, 'dataset_save', ['id' => $A, 'name' => 'Origem A', 'ontology' => ['classes' => [['id' => 0, 'name' => 'Míldio', 'aliases' => ['downy mildew']], ['id' => 1, 'name' => 'Oídio'],
                                                                                                   ['id' => 2, 'name' => 'Folha', 'attributes' => ['lado']], ['id' => 3, 'name' => 'praga'], ['id' => 4, 'name' => 'cacho']]]]);
ok($c === 200, 'acrescentar aliases e classes é livre');
ok(call(RES, 'dataset_save', ['id' => $A, 'name' => 'Origem A', 'ontology' => ['classes' => [['id' => 0, 'name' => 'Míldio', 'aliases' => ['downy mildew']], ['id' => 1, 'name' => 'Oídio'],
                                                                                            ['id' => 2, 'name' => 'Folha', 'attributes' => ['lado']], ['id' => 3, 'name' => 'praga']]]])[0] === 200, 'retirar uma classe sem anotações nem correspondências (cacho): permitido');

// ── biblioteca de ontologias ──
$ref = ['classes' => [['id' => 0, 'name' => 'folha', 'aliases' => ['leaf']], ['id' => 1, 'name' => 'míldio', 'aliases' => ['downy mildew']], ['id' => 2, 'name' => 'oídio', 'synonyms' => ['powdery mildew']],
                      ['id' => 3, 'name' => 'míldio inicial', 'parent' => 1]], 'relations' => [['from' => 0, 'type' => 'excludes', 'to' => 1, 'note' => 'uma região é folha sã ou lesão']]];
ok(call(RES, 'ont_save', ['project_id' => $P1, 'name' => 'Doenças da vinha', 'ontology' => $ref])[0] === 403 && call(OUT, 'ont_save', ['project_id' => $P1, 'name' => 'x', 'ontology' => $ref])[0] === 404,
   'biblioteca: guardar exige edit_meta (investigador 403, de fora 404)');
[$c, $r] = call(MGR, 'ont_save', ['project_id' => $P1, 'name' => 'Doenças da vinha', 'description' => 'referência', 'ontology' => $ref, 'note' => 'primeira']);
$O = $r['id'];
ok($c === 200 && $r['revision'] === 1 && call(MGR, 'ont_save', ['project_id' => $P1, 'name' => 'doenças da VINHA', 'ontology' => $ref])[0] === 409, 'ontologia criada (revisão 1); nome repetido no projecto → 409');
$ref2 = $ref;
$ref2['classes'][] = ['id' => 4, 'name' => 'cacho'];
ok(call(MGR, 'ont_save', ['id' => $O, 'name' => 'Doenças da vinha', 'ontology' => $ref2, 'base_revision' => 0])[0] === 409, 'revisão de base desactualizada → 409 (não se perde trabalho de outra pessoa)');
[$c, $r] = call(MGR, 'ont_save', ['id' => $O, 'name' => 'Doenças da vinha', 'ontology' => $ref2, 'base_revision' => 1, 'note' => '+cacho']);
ok($c === 200 && $r['revision'] === 2 && call(MGR, 'ont_save', ['id' => $O, 'name' => 'Doenças da vinha', 'ontology' => $ref2, 'base_revision' => 2])[1]['revision'] === 2, 'nova revisão só quando o conteúdo muda');
[$c, $g] = call(VIEW, 'ont_get', [], ['id' => $O]);
[, $g1] = call(VIEW, 'ont_get', [], ['id' => $O, 'revision' => 1]);
ok($c === 200 && count($g['revisions']) === 2 && $g['revisions'][1]['note'] === 'primeira' && count($g['doc']['classes']) === 5 && count($g1['doc']['classes']) === 4 && $g['can_edit'] === false,
   'revisões imutáveis consultáveis');
ok(call(OUT, 'ont_get', [], ['id' => $O])[0] === 404, 'de fora: 404');
[$c, $l] = call(VIEW, 'ont_list');
ok($c === 200 && count($l['ontologies']) === 1 && $l['ontologies'][0]['classes'] === 5 && !$l['ontologies'][0]['can_edit'] && count($l['datasets']) === 2, 'lista: biblioteca e datasets visíveis');
ok(call(RES, 'ont_adopt', ['dataset_id' => $A, 'ontology_id' => $O])[0] === 409, 'adoptar uma ontologia que mudaria classes existentes (Míldio id 0 ≠ folha id 0): recusado');

// ── dataset agregado ──
ok(call(ANN, 'agg_create', ['project_id' => $P1, 'name' => 'Vinha — tudo'])[0] === 403, 'criar agregado exige edit_refs');
[$c, $r] = call(RES, 'agg_create', ['project_id' => $P1, 'name' => 'Vinha — tudo', 'ontology_id' => $O, 'revision' => 1]);
$G = $r['id'];
$VG = (int)$pdo->query("SELECT id FROM aiimg_ds_versions WHERE dataset_id=$G")->fetchColumn();
[, $dg] = call(VIEW, 'dataset_get', [], ['id' => $G]);
$gont = json_decode($pdo->query("SELECT ontology_json FROM aiimg_datasets WHERE id=$G")->fetchColumn(), true);
ok($c === 200 && count($gont['classes']) === 4 && $gont['adopted']['ontology_id'] === $O && $gont['adopted']['revision'] === 1 && ($dg['dataset']['aggregate'] ?? $dg['aggregate'] ?? null) === true,
   'agregado criado com a ontologia da biblioteca (revisão 1, registada)');
ok(call(RES, 'ds_members_add', ['version_id' => $VG, 'filter' => ['collection_id' => $C, 'item_ids' => [$item(1)]]])[0] === 409, 'num agregado as imagens entram pelas origens (não avulso)');
ok(call(RES, 'agg_source_add', ['dataset_id' => $G, 'source_version_id' => $VA])[0] === 409, 'só versões publicadas (imutáveis) são origem');
$PA = call(MGR, 'ds_publish', ['version_id' => $VA]);
$PB = call(MGR, 'ds_publish', ['version_id' => $VB]);
ok($PA[0] === 200 && $PB[0] === 200, 'origens publicadas ' . json_encode([$PA[1], $PB[1]]));
$rawBefore = count($S3);
[$c, $r] = call(RES, 'agg_source_add', ['dataset_id' => $G, 'source_version_id' => $VA]);
ok($c === 200 && $r['added'] === 4 && $r['mapping_id'] === null, 'origem A acrescentada (4 imagens); o investigador não cria correspondências (edit_meta)');
[$c, $r] = call(MGR, 'agg_source_add', ['dataset_id' => $G, 'source_version_id' => $VB]);
$MB = $r['mapping_id'];
ok($c === 200 && $r['added'] === 2 && $r['already'] === 2 && $MB, 'origem B: 2 imagens novas, 2 já lá (por SHA-256, sem duplicar); correspondência proposta criada');
[$c, $r] = call(MGR, 'agg_source_add', ['dataset_id' => $G, 'collection_id' => $C, 'split' => 'train']);
ok($c === 200 && $r['added'] === 1 && $r['already'] === 6, 'colecção (imagens sem anotação): só a 7.ª é nova');
ok($n("SELECT COUNT(*) FROM aiimg_ds_members WHERE version_id=$VG") === 7 && $n("SELECT COUNT(*) FROM aiimg_agg_members WHERE version_id=$VG") === 15 && count($S3) === $rawBefore
   && $n("SELECT COUNT(*) FROM aiimg_items") === 7, 'agregado por referências: 7 imagens, 15 ligações às origens, nenhum item nem objecto novo');
// origem de outro projecto que o investigador vê mas que não está partilhada com o do agregado: recusada
call(OUT, 'project_member', ['id' => $P2, 'user_id' => RES, 'role' => 'researcher']);
call(OUT, 'project_member', ['id' => $P2, 'user_id' => MGR, 'role' => 'manager']);
[, $r] = call(OUT, 'collection_save', ['project_id' => $P2, 'name' => 'Outra']);
$C2 = $r['id'];
call(OUT, 'collection_import', ['id' => $C2, 'mode' => 'store', 'prefix' => 'voo/']);
[, $r] = call(OUT, 'dataset_save', ['project_id' => $P2, 'name' => 'Privado', 'ontology' => ['classes' => [['id' => 0, 'name' => 'segredo']]]]);
$DX = $r['id'];
$VX = (int)$pdo->query("SELECT id FROM aiimg_ds_versions WHERE dataset_id=$DX")->fetchColumn();
call(OUT, 'ds_members_add', ['version_id' => $VX, 'split' => 'train', 'filter' => ['collection_id' => $C2]]);
call(OUT, 'ds_publish', ['version_id' => $VX]);
ok(call(RES, 'agg_source_add', ['dataset_id' => $G, 'source_version_id' => $VX])[0] === 403 && call(MGR, 'agg_source_add', ['dataset_id' => $G, 'collection_id' => $C2])[0] === 403
   && call(MGR, 'map_create', ['source_dataset_id' => $DX, 'target_kind' => 'dataset', 'target_id' => $G])[0] === 403,
   'origem de outro projecto sem partilha: recusada (os membros do agregado veriam anotações e classes que não podem ver)');
$assetX = (int)$pdo->query("SELECT asset_id FROM aiimg_datasets WHERE id=$DX")->fetchColumn();
ok(call(MGR, 'asset_share', ['asset_id' => $assetX, 'project_id' => $P1])[0] === 200 && call(MGR, 'map_create', ['source_dataset_id' => $DX, 'target_kind' => 'dataset', 'target_id' => $G])[0] === 200,
   '…partilhada com o projecto do agregado: aceite');
$pdo->exec("DELETE FROM aiimg_onto_maps WHERE source_dataset_id=$DX");
[$c, $r] = call(RES, 'agg_source_add', ['dataset_id' => $G, 'source_version_id' => $VG]);
ok($c === 422 || $c === 409, 'um agregado não é origem de si próprio');

// ── correspondências ──
ok(call(RES, 'map_create', ['source_dataset_id' => $A, 'target_kind' => 'dataset', 'target_id' => $G])[0] === 403, 'criar correspondência exige edit_meta');
[$c, $r] = call(MGR, 'map_create', ['source_dataset_id' => $A, 'target_kind' => 'dataset', 'target_id' => $G]);
$MA = $r['id'];
ok($c === 200 && call(MGR, 'map_create', ['source_dataset_id' => $A, 'target_kind' => 'dataset', 'target_id' => $G])[1]['exists'] === true, 'correspondência A → agregado (idempotente)');
[$c, $m] = call(VIEW, 'map_get', [], ['id' => $MA]);
$row = array_column(array_map(fn($x) => $x + ['sid' => $x['source']['id']], $m['rows']), null, 'sid');
ok($c === 200 && $row[0]['target'] === 1 && $row[0]['status'] === 'proposed' && $row[1]['target'] === 2 && $row[2]['target'] === 0 && $row[3]['target'] === null && $row[3]['relation'] === 'unknown'
   && $row[0]['source']['annotations'] === 1 && $row[0]['candidates'][0]['name'] === 'míldio' && !$m['can_edit'], 'propostas: Míldio→míldio, Oídio→oídio, Folha→folha, praga sem correspondência — todas por validar');
[, $im] = call(VIEW, 'agg_image', [], ['version_id' => $VG, 'image' => $sha(1)]);
ok($im['document'] === null && count($im['coverage']['unknown']) === 1 && $im['coverage']['classes'] === [], 'sem decisões: nada se aplica — as anotações das origens ficam como classe desconhecida');
$dec = fn(int $u, int $id, array $items) => call($u, 'map_decide', ['id' => $id, 'revision' => (int)$pdo->query("SELECT revision FROM aiimg_onto_maps WHERE id=$id")->fetchColumn(), 'items' => $items]);
ok($dec(RES, $MA, [['source_id' => 0, 'decision' => 'accept']])[0] === 403, 'decidir exige edit_meta');
ok(call(MGR, 'map_decide', ['id' => $MA, 'revision' => 0, 'items' => [['source_id' => 0, 'decision' => 'accept']]])[0] === 409, 'revisão desactualizada → 409');
ok($dec(MGR, $MA, [['source_id' => 9, 'decision' => 'accept']])[0] === 422 && $dec(MGR, $MA, [['source_id' => 0, 'decision' => 'set', 'relation' => 'exact', 'target' => 77]])[0] === 422, 'classe inexistente recusada');
[$c, $r] = $dec(MGR, $MA, [['source_id' => 0, 'decision' => 'accept'], ['source_id' => 1, 'decision' => 'accept'], ['source_id' => 2, 'decision' => 'accept', 'note' => 'ok'], ['source_id' => 3, 'decision' => 'accept']]);
ok($c === 200 && array_filter($r['conflicts'], fn($x) => $x['code'] === 'attributes'), 'decisões aceites; atributo "lado" sem equivalente assinalado (fica nas anotações originais)');
[, $m] = call(VIEW, 'map_get', [], ['id' => $MB]);
$row = array_column(array_map(fn($x) => $x + ['sid' => $x['source']['id']], $m['rows']), null, 'sid');
ok($row[0]['target'] === 0 && $row[0]['reasons'] === ['nome ou alias igual'] && $row[1]['target'] === 1 && $row[2]['target'] === 2 && $row[2]['reasons'] === ['sinónimo'] && $row[3]['target'] === 3
   && in_array('hierarquia coerente', $row[3]['reasons'], true), 'propostas B: leaf→folha (alias), mildio→míldio, powdery mildew→oídio (sinónimo), míldio inicial→míldio inicial (hierarquia coerente)');
[$c, $r] = $dec(MGR, $MB, [['source_id' => 0, 'decision' => 'accept'], ['source_id' => 1, 'decision' => 'accept'], ['source_id' => 2, 'decision' => 'accept'],
                         ['source_id' => 3, 'decision' => 'set', 'relation' => 'exact', 'target' => 0]]);
$codes = array_column($r['conflicts'], 'code');
ok($c === 200 && in_array('hierarchy', $codes, true) && in_array('excludes', $codes, true), 'erro humano detectado: míldio inicial → folha quebra a hierarquia e uma exclusão do destino');
ok(call(MGR, 'ds_publish', ['version_id' => $VG])[0] === 409, 'publicar o agregado com conflitos por resolver → 409');
$dec(MGR, $MB, [['source_id' => 3, 'decision' => 'reset']]);
[, $m] = call(VIEW, 'map_get', [], ['id' => $MB]);
ok(current(array_filter($m['rows'], fn($x) => $x['source']['id'] === 3))['status'] === 'proposed', 'reset: volta à proposta');
[$c, $r] = $dec(MGR, $MB, [['source_id' => 3, 'decision' => 'accept']]);
ok($c === 200 && !array_filter($r['conflicts'], fn($x) => $x['severity'] === 'error'), 'conflitos resolvidos');

// ── estados por imagem e classe no agregado ──
$line = function (int $vid, int $i) use ($sha) { [, $r] = call(VIEW, 'agg_image', [], ['version_id' => $vid, 'image' => $sha($i)]); return $r; };
$st = fn(array $r) => array_map(fn($x) => $x['state'], $r['coverage']['classes']);
$i1 = $line($VG, 1);
ok($st($i1) === [0 => 'complete', 1 => 'complete', 2 => 'complete'] && $i1['document']['annotations'][0]['class'] === ['id' => 1, 'name' => 'míldio'] && str_starts_with($i1['document']['annotations'][0]['id'], "s$A.")
   && $i1['document']['annotations'][0]['ext']['pk_aggregate']['class'] === ['id' => 0, 'name' => 'Míldio'], 'imagem 1: completa em A → completa no agregado para as classes "a mesma"; míldio inicial (sem origem) fica por saber; proveniência e classe original');
$i2 = $line($VG, 2);
ok($i2['coverage']['classes'] === [] && count($i2['coverage']['unknown']) === 1 && $i2['coverage']['unknown'][0]['source_class']['name'] === 'praga', 'imagem 2: praga sem correspondência → classe desconhecida (não é "sem objectos")');
$i3 = $line($VG, 3);
ok($st($i3) === [0 => 'partial', 1 => 'absent', 2 => 'complete'] && count($i3['document']['annotations']) === 2 && count($i3['coverage']['sources']) === 2,
   'imagem 3 (A e B): oídio completo e míldio verificado ausente em A; folha só parcial (B)');
$i4 = $line($VG, 4);
ok($st($i4)[1] === 'conflict' && $st($i4)[0] === 'absent' && $st($i4)[2] === 'absent', 'imagem 4: "sem objectos" em A mas míldio anotado em B → conflito (não se esconde)');
$i6 = $line($VG, 6);
$i7 = $line($VG, 7);
ok($i6['coverage']['classes'] === [] && $i6['document'] === null && $i7['coverage']['classes'] === [] && $i7['coverage']['sources'] === [], 'imagens 6 e 7 (sem anotação): não anotadas — nunca negativas');
$now = $pdo->query("SELECT uid, revision, class_id, status, data_json FROM aiimg_annotations WHERE dataset_id=$A ORDER BY id")->fetchAll();
ok($now === $origA && $n("SELECT COUNT(*) FROM aiimg_annotations WHERE dataset_id=$G") === 0, 'as anotações originais não mudaram; o agregado não copiou anotações');
[$c, $s] = call(VIEW, 'cov_summary', [], ['version_id' => $VG]);
$byName = array_column($s['classes'], 'states', 'name');
ok($c === 200 && $s['images']['total'] === 7 && $s['images']['known'] === 0 && $s['images']['with_unknown'] === 1 && $s['images']['with_conflict'] === 1 && $s['images']['multi_source'] === 2
   && $byName['míldio']['complete'] === 1 && $byName['míldio']['conflict'] === 1 && $byName['míldio inicial']['partial'] === 1 && $byName['míldio inicial']['not_annotated'] === 6
   && $s['export_preview']['strict'] === 0, 'resumo por classe e estado; nenhuma imagem totalmente conhecida (míldio inicial nunca foi verificado)');
[$c, $g] = call(VIEW, 'agg_get', [], ['dataset_id' => $G]);
$byKind = array_column(array_filter($g['sources'], fn($x) => $x['kind'] === 'dataset'), null, 'dataset_id');
ok($c === 200 && count($g['sources']) === 3 && $byKind[$A]['images'] === 4 && $byKind[$A]['mapping']['stats']['accepted'] === 4 && $byKind[$B]['versions'] === [1] && $g['multi_source_images'] === 6 && $g['can_edit'] === false,
   'agg_get: origens, versões, correspondências e imagens em várias origens');

// ── publicar: fotografia das origens e correspondências ──
[$c, $pg] = call(MGR, 'ds_publish', ['version_id' => $VG]);
$hdr = json_decode($pdo->query("SELECT header_json FROM aiimg_ds_versions WHERE id=$VG")->fetchColumn(), true)['aggregate'] ?? null;
$ND = $pg['draft_id'] ?? 0;
$hA = $hdr ? array_column($hdr['sources'], null, 'dataset_id')[$A] : null;
ok($c === 200 && $hdr && count($hdr['sources']) === 2 && $hA['map'][0] === [1, 'exact'] && $hA['map'][3] === [null, 'unknown'] && $hA['versions'] === [1] && $hdr['collections'][0]['images'] === 7 && !$hdr['conflicts_accepted'],
   'publicado: cabeçalho com as origens, versões e correspondências usadas ' . json_encode($pg));
ok($n("SELECT COUNT(*) FROM aiimg_agg_members WHERE version_id=$ND") === 15, 'a nova versão de trabalho herda as ligações às origens');
$put($A, $sha(2), [$box('a2', $sha(2), 3), $box('a2b', $sha(2), 0)]);
$pdo->exec("UPDATE aiimg_annotations SET created_at='2099-01-01 00:00:00' WHERE dataset_id=$A AND uid='a2b'");
$dec(MGR, $MA, [['source_id' => 3, 'decision' => 'set', 'relation' => 'ignore']]);
ok(!$line($VG, 2)['document'] && count($line($VG, 2)['coverage']['unknown']) === 1, 'versão publicada: lê as anotações e correspondências como estavam (a anotação nova e a decisão posterior não entram)');
$l2 = $line($ND, 2);
ok(count($l2['document']['annotations']) === 1 && $l2['coverage']['ignored'] === 1 && !$l2['coverage']['unknown'], 'versão de trabalho: anotação nova e praga ignorada');
[$c, $r] = call(RES, 'agg_source_remove', ['dataset_id' => $G, 'source_dataset_id' => $B]);
ok($c === 200 && $r['removed'] === 0 && $r['unlinked'] === 4, 'retirar uma origem: as imagens que outras origens têm ficam (a colecção cobre todas)');
[$c, $r] = call(RES, 'agg_source_remove', ['dataset_id' => $G, 'collection_id' => $C]);
ok($c === 200 && $r['removed'] === 3 && $n("SELECT COUNT(*) FROM aiimg_ds_members WHERE version_id=$ND") === 4, '…e sem a colecção saem as imagens que eram só de B (5, 6) e a 7.ª');

// ── exportação: cobertura e anotações do agregado para o plugin ──
[$c, $r] = call(RES, 'io_export', ['version_id' => $VG, 'format' => 'yolo', 'yolo_remap' => true, 'completeness' => 'strict', 'task' => 'detect']);
$U = $r['job_uuid'] ?? '';
$covl = array_map(fn($l) => json_decode($l, true), array_filter(explode("\n", $S3["ai-derived/exports/$U/request/coverage.jsonl"] ?? '')));
$spec = json_decode($S3["ai-derived/exports/$U/request/spec.json"] ?? 'null', true);
$annl = array_filter(explode("\n", $S3["ai-derived/exports/$U/request/annotations.jsonl"] ?? ''));
ok($c === 200 && count($covl) === 7 && $spec['aggregate'] === true && $spec['images_by_coverage'] === ['known' => 0, 'unlabeled' => 2, 'partial' => 5] && count($annl) === 4
   && end($jobs)['params']['completeness'] === 'strict' && end($jobs)['params']['task'] === 'detect' && str_contains(implode('', $annl), "\"s$B.b3\""),
   'exportar o agregado: cobertura por imagem e anotações das origens (ids com a origem); completude e tarefa para o plugin ' . json_encode($r));
ok(call(RES, 'io_export', ['version_id' => $VG, 'format' => 'coco', 'completeness' => 'talvez'])[0] === 422 && call(RES, 'io_export', ['version_id' => $VG, 'format' => 'coco', 'task' => 'x'])[0] === 422, 'completude e tarefa validadas');
[$c, $r] = call(RES, 'io_export', ['version_id' => $VA, 'format' => 'coco']);
$covA = array_column(array_map(fn($l) => json_decode($l, true), array_filter(explode("\n", $S3["ai-derived/exports/{$r['job_uuid']}/request/coverage.jsonl"]))), null, 'sha256');
ok($c === 200 && $covA[$sha(4)]['classes'] == ['0' => ['state' => 'absent', 'types' => null], '1' => ['state' => 'absent', 'types' => null], '2' => ['state' => 'absent', 'types' => null], '3' => ['state' => 'absent', 'types' => null]]
   && $covA[$sha(2)]['classes'] == ['0' => ['state' => 'partial', 'types' => ['bbox']], '3' => ['state' => 'partial', 'types' => ['bbox']]] && str_contains($S3["ai-derived/exports/{$r['job_uuid']}/request/coverage.jsonl"], '"classes":{"0":'),
   'dataset normal: a mesma cobertura (verificada sem objectos → ausente; anotada sem registo → parcial; classes como objecto JSON)');

// ── auditoria ──
ok($n("SELECT COUNT(*) FROM aiimg_audit WHERE action='mapping.decide'") >= 5 && $n("SELECT COUNT(*) FROM aiimg_audit WHERE action='coverage.set'") >= 4 && $n("SELECT COUNT(*) FROM aiimg_audit WHERE action='aggregate.add'") === 3
   && $n("SELECT COUNT(*) FROM aiimg_audit WHERE action='ontology.create'") === 1 && $n("SELECT COUNT(*) FROM aiimg_audit WHERE action='denied' AND target IN ('ont_save','map_create','map_decide','cov_set')") >= 3,
   'auditoria: ontologias, decisões, cobertura, agregados e recusas');
echo $fails ? "$fails falha(s)\n" : "Tudo ok\n";
exit($fails ? 1 : 0);

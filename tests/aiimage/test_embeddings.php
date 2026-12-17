<?php
// Regras puras de api/aiimage_embeddings.php (sem BD nem MinIO): php tests/aiimage/test_embeddings.php
// Configuração de embeddings, espaço vectorial (o que se pode juntar num índice), parâmetros de análise e filtro de resultados por acesso.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/aiimage_projects.php';
require __DIR__ . '/../../api/aiimage_datasets.php';
require __DIR__ . '/../../api/aiimage_embeddings.php';
$fails = 0;
function ok($c, $msg) { global $fails; echo ($c ? 'OK   ' : 'FAIL ') . $msg . "\n"; if (!$c) $fails++; }

$e = []; $c = ai_emb_norm_config([], $e);
ok(!$e && $c['backend'] === 'transformers' && $c['size'] === 224 && $c['pooling'] === 'cls' && $c['norm'] === 'lvd', 'configuração por omissão');
foreach ([['size' => 100], ['pooling' => 'max'], ['norm' => 'x'], ['backend' => 'fake'], ['context' => 2], ['dtype' => 'int4'], ['crop_mode' => 'x']] as $bad) {
    $e = []; ai_emb_norm_config($bad, $e);
    ok(count($e) === 1, 'configuração recusada: ' . json_encode($bad) . ' (o backend de teste «fake» nunca se aceita no PK)');
}
$e = []; $c = ai_emb_norm_config(['batch_size' => 9999, 'min_side' => 0], $e);
ok($c['batch_size'] === 256 && $c['min_side'] === 1, 'lotes e lado mínimo limitados');

$r1 = ['model_id' => 'dinov3-vits16', 'model_version' => '1.0', 'config_json' => json_encode(['backend' => 'transformers', 'size' => 224, 'pooling' => 'cls', 'norm' => 'lvd', 'context' => 0.1])];
$r2 = $r1; $r2['config_json'] = json_encode(['backend' => 'transformers', 'size' => 224, 'pooling' => 'cls', 'norm' => 'lvd', 'context' => 0.3]);
$r3 = $r1; $r3['config_json'] = json_encode(['backend' => 'transformers', 'size' => 224, 'pooling' => 'mean', 'norm' => 'lvd']);
$r4 = $r1; $r4['model_version'] = '2.0';
ok(ai_emb_space_key($r1) === ai_emb_space_key($r2), 'o contexto dos objectos não muda o espaço vectorial (junta-se)');
ok(ai_emb_space_key($r1) !== ai_emb_space_key($r3), 'pooling diferente = espaço diferente');
ok(ai_emb_space_key($r1) !== ai_emb_space_key($r4), 'versão do modelo diferente = espaço diferente');

$e = []; $p = ai_emb_params('search', ['k' => 20, 'min_sim' => 0.3, 'kinds' => ['image', 'object'], 'datasets' => [1, 2], 'exclude_datasets' => [3], 'evil' => 'x'], $e);
ok(!$e && $p['k'] === 20 && !isset($p['evil']) && $p['exclude_datasets'] === [3], 'parâmetros de pesquisa (campos desconhecidos descartados)');
foreach ([['search', ['k' => 9999]], ['search', ['kinds' => ['video']]], ['search', ['datasets' => ['a']]], ['duplicates', ['threshold' => 0.1]], ['cluster', ['k' => 0]], ['outliers', ['z' => 99]]] as [$op, $bad]) {
    $e = []; ai_emb_params($op, $bad, $e);
    ok(count($e) === 1, "parâmetros recusados $op " . json_encode($bad));
}

// filtro por acesso: itens de execuções a que o utilizador não tem acesso nunca saem
$res = ['result' => [
    'results' => [['hits' => [['id' => 'a', 'run' => 'r1'], ['id' => 'b', 'run' => 'r2']]]],
    'groups' => [['size' => 2, 'members' => [['id' => 'a', 'run' => 'r1'], ['id' => 'b', 'run' => 'r2']]], ['size' => 2, 'members' => [['id' => 'c', 'run' => 'r1'], ['id' => 'd', 'run' => 'r1']]]],
    'clusters' => [['cluster' => 0, 'representatives' => [['id' => 'a', 'run' => 'r1'], ['id' => 'b', 'run' => 'r2']]]],
    'outliers' => [['id' => 'a', 'run' => 'r1'], ['id' => 'b', 'run' => 'r2']]]];
$f = ai_emb_filter_result($res, ['r1' => true])['result'];
ok(count($f['results'][0]['hits']) === 1 && $f['results'][0]['hits'][0]['id'] === 'a', 'pesquisa: só itens acessíveis');
ok(count($f['groups']) === 1 && $f['groups'][0]['members'][0]['id'] === 'c', 'duplicados: grupos que ficam com < 2 membros desaparecem');
ok(count($f['clusters'][0]['representatives']) === 1 && count($f['outliers']) === 1, 'clusters e outliers filtrados');
$e = []; $pp = ai_emb_project_params(['method' => 'umap', 'max_points' => 5000, 'clusters' => 8, 'n_neighbors' => 20, 'min_dist' => 0.2, 'kinds' => ['image'], 'evil' => 1, 'allowed_runs' => ['x']], $e);
ok(!$e && $pp['method'] === 'umap' && $pp['clusters'] === 8 && $pp['min_dist'] === 0.2 && !isset($pp['evil']) && !isset($pp['allowed_runs']), 'parâmetros de projecção (allowed_runs nunca vem do cliente)');
foreach ([['method' => 'tsne'], ['max_points' => 5], ['clusters' => 9999], ['kinds' => ['video']], ['suspect_share' => 0.1]] as $bad) {
    $e = []; ai_emb_project_params($bad, $e);
    ok(count($e) === 1, 'projecção recusada: ' . json_encode($bad));
}
ok(ai_emb_prefix_projection('p') === 'emb/projections/p', 'prefixo da projecção');
ok(ai_emb_prefix_index('u', 3) === 'emb/indexes/u/v3' && ai_emb_prefix_run('x') === 'emb/runs/x', 'prefixos versionados no MinIO');
ok(ai_emb_done('completed') === true && ai_emb_done('failed') === false && ai_emb_done('running') === null && ai_emb_done('cancelled') === false, 'estado do trabalho → resultado');

echo $fails ? "\n$fails FALHA(S)\n" : "\nTudo ok\n";
exit($fails ? 1 : 0);

<?php
// Regras puras de api/aiimage_sam3.php (sem BD nem MinIO): php tests/aiimage/test_sam3.php
// Prompts do browser, sanitização das propostas do agente (nunca se confia em origin/status/autor), política explícita de validação, percentis.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/aiimage_projects.php';
require __DIR__ . '/../../api/aiimage_sam3.php';
$fails = 0;
function ok($c, $msg) { global $fails; echo ($c ? 'OK   ' : 'FAIL ') . $msg . "\n"; if (!$c) $fails++; }
function bad(callable $f, string $msg) { try { $f(); ok(false, $msg . ' (não recusou)'); } catch (AiPjError $e) { ok(true, $msg); } }

$cl = [1 => 'uva', 2 => 'folha'];
$p = ai_sam_clean_prompts([['kind' => 'text', 'text' => ' cacho ', 'class_id' => 1]], $cl);
ok($p[0]['text'] === 'cacho' && $p[0]['class_id'] === 1, 'prompt de texto normalizado');
$p = ai_sam_clean_prompts([['kind' => 'points', 'class_id' => 2, 'points' => [['x' => 10, 'y' => 12, 'label' => 1], ['x' => 30, 'y' => 8, 'label' => 0]]]], $cl, AI_SAM_KINDS, [100, 80]);
ok(count($p[0]['points']) === 2 && $p[0]['points'][1]['label'] === 0, 'pontos positivos e negativos');
$p = ai_sam_clean_prompts([['kind' => 'box', 'class_id' => 1, 'boxes' => [['box' => [-5, 10, 500, 60]]]]], $cl, AI_SAM_KINDS, [100, 80]);
ok($p[0]['boxes'][0]['box'] === [0.0, 10.0, 100.0, 60.0], 'caixa limitada à imagem');
foreach ([
    [[['kind' => 'x', 'class_id' => 1]], 'kind desconhecido'], [[['kind' => 'text', 'class_id' => 9, 'text' => 'a']], 'classe fora da ontologia'], [[['kind' => 'text', 'class_id' => 1]], 'texto em falta'],
    [[['kind' => 'points', 'class_id' => 1, 'points' => [['x' => 1, 'y' => 1, 'label' => 0]]]], 'sem ponto positivo'], [[['kind' => 'box', 'class_id' => 1]], 'box sem caixa'],
    [[['kind' => 'box', 'class_id' => 1, 'boxes' => [['box' => [5, 5, 5, 9]]]]], 'caixa sem área'], [[['kind' => 'text', 'class_id' => '1', 'text' => 'a']], 'class_id não inteiro'],
    [[], 'vazio'], [array_fill(0, 17, ['kind' => 'text', 'class_id' => 1, 'text' => 'a']), 'demasiados'],
    [[['kind' => 'points', 'class_id' => 1, 'points' => [['x' => 'a', 'y' => 1, 'label' => 1]]]], 'coordenada não numérica'],
] as [$ps, $why]) bad(fn() => ai_sam_clean_prompts($ps, $cl, AI_SAM_KINDS, [100, 80]), "prompt recusado: $why");
bad(fn() => ai_sam_clean_prompts([['kind' => 'points', 'class_id' => 1, 'points' => [['x' => 1, 'y' => 1, 'label' => 1]]]], $cl, AI_SAM_BATCH_KINDS), 'o lote não aceita cliques');
bad(fn() => ai_sam_clean_prompts([['kind' => 'points', 'class_id' => 1, 'points' => [['x' => 200, 'y' => 1, 'label' => 1]]]], $cl, AI_SAM_KINDS, [100, 80]), 'ponto fora da imagem');

$sha = str_repeat('a', 64);
$a = ['id' => 'sam3-abc', 'type' => 'mask', 'class' => ['id' => 1], 'mask' => ['encoding' => 'rle', 'size' => [4, 4], 'counts' => [4, 4, 8]], 'bbox' => ['x' => 0, 'y' => 1, 'w' => 4, 'h' => 1, 'evil' => 1],
      'origin' => 'human', 'status' => 'validated', 'author' => ['id' => 1, 'name' => 'x'], 'review' => ['by' => ['id' => 1, 'name' => 'x'], 'at' => 'z'], 'revision' => 9,
      'model' => ['name' => 'outro', 'version' => '1.0', 'ref' => 's3:x'], 'confidence' => 1.7, 'attributes' => ['sam3_prompt' => 'text: uva', 'evil' => 1]];
$s = ai_sam_sanitize($a, $sha, $cl);
ok($s && $s['origin'] === 'model' && $s['status'] === 'pending' && !isset($s['author']) && !isset($s['review']) && !isset($s['revision']), 'origin/status/autor/revisão decididos pelo PK, nunca pelo agente');
ok($s['model']['name'] === 'sam3' && $s['confidence'] === 1.0 && $s['image'] === $sha && !isset($s['bbox']['evil']) && array_keys($s['attributes']) === ['sam3_prompt'], 'modelo fixo, confiança limitada a 0–1, campos extra descartados');
ok(ai_sam_sanitize(array_merge($a, ['class' => ['id' => 7]]), $sha, $cl) === null, 'classe fora da ontologia → descartada');
ok(ai_sam_sanitize(array_merge($a, ['type' => 'bbox']), $sha, $cl) === null, 'só máscaras');
ok(ai_sam_sanitize(array_merge($a, ['mask' => ['encoding' => 'png', 'data' => 'x']]), $sha, $cl) === null, 'só RLE inline do agente');
ok(ai_sam_sanitize(array_merge($a, ['id' => '../x']), $sha, $cl) === null, 'id inválido');

$pol = ['auto_validate' => true, 'min_conf' => 0.9, 'class_ids' => [1]];
ok(ai_sam_policy_allows($pol, ['confidence' => 0.95, 'class' => ['id' => 1]]), 'política: confiança suficiente e classe permitida');
ok(!ai_sam_policy_allows($pol, ['confidence' => 0.85, 'class' => ['id' => 1]]), 'política: confiança baixa fica por validar');
ok(!ai_sam_policy_allows($pol, ['confidence' => 0.99, 'class' => ['id' => 2]]), 'política: classe não incluída');
ok(!ai_sam_policy_allows($pol, ['class' => ['id' => 1]]), 'política: sem confiança nunca se valida');
ok(!ai_sam_policy_allows(null, ['confidence' => 1, 'class' => ['id' => 1]]) && !ai_sam_policy_allows(['auto_validate' => false, 'min_conf' => 0.5], ['confidence' => 1, 'class' => ['id' => 1]]), 'sem política (ou desligada) nada se valida');
ok(ai_sam_policy_allows(['auto_validate' => true, 'min_conf' => 0.5, 'class_ids' => null], ['confidence' => 0.5, 'class' => ['id' => 5]]), 'política sem lista de classes = todas');
ok(ai_sam_pct([5, 1, 3, 2, 4], .5) === 3.0 && ai_sam_pct([1, 2, 3, 4, 5, 6, 7, 8, 9, 10], .95) === 10.0 && ai_sam_pct([], .5) === null, 'percentis');

echo $fails ? "\n$fails FALHA(S)\n" : "\nTudo ok\n";
exit($fails ? 1 : 0);

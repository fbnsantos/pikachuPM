<?php
// Regras puras de api/aiimage_grounding.php (sem BD nem MinIO): php tests/aiimage/test_grounding.php
// Frases do browser, sanitização das propostas do agente (nunca se confia em origin/status/autor), caixas → prompts do SAM 3, opções.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/aiimage_projects.php';
require __DIR__ . '/../../api/aiimage_sam3.php';
require __DIR__ . '/../../api/aiimage_grounding.php';
$fails = 0;
function ok($c, $msg) { global $fails; echo ($c ? 'OK   ' : 'FAIL ') . $msg . "\n"; if (!$c) $fails++; }
function bad(callable $f, string $msg) { try { $f(); ok(false, $msg . ' (não recusou)'); } catch (AiPjError $e) { ok(true, $msg); } }

$cl = [1 => 'cacho', 2 => 'folha'];
$p = ai_gd_clean_prompts([['text' => ' Cacho de Uvas. ', 'class_id' => 1], ['text' => 'folha', 'class_id' => 2]], $cl);
ok($p[0]['text'] === 'cacho de uvas' && $p[1]['class_id'] === 2, 'frases normalizadas (minúsculas, sem ponto final)');
foreach ([
    [[], 'vazio'], [[['text' => '', 'class_id' => 1]], 'frase vazia'], [[['text' => 'a. b', 'class_id' => 1]], 'ponto no meio'], [[['text' => 'a', 'class_id' => 9]], 'classe fora da ontologia'],
    [[['text' => 'a', 'class_id' => '1']], 'class_id não inteiro'], [[['text' => 'a', 'class_id' => 1], ['text' => 'A', 'class_id' => 2]], 'frase repetida'], [[['text' => str_repeat('x', 101), 'class_id' => 1]], 'frase longa'],
    [array_map(fn($i) => ['text' => 'f' . $i, 'class_id' => 1], range(0, 32)), 'mais de 32 frases'], [array_map(fn($i) => ['text' => str_repeat('w', 30) . $i, 'class_id' => 1], range(0, 29)), 'texto total > 800'], ['x', 'não é lista'],
] as [$ps, $why]) bad(fn() => ai_gd_clean_prompts($ps, $cl), "prompts recusados: $why");

$o = ai_gd_opts(['box_threshold' => 5, 'text_threshold' => 'x', 'nms_iou' => 0.0, 'max_results' => 9999]);
ok($o['box_threshold'] === 0.99 && !isset($o['text_threshold']) && $o['nms_iou'] === 0.1 && $o['max_results'] === 500, 'opções limitadas (texto não numérico descartado)');

$sha = str_repeat('a', 64);
$a = ['id' => 'gd-abc', 'type' => 'bbox', 'class' => ['id' => 1], 'bbox' => ['x' => 2, 'y' => 3, 'w' => 10, 'h' => 8, 'evil' => 1], 'origin' => 'human', 'status' => 'validated',
      'author' => ['id' => 1, 'name' => 'x'], 'review' => ['by' => 1], 'revision' => 9, 'model' => ['name' => 'outro', 'version' => '1.0', 'ref' => 's3:x', 'run_id' => 'r1'], 'confidence' => 1.7,
      'attributes' => ['gd_prompt' => 'cacho', 'gd_phrase' => 'cacho de uvas', 'evil' => 'x'], 'ext' => ['grounding' => ['box_threshold' => 0.35, 'text_threshold' => 0.25, 'backend' => 'transformers', 'evil' => 1], 'outro' => 1]];
$s = ai_gd_sanitize($a, $sha, $cl, [40, 30]);
ok($s && $s['origin'] === 'model' && $s['status'] === 'pending' && !isset($s['author']) && !isset($s['review']) && !isset($s['revision']), 'origin/status/autor/revisão decididos pelo PK, nunca pelo agente');
ok($s['model']['name'] === 'grounding-dino' && $s['model']['version'] === '1.0' && $s['model']['run_id'] === 'r1' && $s['confidence'] === 1.0 && $s['image'] === $sha, 'modelo fixo, versão e execução registadas, confiança 0–1');
ok(array_keys($s['attributes']) === ['gd_prompt', 'gd_phrase'] && $s['ext']['grounding'] === ['box_threshold' => 0.35, 'text_threshold' => 0.25, 'backend' => 'transformers'] && !isset($s['bbox']['evil']), 'prompt, frase e parâmetros guardados; campos extra descartados');
ok(ai_gd_sanitize(array_merge($a, ['class' => ['id' => 7]]), $sha, $cl) === null, 'classe fora da ontologia → descartada');
ok(ai_gd_sanitize(array_merge($a, ['type' => 'mask']), $sha, $cl) === null, 'só caixas');
ok(ai_gd_sanitize(array_merge($a, ['bbox' => ['x' => 2, 'y' => 3, 'w' => 0.2, 'h' => 8]]), $sha, $cl) === null, 'caixa sem área');
ok(ai_gd_sanitize(array_merge($a, ['bbox' => ['x' => 35, 'y' => 3, 'w' => 10, 'h' => 8]]), $sha, $cl, [40, 30]) === null, 'caixa fora da imagem');
ok(ai_gd_sanitize(array_merge($a, ['bbox' => ['x' => -1, 'y' => 3, 'w' => 10, 'h' => 8]]), $sha, $cl) === null, 'coordenada negativa');
ok(ai_gd_sanitize(array_merge($a, ['bbox' => ['x' => 'a', 'y' => 3, 'w' => 10, 'h' => 8]]), $sha, $cl) === null, 'coordenada não numérica');
ok(ai_gd_sanitize(array_merge($a, ['id' => '../x']), $sha, $cl) === null, 'id inválido');

$pr = ai_gd_boxes_to_sam([$s, array_merge($s, ['class' => ['id' => 2], 'bbox' => ['x' => 0, 'y' => 0, 'w' => 4, 'h' => 5]])]);
ok(count($pr) === 2 && $pr[0]['kind'] === 'box' && $pr[0]['boxes'][0]['box'] === [2.0, 3.0, 12.0, 11.0] && $pr[0]['boxes'][0]['label'] === 1 && $pr[1]['class_id'] === 2, 'caixas detectadas → prompts box do SAM 3 (xyxy, positivos, classe da detecção)');
ok(count(ai_gd_boxes_to_sam(array_fill(0, 40, $s))) === AI_GD_TO_SAM_MAX, 'no máximo ' . AI_GD_TO_SAM_MAX . ' prompts por pedido');
// o que sai do conversor passa nas regras de prompts do SAM 3
$sp = ai_sam_clean_prompts($pr, $cl, AI_SAM_KINDS, [40, 30]);
ok(count($sp) === 2 && $sp[0]['boxes'][0]['box'] === [2.0, 3.0, 12.0, 11.0], 'prompts aceites pelo SAM 3');

echo "\n" . ($fails ? "FALHAS: $fails" : 'Tudo ok') . "\n";
exit($fails ? 1 : 0);

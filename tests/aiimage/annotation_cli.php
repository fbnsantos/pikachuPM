<?php
// Resultados do validador PHP do formato de anotação para os casos partilhados (lido por tests/aiimage/test_annotation_compat.py).
// Uso: php tests/aiimage/annotation_cli.php  → JSON {cases: [{name, ok, errors, warnings, doc}], golden, future}
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/aiimage_annotation_format.php';
$dir = __DIR__ . '/fixtures/annotations';
$rd = fn($f) => json_decode(file_get_contents("$dir/$f"), true);
$pairs = fn(array $l) => array_map(fn($e) => [$e['path'], $e['code']], $l);
$out = ['cases' => []];
foreach ($rd('cases.json')['cases'] as $c) {
    $o = $c['options'];
    $r = ai_an_validate_doc($c['document'], ['classes' => $o['classes'] ?? null, 'mode' => $o['mode'] ?? 'stored', 'known_ids' => $o['known_ids'] ?? [], 'require_meta' => $o['require_meta'] ?? true]);
    $out['cases'][] = ['name' => $c['name'], 'ok' => $r['ok'], 'errors' => $pairs($r['errors']), 'warnings' => $pairs($r['warnings']), 'doc' => $r['doc'] ? ai_an_doc_json($r['doc']) : null];
}
$ont = [];
foreach ($rd('ontology.json')['classes'] as $c) $ont[$c['id']] = $c['name'];
foreach (['golden' => 'golden-1.0.json', 'future' => 'future-1.1.json'] as $k => $f) {
    $r = ai_an_validate_doc($rd($f), ['classes' => $ont]);
    $out[$k] = ['ok' => $r['ok'], 'errors' => $pairs($r['errors']), 'warnings' => $pairs($r['warnings']), 'json' => $r['doc'] ? ai_an_doc_json($r['doc']) : null];
}
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

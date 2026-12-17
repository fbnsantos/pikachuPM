<?php
// Constantes de topo de api/aiimage.php têm de estar definidas antes do bloco dos pedidos agent_* (e antes dos
// outros pontos de saída): uma `const` fora de classe só existe quando a execução passa por ela, e os pedidos dos
// agentes saem antes do fim do ficheiro. (Erro real: "Undefined constant AI_JOB_COLS" em agent_poll → HTTP 500.)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$lines = file(__DIR__ . '/../../api/aiimage.php');
$first = null;
foreach ($lines as $i => $l)
    if ($first === null && preg_match('/^if \(\$action === \'installer\'\)|^if \(str_starts_with\(\$action, \'agent_\'\)\)/', $l)) $first = $i + 1;
$late = [];
foreach ($lines as $i => $l)
    if (preg_match('/^const (\w+)/', $l, $m) && $first !== null && $i + 1 > $first) $late[] = "$m[1] (linha " . ($i + 1) . ")";
$ok = $first !== null && !$late;
echo ($ok ? 'OK   ' : 'FAIL ') . 'nenhuma const de topo depois do 1.º bloco de pedidos (linha ' . ($first ?? '?') . ')' . ($late ? ': ' . implode(', ', $late) : '') . "\n";
exit($ok ? 0 : 1);

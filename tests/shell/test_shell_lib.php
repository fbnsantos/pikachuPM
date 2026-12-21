<?php
// tests/shell/test_shell_lib.php — decisões puras do relay da Shell remota (api/shell_lib.php).
// Correr: php tests/shell/test_shell_lib.php
require __DIR__ . '/../../api/shell_lib.php';

$fail = 0;
function ok($c, string $m): void { global $fail; echo ($c ? "OK   " : "FAIL ") . $m . "\n"; if (!$c) $fail++; }

// long-poll
ok(sh_poll_hold([]) === 20, 'agente ≤ 1.1 (sem wait): 20 s como antes');
ok(sh_poll_hold(['wait' => 25]) === 25 && sh_poll_hold(['wait' => 600]) === 25 && sh_poll_hold(['wait' => 0]) === 1, 'wait pedido pelo agente: limitado a 1–25 s');
ok(sh_poll_hold(['nowait' => 1, 'wait' => 25]) === 0, 'nowait (--status) responde já');
ok(sh_poll_tick_us([]) === 500000 && sh_poll_tick_us([3]) === 150000, 'consulta à BD: 0,5 s em repouso, 0,15 s com shells abertas');

// pedidos de fecho
ok(sh_close_wakes([['id' => 1, 'sent_ago' => null]]), 'fecho nunca enviado acorda o long-poll');
ok(!sh_close_wakes([['id' => 1, 'sent_ago' => 3], ['id' => 2, 'sent_ago' => 14]]), 'fecho já enviado há < 15 s não acorda (agente que não fecha não entra em ciclo)');
ok(sh_close_wakes([['id' => 1, 'sent_ago' => 3], ['id' => 2, 'sent_ago' => 15]]), 'fecho reenviado ao fim de 15 s');
ok(!sh_close_wakes([]), 'sem fechos pendentes');

// sessões perdidas pelo agente
$open = [['id' => 5, 'idle' => 30], ['id' => 6, 'idle' => 2], ['id' => 7, 'idle' => null], ['id' => 8, 'idle' => 300]];
ok(sh_lost_sessions($open, [8]) === [5, 7], 'perdidas: open no PK, ausentes do agente e sem actividade há ≥ 10 s');
ok(sh_lost_sessions($open, [5, 6, 7, 8]) === [], 'o agente tem todas → nenhuma perdida');

// input só para sessões do agente
ok(sh_input_sessions([3, 4], [9, 3]) === [3, 4, 9], 'input: sessões do agente + abertas nesta resposta (sem repetidos)');
ok(sh_input_sessions([], []) === [] && sh_input_sessions([0, -1], []) === [], 'input: nenhuma sessão → nenhum input (antes: input órfão em ciclo)');

// actualização
$L = '1.2';
$d = fn(array $x) => $x + ['agent_version' => '1.1', 'update_requested' => 0, 'offered_ago' => null];
$r = sh_update_decision($d([]), false, $L, true);
ok($r['offer'] && $r['auto'] && $r['fail'] === null, 'agente antigo sem shells: actualização automática oferecida');
ok(!sh_update_decision($d([]), true, $L, true)['offer'], 'com shells abertas nunca se oferece');
ok(!sh_update_decision($d([]), false, $L, false)['offer'], 'automática desligada ($shell_auto_update = false)');
ok(!sh_update_decision($d(['agent_version' => '1.2']), false, $L, true)['offer'] && !sh_update_decision($d(['agent_version' => '']), false, $L, true)['offer'],
   'versão actual ou desconhecida: nada a fazer');
ok(!sh_update_decision($d(['offered_ago' => 3600]), false, $L, true)['offer'], 'automática já oferecida há 1 h: espera 6 h');
ok(sh_update_decision($d(['offered_ago' => 21600]), false, $L, true)['auto'], 'automática volta a ser oferecida ao fim de 6 h');
$r = sh_update_decision($d(['update_requested' => 1, 'offered_ago' => 30]), false, $L, true);
ok(!$r['offer'] && str_contains((string)$r['fail'], 'continua em v1.1'), 'oferecida há 30 s e o agente voltou antigo → falhou (sem ciclo de descargas)');
$r = sh_update_decision($d(['update_requested' => 1]), false, $L, false);
ok($r['offer'] && !$r['auto'], 'pedido manual (botão) funciona mesmo com a automática desligada');
ok(sh_update_decision($d(['update_requested' => 1, 'offered_ago' => 500]), false, $L, true)['offer'], 'pedido manual depois de uma oferta antiga: oferece de novo');
ok(!sh_update_decision($d(['agent_version' => '1.10']), false, '1.9', true)['offer'], 'comparação de versões numérica (1.10 > 1.9)');

// estatísticas
$s = sh_clean_stats(['requests' => '12', 'dns' => 1, 'cpu_pct' => 0.123, 'state' => 'inactivo', 'evil' => '<script>', 'threads' => -4]);
ok($s === ['requests' => 12, 'dns' => 1, 'threads' => 0, 'cpu_pct' => 0.12, 'state' => 'inactivo'], 'estatísticas: só campos conhecidos e números ' . json_encode($s));
ok(sh_clean_stats('x') === null && sh_clean_stats([]) === null, 'estatísticas inválidas ignoradas');

echo $fail ? "\n$fail falha(s)\n" : "\nTudo ok\n";
exit($fail ? 1 : 0);

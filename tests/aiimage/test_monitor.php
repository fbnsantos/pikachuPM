<?php
// Teste da supervisão (métricas agregadas, alertas, registos incrementais) sem MySQL.
// Uso: php tests/aiimage/test_monitor.php   (código 0 = tudo ok)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$src = file_get_contents(__DIR__ . '/../../api/aiimage.php');
if (!preg_match('/\n(function ai_n\(.*?)\n\$action = \$_GET/s', $src, $m)) { fwrite(STDERR, "bloco não encontrado\n"); exit(1); }
function ai_str($v, int $n): string { return mb_substr((string)$v, 0, $n); }   // (fora do bloco)
eval($m[1]);

$fails = 0;
function ok($c, $msg) { global $fails; echo ($c ? 'OK   ' : 'FAIL ') . $msg . "\n"; if (!$c) $fails++; }

// ── configuração ──
$c = ai_mon_config(['disk_pct' => 99, 'gpu_temp_c' => 10, 'offline_on' => false, 'm5_days' => '3', 'x' => 1]);
ok($c['disk_pct'] === 50 && $c['gpu_temp_c'] === 50 && $c['offline_on'] === 0 && $c['m5_days'] === 3 && !isset($c['x']) && $c['h1_days'] === 90,
   'configuração limitada (percentagens, temperaturas, retenção) e valores por omissão');
$C = ai_mon_config([]);

// ── linhas de métricas ──
$M = ai_norm_metrics(['cpu_pct' => 37.5, 'cpu_temp' => 61, 'cores' => 8, 'mem' => ['total' => 16 * 1073741824, 'available' => 4 * 1073741824],
                      'disk' => ['total' => 1000 * 1073741824, 'free' => 30 * 1073741824],
                      'gpus' => [['name' => 'A', 'util' => 90, 'mem_used' => 20000, 'mem_total' => 24576, 'temp' => 88], ['name' => 'B', 'util' => 0, 'mem_used' => 0, 'mem_total' => 24576, 'temp' => 40]],
                      'gpu_procs' => [['pid' => 10, 'name' => 'python', 'mem' => 20000, 'gpu' => 0], ['pid' => 11, 'name' => 'x', 'mem' => 5, 'gpu' => 0], 'lixo']]);
ok($M['cpu_temp'] == 61 && count($M['gpu_procs']) === 2, 'métricas normalizadas: temperatura do CPU, processos nas GPUs (lixo ignorado)');
$R = ai_metric_rows($M, 3);
ok(count($R) === 3 && $R[0]['gpu'] === -1 && $R[0]['mem_used'] === 12288 && $R[0]['mem_total'] === 16384 && $R[0]['disk_free'] === 30720 && $R[0]['procs'] === 3 && $R[0]['temp'] == 61,
   'linha do servidor: CPU, RAM usada (MB), disco livre (MB), trabalhos, temperatura');
ok($R[1]['gpu'] === 0 && $R[1]['util'] == 90 && $R[1]['mem_used'] === 20000 && $R[1]['procs'] === 2 && $R[2]['procs'] === 0, 'uma linha por GPU (processos contados por GPU)');
$P = ai_metric_points([['bucket' => 300, 'gpu' => -1, 'n' => 4, 'util_sum' => 100, 'util_max' => 50, 'mem_used_max' => 1, 'mem_total' => 2, 'temp_max' => null, 'disk_free_min' => 5, 'procs_max' => 1],
                       ['bucket' => 300, 'gpu' => 0, 'n' => 0, 'util_sum' => 0, 'util_max' => null, 'mem_used_max' => null, 'mem_total' => null, 'temp_max' => 70, 'disk_free_min' => null, 'procs_max' => 0]]);
ok($P['-1'][0]['util'] == 25 && $P['0'][0]['util'] === null && $P['0'][0]['temp'] == 70, 'pontos: média = soma / amostras; sem amostras → null');

// ── alertas por servidor ──
$A = ai_alert_server($M, 7, 'gpu-01', $C, []);
ok(isset($A['srv:7:gpu0']) && $A['srv:7:gpu0'][1] === 'warning' && !isset($A['srv:7:gpu1']) && strpos($A['srv:7:gpu0'][2], '88 °C') !== false, 'GPU a 88 °C (limite 85) → aviso; a outra GPU não');
ok(($A['srv:7:disk'][1] ?? '') === 'critical' && !isset($A['srv:7:cpu']), '30 GB livres (3 %, limite 10 %) → crítico (abaixo de metade); CPU a 61 °C sem alerta');
$M2 = $M; $M2['disk'] = ['total' => 1000 * 1073741824, 'free' => 150 * 1073741824];
ok(!isset(ai_alert_server($M2, 7, 'g', $C, [])['srv:7:disk']), 'disco com 15 % e 150 GB livres → sem alerta');
$M2['disk']['free'] = 80 * 1073741824;
ok((ai_alert_server($M2, 7, 'g', $C, [])['srv:7:disk'][1] ?? '') === 'warning', '8 % livres → aviso');
$M2['disk']['free'] = 4 * 1073741824;
ok((ai_alert_server($M2, 7, 'g', $C, [])['srv:7:disk'][1] ?? '') === 'critical', '0,4 % / 4 GB livres → crítico');
$M2['disk']['free'] = 110 * 1073741824;
ok(isset(ai_alert_server($M2, 7, 'g', $C, ['srv:7:disk' => 1])['srv:7:disk']) && !isset(ai_alert_server($M2, 7, 'g', $C, [])['srv:7:disk']), 'histerese do disco: 11 % mantém o alerta aberto, não abre um novo');
$M3 = $M; $M3['gpus'][0]['temp'] = 82;
ok(isset(ai_alert_server($M3, 7, 'g', $C, ['srv:7:gpu0' => 1])['srv:7:gpu0']) && !isset(ai_alert_server($M3, 7, 'g', $C, [])['srv:7:gpu0']), 'histerese da temperatura: 82 °C mantém aberto (fecha abaixo de 80)');
$M3['gpus'][0]['temp'] = 96;
ok(ai_alert_server($M3, 7, 'g', $C, [])['srv:7:gpu0'][1] === 'critical', 'GPU a 96 °C → crítico');
$M3['cpu_temp'] = 95;
ok(isset(ai_alert_server($M3, 7, 'g', $C, [])['srv:7:cpu']), 'CPU a 95 °C → alerta');
ok(ai_alert_server($M3, 7, 'g', ai_mon_config(['gpu_temp_on' => 0, 'cpu_temp_on' => 0, 'disk_on' => 0]), []) === [], 'alertas desligados na configuração');

// ── registos incrementais ──
$ch = fn($off, $text, $len = null) => ['off' => $off, 'len' => $len ?? strlen($text), 'text' => $text];
ok(ai_log_merge(null, $ch(0, "a\nb\n"), false) === ["a\nb\n", 4], '1.º pedaço: acrescenta e passa a ter 4 bytes');
ok(ai_log_merge(4, $ch(0, "a\nb\n"), false) === null, 'pedaço repetido (ack perdido) → ignorado');
ok(ai_log_merge(4, $ch(2, "b\nc\n"), false) === ["c\n", 6], 'sobreposição: só o que falta');
[$t, $h] = ai_log_merge(4, $ch(100, "z\n"), false);
ok($h === 102 && strpos($t, 'não transferidos') !== false && substr($t, -2) === "z\n", 'lacuna (o agente saltou para o fim) → marca a lacuna');
ok(ai_log_merge(0, $ch(0, "x\n##pk-progress {\"pct\":5}\ny\n"), true)[0] === "x\ny\n", 'linhas de progresso tiradas do stdout');
ok(ai_log_merge(0, ['off' => -1, 'len' => 1, 'text' => 'a'], false) === null && ai_log_merge(0, 'x', false) === null && ai_log_merge(0, ['off' => 0, 'len' => 1], false) === null, 'pedaços inválidos ignorados');
ok(ai_log_merge(0, $ch(0, "a\0b\xff\n"), false)[0] === "ab?\n", 'NUL e UTF-8 inválido limpos');
$cols = $vals = [];
ai_log_sql('err_log', 'err', ["ab", 9], $cols, $vals);
ok(count($cols) === 3 && $cols[0] === 'err_ack=?' && strpos($cols[1], 'err_log=IF(err_total IS NULL') === 0 && $cols[2] === 'err_total=COALESCE(err_total, 0)+?' && $vals === [9, 'ab', 'ab', 2],
   'SQL: ack, texto (o 1.º substitui o fim antigo), total — por esta ordem');
$cols = $vals = [];
ai_log_sql('log', 'log', ['', 9], $cols, $vals);
ok($cols === ['log_ack=?'], 'sem texto novo: só o ack');
ok(ai_utf8_cut("a\xc3") === 'a' && ai_utf8_cut("aç") === 'aç' && ai_utf8_cut("a\xe2\x82") === 'a' && ai_utf8_cut('abc') === 'abc', 'corte UTF-8 no fim de um pedaço');

echo $fails ? "$fails falha(s)\n" : "Tudo ok\n";
exit($fails ? 1 : 0);

<?php
// Teste da monitorização do servidor do PK (ai_pk_stats / ai_pk_tick) com um /proc simulado.
// Uso: php tests/aiimage/test_pk_stats.php   (código 0 = tudo ok). Não precisa de MySQL.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$src = file_get_contents(__DIR__ . '/../../api/aiimage.php');
if (!preg_match('/(const AI_STAT_GAP.*?)\n\/\/ ── Assinatura das releases/s', $src, $m)) { fwrite(STDERR, "bloco não encontrado\n"); exit(1); }
eval($m[1]);

$fails = 0;
function ok($c, $msg) { global $fails; echo ($c ? 'OK   ' : 'FAIL ') . $msg . "\n"; if (!$c) $fails++; }

$P = sys_get_temp_dir() . '/aiimg-proc-' . bin2hex(random_bytes(4));
mkdir("$P/net", 0700, true);
$cache = "$P/cache.json";
// estado simulado: jiffies totais e ocupados, bytes de rede
$J = ['busy' => 0, 'idle' => 0, 'iow' => 0, 'rx' => 0, 'tx' => 0];
function put() {
    global $P, $J;
    // user nice system idle iowait irq softirq steal guest guest_nice
    file_put_contents("$P/stat", sprintf("cpu  %d 0 0 %d %d 0 0 0 0 0\ncpu0 1 0 0 1 0 0 0 0 0 0\n", $J['busy'], $J['idle'], $J['iow']));
    file_put_contents("$P/net/dev", "Inter-|   Receive |  Transmit\n face |bytes packets errs drop fifo frame compressed multicast|bytes packets\n"
        . sprintf("    lo: 999999 1 0 0 0 0 0 0 999999 1 0 0 0 0 0 0\n  eth0: %d 1 0 0 0 0 0 0 %d 1 0 0 0 0 0 0\n", $J['rx'], $J['tx'])
        . " veth12ab: 555555 1 0 0 0 0 0 0 555555 1 0 0 0 0 0 0\ndocker0: 777 1 0 0 0 0 0 0 777 1 0 0 0 0 0 0\n");
    file_put_contents("$P/loadavg", "4.50 2.25 1.00 3/412 12345\n");
    file_put_contents("$P/meminfo", "MemTotal:       16000000 kB\nMemFree:  100 kB\nMemAvailable:    4000000 kB\nSwapTotal: 2000000 kB\nSwapFree: 1500000 kB\n");
}
// avança $secs segundos com $pct% de CPU ocupado (100 jiffies/s) e $bps bytes/s de rede
function step($secs, $pct, $bps = 1000) {
    global $J;
    $j = 100 * $secs;
    $J['busy'] += (int)round($j * $pct / 100);
    $J['idle'] += $j - (int)round($j * $pct / 100);
    $J['rx'] += $bps * $secs;
    $J['tx'] += (int)($bps * $secs / 2);
    put();
}
put();
$t = 1800000000.0;
$s = ai_pk_stats($P, $cache, $t, false);
ok($s['cpu']['now'] === null && $s['samples'] === 0, 'primeira leitura: sem amostra anterior → CPU "a recolher"');
ok($s['load'] === [4.5, 2.25, 1.0] && $s['procs'] === ['running' => 3, 'total' => 412], 'load average 1/5/15 e processos de /proc/loadavg');
ok($s['mem'] === ['total' => 16384000000, 'available' => 4096000000] && $s['swap']['free'] === 1536000000, 'memória disponível e swap');
ok($s['net']['ifaces'] === ['eth0'], 'rede: ignora lo, veth e docker');
ok(is_array($s['disk']) && $s['disk']['total'] > 0, 'disco da pasta do PK');

// 15 min a 20 % e depois 1 min a 80 %, um pedido a cada 20 s
for ($i = 0; $i < 45; $i++) { step(20, 20); $t += 20; ai_pk_stats($P, $cache, $t, false); }
for ($i = 0; $i < 3; $i++) { step(20, 80, 4000); $t += 20; $s = ai_pk_stats($P, $cache, $t, false); }
ok($s['cpu']['now']['pct'] == 80 && $s['cpu']['now']['span'] == 20, 'CPU utilizado agora = 80% (diferença das 2 últimas leituras)');
[$a1, $a5, $a15] = $s['cpu']['avg'];
ok($a1['pct'] == 80 && $a1['span'] == 60, 'média 1 min = 80%');
ok(abs($a5['pct'] - 32) < 0.2 && $a5['span'] == 300, 'média 5 min = 32% (1 min a 80 + 4 a 20) → ' . $a5['pct']);
ok(abs($a15['pct'] - 24) < 0.2 && $a15['span'] == 900, 'média 15 min = 24% → ' . $a15['pct']);
ok($s['load'][0] == 4.5 && $s['cpu']['now']['pct'] != $s['load_per_cpu'][0] * 100, 'load average e CPU utilizado são valores separados');
ok($s['net']['now'] === ['rx' => 4000, 'tx' => 2000, 'span' => 20], 'rede agora: 4000/2000 B/s');
ok(abs($s['net']['avg5']['rx'] - 1600) < 1, 'rede média 5 min ≈ 1600 B/s → ' . $s['net']['avg5']['rx']);
$n = count(json_decode(file_get_contents($cache), true));
ok($n === 49 && AI_STAT_KEEP / AI_STAT_GAP <= 120, "cache limitada ($n amostras, " . filesize($cache) . ' bytes)');

$c2 = "$P/c3.json"; $t2 = $t;
for ($i = 0; $i < 180; $i++) { $t2 += 10; ai_pk_stats($P, $c2, $t2, false); }
$n2 = count(json_decode(file_get_contents($c2), true));
ok($n2 <= AI_STAT_KEEP / AI_STAT_GAP + 1, "30 min de pedidos a cada 10 s → $n2 amostras (" . filesize($c2) . ' bytes)');

// pedidos seguidos (vários browsers) não escrevem a cada pedido
$mt = md5_file($cache);
step(3, 50); $s = ai_pk_stats($P, $cache, $t + 3, false);
ok(md5_file($cache) === $mt, 'pedido 3 s depois não escreve na cache');
ok($s['cpu']['now']['span'] == 3 && $s['cpu']['now']['pct'] == 50, 'mas calcula o CPU contra a última amostra');
$t += 3;

// sem pedidos durante 1 h: médias antigas deixam de ser válidas
step(3600, 10); $t += 3600;
$s = ai_pk_stats($P, $cache, $t, false);
ok($s['cpu']['now'] === null && $s['cpu']['avg'] === [null, null, null], 'amostras com mais de 20 min descartadas (sem médias falsas)');

// reinício do servidor: contadores voltam a zero
step(20, 30); $t += 20; ai_pk_stats($P, $cache, $t, false);
$J = ['busy' => 0, 'idle' => 0, 'iow' => 0, 'rx' => 0, 'tx' => 0];
step(20, 40); $t += 20;
$s = ai_pk_stats($P, $cache, $t, false);
ok($s['cpu']['now'] === null && $s['samples'] === 0, 'reinício (contadores a descer) → recomeça sem valores negativos');

// iowait e cache corrompida
step(20, 10); $J['iow'] += 500; $J['idle'] += 500; put(); $t += 20;
$s = ai_pk_stats($P, $cache, $t, false);
ok($s['cpu']['now']['iowait'] > 0 && $s['cpu']['now']['pct'] < 15, 'iowait reportado à parte (não conta como CPU utilizado)');
file_put_contents($cache, '{lixo');
$s = ai_pk_stats($P, $cache, $t + 20, false);
ok($s['cpu']['now'] === null && is_array(json_decode(file_get_contents($cache), true)), 'cache corrompida é ignorada e reescrita');

// sem /proc (ex.: Windows/macOS): não falha
$s = ai_pk_stats("$P/nada", "$P/c2.json", $t, false);
ok($s['cpu']['now'] === null && $s['load'] === null && $s['mem'] === null && $s['net'] === null, 'sem /proc → campos vazios, sem erros');

// arranque a frio real (lê o /proc verdadeiro uma 2.ª vez 0,25 s depois)
if (is_readable('/proc/stat')) {
    $t0 = microtime(true);
    $s = ai_pk_stats('/proc', "$P/real.json");
    ok($s['cpu']['now'] !== null && microtime(true) - $t0 < 1, 'arranque a frio com /proc real: CPU em ' . round((microtime(true) - $t0) * 1000) . ' ms');
    $t0 = microtime(true);
    for ($i = 0; $i < 200; $i++) ai_pk_stats('/proc', "$P/real.json");
    ok(true, sprintf('custo por pedido com cache quente: %.2f ms', (microtime(true) - $t0) / 200 * 1000));
}

array_map('unlink', array_filter(glob("$P/{,net/}*", GLOB_BRACE), 'is_file'));
@rmdir("$P/net");
@rmdir($P);
echo "\n$fails falha(s)\n";
exit($fails ? 1 : 0);

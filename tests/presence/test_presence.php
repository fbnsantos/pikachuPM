<?php
// Contadores do cabeçalho: php tests/presence/test_presence.php   (SQLite em memória, sem MySQL)
require __DIR__ . '/../../api/presence_lib.php';
$fails = 0;
function ok(bool $c, string $m): void { global $fails; echo ($c ? 'OK   ' : 'FALHA ') . $m . "\n"; if (!$c) $fails++; }
/** Traduz só o intervalo de datas do MySQL. */
class TestPDO extends PDO {
    #[\ReturnTypeWillChange]
    public function query($q, $mode = null, ...$a) {
        return parent::query(str_replace('DATE_SUB(NOW(), INTERVAL 24 HOUR)', "datetime('now','-24 hours')", $q));
    }
}
$pdo = new TestPDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
pk_presence_init($pdo); pk_presence_init($pdo);
$t = 1800000000;
ini_set('error_log', '/dev/null');
ok(pk_presence_counts($pdo, $t) === ['online' => 0, 'sessions' => 0, 'failed' => null], 'vazio; sem login_attempts o valor é desconhecido, não 0');
$pdo->exec("CREATE TABLE login_attempts (success INT, attempted_at TEXT)");
$pdo->exec("INSERT INTO login_attempts VALUES (0,datetime('now','-1 hours')),(0,datetime('now','-23 hours')),(0,datetime('now','-25 hours')),(1,datetime('now'))");
ok(pk_presence_counts($pdo, $t)['failed'] === 2, 'só contam os falhados das últimas 24 h');
pk_presence_touch($pdo, 'a', 1, $t); pk_presence_touch($pdo, 'a', 1, $t); pk_presence_touch($pdo, 'b', 1, $t); pk_presence_touch($pdo, 'c', 2, $t - 3600);
$c = pk_presence_counts($pdo, $t);
ok($c['online'] === 1 && $c['sessions'] === 2, 'dois browsers do mesmo utilizador contam uma vez; quem fechou a página fica só autenticado');
ok(!$pdo->query("SELECT COUNT(*) FROM user_presence WHERE sid_hash IN ('a','b','c')")->fetchColumn(), 'o id da sessão não é guardado');
pk_presence_leave($pdo, 'a');
ok(pk_presence_counts($pdo, $t)['online'] === 1, 'sair num browser mantém o outro');
pk_presence_leave($pdo, 'b');
ok(pk_presence_counts($pdo, $t)['online'] === 0, 'sair em todos deixa de contar');
pk_presence_touch($pdo, 'd', 3, $t + 86400);
ok((int)$pdo->query("SELECT COUNT(*) FROM user_presence")->fetchColumn() === 1, 'sessões com mais de 24 h são limpas');
echo $fails ? "$fails FALHAS\n" : "0 falhas\n";
exit($fails ? 1 : 0);

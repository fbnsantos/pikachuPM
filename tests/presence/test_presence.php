<?php
// Contadores do cabeçalho: php tests/presence/test_presence.php   (SQLite em memória, sem MySQL)
require __DIR__ . '/../../api/presence_lib.php';
$fails = 0;
function ok(bool $c, string $m): void { global $fails; echo ($c ? 'OK   ' : 'FALHA ') . $m . "\n"; if (!$c) $fails++; }
/** Traduz só o intervalo de datas do MySQL. */
class TestPDO extends PDO {
    #[\ReturnTypeWillChange]
    public function query($q, $mode = null, ...$a) {
        return parent::query(str_replace(['DATE_SUB(NOW(), INTERVAL 24 HOUR)', 'UNIX_TIMESTAMP(attempted_at)'], ["datetime('now','-24 hours')", "CAST(strftime('%s', attempted_at) AS INT)"], $q));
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

// ── listas por trás dos contadores ──
$pdo->exec("DELETE FROM user_presence"); $pdo->exec("DROP TABLE login_attempts");
$pdo->exec("CREATE TABLE user_tokens (user_id INT, username TEXT, full_name TEXT)");
$pdo->exec("INSERT INTO user_tokens VALUES (1,'ana','Ana Silva'),(2,'rui',NULL)");
pk_presence_touch($pdo, 'a', 1, $t - 30); pk_presence_touch($pdo, 'b', 1, $t - 4000); pk_presence_touch($pdo, 'c', 2, $t - 7200); pk_presence_touch($pdo, 'd', 9, $t - 9000);
$u = pk_presence_users($pdo, $t); $c = pk_presence_counts($pdo, $t);
ok($u[0] === ['name' => 'Ana Silva', 'username' => 'ana', 'online' => true, 'ago' => 30, 'sessions' => 2] && $u[1]['name'] === 'rui' && !$u[1]['online'] && $u[2]['name'] === 'Utilizador 9', 'uma linha por utilizador, com nome e estado');
ok(count($u) === $c['sessions'] && count(array_filter($u, fn($x) => $x['online'])) === $c['online'], 'a lista bate certo com os contadores');
$pdo->exec("CREATE TABLE login_attempts (id INTEGER PRIMARY KEY, username TEXT, ip_address TEXT, success INT, attempted_at TEXT)");
$pdo->exec("INSERT INTO login_attempts (username, ip_address, success, attempted_at) VALUES ('velho','1.1.1.1',0,datetime('now','-30 hours')),('ANA','10.0.0.1',0,datetime('now','-2 hours')),('ana','10.0.0.1',1,datetime('now','-1 hours')),('root','6.6.6.6',0,datetime('now','-10 minutes'))");
$f = pk_presence_failed($pdo);
ok(array_column($f, 'username') === ['root', 'ANA'] && !$f[0]['known'] && !$f[0]['later_ok'] && $f[1]['known'] && $f[1]['later_ok'] && $f[0]['ip'] === '6.6.6.6' && abs(time() - 600 - $f[0]['at']) < 5, 'falhados em 24 h: quem, de onde, quando, e se entrou depois');
ok(count($f) === pk_presence_counts($pdo, $t)['failed'], 'a lista de falhados bate certo com o contador');
ok(!pk_presence_is_admin($pdo, 1), 'sem admin_users ninguém é administrador');
$pdo->exec("CREATE TABLE admin_users (user_id INT)"); $pdo->exec("INSERT INTO admin_users VALUES (1)");
ok(pk_presence_is_admin($pdo, 1) && !pk_presence_is_admin($pdo, 2), 'só quem está em admin_users vê as tentativas');
echo $fails ? "$fails FALHAS\n" : "0 falhas\n";
exit($fails ? 1 : 0);

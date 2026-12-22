<?php
// Shell remota pelo Installation Manager (api/aiimage_shell.php), em SQLite: quando se envia o instalador e o que fica no fim.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/aiimage_shell.php';
$fails = 0;
function ok($c, $m) { global $fails; echo ($c ? 'OK   ' : 'FAIL ') . $m . "\n"; if (!$c) $fails++; }
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE shell_devices (id INTEGER PRIMARY KEY, owner_id INT, name TEXT, notes TEXT, shared INT DEFAULT 1, pair_code TEXT, pair_expires TEXT, token_hash TEXT)");
$pdo->exec("CREATE TABLE aiimg_installs (id INTEGER PRIMARY KEY, server_id INT, mode TEXT, params_json TEXT, approved_by INT, recover_of INT, shell_device_id INT)");
$R = json_decode(file_get_contents(__DIR__ . '/../../assets/aiimage/recipes/remote-shell.json'), true);
$S = ['id' => 3, 'owner_id' => 2, 'name' => 'gpu "1" $(x)'];
function row($id) { global $pdo; return $pdo->query("SELECT * FROM aiimg_installs WHERE id=$id")->fetch(); }
function add($id, $by, $p = '{}', $mode = 'apply', $of = null) { global $pdo; $pdo->prepare("INSERT INTO aiimg_installs VALUES (?,3,?,?,?,?,NULL)")->execute([$id, $mode, $p, $by, $of]); }
function offer($id, $r = null) { global $pdo, $R, $S; return ai_shell_offer($pdo, row($id), $r ?? $R, $S, 'https://pk/api/shell.php', fn($t) => 'sig:' . md5($t), fn($u) => $u === 1); }
$devs = fn() => $pdo->query('SELECT * FROM shell_devices')->fetchAll();

add(1, null); add(2, 2); add(3, 1, '{}', 'dry_run');
ok(offer(1) === null && offer(2) === null && offer(3) === null && !$devs(), 'sem aprovação de um administrador (ou dry-run) não há instalador nem código');
add(4, 1);
ok(offer(4, ['operations' => ['pip_install']]) === null, 'outra receita não leva o instalador');
$o = offer(4); $m = json_decode($o['manifest'], true); $d = $devs()[0];
ok($o['signature'] === 'sig:' . md5($o['manifest']) && $m['install_id'] === 4 && $m['product'] === 'pk-shell-agent', 'instalador assinado e ligado ao pedido');
ok((int)$d['owner_id'] === 2 && (int)$d['shared'] === 0 && !$d['token_hash'], 'o computador fica do dono do servidor, privado');
ok(str_contains($m['script'], 'PAIR_CODE = "' . $d['pair_code'] . '"') && str_contains($m['script'], 'API_URL = "https://pk/api/shell.php"') && str_contains($m['script'], 'DEVICE_NAME = "gpu 1 x"'), 'script com URL e código; o nome não traz aspas para o código');
ok(json_decode(offer(4)['manifest'], true) === $m && count($devs()) === 1, 'reenvio: o mesmo código, sem criar outro computador');
$pdo->exec("UPDATE shell_devices SET token_hash='h', pair_code=NULL");
ok(offer(4) === null, 'código já usado: não gera outro');
ai_shell_finish($pdo, row(4), true);
ok(count($devs()) === 1 && row(4)['shell_device_id'], 'instalação concluída: o computador fica');
add(5, 1, '{}', 'recover', 4);
ai_shell_finish($pdo, row(5), false);
ok($devs()[0]['token_hash'] === 'h', 'recuperação falhada não mexe no acesso');
ai_shell_finish($pdo, row(5), true);
ok($devs()[0]['token_hash'] === null, 'recuperação: o acesso é revogado');
add(6, 1, '{"shared":true}'); offer(6);
ok((int)$devs()[1]['shared'] === 1, 'parâmetro shared: todos os utilizadores do PK');
ai_shell_finish($pdo, row(6), true);
ok(count($devs()) === 1 && !row(6)['shell_device_id'], 'já estava instalada (código por usar): o computador criado é removido');
add(7, 1); offer(7); $pdo->exec("UPDATE shell_devices SET token_hash='h7' WHERE id=" . row(7)['shell_device_id']);
ai_shell_finish($pdo, row(7), false);
ok(count($devs()) === 1, 'instalação falhada: não fica acesso');
echo $fails ? "\n$fails FALHA(S)\n" : "\nTudo ok\n";
exit($fails ? 1 : 0);

<?php
// TLS nas portas principais MQTT (port_tls) e WebSockets (ws_tls): php tests/broker/test_mqtt_tls.php
define('PK_BROKER_KEY', 'teste');
require __DIR__ . '/../../api/broker_lib.php';
$fails = 0;
function ok(bool $c, string $m): void { global $fails; echo ($c ? 'OK   ' : 'FALHA ') . $m . "\n"; if (!$c) $fails++; }

// bk_bundle só faz SELECT … → base de dados vazia
class NoStmt extends PDOStatement { public function __construct() {} public function execute(?array $p = null): bool { return true; }
    public function fetchAll(int $m = PDO::FETCH_DEFAULT, ...$a): array { return []; } }
class NoPdo extends PDO { public function __construct() {} public function prepare(string $q, array $o = []): PDOStatement|false { return new NoStmt(); } }
function conf(array $m, array $srv = []): array {
    $b = bk_bundle(new NoPdo(), $srv + ['id' => 1, 'name' => 't', 'config_rev' => 1, 'mqtt_json' => json_encode($m), 'webrtc_json' => '{"enabled":false}', 'extra_services' => '', 'hostname' => 'h', 'last_ip' => '']);
    return [$b['mosquitto']['files']['/etc/mosquitto/conf.d/pk.conf'], $b];
}
/** Blocos listener: porta => linhas */
function listeners(string $c): array {
    $o = []; $p = null;
    foreach (explode("\n", $c) as $l) { if (preg_match('/^listener (\d+)/', $l, $x)) { $p = $x[1]; $o[$p] = []; } elseif ($p && $l !== '' && $l[0] !== '#') $o[$p][] = $l; }
    return $o;
}
$tls = ['certfile /c/a.crt', 'keyfile /c/a.key'];
$files = ['certfile' => '/c/a.crt', 'keyfile' => '/c/a.key'];

[$c] = conf([]);
ok(listeners($c) === ['1883' => ['protocol mqtt'], '9001' => ['protocol websockets']], 'configuração antiga: igual ao que era');
[$c] = conf($files + ['tls_port' => 8883]);
ok(listeners($c) === ['1883' => ['protocol mqtt'], '9001' => ['protocol websockets'], '8883' => ['protocol mqtt', ...$tls]], 'sem a opção, a 1883 continua sem cifra ao lado da 8883');
[$c] = conf($files + ['port_tls' => true]);
ok(listeners($c) === ['1883' => ['protocol mqtt', ...$tls], '9001' => ['protocol websockets']], '1883 cifrada; WebSockets não muda');
[$c] = conf($files + ['port_tls' => true, 'bind' => '10.0.0.1', 'cafile' => '/c/ca.crt', 'tls_port' => 8883, 'wss_port' => 8084]);
ok(str_contains($c, "listener 1883 10.0.0.1\nprotocol mqtt\ncertfile /c/a.crt\nkeyfile /c/a.key\ncafile /c/ca.crt\n") && count(listeners($c)) === 4, 'com bind, cafile e as outras portas TLS');
[$c] = conf(['port_tls' => true]);
ok(!isset(listeners($c)['1883']), 'sem certificado a 1883 não abre em texto simples');
[$c] = conf($files + ['ws_tls' => true]);
ok(listeners($c) === ['1883' => ['protocol mqtt'], '9001' => ['protocol websockets', ...$tls]], '9001 cifrada; a 1883 não muda');
[$c] = conf($files + ['port_tls' => true, 'ws_tls' => true]);
ok(listeners($c) === ['1883' => ['protocol mqtt', ...$tls], '9001' => ['protocol websockets', ...$tls]], 'as duas cifradas');
[$c] = conf(['port_tls' => true, 'ws_tls' => true]);
ok(listeners($c) === [], 'sem certificado nenhuma das duas abre em texto simples');
[$c] = conf($files + ['ws_tls' => true, 'ws_enabled' => false]);
ok(!isset(listeners($c)['9001']), 'WebSockets desligado continua desligado');
[$c, $b] = conf(['port_tls' => true], ['cert_pem' => 'PEM', 'cert_key_enc' => bk_encrypt('KEY')]);
$f = $b['mosquitto']['files'];
ok(listeners($c)['1883'][1] === 'certfile /etc/mosquitto/certs/server.crt' && $f['/etc/mosquitto/certs/server.crt'] === 'PEM' && $f['/etc/mosquitto/certs/server.key'] === 'KEY', 'certificado carregado no PK');
[$c, $b] = conf(['port_tls' => true, 'acme_domains' => 'b.exemplo.pt']);
ok(listeners($c)['1883'][1] === "certfile {$b['acme']['certfile']}", "Let's Encrypt");

$e = fn(array $m, bool $h = false) => bk_mqtt_tls_error($m + bk_mqtt_defaults(), $h);
ok($e([]) === null && $e(['tls_port' => 1883]) === null, 'validação: só se aplica com a opção ligada');
ok(str_contains((string)$e(['port_tls' => true]), 'certificado') && str_contains((string)$e(['port_tls' => true, 'certfile' => '/c/a.crt']), 'certificado'), 'validação: recusa sem certificado ou só com metade');
ok($e(['port_tls' => true], true) === null && $e($files + ['port_tls' => true]) === null && $e(['port_tls' => true, 'acme_domains' => 'b.exemplo.pt']) === null, 'validação: aceita as três origens de certificado');
ok(str_contains((string)$e($files + ['port_tls' => true, 'tls_port' => 1883]), 'já fica cifrada'), 'validação: a mesma porta duas vezes');
ok($e(['port_tls' => true, 'enabled' => false]) === null, 'validação: Mosquitto não gerido');
ok(str_contains((string)$e(['ws_tls' => true]), '9001') && $e(['ws_tls' => true], true) === null && $e(['ws_tls' => true, 'ws_enabled' => false]) === null, 'validação: WebSockets precisa de certificado, só se estiver activo');
ok(str_contains((string)$e($files + ['ws_tls' => true, 'wss_port' => 9001]), 'já fica cifrada'), 'validação: a mesma porta WebSockets duas vezes');
ok(bk_clean_cfg(['port_tls' => 1], bk_mqtt_defaults())['port_tls'] === true, 'a opção é gravada como booleano');
echo "\n$fails falha(s)\n";
exit($fails ? 1 : 0);

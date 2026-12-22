<?php
// Comando de instalação do ShellMQ: php tests/shellmq/test_quick_install.php   (sem rede, sem root e sem MySQL)
define('PK_BROKER_KEY', 'teste');
require __DIR__ . '/../../api/shellmq_lib.php';
$fails = 0;
function ok(bool $c, string $m): void { global $fails; echo ($c ? 'OK   ' : 'FALHA ') . $m . "\n"; if (!$c) $fails++; }

// ── password e porta ──
$rec = fn(array $o = []) => $o + ['name' => 'L', 'ws_url' => 'wss://vcriis01.inesctec.pt:9001/mqtt', 'mqtt_host' => null, 'mqtt_port' => 1883, 'mqtt_tls' => 0, 'username' => 'shelluser', 'pass_enc' => bk_encrypt('rec')];
$srv = fn(array $m = [], array $o = []) => $o + ['name' => 'S', 'hostname' => 'vcriis01', 'mqtt_json' => json_encode($m), 'user_pass_enc' => bk_encrypt('srv')];
$tls = ['certfile' => '/c.crt', 'keyfile' => '/c.key'];
$p = smq_quick_pick([$rec()], [$srv()]);
ok($p === ['port' => 1883, 'tls' => false, 'pass' => 'srv', 'source' => 'MQTT & WebRTC → S'], 'a password do servidor gerido tem prioridade');
ok(smq_quick_pick([$rec()], [$srv([], ['user_pass_enc' => null])])['pass'] === 'rec', 'senão, a da ligação do ShellMQ');
ok(smq_quick_pick([$rec(['username' => 'outro']), $rec(['ws_url' => 'wss://outro.pt/mqtt'])], [$srv([], ['hostname' => 'vcriis02'])])['pass'] === null, 'outro utilizador ou outro broker não servem');
ok(smq_quick_pick([$rec(['ws_url' => 'wss://x.pt/', 'mqtt_host' => 'VCRIIS01.inesctec.pt'])], [])['pass'] === 'rec', 'o host MQTT da ligação conta, sem distinguir maiúsculas');
ok(smq_quick_pick([$rec(['pass_enc' => 'v1:estragada'])], [])['pass'] === null, 'password que não se decifra não é usada');
$pt = fn($r, $s) => array_intersect_key(smq_quick_pick($r, $s), ['port' => 1, 'tls' => 1]);
ok($pt([$rec()], [$srv($tls + ['tls_port' => 8883])]) === ['port' => 8883, 'tls' => true], 'prefere a porta cifrada do servidor');
ok($pt([$rec()], [$srv(['tls_port' => 8883])]) === ['port' => 1883, 'tls' => false], 'sem certificado, a porta TLS não existe');
ok($pt([$rec(['mqtt_tls' => 1, 'mqtt_port' => 8884])], [$srv()]) === ['port' => 8884, 'tls' => true], 'TLS definido na ligação');
ok($pt([], [$srv([], ['hostname' => 'x', 'mqtt_json' => json_encode(['acme_domains' => 'vcriis01.inesctec.pt', 'port' => 1884])])]) === ['port' => 1884, 'tls' => false], 'servidor reconhecido pelo domínio do certificado');

// ── o script, corrido com o GitHub, o sudo e o systemd simulados ──
$T = sys_get_temp_dir() . '/pksmq' . getmypid();
mkdir("$T/bin", 0700, true); mkdir("$T/src/ShellMQ-abc/Python", 0700, true); mkdir("$T/tmp");
$pass = "a'b\"c \$HOME `id` \\x";
file_put_contents("$T/src/ShellMQ-abc/Python/install.sh", "printf '%s\\n' \"\$@\" > '$T/args'; cat > '$T/stdin'\n");
exec('tar -czf ' . escapeshellarg("$T/r.tgz") . ' -C ' . escapeshellarg("$T/src") . ' ShellMQ-abc');
$bin = ['id' => 'echo ${FAKE_UID:-0}', 'systemctl' => 'exit 0', 'curl' => "echo \"\$*\" > '$T/url'; [ -z \"\${FAKE_404:-}\" ] || exit 22; cat '$T/r.tgz'", 'timeout' => 'exit ${FAKE_NET:-0}'];
foreach ($bin as $n => $c) { file_put_contents("$T/bin/$n", "#!/bin/bash\n$c\n"); chmod("$T/bin/$n", 0755); }
$script = str_replace('/opt/mole/mole.env', "$T/mole.env", smq_install_script('shelluser', $pass));
file_put_contents("$T/s.sh", $script);
$run = function (string $args, string $env = '') use ($T): array {
    @unlink("$T/args");
    exec("cat '$T/s.sh' | env -u USER PATH='$T/bin':/usr/bin:/bin TMPDIR='$T/tmp' $env bash -s -- $args 2>&1", $o, $rc);
    return [$rc, implode("\n", $o), is_file("$T/args") ? file("$T/args", FILE_IGNORE_NEW_LINES) : null];
};
$net = '--broker vcriis01.inesctec.pt --port 8883 --tls';
[$rc, $o, $a] = $run("$net --device-id robot-1");
ok($rc === 0 && $a === ['--username', 'shelluser', '--password', $pass, '--broker', 'vcriis01.inesctec.pt', '--port', '8883', '--tls', '--device-id', 'robot-1'], 'o install.sh recebe tudo, com a password intacta ' . ($rc ? $o : ''));
ok(str_contains((string)file_get_contents("$T/url"), SMQ_REPO_TGZ) && file_get_contents("$T/stdin") === '' && !str_contains($o, $pass), 'descarrega a última versão; a password não aparece no ecrã');
ok(count(scandir("$T/tmp")) === 2, 'a pasta temporária é apagada');
file_put_contents("$T/mole.env", "MOLE_BROKER=x\nMOLE_DEVICE_ID=antigo\n");
[, , $a] = $run($net);
ok(array_slice($a ?? [], -2) === ['--device-id', 'antigo'], 'ao actualizar mantém o nome do dispositivo');
[, , $a] = $run("$net --device-id novo");
ok(array_slice($a ?? [], -2) === ['--device-id', 'novo'] && !in_array('antigo', $a, true), 'um nome dado no comando prevalece');
[$rc, $o, $a] = $run($net, 'FAKE_UID=1000');
ok($rc === 1 && $a === null && str_contains($o, 'sudo'), 'sem root não faz nada');
[$rc, $o, $a] = $run($net, 'FAKE_404=1');
ok($rc === 1 && $a === null && str_contains($o, 'GitHub'), 'GitHub inacessível: pára com o motivo');
[$rc, $o, $a] = $run($net, 'FAKE_NET=1');
ok($rc === 0 && $a !== null && str_contains($o, 'AVISO') && str_contains($o, ':8883'), 'porta inacessível: avisa e instala');
file_put_contents("$T/s.sh", substr($script, 0, (int)strrpos($script, 'main "$@"')));
[, , $a] = $run($net);
ok($a === null, 'script cortado a meio não executa nada');
exec('rm -rf ' . escapeshellarg($T));
echo "\n$fails falha(s)\n";
exit($fails ? 1 : 0);

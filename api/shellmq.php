<?php
// api/shellmq.php — Ligações a brokers MQTT com dispositivos ShellMQ (https://github.com/fbnsantos/ShellMQ).
//
// O PK não faz relay: o browser liga-se directamente ao broker por WebSocket (mqtt.js) e fala o protocolo
// ShellMQ (shell/<device>/presence, control/new|attach|close|keepalive, session/<id>/in|out|resize|replay).
// Aqui só se guardam as ligações (URL ws/wss, utilizador, password cifrada com a chave de api/broker_lib.php)
// e notas/nomes por dispositivo.
//
// Autenticação: sessão PHP; POST exige header X-PK-ShellMQ: 1.
// Permissões: ligação partilhada (default) → todos os utilizadores do tab a vêem e usam; privada → só o dono.
// Editar/apagar = dono ou admin.

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

require_once __DIR__ . '/broker_lib.php';   // bk_err, bk_json, bk_body, bk_encrypt, bk_decrypt
require_once __DIR__ . '/../config.php';
try {
    $pdo = new PDO("mysql:host=$db_host;dbname=$db_name;charset=utf8mb4", $db_user, $db_pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (PDOException $e) {
    bk_err(500, 'Erro de ligação à base de dados');
}

$pdo->exec("CREATE TABLE IF NOT EXISTS shellmq_brokers (
    id INT AUTO_INCREMENT PRIMARY KEY,
    owner_id INT NOT NULL,
    name VARCHAR(120) NOT NULL,
    ws_url VARCHAR(255) NOT NULL,
    username VARCHAR(128) NULL,
    pass_enc VARCHAR(400) NULL,
    mqtt_host VARCHAR(255) NULL,
    mqtt_port INT NOT NULL DEFAULT 1883,
    mqtt_tls TINYINT(1) NOT NULL DEFAULT 0,
    notes TEXT NULL,
    shared TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE IF NOT EXISTS shellmq_devices (
    id INT AUTO_INCREMENT PRIMARY KEY,
    broker_id INT NOT NULL,
    device_id VARCHAR(128) NOT NULL,
    alias VARCHAR(120) NULL,
    notes TEXT NULL,
    updated_by INT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_dev (broker_id, device_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

if (session_status() === PHP_SESSION_NONE) session_start();
$uid = (int)($_SESSION['user_id'] ?? 0);
session_write_close();
if (!$uid) bk_err(401, 'Sessão expirada');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'POST' && ($_SERVER['HTTP_X_PK_SHELLMQ'] ?? '') !== '1') bk_err(403, 'Pedido recusado');
$isAdmin = false;
try {
    $st = $pdo->prepare('SELECT 1 FROM admin_users WHERE user_id=? LIMIT 1');
    $st->execute([$uid]);
    $isAdmin = (bool)$st->fetchColumn();
} catch (PDOException $e) {}

function smq_broker(PDO $pdo, int $id, int $uid, bool $isAdmin, bool $manage = false): array {
    $st = $pdo->prepare("SELECT * FROM shellmq_brokers WHERE id=?");
    $st->execute([$id]);
    $b = $st->fetch();
    $mine = $b && (int)$b['owner_id'] === $uid;
    if (!$b || (!$b['shared'] && !$mine && !$isAdmin)) bk_err(404, 'Ligação não encontrada');
    if ($manage && !$mine && !$isAdmin) bk_err(403, 'Só o dono ou um administrador pode alterar esta ligação');
    return $b;
}
function smq_valid_url(string $u): string {
    $u = trim($u);
    if (!preg_match('~^wss?://[A-Za-z0-9.\-\[\]:]+(:\d{1,5})?(/[\w\-./]*)?$~', $u)) bk_err(400, 'URL inválido. Ex: wss://broker.exemplo.pt:9001/mqtt ou ws://10.0.0.5:9001/mqtt');
    return $u;
}

$action = $_GET['action'] ?? '';
$in = $method === 'POST' ? bk_body() : [];

switch ($action) {
    case 'list': {
        $names = [];
        try { $names = $pdo->query("SELECT user_id, username FROM user_tokens")->fetchAll(PDO::FETCH_KEY_PAIR); } catch (PDOException $e) {}
        $st = $pdo->prepare("SELECT * FROM shellmq_brokers WHERE shared=1 OR owner_id=? OR ? ORDER BY name");
        $st->execute([$uid, $isAdmin ? 1 : 0]);
        $brokers = [];
        foreach ($st->fetchAll() as $b) {
            $mine = (int)$b['owner_id'] === $uid;
            $brokers[] = [
                'id' => (int)$b['id'], 'name' => $b['name'], 'ws_url' => $b['ws_url'], 'username' => (string)$b['username'],
                'has_pass' => !empty($b['pass_enc']), 'mqtt_host' => (string)$b['mqtt_host'], 'mqtt_port' => (int)$b['mqtt_port'],
                'mqtt_tls' => (bool)$b['mqtt_tls'], 'notes' => (string)$b['notes'], 'shared' => (bool)$b['shared'],
                'owner' => $names[(int)$b['owner_id']] ?? ('user' . $b['owner_id']), 'can_manage' => $mine || $isAdmin,
            ];
        }
        $devices = [];
        if ($brokers) {
            $ids = implode(',', array_map(fn($b) => $b['id'], $brokers));
            foreach ($pdo->query("SELECT broker_id, device_id, alias, notes FROM shellmq_devices WHERE broker_id IN ($ids)")->fetchAll() as $d)
                $devices[] = ['broker_id' => (int)$d['broker_id'], 'device_id' => $d['device_id'], 'alias' => (string)$d['alias'], 'notes' => (string)$d['notes']];
        }
        bk_json(['brokers' => $brokers, 'devices' => $devices, 'is_admin' => $isAdmin]);
    }
    case 'creds': {
        // A password tem de ir para o browser: é ele que se autentica no broker por WebSocket.
        $b = smq_broker($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        $pass = bk_decrypt($b['pass_enc'] ?: null);
        if ($b['pass_enc'] && $pass === null) bk_err(500, 'Não foi possível decifrar a password desta ligação (a chave mudou?). Edita a ligação e volta a pô-la.');
        bk_json(['ws_url' => $b['ws_url'], 'username' => (string)$b['username'], 'password' => (string)$pass]);
    }
    case 'save': {
        $id = (int)($in['id'] ?? 0);
        $b = $id ? smq_broker($pdo, $id, $uid, $isAdmin, true) : null;
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') bk_err(400, 'Dá um nome à ligação');
        $url = smq_valid_url((string)($in['ws_url'] ?? ''));
        $user = trim((string)($in['username'] ?? ''));
        if (strlen($user) > 128) bk_err(400, 'Utilizador demasiado longo');
        $pass = (string)($in['password'] ?? '');
        if (strlen($pass) > 256) bk_err(400, 'Password demasiado longa');
        $passEnc = $b['pass_enc'] ?? null;
        if (!empty($in['clear_password'])) $passEnc = null;
        if ($pass !== '') $passEnc = bk_encrypt($pass);
        $host = trim((string)($in['mqtt_host'] ?? ''));
        if ($host !== '' && !preg_match('/^[A-Za-z0-9.\-:\[\]]{1,255}$/', $host)) bk_err(400, 'Host MQTT inválido');
        $port = max(1, min(65535, (int)($in['mqtt_port'] ?? 1883)));
        $vals = [mb_substr($name, 0, 120), $url, $user !== '' ? $user : null, $passEnc, $host !== '' ? $host : null, $port,
                 !empty($in['mqtt_tls']) ? 1 : 0, mb_substr((string)($in['notes'] ?? ''), 0, 20000), array_key_exists('shared', $in) ? (!empty($in['shared']) ? 1 : 0) : 1];
        if ($b) {
            $pdo->prepare("UPDATE shellmq_brokers SET name=?, ws_url=?, username=?, pass_enc=?, mqtt_host=?, mqtt_port=?, mqtt_tls=?, notes=?, shared=? WHERE id=?")
                ->execute(array_merge($vals, [$id]));
        } else {
            $pdo->prepare("INSERT INTO shellmq_brokers (name, ws_url, username, pass_enc, mqtt_host, mqtt_port, mqtt_tls, notes, shared, owner_id) VALUES (?,?,?,?,?,?,?,?,?,?)")
                ->execute(array_merge($vals, [$uid]));
            $id = (int)$pdo->lastInsertId();
        }
        bk_json(['id' => $id]);
    }
    case 'delete': {
        $b = smq_broker($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin, true);
        $pdo->prepare("DELETE FROM shellmq_devices WHERE broker_id=?")->execute([$b['id']]);
        $pdo->prepare("DELETE FROM shellmq_brokers WHERE id=?")->execute([$b['id']]);
        bk_json(['ok' => true]);
    }
    case 'device_save': {
        $b = smq_broker($pdo, (int)($in['broker_id'] ?? 0), $uid, $isAdmin);
        $dev = (string)($in['device_id'] ?? '');
        if (!preg_match('/^[^\/+#\x00-\x1f]{1,128}$/u', $dev)) bk_err(400, 'Device id inválido');
        $alias = mb_substr(trim((string)($in['alias'] ?? '')), 0, 120);
        $notes = mb_substr((string)($in['notes'] ?? ''), 0, 20000);
        if ($alias === '' && trim($notes) === '') {
            $pdo->prepare("DELETE FROM shellmq_devices WHERE broker_id=? AND device_id=?")->execute([$b['id'], $dev]);
        } else {
            $pdo->prepare("INSERT INTO shellmq_devices (broker_id, device_id, alias, notes, updated_by) VALUES (?,?,?,?,?)
                           ON DUPLICATE KEY UPDATE alias=VALUES(alias), notes=VALUES(notes), updated_by=VALUES(updated_by)")
                ->execute([$b['id'], $dev, $alias, $notes, $uid]);
        }
        bk_json(['ok' => true]);
    }
    default:
        bk_err(400, 'Acção desconhecida');
}

<?php
// api/broker.php — Gestão de servidores MQTT (Mosquitto) + WebRTC (MediaMTX) + TURN (coturn) a partir do PK.
//
// Cada servidor corre o agente assets/broker/pk_broker_agent.py (serviço systemd, root) que:
//   • faz long-poll a `agent_poll`, reporta o estado dos serviços e recebe comandos (restart/logs/status);
//   • quando config_rev > applied_rev descarrega `agent_config` (ficheiros gerados aqui), escreve-os,
//     recarrega/reinicia os serviços e, se algum falhar, repõe a cópia anterior (rollback);
//   • actualiza-se a si próprio quando pedido (`agent_update`, sha256 + compile).
//
// Utilizadores (MQTT e WebRTC partilham a mesma lista): só ficam guardados os hashes
//   mosquitto  → $7$101$<salt b64>$<pbkdf2-sha512 b64>   (formato do mosquitto_passwd 2.x)
//   mediamtx   → sha256:<b64(sha256(pass))>
// Acessos (broker_acls): service mqtt|webrtc, sujeito user|group|all|anon, tópico/caminho (+ subárvore).
//
// Autenticação: web = sessão PHP + header X-PK-Broker: 1 nos POST; agente = Bearer <token> / X-PK-Agent-Token.
// Permissões: qualquer utilizador com acesso ao tab gere os servidores; apagar/revogar = dono ou admin.

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
date_default_timezone_set('Europe/Lisbon');

const BK_ONLINE_SECS = 60;
const BK_AGENT_HOLD  = 25;
const BK_PAIR_HOURS  = 24;

require_once __DIR__ . '/broker_lib.php';

require_once __DIR__ . '/../config.php';
try {
    $pdo = new PDO("mysql:host=$db_host;dbname=$db_name;charset=utf8mb4", $db_user, $db_pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (PDOException $e) {
    bk_err(500, 'Erro de ligação à base de dados');
}

// ── Schema ───────────────────────────────────────────────────────
$pdo->exec("CREATE TABLE IF NOT EXISTS broker_servers (
    id INT AUTO_INCREMENT PRIMARY KEY,
    owner_id INT NOT NULL,
    name VARCHAR(120) NOT NULL,
    notes TEXT NULL,
    pair_code VARCHAR(64) NULL,
    pair_expires DATETIME NULL,
    token_hash CHAR(64) NULL,
    hostname VARCHAR(255) NULL,
    os_info VARCHAR(255) NULL,
    agent_version VARCHAR(20) NULL,
    last_ip VARCHAR(64) NULL,
    last_seen DATETIME NULL,
    paired_at DATETIME NULL,
    update_requested TINYINT(1) NOT NULL DEFAULT 0,
    update_msg VARCHAR(255) NULL,
    mqtt_json TEXT NULL,
    webrtc_json TEXT NULL,
    extra_services VARCHAR(255) NULL,
    dirty TINYINT(1) NOT NULL DEFAULT 1,
    config_rev INT NOT NULL DEFAULT 0,
    applied_rev INT NOT NULL DEFAULT 0,
    apply_ok TINYINT(1) NULL,
    apply_msg TEXT NULL,
    applied_at DATETIME NULL,
    status_json TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_token (token_hash),
    UNIQUE KEY uk_pair (pair_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE IF NOT EXISTS broker_users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    server_id INT NOT NULL,
    username VARCHAR(64) NOT NULL,
    description VARCHAR(255) NULL,
    mosq_hash VARCHAR(255) NULL,
    mtx_hash VARCHAR(100) NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    is_admin TINYINT(1) NOT NULL DEFAULT 0,
    pass_set_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_user (server_id, username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
function bk_add_col(PDO $pdo, string $table, string $col, string $def): void {
    $st = $pdo->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?");
    $st->execute([$table, $col]);
    if (!$st->fetchColumn()) $pdo->exec("ALTER TABLE $table ADD COLUMN $col $def");
}
bk_add_col($pdo, 'broker_users', 'pass_enc', 'VARCHAR(400) NULL AFTER mtx_hash');
bk_add_col($pdo, 'broker_users', 'services', "VARCHAR(20) NOT NULL DEFAULT 'mqtt,webrtc' AFTER is_admin");
bk_add_col($pdo, 'broker_servers', 'cert_pem', 'MEDIUMTEXT NULL');
bk_add_col($pdo, 'broker_servers', 'cert_key_enc', 'TEXT NULL');
bk_add_col($pdo, 'broker_servers', 'cert_set_at', 'DATETIME NULL');
bk_add_col($pdo, 'broker_servers', 'turn_json', 'TEXT NULL');
$pdo->exec("CREATE TABLE IF NOT EXISTS broker_groups (
    id INT AUTO_INCREMENT PRIMARY KEY,
    server_id INT NOT NULL,
    name VARCHAR(64) NOT NULL,
    description VARCHAR(255) NULL,
    UNIQUE KEY uk_group (server_id, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE IF NOT EXISTS broker_user_groups (
    user_id INT NOT NULL,
    group_id INT NOT NULL,
    PRIMARY KEY (user_id, group_id)
) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE IF NOT EXISTS broker_topics (
    id INT AUTO_INCREMENT PRIMARY KEY,
    server_id INT NOT NULL,
    path VARCHAR(255) NOT NULL,
    description VARCHAR(500) NULL,
    UNIQUE KEY uk_topic (server_id, path)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE IF NOT EXISTS broker_acls (
    id INT AUTO_INCREMENT PRIMARY KEY,
    server_id INT NOT NULL,
    service ENUM('mqtt','webrtc') NOT NULL DEFAULT 'mqtt',
    subject_type ENUM('user','group','all','anon') NOT NULL,
    subject_id INT NULL,
    target VARCHAR(255) NOT NULL,
    subtree TINYINT(1) NOT NULL DEFAULT 1,
    access VARCHAR(20) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_srv (server_id, service)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE IF NOT EXISTS broker_paths (
    id INT AUTO_INCREMENT PRIMARY KEY,
    server_id INT NOT NULL,
    name VARCHAR(255) NOT NULL,
    source VARCHAR(1000) NOT NULL DEFAULT 'publisher',
    on_demand TINYINT(1) NOT NULL DEFAULT 0,
    record TINYINT(1) NOT NULL DEFAULT 0,
    notes VARCHAR(500) NULL,
    UNIQUE KEY uk_path (server_id, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE IF NOT EXISTS broker_commands (
    id INT AUTO_INCREMENT PRIMARY KEY,
    server_id INT NOT NULL,
    user_id INT NOT NULL,
    type VARCHAR(20) NOT NULL,
    arg VARCHAR(100) NULL,
    status ENUM('pending','sent','done','error') NOT NULL DEFAULT 'pending',
    result MEDIUMTEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    done_at DATETIME NULL,
    INDEX idx_srv (server_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// ══════════════════════════════════════════════════════════════════
//  Instalador / emparelhamento
// ══════════════════════════════════════════════════════════════════
if ($action === 'installer') {
    $code = (string)($_GET['code'] ?? '');
    $st = $pdo->prepare("SELECT * FROM broker_servers WHERE pair_code=? AND pair_expires > NOW()");
    $st->execute([$code]);
    $srv = $code !== '' ? $st->fetch() : null;
    if (!$srv) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo "Código de emparelhamento inválido ou expirado.\n"; exit; }
    header('Content-Type: text/x-python; charset=utf-8');
    header('Content-Disposition: attachment; filename="pk_broker_agent.py"');
    echo bk_agent_script($srv, $code);
    exit;
}
if ($action === 'pair') {
    if ($method !== 'POST') bk_err(405, 'POST');
    $in = bk_body();
    $code = (string)($in['code'] ?? '');
    $st = $pdo->prepare("SELECT id, name FROM broker_servers WHERE pair_code=? AND pair_expires > NOW()");
    $st->execute([$code]);
    $srv = $code !== '' ? $st->fetch() : null;
    if (!$srv) bk_err(404, 'Código de emparelhamento inválido, já usado ou expirado. Gera um novo no PK.');
    $token = 'pkb_' . bk_rand(32);
    $pdo->prepare("UPDATE broker_servers SET token_hash=?, pair_code=NULL, pair_expires=NULL, paired_at=NOW(), last_seen=NOW(),
                   hostname=?, os_info=?, agent_version=?, last_ip=?, applied_rev=0 WHERE id=?")
        ->execute([bk_hash($token), mb_substr((string)($in['hostname'] ?? ''), 0, 255), mb_substr((string)($in['os'] ?? ''), 0, 255),
                   mb_substr((string)($in['version'] ?? ''), 0, 20), $_SERVER['REMOTE_ADDR'] ?? null, $srv['id']]);
    bk_json(['token' => $token, 'server_id' => (int)$srv['id'], 'name' => $srv['name']]);
}

// ══════════════════════════════════════════════════════════════════
//  Agente
// ══════════════════════════════════════════════════════════════════
if (str_starts_with($action, 'agent_')) {
    $tok = $_SERVER['HTTP_X_PK_AGENT_TOKEN'] ?? '';
    if ($tok === '' && preg_match('/Bearer\s+(\S+)/', $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''), $mm)) $tok = $mm[1];
    if ($tok === '') bk_err(401, 'Token em falta');
    $st = $pdo->prepare("SELECT * FROM broker_servers WHERE token_hash=?");
    $st->execute([bk_hash($tok)]);
    $srv = $st->fetch();
    if (!$srv) bk_err(401, 'Servidor revogado ou desconhecido');
    $sid = (int)$srv['id'];
    if ($method !== 'POST') bk_err(405, 'POST');
    $in = bk_body();
    $pdo->prepare("UPDATE broker_servers SET last_seen=NOW(), last_ip=? WHERE id=?")->execute([$_SERVER['REMOTE_ADDR'] ?? null, $sid]);

    if ($action === 'agent_update') {
        $script = bk_agent_script($srv, '');
        header('Content-Type: text/x-python; charset=utf-8');
        echo $script;
        exit;
    }
    if ($action === 'agent_config') {
        bk_json(bk_bundle($pdo, $srv));
    }
    if ($action === 'agent_poll') {
        if (!empty($in['hostname'])) {
            $ver = mb_substr((string)($in['version'] ?? ''), 0, 20);
            $pdo->prepare("UPDATE broker_servers SET hostname=?, os_info=?, agent_version=? WHERE id=?")
                ->execute([mb_substr((string)$in['hostname'], 0, 255), mb_substr((string)($in['os'] ?? ''), 0, 255), $ver, $sid]);
            if ($srv['update_requested'] && $ver === bk_latest_version()) {
                $pdo->prepare("UPDATE broker_servers SET update_requested=0, update_msg=? WHERE id=?")
                    ->execute(['Actualizado para v' . $ver . ' em ' . date('Y-m-d H:i'), $sid]);
                $srv['update_requested'] = 0;
            }
        }
        if (!empty($in['update_error'])) {
            $pdo->prepare("UPDATE broker_servers SET update_requested=0, update_msg=? WHERE id=?")
                ->execute([mb_substr('Falhou: ' . $in['update_error'], 0, 255), $sid]);
            $srv['update_requested'] = 0;
        }
        if (isset($in['status']) && is_array($in['status'])) {
            $pdo->prepare("UPDATE broker_servers SET status_json=? WHERE id=?")
                ->execute([json_encode($in['status'], JSON_UNESCAPED_UNICODE), $sid]);
        }
        if (isset($in['config_result']) && is_array($in['config_result'])) {
            $cr = $in['config_result'];
            $pdo->prepare("UPDATE broker_servers SET applied_rev=?, apply_ok=?, apply_msg=?, applied_at=NOW() WHERE id=?")
                ->execute([(int)($cr['rev'] ?? 0), !empty($cr['ok']) ? 1 : 0, mb_substr((string)($cr['msg'] ?? ''), 0, 20000), $sid]);
            $srv['applied_rev'] = (int)($cr['rev'] ?? 0);
        }
        foreach (($in['results'] ?? []) as $r) {
            $pdo->prepare("UPDATE broker_commands SET status=?, result=?, done_at=NOW() WHERE id=? AND server_id=?")
                ->execute([!empty($r['ok']) ? 'done' : 'error', mb_substr((string)($r['output'] ?? ''), 0, 200000), (int)($r['id'] ?? 0), $sid]);
        }
        if ($srv['update_requested']) {
            bk_json(['commands' => [], 'config_rev' => (int)$srv['config_rev'],
                     'update' => ['version' => bk_latest_version(), 'sha256' => hash('sha256', bk_agent_script($srv, ''))]]);
        }
        @set_time_limit(BK_AGENT_HOLD + 15);
        $deadline = microtime(true) + (!empty($in['nowait']) || isset($in['config_result']) || !empty($in['results']) ? 0 : BK_AGENT_HOLD);
        $qCmd = $pdo->prepare("SELECT id, type, arg FROM broker_commands WHERE server_id=? AND status='pending' ORDER BY id LIMIT 20");
        $qRev = $pdo->prepare("SELECT config_rev, update_requested FROM broker_servers WHERE id=?");
        $applied = (int)($in['applied_rev'] ?? $srv['applied_rev']);
        do {
            $qCmd->execute([$sid]);
            $cmds = $qCmd->fetchAll();
            $qRev->execute([$sid]);
            $cur = $qRev->fetch();
            if ($cmds || (int)$cur['config_rev'] > $applied || $cur['update_requested']) break;
            if (connection_aborted()) exit;
            usleep(500000);
        } while (microtime(true) < $deadline);
        foreach ($cmds as $c) $pdo->prepare("UPDATE broker_commands SET status='sent' WHERE id=?")->execute([$c['id']]);
        bk_json(['commands' => array_map(fn($c) => ['id' => (int)$c['id'], 'type' => $c['type'], 'arg' => $c['arg']], $cmds),
                 'config_rev' => (int)$cur['config_rev'], 'services' => bk_services($srv)]);
    }
    bk_err(400, 'Acção desconhecida');
}

// ══════════════════════════════════════════════════════════════════
//  Web
// ══════════════════════════════════════════════════════════════════
if (session_status() === PHP_SESSION_NONE) session_start();
$uid = (int)($_SESSION['user_id'] ?? 0);
session_write_close();
if (!$uid) bk_err(401, 'Sessão expirada');
if ($method === 'POST' && ($_SERVER['HTTP_X_PK_BROKER'] ?? '') !== '1') bk_err(403, 'Pedido recusado');
$isAdmin = false;
try {
    $st = $pdo->prepare('SELECT 1 FROM admin_users WHERE user_id=? LIMIT 1');
    $st->execute([$uid]);
    $isAdmin = (bool)$st->fetchColumn();
} catch (PDOException $e) {}

function bk_server(PDO $pdo, int $id, int $uid, bool $isAdmin, bool $manage = false): array {
    $st = $pdo->prepare("SELECT * FROM broker_servers WHERE id=?");
    $st->execute([$id]);
    $s = $st->fetch();
    if (!$s) bk_err(404, 'Servidor não encontrado');
    if ($manage && (int)$s['owner_id'] !== $uid && !$isAdmin) bk_err(403, 'Só o dono ou um administrador pode fazer isto');
    return $s;
}
function bk_names(PDO $pdo): array {
    try { return $pdo->query("SELECT user_id, username FROM user_tokens")->fetchAll(PDO::FETCH_KEY_PAIR); } catch (PDOException $e) { return []; }
}
function bk_public(array $s, int $uid, bool $isAdmin, array $names): array {
    $online = $s['token_hash'] && $s['last_seen'] && (time() - strtotime($s['last_seen'])) < BK_ONLINE_SECS;
    $mine = (int)$s['owner_id'] === $uid;
    $r = [
        'id' => (int)$s['id'], 'name' => $s['name'], 'notes' => (string)$s['notes'],
        'owner' => $names[(int)$s['owner_id']] ?? ('user' . $s['owner_id']), 'mine' => $mine,
        'can_manage' => $mine || $isAdmin,
        'paired' => (bool)$s['token_hash'], 'online' => $online,
        'hostname' => $s['hostname'], 'os' => $s['os_info'], 'agent_version' => $s['agent_version'],
        'last_ip' => $s['last_ip'], 'last_seen' => $s['last_seen'], 'paired_at' => $s['paired_at'],
        'update_requested' => (bool)$s['update_requested'], 'update_msg' => $s['update_msg'],
        'outdated' => $s['token_hash'] && $s['agent_version'] && version_compare($s['agent_version'], bk_latest_version(), '<'),
        'mqtt' => bk_cfg($s['mqtt_json'], bk_mqtt_defaults()),
        'webrtc' => bk_cfg($s['webrtc_json'], bk_webrtc_defaults()),
        'turn' => bk_cfg($s['turn_json'] ?? null, bk_turn_defaults()),
        'turn_urls' => bk_turn_urls(bk_cfg($s['turn_json'] ?? null, bk_turn_defaults()), $s),
        'extra_services' => (string)$s['extra_services'],
        'dirty' => (bool)$s['dirty'], 'config_rev' => (int)$s['config_rev'], 'applied_rev' => (int)$s['applied_rev'],
        'apply_ok' => $s['apply_ok'] === null ? null : (bool)$s['apply_ok'], 'apply_msg' => $s['apply_msg'], 'applied_at' => $s['applied_at'],
        'status' => json_decode((string)$s['status_json'], true) ?: null,
        'services' => bk_services($s),
        'cert' => !empty($s['cert_pem']) ? (bk_cert_info($s['cert_pem']) ?? ['invalid' => true]) + [
            'set_at' => $s['cert_set_at'], 'has_key' => !empty($s['cert_key_enc']),
            'paths' => bk_cert_paths(bk_cfg($s['mqtt_json'], bk_mqtt_defaults()))] : null,
    ];
    if ($s['pair_code']) {
        $url = bk_base_url() . '?action=installer&code=' . rawurlencode($s['pair_code']);
        $r += ['installer_url' => $url, 'pair_expires' => $s['pair_expires'],
               'cmd_install' => "curl -fsSL '$url' -o pk_broker_agent.py && sudo python3 pk_broker_agent.py --install",
               'cmd_install_deps' => "curl -fsSL '$url' -o pk_broker_agent.py && sudo python3 pk_broker_agent.py --install --install-deps"];
    }
    return $r;
}
function bk_touch(PDO $pdo, int $sid): void { $pdo->prepare("UPDATE broker_servers SET dirty=1 WHERE id=?")->execute([$sid]); }
function bk_owned(PDO $pdo, string $table, int $id, int $sid): void {
    $st = $pdo->prepare("SELECT 1 FROM $table WHERE id=? AND server_id=?");
    $st->execute([$id, $sid]);
    if (!$st->fetchColumn()) bk_err(404, 'Registo não encontrado');
}

$in = $method === 'POST' ? bk_body() : [];
$names = null;

switch ($action) {
    case 'servers': {
        $names = bk_names($pdo);
        $rows = $pdo->query("SELECT * FROM broker_servers ORDER BY name")->fetchAll();
        $out = [];
        foreach ($rows as $s) {
            $p = bk_public($s, $uid, $isAdmin, $names);
            $cnt = $pdo->prepare("SELECT (SELECT COUNT(*) FROM broker_users WHERE server_id=?) u, (SELECT COUNT(*) FROM broker_paths WHERE server_id=?) p");
            $cnt->execute([$s['id'], $s['id']]);
            $out[] = $p + $cnt->fetch();
        }
        bk_json(['servers' => $out, 'latest_version' => bk_latest_version(), 'is_admin' => $isAdmin]);
    }
    case 'server': {
        $s = bk_server($pdo, (int)($_GET['id'] ?? 0), $uid, $isAdmin);
        $all = bk_load_all($pdo, (int)$s['id']);
        foreach ($all['users'] as &$u) { $u['has_pass'] = (bool)$u['mtx_hash']; unset($u['mtx_hash']); }
        unset($u);
        $st = $pdo->prepare("SELECT c.id, c.type, c.arg, c.status, c.created_at, c.done_at, c.user_id FROM broker_commands c WHERE server_id=? ORDER BY id DESC LIMIT 15");
        $st->execute([$s['id']]);
        $names = bk_names($pdo);
        $cmds = array_map(fn($c) => $c + ['user' => $names[(int)$c['user_id']] ?? ''], $st->fetchAll());
        bk_json(['server' => bk_public($s, $uid, $isAdmin, $names), 'commands' => $cmds, 'latest_version' => bk_latest_version()] + $all);
    }
    case 'preview': {
        $s = bk_server($pdo, (int)($_GET['id'] ?? 0), $uid, $isAdmin);
        bk_json(bk_bundle($pdo, $s));
    }
    case 'create': {
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') bk_err(400, 'Dá um nome ao servidor');
        $pdo->prepare("INSERT INTO broker_servers (owner_id, name, notes, mqtt_json, webrtc_json, pair_code, pair_expires) VALUES (?,?,?,?,?,?, NOW() + INTERVAL " . BK_PAIR_HOURS . " HOUR)")
            ->execute([$uid, mb_substr($name, 0, 120), mb_substr((string)($in['notes'] ?? ''), 0, 20000),
                       json_encode(bk_mqtt_defaults()), json_encode(bk_webrtc_defaults()), bk_rand(24)]);
        bk_json(['id' => (int)$pdo->lastInsertId()]);
    }
    case 'save_server': {
        $s = bk_server($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        $name = trim((string)($in['name'] ?? $s['name']));
        if ($name === '') bk_err(400, 'Nome vazio');
        $mq = isset($in['mqtt']) ? json_encode(bk_clean_cfg((array)$in['mqtt'], bk_mqtt_defaults())) : $s['mqtt_json'];
        if (isset($in['mqtt']) && ($e = bk_mqtt_tls_error(bk_cfg($mq, bk_mqtt_defaults()), !empty($s['cert_pem']) && !empty($s['cert_key_enc'])))) bk_err(400, $e);
        $wr = isset($in['webrtc']) ? json_encode(bk_clean_cfg((array)$in['webrtc'], bk_webrtc_defaults())) : $s['webrtc_json'];
        $tn = $s['turn_json'] ?? null;
        if (isset($in['turn'])) {
            $t = bk_clean_cfg((array)$in['turn'], bk_turn_defaults());
            if ($t['secret'] === '') $t['secret'] = bk_rand(32);       // gerados uma vez; o PK mostra-os
            if ($t['mtx_pass'] === '') $t['mtx_pass'] = bk_rand(24);
            if ($t['enabled'] && $t['port'] === 0) bk_err(400, 'Define a porta TURN (normalmente 3478)');
            $tn = json_encode($t);
        }
        $extra = isset($in['extra_services']) ? implode(' ', array_filter(preg_split('/[\s,]+/', (string)$in['extra_services'], -1, PREG_SPLIT_NO_EMPTY), fn($x) => preg_match('/^[\w@.-]{1,80}$/', $x))) : $s['extra_services'];
        $cfgChanged = $mq !== $s['mqtt_json'] || $wr !== $s['webrtc_json'] || $tn !== ($s['turn_json'] ?? null) || $extra !== $s['extra_services'];
        $pdo->prepare("UPDATE broker_servers SET name=?, notes=?, mqtt_json=?, webrtc_json=?, turn_json=?, extra_services=?, dirty=IF(?,1,dirty) WHERE id=?")
            ->execute([mb_substr($name, 0, 120), mb_substr((string)($in['notes'] ?? $s['notes']), 0, 20000), $mq, $wr, $tn, $extra, $cfgChanged ? 1 : 0, $s['id']]);
        bk_json(['ok' => true]);
    }
    case 'apply': {
        $s = bk_server($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        if ($e = bk_mqtt_tls_error(bk_cfg($s['mqtt_json'], bk_mqtt_defaults()), !empty($s['cert_pem']) && !empty($s['cert_key_enc']))) bk_err(409, $e);
        $pdo->prepare("UPDATE broker_servers SET config_rev=config_rev+1, dirty=0 WHERE id=?")->execute([$s['id']]);
        bk_json(['ok' => true, 'rev' => (int)$s['config_rev'] + 1]);
    }
    case 'command': {
        $s = bk_server($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        $type = (string)($in['type'] ?? '');
        $arg = (string)($in['arg'] ?? '');
        if (!in_array($type, ['restart', 'logs', 'status', 'reapply', 'acme_renew'], true)) bk_err(400, 'Comando desconhecido');
        if (in_array($type, ['restart', 'logs'], true) && !in_array($arg, bk_services($s), true)) bk_err(400, 'Serviço não gerido por este servidor');
        $pdo->prepare("INSERT INTO broker_commands (server_id, user_id, type, arg) VALUES (?,?,?,?)")->execute([$s['id'], $uid, $type, $arg ?: null]);
        bk_json(['command_id' => (int)$pdo->lastInsertId()]);
    }
    case 'command_result': {
        $st = $pdo->prepare("SELECT c.* FROM broker_commands c WHERE c.id=?");
        $st->execute([(int)($_GET['cid'] ?? 0)]);
        $c = $st->fetch();
        if (!$c) bk_err(404, 'Comando não encontrado');
        bk_server($pdo, (int)$c['server_id'], $uid, $isAdmin);
        bk_json(['status' => $c['status'], 'result' => $c['result'], 'type' => $c['type'], 'arg' => $c['arg']]);
    }
    case 'repair': {
        $s = bk_server($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin, true);
        $pdo->prepare("UPDATE broker_servers SET token_hash=NULL, pair_code=?, pair_expires=NOW() + INTERVAL " . BK_PAIR_HOURS . " HOUR WHERE id=?")
            ->execute([bk_rand(24), $s['id']]);
        bk_json(['ok' => true]);
    }
    case 'revoke': {
        $s = bk_server($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin, true);
        $pdo->prepare("UPDATE broker_servers SET token_hash=NULL, pair_code=NULL, pair_expires=NULL WHERE id=?")->execute([$s['id']]);
        bk_json(['ok' => true]);
    }
    case 'delete': {
        $s = bk_server($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin, true);
        $id = (int)$s['id'];
        $pdo->prepare("DELETE ug FROM broker_user_groups ug JOIN broker_users u ON u.id=ug.user_id WHERE u.server_id=?")->execute([$id]);
        foreach (['broker_users', 'broker_groups', 'broker_topics', 'broker_acls', 'broker_paths', 'broker_commands'] as $t)
            $pdo->prepare("DELETE FROM $t WHERE server_id=?")->execute([$id]);
        $pdo->prepare("DELETE FROM broker_servers WHERE id=?")->execute([$id]);
        bk_json(['ok' => true]);
    }
    case 'update_agent': {
        $s = bk_server($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        if (!$s['token_hash']) bk_err(409, 'O servidor ainda não foi emparelhado');
        $cancel = !empty($in['cancel']);
        $pdo->prepare("UPDATE broker_servers SET update_requested=?, update_msg=? WHERE id=?")
            ->execute([$cancel ? 0 : 1, $cancel ? null : 'Pedida em ' . date('Y-m-d H:i') . ' (v' . bk_latest_version() . ')', $s['id']]);
        bk_json(['ok' => true]);
    }

    // ── Certificado TLS do Mosquitto ─────────────────────────────
    case 'cert_save': {
        $s = bk_server($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        [$cert, $key, $info] = bk_cert_validate((string)($in['cert'] ?? ''), (string)($in['key'] ?? ''), bk_decrypt($s['cert_key_enc'] ?? null));
        $enc = bk_encrypt($key);
        if ($enc === null) bk_err(500, 'Não foi possível cifrar a chave');
        // caminhos e portas por omissão
        $m = bk_cfg($s['mqtt_json'], bk_mqtt_defaults());
        [$m['certfile'], $m['keyfile']] = bk_cert_paths($m);
        $note = '';
        if (!$m['tls_port'] && !$m['wss_port'] && !$m['port_tls'] && !$m['ws_tls']) { $m['tls_port'] = 8883; $note = ' Activada a porta MQTT/TLS 8883.'; }
        $m['acme_domains'] = '';   // certificado carregado substitui o Let's Encrypt
        $pdo->prepare("UPDATE broker_servers SET cert_pem=?, cert_key_enc=?, cert_set_at=NOW(), mqtt_json=?, dirty=1 WHERE id=?")
            ->execute([$cert, $enc, json_encode($m), $s['id']]);
        bk_json(['ok' => true, 'msg' => 'Certificado guardado (' . ($info['cn'] ?? '') . ', válido até ' . date('Y-m-d', $info['valid_to'] ?? 0) . ').' . $note]);
    }
    case 'acme_save': {
        $s = bk_server($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        $m = bk_cfg($s['mqtt_json'], bk_mqtt_defaults());
        if (!empty($in['disable'])) {
            $m['acme_domains'] = '';
            $pdo->prepare("UPDATE broker_servers SET mqtt_json=?, dirty=1 WHERE id=?")->execute([json_encode($m), $s['id']]);
            bk_json(['ok' => true]);
        }
        $raw = (string)($in['domains'] ?? '');
        $domains = bk_acme_domains($raw);
        $bad = array_diff(preg_split('/[\s,;]+/', strtolower($raw), -1, PREG_SPLIT_NO_EMPTY), $domains);
        if ($bad) bk_err(400, 'Domínio inválido: ' . implode(', ', $bad) . ' (usa nomes DNS públicos, sem wildcards nem IPs)');
        if (!$domains) bk_err(400, 'Indica pelo menos um domínio (ex: broker.exemplo.pt)');
        $email = trim((string)($in['email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) bk_err(400, 'Email inválido');
        if (empty($in['agree'])) bk_err(400, 'Tens de aceitar os termos do Let\'s Encrypt');
        $method = ($in['method'] ?? '') === 'webroot' ? 'webroot' : 'standalone';
        $webroot = trim((string)($in['webroot'] ?? ''));
        if ($method === 'webroot' && !preg_match('~^/[\w./-]+$~', $webroot)) bk_err(400, 'Pasta webroot inválida (ex: /var/www/html)');
        $m = array_merge($m, ['acme_domains' => implode(' ', $domains), 'acme_email' => $email, 'acme_method' => $method,
                              'acme_webroot' => $method === 'webroot' ? $webroot : '', 'acme_staging' => !empty($in['staging'])]);
        [$m['certfile'], $m['keyfile']] = bk_cert_paths($m);
        $note = '';
        if (!$m['tls_port'] && !$m['wss_port'] && !$m['port_tls'] && !$m['ws_tls']) { $m['tls_port'] = 8883; $note = ' Activada a porta MQTT/TLS 8883.'; }
        $pdo->prepare("UPDATE broker_servers SET mqtt_json=?, cert_pem=NULL, cert_key_enc=NULL, cert_set_at=NULL, dirty=1 WHERE id=?")->execute([json_encode($m), $s['id']]);
        bk_json(['ok' => true, 'msg' => 'Guardado. Carrega em "Aplicar configuração": o agente pede o certificado e instala-o.' . $note]);
    }
    case 'cert_delete': {
        $s = bk_server($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        $pdo->prepare("UPDATE broker_servers SET cert_pem=NULL, cert_key_enc=NULL, cert_set_at=NULL WHERE id=?")->execute([$s['id']]);
        bk_json(['ok' => true]);
    }

    // ── Utilizadores ─────────────────────────────────────────────
    case 'user_save': {
        $s = bk_server($pdo, (int)($in['server_id'] ?? 0), $uid, $isAdmin);
        $sid = (int)$s['id'];
        $username = bk_valid_name((string)($in['username'] ?? ''), 'Utilizador');
        $pass = (string)($in['password'] ?? '');
        if ($pass !== '' && strlen($pass) < 8) bk_err(400, 'A password tem de ter pelo menos 8 caracteres');
        if (preg_match('/[\r\n:]/', $pass)) bk_err(400, 'A password não pode ter ":" nem quebras de linha');
        if (strlen($pass) > 128) bk_err(400, 'A password tem no máximo 128 caracteres');
        $id = (int)($in['id'] ?? 0);
        $svcs = isset($in['services']) && is_array($in['services']) ? implode(',', array_intersect(BK_USER_SERVICES, $in['services'])) : 'mqtt,webrtc';
        if ($svcs === '') bk_err(400, 'Escolhe pelo menos um serviço (MQTT, WebRTC e/ou TURN)');
        try {
            if ($id) {
                bk_owned($pdo, 'broker_users', $id, $sid);
                $pdo->prepare("UPDATE broker_users SET username=?, description=?, enabled=?, is_admin=?, services=? WHERE id=?")
                    ->execute([$username, mb_substr((string)($in['description'] ?? ''), 0, 255), !empty($in['enabled']) ? 1 : 0, !empty($in['is_admin']) ? 1 : 0, $svcs, $id]);
            } else {
                if ($pass === '') bk_err(400, 'Define uma password para o utilizador novo');
                $pdo->prepare("INSERT INTO broker_users (server_id, username, description, enabled, is_admin, services) VALUES (?,?,?,?,?,?)")
                    ->execute([$sid, $username, mb_substr((string)($in['description'] ?? ''), 0, 255), !empty($in['enabled']) ? 1 : 0, !empty($in['is_admin']) ? 1 : 0, $svcs]);
                $id = (int)$pdo->lastInsertId();
            }
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') bk_err(409, 'Já existe um utilizador com esse nome');
            throw $e;
        }
        if ($pass !== '') {
            $pdo->prepare("UPDATE broker_users SET mosq_hash=?, mtx_hash=?, pass_enc=?, pass_set_at=NOW() WHERE id=?")->execute([bk_mosq_hash($pass), bk_mtx_hash($pass), bk_encrypt($pass), $id]);
        }
        if (isset($in['groups']) && is_array($in['groups'])) {
            $pdo->prepare("DELETE FROM broker_user_groups WHERE user_id=?")->execute([$id]);
            $ins = $pdo->prepare("INSERT IGNORE INTO broker_user_groups (user_id, group_id) SELECT ?, id FROM broker_groups WHERE id=? AND server_id=?");
            foreach ($in['groups'] as $g) $ins->execute([$id, (int)$g, $sid]);
        }
        // acesso WebRTC rápido (formulário de utilizador WebRTC)
        $quick = (string)($in['webrtc_access'] ?? '');
        if (in_array($quick, ['read', 'publish', 'readpublish'], true)) {
            $tgt = trim((string)($in['webrtc_path'] ?? ''));
            $tgt = $tgt === '' ? '*' : bk_valid_path($tgt);
            $pdo->prepare("INSERT INTO broker_acls (server_id, service, subject_type, subject_id, target, subtree, access) VALUES (?, 'webrtc', 'user', ?, ?, 1, ?)")
                ->execute([$sid, $id, $tgt, $quick]);
        }
        bk_touch($pdo, $sid);
        bk_json(['id' => $id]);
    }
    case 'user_password': {
        $s = bk_server($pdo, (int)($in['server_id'] ?? 0), $uid, $isAdmin);
        $st = $pdo->prepare("SELECT pass_enc FROM broker_users WHERE id=? AND server_id=?");
        $st->execute([(int)($in['id'] ?? 0), (int)$s['id']]);
        $enc = $st->fetchColumn();
        if ($enc === false) bk_err(404, 'Utilizador não encontrado');
        $p = bk_decrypt($enc ?: null);
        if ($p === null) bk_err(404, $enc ? 'Não foi possível decifrar a password (a chave mudou?). Define uma nova.' : 'Esta password foi definida antes de o PK as guardar. Define uma nova para a poderes ver.');
        bk_json(['password' => $p]);
    }
    case 'user_delete': {
        $s = bk_server($pdo, (int)($in['server_id'] ?? 0), $uid, $isAdmin);
        $id = (int)($in['id'] ?? 0);
        bk_owned($pdo, 'broker_users', $id, (int)$s['id']);
        $pdo->prepare("DELETE FROM broker_user_groups WHERE user_id=?")->execute([$id]);
        $pdo->prepare("DELETE FROM broker_acls WHERE server_id=? AND subject_type='user' AND subject_id=?")->execute([$s['id'], $id]);
        $pdo->prepare("DELETE FROM broker_users WHERE id=?")->execute([$id]);
        bk_touch($pdo, (int)$s['id']);
        bk_json(['ok' => true]);
    }

    // ── Grupos ───────────────────────────────────────────────────
    case 'group_save': {
        $s = bk_server($pdo, (int)($in['server_id'] ?? 0), $uid, $isAdmin);
        $name = bk_valid_name((string)($in['name'] ?? ''), 'Nome do grupo');
        $id = (int)($in['id'] ?? 0);
        try {
            if ($id) {
                bk_owned($pdo, 'broker_groups', $id, (int)$s['id']);
                $pdo->prepare("UPDATE broker_groups SET name=?, description=? WHERE id=?")->execute([$name, mb_substr((string)($in['description'] ?? ''), 0, 255), $id]);
            } else {
                $pdo->prepare("INSERT INTO broker_groups (server_id, name, description) VALUES (?,?,?)")->execute([$s['id'], $name, mb_substr((string)($in['description'] ?? ''), 0, 255)]);
                $id = (int)$pdo->lastInsertId();
            }
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') bk_err(409, 'Já existe um grupo com esse nome');
            throw $e;
        }
        if (isset($in['members']) && is_array($in['members'])) {
            $pdo->prepare("DELETE FROM broker_user_groups WHERE group_id=?")->execute([$id]);
            $ins = $pdo->prepare("INSERT IGNORE INTO broker_user_groups (user_id, group_id) SELECT id, ? FROM broker_users WHERE id=? AND server_id=?");
            foreach ($in['members'] as $u) $ins->execute([$id, (int)$u, $s['id']]);
        }
        bk_touch($pdo, (int)$s['id']);
        bk_json(['id' => $id]);
    }
    case 'group_delete': {
        $s = bk_server($pdo, (int)($in['server_id'] ?? 0), $uid, $isAdmin);
        $id = (int)($in['id'] ?? 0);
        bk_owned($pdo, 'broker_groups', $id, (int)$s['id']);
        $pdo->prepare("DELETE FROM broker_user_groups WHERE group_id=?")->execute([$id]);
        $pdo->prepare("DELETE FROM broker_acls WHERE server_id=? AND subject_type='group' AND subject_id=?")->execute([$s['id'], $id]);
        $pdo->prepare("DELETE FROM broker_groups WHERE id=?")->execute([$id]);
        bk_touch($pdo, (int)$s['id']);
        bk_json(['ok' => true]);
    }

    // ── Tópicos (documentação da árvore) ─────────────────────────
    case 'topic_save': {
        $s = bk_server($pdo, (int)($in['server_id'] ?? 0), $uid, $isAdmin);
        $path = bk_valid_topic((string)($in['path'] ?? ''));
        if (str_contains($path, '+') || str_contains($path, '#')) bk_err(400, 'Na árvore de tópicos usa nomes concretos (os wildcards usam-se nos acessos)');
        $id = (int)($in['id'] ?? 0);
        try {
            if ($id) {
                bk_owned($pdo, 'broker_topics', $id, (int)$s['id']);
                $pdo->prepare("UPDATE broker_topics SET path=?, description=? WHERE id=?")->execute([$path, mb_substr((string)($in['description'] ?? ''), 0, 500), $id]);
            } else {
                $pdo->prepare("INSERT INTO broker_topics (server_id, path, description) VALUES (?,?,?)")->execute([$s['id'], $path, mb_substr((string)($in['description'] ?? ''), 0, 500)]);
                $id = (int)$pdo->lastInsertId();
            }
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') bk_err(409, 'Esse tópico já existe');
            throw $e;
        }
        bk_json(['id' => $id]);
    }
    case 'topic_delete': {
        $s = bk_server($pdo, (int)($in['server_id'] ?? 0), $uid, $isAdmin);
        $id = (int)($in['id'] ?? 0);
        bk_owned($pdo, 'broker_topics', $id, (int)$s['id']);
        $pdo->prepare("DELETE FROM broker_topics WHERE id=?")->execute([$id]);
        bk_json(['ok' => true]);
    }

    // ── Acessos ──────────────────────────────────────────────────
    case 'acl_save': {
        $s = bk_server($pdo, (int)($in['server_id'] ?? 0), $uid, $isAdmin);
        $sid = (int)$s['id'];
        $service = ($in['service'] ?? '') === 'webrtc' ? 'webrtc' : 'mqtt';
        $stype = (string)($in['subject_type'] ?? '');
        if (!in_array($stype, ['user', 'group', 'all', 'anon'], true)) bk_err(400, 'Sujeito inválido');
        $subj = null;
        if ($stype === 'user')  { $subj = (int)($in['subject_id'] ?? 0); bk_owned($pdo, 'broker_users', $subj, $sid); }
        if ($stype === 'group') { $subj = (int)($in['subject_id'] ?? 0); bk_owned($pdo, 'broker_groups', $subj, $sid); }
        $access = (string)($in['access'] ?? '');
        $valid = $service === 'mqtt' ? ['read', 'write', 'readwrite', 'deny'] : ['read', 'publish', 'readpublish'];
        if (!in_array($access, $valid, true)) bk_err(400, 'Tipo de acesso inválido');
        $target = $service === 'mqtt' ? bk_valid_topic((string)($in['target'] ?? '')) : (trim((string)($in['target'] ?? '')) === '' ? '*' : bk_valid_path((string)$in['target']));
        if ($service === 'mqtt' && str_contains($target, '%c') && $stype !== 'all') bk_err(400, '%c (client id) só pode ser usado em regras para "Todos os utilizadores"');
        if ($service === 'mqtt' && $stype === 'anon' && preg_match('/%[uc]/', $target)) bk_err(400, '%u e %c não se aplicam a clientes anónimos');
        if ($service === 'webrtc' && preg_match('/%[uc]/', $target)) bk_err(400, '%u e %c só existem nos tópicos MQTT');
        $subtree = !empty($in['subtree']) ? 1 : 0;
        $id = (int)($in['id'] ?? 0);
        if ($id) {
            bk_owned($pdo, 'broker_acls', $id, $sid);
            $pdo->prepare("UPDATE broker_acls SET service=?, subject_type=?, subject_id=?, target=?, subtree=?, access=? WHERE id=?")
                ->execute([$service, $stype, $subj, $target, $subtree, $access, $id]);
        } else {
            $pdo->prepare("INSERT INTO broker_acls (server_id, service, subject_type, subject_id, target, subtree, access) VALUES (?,?,?,?,?,?,?)")
                ->execute([$sid, $service, $stype, $subj, $target, $subtree, $access]);
            $id = (int)$pdo->lastInsertId();
        }
        bk_touch($pdo, $sid);
        bk_json(['id' => $id]);
    }
    case 'acl_delete': {
        $s = bk_server($pdo, (int)($in['server_id'] ?? 0), $uid, $isAdmin);
        $id = (int)($in['id'] ?? 0);
        bk_owned($pdo, 'broker_acls', $id, (int)$s['id']);
        $pdo->prepare("DELETE FROM broker_acls WHERE id=?")->execute([$id]);
        bk_touch($pdo, (int)$s['id']);
        bk_json(['ok' => true]);
    }

    // ── Caminhos WebRTC (MediaMTX paths) ─────────────────────────
    case 'path_save': {
        $s = bk_server($pdo, (int)($in['server_id'] ?? 0), $uid, $isAdmin);
        $name = bk_valid_path((string)($in['name'] ?? ''));
        if ($name === 'all_others') bk_err(400, 'Nome reservado');
        $source = trim((string)($in['source'] ?? '')) ?: 'publisher';
        if (preg_match('/[\r\n"]/', $source)) bk_err(400, 'Fonte inválida');
        $id = (int)($in['id'] ?? 0);
        $vals = [$name, mb_substr($source, 0, 1000), !empty($in['on_demand']) ? 1 : 0, !empty($in['record']) ? 1 : 0, mb_substr((string)($in['notes'] ?? ''), 0, 500)];
        try {
            if ($id) {
                bk_owned($pdo, 'broker_paths', $id, (int)$s['id']);
                $pdo->prepare("UPDATE broker_paths SET name=?, source=?, on_demand=?, record=?, notes=? WHERE id=?")->execute([...$vals, $id]);
            } else {
                $pdo->prepare("INSERT INTO broker_paths (name, source, on_demand, record, notes, server_id) VALUES (?,?,?,?,?,?)")->execute([...$vals, $s['id']]);
                $id = (int)$pdo->lastInsertId();
            }
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') bk_err(409, 'Já existe um caminho com esse nome');
            throw $e;
        }
        bk_touch($pdo, (int)$s['id']);
        bk_json(['id' => $id]);
    }
    case 'path_delete': {
        $s = bk_server($pdo, (int)($in['server_id'] ?? 0), $uid, $isAdmin);
        $id = (int)($in['id'] ?? 0);
        bk_owned($pdo, 'broker_paths', $id, (int)$s['id']);
        $pdo->prepare("DELETE FROM broker_paths WHERE id=?")->execute([$id]);
        bk_touch($pdo, (int)$s['id']);
        bk_json(['ok' => true]);
    }
}
bk_err(400, 'Acção desconhecida');

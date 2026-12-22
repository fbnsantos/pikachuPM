<?php
// api/broker_lib.php — funções puras do módulo MQTT & WebRTC (geração de configs, hashes, validação).
// Usado por api/broker.php; separado para poder ser testado sem MySQL.

const BK_TEMPLATE = __DIR__ . '/../assets/broker/pk_broker_agent.py';

function bk_err(int $code, string $msg): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}
function bk_json($data): void {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function bk_body(): array {
    $b = json_decode(file_get_contents('php://input'), true);
    return is_array($b) ? $b : [];
}
function bk_hash(string $t): string { return hash('sha256', $t); }
function bk_rand(int $bytes): string { return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '='); }

// ── Defaults e helpers de configuração ──────────────────────────
function bk_mqtt_defaults(): array {
    return ['enabled' => true, 'port' => 1883, 'port_tls' => false, 'bind' => '', 'ws_enabled' => true, 'ws_port' => 9001, 'ws_tls' => false,
            'allow_anonymous' => false, 'tls_port' => 0, 'wss_port' => 0, 'certfile' => '', 'keyfile' => '', 'cafile' => '',
            'conf_dir' => '/etc/mosquitto', 'service' => 'mosquitto', 'extra' => '',
            // Let's Encrypt pelo agente (certbot): domínios separados por espaço/vírgula; vazio = desligado
            'acme_domains' => '', 'acme_email' => '', 'acme_method' => 'standalone', 'acme_webroot' => '', 'acme_staging' => false];
}
function bk_webrtc_defaults(): array {
    return ['enabled' => true, 'http_port' => 8889, 'udp_port' => 8189, 'additional_hosts' => '',
            'stun' => 'stun:stun.l.google.com:19302', 'turn_url' => '', 'turn_user' => '', 'turn_pass' => '',
            'rtsp' => true, 'rtsp_port' => 8554, 'hls' => false, 'hls_port' => 8888, 'record_path' => '',
            'config_path' => '/usr/local/etc/mediamtx.yml', 'service' => 'mediamtx',
            'raw_mode' => false, 'raw_yaml' => ''];
}
// coturn (servidor TURN/STUN para WebRTC atrás de NAT/firewalls)
function bk_turn_defaults(): array {
    return ['enabled' => false, 'port' => 3478, 'tls_port' => 0, 'listen_ip' => '', 'external_ip' => '', 'realm' => '',
            'min_port' => 49160, 'max_port' => 49200,
            'auth' => 'users',          // users = lt-cred-mech com os utilizadores do PK; secret = use-auth-secret (credenciais temporárias)
            'secret' => '',             // static-auth-secret (gerado ao guardar)
            'tls_source' => 'none',     // none | mqtt (mesmo certificado do MQTT, gerido pelo PK) | files (caminhos abaixo)
            'cert' => '', 'pkey' => '',
            'allow_private' => false,   // false = recusa relay para redes privadas/loopback (protege a rede interna)
            'mtx_ice' => true,          // anunciar este TURN ao MediaMTX (webrtcICEServers2)
            'mtx_pass' => '',           // password do utilizador interno pk-mediamtx (gerada ao guardar)
            'config_path' => '/etc/turnserver.conf', 'service' => 'coturn', 'extra' => ''];
}
const BK_TURN_CERT = '/etc/coturn/certs/turn.crt';
const BK_TURN_KEY  = '/etc/coturn/certs/turn.key';

function bk_cfg(?string $json, array $def): array {
    $v = json_decode((string)$json, true);
    return array_merge($def, is_array($v) ? array_intersect_key($v, $def) : []);
}
function bk_clean_cfg(array $in, array $def): array {
    $out = [];
    foreach ($def as $k => $d) {
        $v = $in[$k] ?? $d;
        if (is_bool($d))      $out[$k] = (bool)$v;
        elseif (is_int($d))   $out[$k] = max(0, min(65535, (int)$v));
        else                  $out[$k] = mb_substr(str_replace("\r", '', (string)$v), 0, $k === 'raw_yaml' || $k === 'extra' ? 60000 : 1000);
    }
    if (isset($out['acme_domains'])) $out['acme_domains'] = implode(' ', bk_acme_domains($out['acme_domains']));
    if (isset($out['acme_method']) && !in_array($out['acme_method'], ['standalone', 'webroot'], true)) $out['acme_method'] = 'standalone';
    if (isset($out['auth']) && !in_array($out['auth'], ['users', 'secret'], true)) $out['auth'] = 'users';
    if (isset($out['tls_source']) && !in_array($out['tls_source'], ['none', 'mqtt', 'files'], true)) $out['tls_source'] = 'none';
    foreach (['listen_ip', 'external_ip'] as $k)
        if (isset($out[$k]) && !preg_match('~^[0-9A-Fa-f.:/ ,]*$~', $out[$k])) bk_err(400, "Endereço IP inválido em $k (ex: 193.136.1.10 ou 193.136.1.10/10.0.0.5)");
    if (isset($out['realm']) && $out['realm'] !== '' && !preg_match('/^[A-Za-z0-9.-]{1,253}$/', $out['realm'])) bk_err(400, 'Domínio (realm) inválido');
    foreach (['secret', 'mtx_pass'] as $k) if (isset($out[$k]) && preg_match('/[\s"\'\\\\]/', $out[$k])) bk_err(400, "Valor inválido em $k (sem espaços nem aspas)");
    if (isset($out['min_port'], $out['max_port']) && $out['min_port'] > $out['max_port']) bk_err(400, 'Intervalo de portas de relay inválido');
    foreach (['conf_dir', 'config_path', 'certfile', 'keyfile', 'cafile', 'record_path', 'acme_webroot', 'cert', 'pkey'] as $k) {
        if (isset($out[$k]) && $out[$k] !== '' && !preg_match('~^/[\w./%-]+$~', $out[$k])) bk_err(400, "Caminho inválido em $k (tem de ser absoluto, sem espaços)");
    }
    foreach (['service'] as $k) if (isset($out[$k]) && !preg_match('/^[\w@.-]{1,80}$/', $out[$k])) bk_err(400, 'Nome de serviço inválido');
    return $out;
}
function bk_services(array $srv): array {
    $m = bk_cfg($srv['mqtt_json'], bk_mqtt_defaults());
    $w = bk_cfg($srv['webrtc_json'], bk_webrtc_defaults());
    $t = bk_cfg($srv['turn_json'] ?? null, bk_turn_defaults());
    $list = [];
    if ($m['enabled']) $list[] = $m['service'];
    if ($w['enabled']) $list[] = $w['service'];
    if ($t['enabled']) $list[] = $t['service'];
    foreach (preg_split('/[\s,]+/', (string)$srv['extra_services'], -1, PREG_SPLIT_NO_EMPTY) as $s)
        if (preg_match('/^[\w@.-]{1,80}$/', $s)) $list[] = $s;
    return array_values(array_unique($list));
}
function bk_valid_name(string $s, string $what): string {
    $s = trim($s);
    if (!preg_match('/^[A-Za-z0-9_.@-]{1,64}$/', $s)) bk_err(400, "$what inválido (letras, números, _ . @ -)");
    return $s;
}
function bk_valid_topic(string $t): string {
    $t = trim($t);
    if ($t === '' || strlen($t) > 255 || preg_match('/[\x00-\x1f]/', $t)) bk_err(400, 'Tópico inválido');
    $levels = explode('/', $t);
    foreach ($levels as $i => $l) {
        if (str_contains($l, '+') && $l !== '+') bk_err(400, 'Wildcard "+" tem de ocupar um nível inteiro (ex: robots/+/estado)');
        if (str_contains($l, '#') && ($l !== '#' || $i !== count($levels) - 1)) bk_err(400, 'Wildcard "#" só pode ser o último nível (ex: robots/#)');
    }
    return $t;
}
function bk_valid_path(string $p): string {
    $p = trim($p);
    if ($p === '' || strlen($p) > 255 || preg_match('/[\x00-\x1f\s"]/', $p)) bk_err(400, 'Caminho WebRTC inválido');
    return $p;
}

// Hashes de password
function bk_mosq_hash(string $pass): string {
    $salt = random_bytes(12);
    $hash = hash_pbkdf2('sha512', $pass, $salt, 101, 64, true);
    return '$7$101$' . base64_encode($salt) . '$' . base64_encode($hash);
}
function bk_mtx_hash(string $pass): string { return 'sha256:' . base64_encode(hash('sha256', $pass, true)); }

// Password cifrada (AES-256-GCM) para se poder ver no PK. Chave: constante PK_BROKER_KEY (config.php)
// ou ficheiro files/broker/secret.php gerado na 1.ª utilização (PHP → não é servido como texto; fora do git).
function bk_key(): string {
    if (defined('PK_BROKER_KEY') && PK_BROKER_KEY) return hash('sha256', PK_BROKER_KEY, true);
    $f = __DIR__ . '/../files/broker/secret.php';
    if (!is_file($f)) {
        @mkdir(dirname($f), 0700, true);
        $k = base64_encode(random_bytes(32));
        if (@file_put_contents($f, "<?php\n// Chave das passwords MQTT/WebRTC do PK. Se se perder, as passwords deixam de se poder ver (os hashes continuam válidos).\nreturn '$k';\n", LOCK_EX) === false)
            throw new RuntimeException('Não foi possível criar ' . $f);
        @chmod($f, 0600);
    }
    $k = base64_decode((string)(include $f), true);
    if (!$k || strlen($k) !== 32) throw new RuntimeException('Chave inválida em ' . $f);
    return $k;
}
function bk_encrypt(string $plain): ?string {
    if (!function_exists('openssl_encrypt')) return null;
    $iv = random_bytes(12);
    $ct = openssl_encrypt($plain, 'aes-256-gcm', bk_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return $ct === false ? null : 'v1:' . base64_encode($iv . $tag . $ct);
}
function bk_decrypt(?string $enc): ?string {
    if (!$enc || !str_starts_with($enc, 'v1:') || !function_exists('openssl_decrypt')) return null;
    $raw = base64_decode(substr($enc, 3), true);
    if ($raw === false || strlen($raw) < 29) return null;
    $p = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', bk_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $p === false ? null : $p;
}

// YAML: strings em JSON (subconjunto válido de YAML)
function bk_y($v): string {
    if (is_bool($v)) return $v ? 'true' : 'false';
    if (is_int($v)) return (string)$v;
    return json_encode((string)$v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

// ── Geração dos ficheiros ───────────────────────────────────────
function bk_load_all(PDO $pdo, int $sid): array {
    $q = fn($sql) => (function () use ($pdo, $sql, $sid) { $st = $pdo->prepare($sql); $st->execute([$sid]); return $st->fetchAll(); })();
    $users  = $q("SELECT * FROM broker_users WHERE server_id=? ORDER BY username");
    $groups = $q("SELECT * FROM broker_groups WHERE server_id=? ORDER BY name");
    $ug     = $q("SELECT ug.* FROM broker_user_groups ug JOIN broker_users u ON u.id=ug.user_id WHERE u.server_id=?");
    $topics = $q("SELECT * FROM broker_topics WHERE server_id=? ORDER BY path");
    $acls   = $q("SELECT * FROM broker_acls WHERE server_id=? ORDER BY service, id");
    $paths  = $q("SELECT * FROM broker_paths WHERE server_id=? ORDER BY name");
    $member = [];
    foreach ($ug as $r) $member[(int)$r['user_id']][] = (int)$r['group_id'];
    foreach ($users as &$u) { $u['groups'] = $member[(int)$u['id']] ?? []; $u['services'] = bk_user_services($u); $u['can_view_pass'] = !empty($u['pass_enc']); unset($u['mosq_hash'], $u['mtx_hash_raw'], $u['pass_enc']); }
    unset($u);
    return compact('users', 'groups', 'topics', 'acls', 'paths');
}

// Serviços em que o utilizador existe (coluna services: "mqtt,webrtc,turn"; antigo = mqtt,webrtc)
const BK_USER_SERVICES = ['mqtt', 'webrtc', 'turn'];
function bk_user_services(array $u): array {
    $s = array_values(array_intersect(BK_USER_SERVICES, explode(',', (string)($u['services'] ?? 'mqtt,webrtc'))));
    return $s;
}

// Certificado TLS guardado no PK (PEM) → informação para mostrar; null se não houver/inválido
function bk_cert_info(?string $pem): ?array {
    if (!$pem || !function_exists('openssl_x509_parse')) return null;
    $x = @openssl_x509_parse($pem);
    if (!$x) return null;
    $san = [];
    foreach (explode(',', (string)($x['extensions']['subjectAltName'] ?? '')) as $e) if (trim($e) !== '') $san[] = trim(preg_replace('/^DNS:/', '', trim($e)));
    $n = fn($a) => is_array($a) ? implode(', ', array_map(fn($k, $v) => "$k=" . (is_array($v) ? implode('/', $v) : $v), array_keys($a), $a)) : '';
    return ['cn' => $x['subject']['CN'] ?? '', 'subject' => $n($x['subject'] ?? []), 'issuer' => $n($x['issuer'] ?? []),
            'issuer_cn' => $x['issuer']['CN'] ?? ($x['issuer']['O'] ?? ''), 'san' => $san,
            'valid_from' => (int)$x['validFrom_time_t'], 'valid_to' => (int)$x['validTo_time_t'],
            'chain' => substr_count($pem, '-----BEGIN CERTIFICATE-----'),
            'self_signed' => ($x['subject'] ?? null) == ($x['issuer'] ?? null), 'sha256' => hash('sha256', $pem)];
}
// Valida certificado (PEM, pode trazer a cadeia) + chave; $oldKey é usada se a chave vier vazia. Devolve [cert, key, info].
function bk_cert_validate(string $cert, string $key, ?string $oldKey): array {
    if (!function_exists('openssl_x509_read')) bk_err(500, 'A extensão openssl do PHP não está disponível');
    if (strlen($cert) > 65536 || strlen($key) > 16384) bk_err(400, 'Ficheiro demasiado grande');
    $cert = str_replace("\r", '', $cert);
    if (!preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $cert, $mm)) bk_err(400, 'O certificado tem de estar em formato PEM (-----BEGIN CERTIFICATE-----)');
    $cert = implode("\n", $mm[0]) . "\n";   // só os blocos de certificado (descarta texto à volta)
    $x = @openssl_x509_read($cert);
    if (!$x) bk_err(400, 'Certificado inválido');
    $key = trim(str_replace("\r", '', $key));
    if ($key === '') {
        if ($oldKey === null) bk_err(400, 'Falta a chave privada (.key)');
        $key = $oldKey;
    }
    if (str_contains($key, 'ENCRYPTED')) bk_err(400, 'A chave privada está protegida por password — o mosquitto não a consegue usar. Remove a password (openssl pkey -in server.key -out server.key).');
    if (!preg_match('/-----BEGIN (RSA |EC )?PRIVATE KEY-----.+?-----END (RSA |EC )?PRIVATE KEY-----/s', $key, $km)) bk_err(400, 'A chave privada tem de estar em formato PEM (-----BEGIN PRIVATE KEY-----)');
    $key = $km[0] . "\n";
    if (!@openssl_pkey_get_private($key)) bk_err(400, 'Chave privada inválida');
    if (!openssl_x509_check_private_key($x, $key)) bk_err(400, 'A chave privada não corresponde ao certificado');
    $info = bk_cert_info($cert);
    if ($info && $info['valid_to'] < time()) bk_err(400, 'Este certificado já expirou em ' . date('Y-m-d', $info['valid_to']));
    return [$cert, $key, $info];
}
function bk_acme_domains(string $s): array {
    $out = [];
    foreach (preg_split('/[\s,;]+/', strtolower($s), -1, PREG_SPLIT_NO_EMPTY) as $d)
        if (strlen($d) <= 253 && preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $d)) $out[] = $d;
    return array_slice(array_values(array_unique($out)), 0, 20);
}
function bk_cert_paths(array $m): array {
    $dir = rtrim($m['conf_dir'], '/');
    return [$m['certfile'] !== '' ? $m['certfile'] : "$dir/certs/server.crt", $m['keyfile'] !== '' ? $m['keyfile'] : "$dir/certs/server.key"];
}

// Motivo para não aceitar a cifra das portas MQTT (port_tls) e WebSockets (ws_tls), ou null. $hasCert = há certificado carregado no PK.
function bk_mqtt_tls_error(array $m, bool $hasCert): ?string {
    if (!$m['enabled']) return null;
    $on = [];
    if ($m['port_tls']) $on[] = ['port', 'tls_port', 'MQTT', '1883', '8883'];
    if ($m['ws_enabled'] && $m['ws_tls']) $on[] = ['ws_port', 'wss_port', 'WebSockets', '9001', '8084'];
    foreach ($on as [$k, $kt, $n, $def, $alt]) {
        if (!$m[$k]) return "Define a porta $n (normalmente $def)";
        if ($m[$kt] === $m[$k]) return "A porta {$m[$k]} já fica cifrada: põe a porta $n/TLS a 0 ou usa outra (ex: $alt)";
        if (!$hasCert && !bk_acme_domains($m['acme_domains']) && ($m['certfile'] === '' || $m['keyfile'] === ''))
            return "Para cifrar a porta {$m[$k]} é preciso um certificado: gera-o com o Let's Encrypt ou carrega um em MQTT → TLS";
    }
    return null;
}

// Nome/IP pelo qual os clientes chegam ao TURN (para os URLs turn:)
function bk_turn_host(array $t, array $srv): string {
    if ($t['realm'] !== '') return $t['realm'];
    $ext = preg_split('/[\s,]+/', $t['external_ip'], -1, PREG_SPLIT_NO_EMPTY);
    if ($ext) return explode('/', $ext[0])[0];
    return (string)($srv['hostname'] ?: $srv['last_ip'] ?: 'localhost');
}
// Lista iceServers (formato RTCPeerConnection) para mostrar/usar em clientes
function bk_turn_urls(array $t, array $srv): array {
    $h = bk_turn_host($t, $srv);
    if (str_contains($h, ':')) $h = "[$h]";   // IPv6
    $u = ["turn:$h:{$t['port']}?transport=udp", "turn:$h:{$t['port']}?transport=tcp"];
    if ($t['tls_port']) $u[] = "turns:$h:{$t['tls_port']}?transport=tcp";
    return $u;
}
// Chave lt-cred-mech do coturn: 0x + md5(user:realm:pass) — a password não fica em claro no turnserver.conf
function bk_turn_key(string $user, string $realm, string $pass): string { return '0x' . md5("$user:$realm:$pass"); }

function bk_rules_for(array $acls, string $service, array $user): array {
    $out = [];
    foreach ($acls as $a) {
        if ($a['service'] !== $service) continue;
        $hit = $a['subject_type'] === 'all'
            || ($a['subject_type'] === 'user' && (int)$a['subject_id'] === (int)$user['id'])
            || ($a['subject_type'] === 'group' && in_array((int)$a['subject_id'], $user['groups'] ?? [], true));
        if ($hit) $out[] = $a;
    }
    return $out;
}
function bk_mqtt_topic(array $a): string {
    $t = $a['target'];
    if ($a['subtree'] && $t !== '#' && !str_ends_with($t, '/#')) $t = rtrim($t, '/') . '/#';
    return $t;
}

function bk_bundle(PDO $pdo, array $srv): array {
    $sid = (int)$srv['id'];
    $m = bk_cfg($srv['mqtt_json'], bk_mqtt_defaults());
    $w = bk_cfg($srv['webrtc_json'], bk_webrtc_defaults());
    $st = $pdo->prepare("SELECT * FROM broker_users WHERE server_id=? AND enabled=1 ORDER BY username");
    $st->execute([$sid]);
    $users = $st->fetchAll();
    foreach ($users as &$u) $u['services'] = bk_user_services($u);
    unset($u);
    $st = $pdo->prepare("SELECT ug.* FROM broker_user_groups ug JOIN broker_users u ON u.id=ug.user_id WHERE u.server_id=?");
    $st->execute([$sid]);
    foreach ($st->fetchAll() as $r) foreach ($users as &$u) if ((int)$u['id'] === (int)$r['user_id']) $u['groups'][] = (int)$r['group_id'];
    unset($u);
    $st = $pdo->prepare("SELECT * FROM broker_acls WHERE server_id=? ORDER BY id");
    $st->execute([$sid]);
    $acls = $st->fetchAll();
    $st = $pdo->prepare("SELECT * FROM broker_paths WHERE server_id=? ORDER BY name");
    $st->execute([$sid]);
    $paths = $st->fetchAll();
    $stamp = "# Gerado pelo PK (servidor \"" . str_replace(["\n", '"'], '', $srv['name']) . "\", revisão " . (int)$srv['config_rev'] . ") — alterações manuais são substituídas.\n";

    $out = ['rev' => (int)$srv['config_rev'], 'services' => bk_services($srv)];
    $t = bk_cfg($srv['turn_json'] ?? null, bk_turn_defaults());
    // certificado do MQTT gerido pelo PK (carregado ou Let's Encrypt) — o coturn pode reutilizá-lo
    $acmeDomains = $m['enabled'] ? bk_acme_domains($m['acme_domains']) : [];
    $hasCert = $m['enabled'] && !$acmeDomains && !empty($srv['cert_pem']) && !empty($srv['cert_key_enc']);
    $turnPkCert = $t['enabled'] && $t['tls_port'] && $t['tls_source'] === 'mqtt' && ($hasCert || $acmeDomains);

    // Mosquitto
    if ($m['enabled']) {
        $dir = rtrim($m['conf_dir'], '/');
        $c = $stamp . "per_listener_settings false\n";
        $c .= "allow_anonymous " . ($m['allow_anonymous'] ? 'true' : 'false') . "\n";
        $c .= "password_file $dir/pk_passwd\nacl_file $dir/pk_acl\n\n";
        // TLS: com certificado carregado no PK os caminhos por omissão são <pasta>/certs/server.crt|key
        [$certfile, $keyfile] = $hasCert || $acmeDomains ? bk_cert_paths($m) : [$m['certfile'], $m['keyfile']];
        $tls = $certfile && $keyfile ? "certfile $certfile\nkeyfile $keyfile\n" . ($m['cafile'] ? "cafile {$m['cafile']}\n" : '') : '';
        // port_tls/ws_tls: a porta só existe cifrada; sem certificado não se abre (nunca volta a texto simples)
        $main = [[$m['port'], 'mqtt', $m['port_tls']]];
        if ($m['ws_enabled']) $main[] = [$m['ws_port'], 'websockets', $m['ws_tls']];
        foreach ($main as [$port, $proto, $enc]) {
            if ($enc && $tls === '') $c .= "# porta $port pedida com TLS mas sem certificado: não aberta\n\n";
            else $c .= "listener $port" . ($m['bind'] !== '' ? " {$m['bind']}" : '') . "\nprotocol $proto\n" . ($enc ? $tls : '') . "\n";
        }
        if ($tls !== '') {
            if ($m['tls_port']) $c .= "listener {$m['tls_port']}" . ($m['bind'] !== '' ? " {$m['bind']}" : '') . "\nprotocol mqtt\n$tls\n";
            if ($m['wss_port']) $c .= "listener {$m['wss_port']}" . ($m['bind'] !== '' ? " {$m['bind']}" : '') . "\nprotocol websockets\n$tls\n";
        }
        if (trim($m['extra']) !== '') $c .= "# --- extra (PK) ---\n" . trim($m['extra']) . "\n";

        $pw = $stamp;
        $mqUsers = array_values(array_filter($users, fn($u) => in_array('mqtt', $u['services'], true)));
        foreach ($mqUsers as $u) if ($u['mosq_hash']) $pw .= $u['username'] . ':' . $u['mosq_hash'] . "\n";

        $acl = $stamp;
        $anon = array_filter($acls, fn($a) => $a['service'] === 'mqtt' && $a['subject_type'] === 'anon');
        if ($anon) {
            $acl .= "# clientes anónimos\n";
            foreach ($anon as $a) $acl .= "topic {$a['access']} " . bk_mqtt_topic($a) . "\n";
            $acl .= "\n";
        }
        // %c (client id) só existe em linhas "pattern", que o mosquitto aplica a todos → só regras "Todos"
        $patterns = array_filter($acls, fn($a) => $a['service'] === 'mqtt' && $a['subject_type'] === 'all' && str_contains($a['target'], '%c'));
        if ($patterns) {
            $acl .= "# todos os utilizadores (pattern: %c = client id, %u = utilizador)\n";
            foreach ($patterns as $a) $acl .= "pattern {$a['access']} " . bk_mqtt_topic($a) . "\n";
            $acl .= "\n";
        }
        foreach ($mqUsers as $u) {
            if (!$u['mosq_hash']) continue;
            $acl .= "user {$u['username']}\n";
            if ($u['is_admin']) $acl .= "topic readwrite #\ntopic read \$SYS/#\n";
            // deny primeiro (mosquitto aplica deny antes de allow); %u substituído aqui
            $rules = array_filter(bk_rules_for($acls, 'mqtt', $u), fn($a) => !str_contains($a['target'], '%c'));
            usort($rules, fn($a, $b) => ($b['access'] === 'deny') <=> ($a['access'] === 'deny'));
            $seen = [];
            foreach ($rules as $a) {
                $line = "topic {$a['access']} " . str_replace('%u', $u['username'], bk_mqtt_topic($a));
                if (!isset($seen[$line])) $acl .= $line . "\n";
                $seen[$line] = 1;
            }
            $acl .= "\n";
        }
        $files = ["$dir/conf.d/pk.conf" => $c, "$dir/pk_passwd" => $pw, "$dir/pk_acl" => $acl];
        if ($hasCert) {
            $key = bk_decrypt($srv['cert_key_enc']);
            if ($key !== null) { $files[$certfile] = $srv['cert_pem']; $files[$keyfile] = $key; }
        }
        $out['mosquitto'] = ['dir' => $dir, 'service' => $m['service'], 'files' => $files];
        if ($acmeDomains) $out['acme'] = ['cert_name' => 'pk-mosquitto', 'domains' => $acmeDomains, 'email' => $m['acme_email'],
            'method' => $m['acme_method'], 'webroot' => $m['acme_webroot'], 'staging' => (bool)$m['acme_staging'],
            'certfile' => $certfile, 'keyfile' => $keyfile, 'service' => $m['service'], 'extra' => []];
    }

    // coturn
    if ($t['enabled']) {
        $realm = $t['realm'] !== '' ? $t['realm'] : bk_turn_host($t, $srv);
        $c = $stamp . "listening-port={$t['port']}\n";
        foreach (preg_split('/[\s,]+/', $t['listen_ip'], -1, PREG_SPLIT_NO_EMPTY) as $ip) $c .= "listening-ip=$ip\n";
        foreach (preg_split('/[\s,]+/', $t['external_ip'], -1, PREG_SPLIT_NO_EMPTY) as $ip) $c .= "external-ip=$ip\n";
        $c .= "min-port={$t['min_port']}\nmax-port={$t['max_port']}\n";
        $c .= "realm=$realm\nserver-name=$realm\nfingerprint\n";
        $files = [];
        [$tc, $tk] = $t['tls_source'] === 'mqtt' ? [BK_TURN_CERT, BK_TURN_KEY] : [$t['cert'], $t['pkey']];
        if ($t['tls_port'] && $tc && $tk && ($t['tls_source'] === 'files' || $turnPkCert)) {
            $c .= "tls-listening-port={$t['tls_port']}\ncert=$tc\npkey=$tk\nno-tlsv1\nno-tlsv1_1\n";
            if ($t['tls_source'] === 'mqtt' && $hasCert) {
                $key = bk_decrypt($srv['cert_key_enc']);
                if ($key !== null) { $files[$tc] = $srv['cert_pem']; $files[$tk] = $key; }
            }
            if ($t['tls_source'] === 'mqtt' && $acmeDomains && isset($out['acme']))
                $out['acme']['extra'][] = ['certfile' => $tc, 'keyfile' => $tk, 'group' => 'turnserver', 'service' => $t['service']];
        } else {
            $c .= ($t['tls_port'] ? "# TLS pedido mas sem certificado disponível (tls_source={$t['tls_source']})\n" : '') . "no-tls\nno-dtls\n";
        }
        if ($t['auth'] === 'secret') {
            $c .= "use-auth-secret\nstatic-auth-secret={$t['secret']}\n";
        } else {
            $c .= "lt-cred-mech\n";
            $skipped = [];
            foreach ($users as $u) {
                if (!in_array('turn', $u['services'], true)) continue;
                $p = bk_decrypt($u['pass_enc'] ?? null);
                if ($p === null) { $skipped[] = $u['username']; continue; }
                $c .= "user={$u['username']}:" . bk_turn_key($u['username'], $realm, $p) . "\n";
            }
            if ($t['mtx_ice'] && $w['enabled'] && $t['mtx_pass'] !== '') $c .= "user=pk-mediamtx:" . bk_turn_key('pk-mediamtx', $realm, $t['mtx_pass']) . "\n";
            if ($skipped) $c .= "# sem password guardada no PK (define uma nova): " . implode(', ', $skipped) . "\n";
        }
        $c .= "no-cli\nno-multicast-peers\nsyslog\n";
        if (!$t['allow_private']) {
            $c .= "# não fazer relay para a rede interna / loopback\n";
            foreach (['0.0.0.0-0.255.255.255', '10.0.0.0-10.255.255.255', '100.64.0.0-100.127.255.255', '127.0.0.0-127.255.255.255',
                      '169.254.0.0-169.254.255.255', '172.16.0.0-172.31.255.255', '192.0.0.0-192.0.0.255', '192.168.0.0-192.168.255.255',
                      '198.18.0.0-198.19.255.255', '240.0.0.0-255.255.255.255', '::1', 'fc00::-fdff:ffff:ffff:ffff:ffff:ffff:ffff:ffff',
                      'fe80::-febf:ffff:ffff:ffff:ffff:ffff:ffff:ffff'] as $r) $c .= "denied-peer-ip=$r\n";
        }
        if (trim($t['extra']) !== '') $c .= "# --- extra (PK) ---\n" . trim($t['extra']) . "\n";
        $out['coturn'] = ['service' => $t['service'], 'files' => [$t['config_path'] => $c] + $files];
    }

    // MediaMTX
    if ($w['enabled']) {
        if ($w['raw_mode'] && trim($w['raw_yaml']) !== '') {
            $y = $stamp . rtrim($w['raw_yaml']) . "\n";
        } else {
            $y = $stamp . "logLevel: info\n\n";
            $y .= "api: true\napiAddress: 127.0.0.1:9997\nmetrics: false\n\n";
            $y .= "rtsp: " . bk_y($w['rtsp']) . "\n" . ($w['rtsp'] ? "rtspAddress: :{$w['rtsp_port']}\n" : '');
            $y .= "rtmp: false\nsrt: false\n";
            $y .= "hls: " . bk_y($w['hls']) . "\n" . ($w['hls'] ? "hlsAddress: :{$w['hls_port']}\n" : '');
            $y .= "\nwebrtc: true\nwebrtcAddress: :{$w['http_port']}\nwebrtcLocalUDPAddress: :{$w['udp_port']}\n";
            $hosts = preg_split('/[\s,]+/', $w['additional_hosts'], -1, PREG_SPLIT_NO_EMPTY);
            if ($hosts) $y .= "webrtcAdditionalHosts: [" . implode(', ', array_map('bk_y', $hosts)) . "]\n";
            $ice = [];
            foreach (preg_split('/[\s,]+/', $w['stun'], -1, PREG_SPLIT_NO_EMPTY) as $s) $ice[] = "  - url: " . bk_y($s) . "\n";
            if ($w['turn_url'] !== '') $ice[] = "  - url: " . bk_y($w['turn_url']) . "\n    username: " . bk_y($w['turn_user']) . "\n    password: " . bk_y($w['turn_pass']) . "\n";
            elseif ($t['enabled'] && $t['mtx_ice'] && ($t['auth'] === 'secret' ? $t['secret'] : $t['mtx_pass']) !== '') {
                // coturn deste servidor; AUTH_SECRET = o MediaMTX gera credenciais temporárias a partir do segredo
                [$tu, $tp] = $t['auth'] === 'secret' ? ['AUTH_SECRET', $t['secret']] : ['pk-mediamtx', $t['mtx_pass']];
                foreach (bk_turn_urls($t, $srv) as $url) $ice[] = "  - url: " . bk_y($url) . "\n    username: " . bk_y($tu) . "\n    password: " . bk_y($tp) . "\n";
            }
            if ($ice) $y .= "webrtcICEServers2:\n" . implode('', $ice);

            $y .= "\nauthMethod: internal\nauthInternalUsers:\n";
            $y .= "  - user: any\n    pass:\n    ips: ['127.0.0.1', '::1']\n    permissions:\n      - action: api\n      - action: metrics\n      - action: pprof\n";
            $perm = function (array $rules) {
                $p = '';
                foreach ($rules as $a) {
                    $t = trim($a['target']);
                    $path = ($t === '' || $t === '*' || $t === '#') ? null
                          : ($a['subtree'] ? '~^' . preg_quote(rtrim($t, '/'), '') . '(/.*)?$' : $t);
                    $acts = ['read' => ['read', 'playback'], 'publish' => ['publish'], 'readpublish' => ['read', 'playback', 'publish']][$a['access']] ?? [];
                    foreach ($acts as $act) $p .= "      - action: $act\n" . ($path !== null ? "        path: " . bk_y($path) . "\n" : '');
                }
                return $p;
            };
            $anon = array_values(array_filter($acls, fn($a) => $a['service'] === 'webrtc' && $a['subject_type'] === 'anon'));
            if ($anon) $y .= "  - user: any\n    pass:\n    permissions:\n" . $perm($anon);
            foreach ($users as $u) {
                if (!$u['mtx_hash'] || !in_array('webrtc', $u['services'], true)) continue;
                $p = $u['is_admin'] ? "      - action: publish\n      - action: read\n      - action: playback\n      - action: api\n" : $perm(bk_rules_for($acls, 'webrtc', $u));
                if ($p === '') continue;
                $y .= "  - user: " . bk_y($u['username']) . "\n    pass: " . bk_y($u['mtx_hash']) . "\n    permissions:\n" . $p;
            }
            if ($w['record_path'] !== '') $y .= "\npathDefaults:\n  recordPath: " . bk_y(rtrim($w['record_path'], '/') . '/%path/%Y-%m-%d_%H-%M-%S-%f') . "\n";
            $y .= "\npaths:\n";
            foreach ($paths as $p) {
                $y .= "  " . bk_y($p['name']) . ":\n";
                $src = trim($p['source']) ?: 'publisher';
                $y .= "    source: " . bk_y($src) . "\n";
                if ($p['on_demand'] && $src !== 'publisher') $y .= "    sourceOnDemand: true\n";
                if ($p['record']) $y .= "    record: true\n";
            }
            $y .= "  all_others:\n";
        }
        $out['mediamtx'] = ['service' => $w['service'], 'files' => [$w['config_path'] => $y]];
    }
    return $out;
}

function bk_latest_version(): string {
    static $v = null;
    if ($v === null) $v = preg_match('/^VERSION\s*=\s*"([^"]+)"/m', (string)@file_get_contents(BK_TEMPLATE), $m) ? $m[1] : '0';
    return $v;
}
function bk_base_url(): string {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $_SERVER['SCRIPT_NAME'];
}
function bk_agent_script(array $srv, string $code): string {
    $tpl = @file_get_contents(BK_TEMPLATE);
    if ($tpl === false) bk_err(500, 'Template do agente em falta');
    return strtr($tpl, [
        '__PK_API_URL__'   => bk_base_url(),
        '__PK_PAIR_CODE__' => $code,
        '__PK_SERVER__'    => preg_replace('/[^\w .\-]/u', '', $srv['name']),
    ]);
}


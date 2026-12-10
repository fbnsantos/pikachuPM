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
    return ['enabled' => true, 'port' => 1883, 'bind' => '', 'ws_enabled' => true, 'ws_port' => 9001,
            'allow_anonymous' => false, 'tls_port' => 0, 'certfile' => '', 'keyfile' => '', 'cafile' => '',
            'conf_dir' => '/etc/mosquitto', 'service' => 'mosquitto', 'extra' => ''];
}
function bk_webrtc_defaults(): array {
    return ['enabled' => true, 'http_port' => 8889, 'udp_port' => 8189, 'additional_hosts' => '',
            'stun' => 'stun:stun.l.google.com:19302', 'turn_url' => '', 'turn_user' => '', 'turn_pass' => '',
            'rtsp' => true, 'rtsp_port' => 8554, 'hls' => false, 'hls_port' => 8888, 'record_path' => '',
            'config_path' => '/usr/local/etc/mediamtx.yml', 'service' => 'mediamtx',
            'raw_mode' => false, 'raw_yaml' => ''];
}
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
    foreach (['conf_dir', 'config_path', 'certfile', 'keyfile', 'cafile', 'record_path'] as $k) {
        if (isset($out[$k]) && $out[$k] !== '' && !preg_match('~^/[\w./%-]+$~', $out[$k])) bk_err(400, "Caminho inválido em $k (tem de ser absoluto, sem espaços)");
    }
    foreach (['service'] as $k) if (isset($out[$k]) && !preg_match('/^[\w@.-]{1,80}$/', $out[$k])) bk_err(400, 'Nome de serviço inválido');
    return $out;
}
function bk_services(array $srv): array {
    $m = bk_cfg($srv['mqtt_json'], bk_mqtt_defaults());
    $w = bk_cfg($srv['webrtc_json'], bk_webrtc_defaults());
    $list = [];
    if ($m['enabled']) $list[] = $m['service'];
    if ($w['enabled']) $list[] = $w['service'];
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
    foreach ($users as &$u) { $u['groups'] = $member[(int)$u['id']] ?? []; $u['can_view_pass'] = !empty($u['pass_enc']); unset($u['mosq_hash'], $u['mtx_hash_raw'], $u['pass_enc']); }
    unset($u);
    return compact('users', 'groups', 'topics', 'acls', 'paths');
}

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

    // Mosquitto
    if ($m['enabled']) {
        $dir = rtrim($m['conf_dir'], '/');
        $c = $stamp . "per_listener_settings false\n";
        $c .= "allow_anonymous " . ($m['allow_anonymous'] ? 'true' : 'false') . "\n";
        $c .= "password_file $dir/pk_passwd\nacl_file $dir/pk_acl\n\n";
        $c .= "listener {$m['port']}" . ($m['bind'] !== '' ? " {$m['bind']}" : '') . "\nprotocol mqtt\n\n";
        if ($m['ws_enabled']) $c .= "listener {$m['ws_port']}" . ($m['bind'] !== '' ? " {$m['bind']}" : '') . "\nprotocol websockets\n\n";
        if ($m['tls_port'] && $m['certfile'] && $m['keyfile']) {
            $c .= "listener {$m['tls_port']}\nprotocol mqtt\ncertfile {$m['certfile']}\nkeyfile {$m['keyfile']}\n";
            if ($m['cafile']) $c .= "cafile {$m['cafile']}\n";
            $c .= "\n";
        }
        if (trim($m['extra']) !== '') $c .= "# --- extra (PK) ---\n" . trim($m['extra']) . "\n";

        $pw = $stamp;
        foreach ($users as $u) if ($u['mosq_hash']) $pw .= $u['username'] . ':' . $u['mosq_hash'] . "\n";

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
        foreach ($users as $u) {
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
        $out['mosquitto'] = ['dir' => $dir, 'service' => $m['service'],
            'files' => ["$dir/conf.d/pk.conf" => $c, "$dir/pk_passwd" => $pw, "$dir/pk_acl" => $acl]];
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
                if (!$u['mtx_hash']) continue;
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


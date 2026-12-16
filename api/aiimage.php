<?php
// api/aiimage.php — AI image (Infraestrutura): servidores/computadores emparelhados com um agente Python.
//
// Emparelhamento igual à Shell remota: "Novo servidor" → pair_code de uso único (24 h) → o instalador
// (?action=installer&code=…) troca-o por um token permanente `pka_…` (só o sha256 fica na BD).
//
// Actualização automática: o agente envia em cada heartbeat o sha256 do modelo com que foi gerado
// (TEMPLATE_SHA). Quando assets/aiimage/pk_aiimage_agent.py muda no PK, o sha deixa de bater certo e a
// resposta traz `update` → o agente descarrega `agent_update`, confere sha256 + compile(), guarda .bak e
// reinicia-se. Se falhar, esse sha fica em `update_fail_sha` e não se tenta de novo até o modelo mudar
// (ou alguém carregar em "Tentar de novo").
//
// CPU do servidor do PK: `pk_cpu` lê /proc/loadavg (média 1/5/15 min, mantida pelo kernel — custo ~0).
//
// Autenticação: web só com sessão PHP; POST exige header X-PK-AIImage: 1. Agente: Bearer <token>.
// Todos os utilizadores do tab vêem todos os servidores; editar/re-emparelhar/revogar/apagar = dono ou admin.

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
date_default_timezone_set('Europe/Lisbon');

const AI_ONLINE_SECS = 90;     // heartbeat do agente a cada 30 s
const AI_BEAT_SECS   = 30;
const AI_PAIR_HOURS  = 24;
const AI_TEMPLATE    = __DIR__ . '/../assets/aiimage/pk_aiimage_agent.py';

function ai_err(int $code, string $msg): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}
function ai_json($data): void {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function ai_body(): array {
    $b = json_decode(file_get_contents('php://input'), true);
    return is_array($b) ? $b : [];
}
function ai_hash(string $t): string { return hash('sha256', $t); }
function ai_rand(int $bytes): string { return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '='); }

// ── CPU do servidor do PK (barato: só lê /proc) ──────────────────
function ai_cpu_count(): int {
    static $n = null;
    if ($n !== null) return $n;
    $n = 0;
    $on = @file_get_contents('/sys/devices/system/cpu/online');   // ex: "0-7" ou "0-3,6"
    if ($on !== false) {
        foreach (explode(',', trim($on)) as $r) {
            $p = explode('-', $r);
            $n += count($p) === 2 ? ((int)$p[1] - (int)$p[0] + 1) : 1;
        }
    }
    if ($n < 1) {
        $ci = @file_get_contents('/proc/cpuinfo');
        $n = $ci ? preg_match_all('/^processor\s*:/m', $ci) : 0;
    }
    return $n = max(1, $n);
}
function ai_pk_cpu(): ?array {
    $la = function_exists('sys_getloadavg') ? @sys_getloadavg() : false;
    if (!$la) return null;
    $n = ai_cpu_count();
    $pct = fn($v) => round(min(100, $v / $n * 100), 1);
    $mem = null;
    $mi = @file_get_contents('/proc/meminfo');
    if ($mi && preg_match('/^MemTotal:\s+(\d+)/m', $mi, $t) && preg_match('/^MemAvailable:\s+(\d+)/m', $mi, $a))
        $mem = ['total' => (int)$t[1] * 1024, 'available' => (int)$a[1] * 1024];
    return ['cores' => $n, 'load' => array_map(fn($v) => round($v, 2), $la),
            'pct' => [$pct($la[0]), $pct($la[1]), $pct($la[2])], 'mem' => $mem, 'at' => date('Y-m-d H:i:s')];
}

require_once __DIR__ . '/../config.php';
try {
    $pdo = new PDO("mysql:host=$db_host;dbname=$db_name;charset=utf8mb4", $db_user, $db_pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (PDOException $e) {
    ai_err(500, 'Erro de ligação à base de dados');
}

$pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_servers (
    id INT AUTO_INCREMENT PRIMARY KEY,
    owner_id INT NOT NULL,
    name VARCHAR(120) NOT NULL,
    notes TEXT NULL,
    run_as VARCHAR(64) NULL,
    pair_code VARCHAR(64) NULL,
    pair_expires DATETIME NULL,
    token_hash CHAR(64) NULL,
    hostname VARCHAR(255) NULL,
    os_info VARCHAR(255) NULL,
    agent_user VARCHAR(100) NULL,
    agent_version VARCHAR(20) NULL,
    agent_sha CHAR(64) NULL,
    update_fail_sha CHAR(64) NULL,
    update_msg VARCHAR(255) NULL,
    metrics_json TEXT NULL,
    last_ip VARCHAR(64) NULL,
    last_seen DATETIME NULL,
    paired_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_token (token_hash),
    UNIQUE KEY uk_pair (pair_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

function ai_base_url(): string {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
          || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    return ($https ? 'https' : 'http') . '://' . $host . $_SERVER['SCRIPT_NAME'];
}
function ai_template(): string {
    static $t = null;
    if ($t === null) {
        $t = @file_get_contents(AI_TEMPLATE);
        if ($t === false) ai_err(500, 'Modelo do agente em falta (assets/aiimage/pk_aiimage_agent.py)');
    }
    return $t;
}
function ai_template_sha(): string { return hash('sha256', ai_template()); }
function ai_latest_version(): string {
    return preg_match('/^VERSION\s*=\s*"([^"]+)"/m', ai_template(), $m) ? $m[1] : '0';
}
function ai_agent_script(array $s, string $pairCode): string {
    return strtr(ai_template(), [
        '__PK_API_URL__'      => ai_base_url(),
        '__PK_PAIR_CODE__'    => $pairCode,
        '__PK_DEVICE__'       => preg_replace('/[^\w .\-]/u', '', $s['name']),
        '__PK_RUN_AS__'       => (string)($s['run_as'] ?? ''),
        '__PK_TEMPLATE_SHA__' => ai_template_sha(),
    ]);
}
function ai_valid_user(?string $u): ?string {
    $u = trim((string)$u);
    if ($u === '') return null;
    if (!preg_match('/^[a-z_][a-z0-9_.-]{0,31}$/', $u)) ai_err(400, 'Nome de utilizador Linux inválido (minúsculas, números, _ . -)');
    return $u;
}
// métricas enviadas pelo agente: só números/strings curtas, tamanho limitado
function ai_clean_metrics($m): ?string {
    if (!is_array($m)) return null;
    $j = json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return ($j !== false && strlen($j) <= 16000) ? $j : null;
}

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// ══════════════════════════════════════════════════════════════════
//  Instalador e emparelhamento (autenticados pelo pair_code)
// ══════════════════════════════════════════════════════════════════
if ($action === 'installer') {
    $code = (string)($_GET['code'] ?? '');
    $st = $pdo->prepare("SELECT * FROM aiimg_servers WHERE pair_code=? AND pair_expires > NOW()");
    $st->execute([$code]);
    $s = $code !== '' ? $st->fetch() : null;
    if (!$s) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo "Código de emparelhamento inválido ou expirado.\n"; exit; }
    header('Content-Type: text/x-python; charset=utf-8');
    header('Content-Disposition: attachment; filename="pk_aiimage_agent.py"');
    echo ai_agent_script($s, $code);
    exit;
}

if ($action === 'pair') {
    if ($method !== 'POST') ai_err(405, 'POST');
    $in = ai_body();
    $code = (string)($in['code'] ?? '');
    $st = $pdo->prepare("SELECT id, name FROM aiimg_servers WHERE pair_code=? AND pair_expires > NOW()");
    $st->execute([$code]);
    $s = $code !== '' ? $st->fetch() : null;
    if (!$s) ai_err(404, 'Código de emparelhamento inválido, já usado ou expirado. Cria um novo no PK.');
    $token = 'pka_' . ai_rand(32);
    $pdo->prepare("UPDATE aiimg_servers SET token_hash=?, pair_code=NULL, pair_expires=NULL, paired_at=NOW(), last_seen=NOW(),
                   hostname=?, os_info=?, agent_user=?, agent_version=?, agent_sha=?, last_ip=? WHERE id=?")
        ->execute([ai_hash($token), mb_substr((string)($in['hostname'] ?? ''), 0, 255), mb_substr((string)($in['os'] ?? ''), 0, 255),
                   mb_substr((string)($in['user'] ?? ''), 0, 100), mb_substr((string)($in['version'] ?? ''), 0, 20),
                   preg_match('/^[0-9a-f]{64}$/', (string)($in['template_sha'] ?? '')) ? $in['template_sha'] : null,
                   $_SERVER['REMOTE_ADDR'] ?? null, $s['id']]);
    ai_json(['token' => $token, 'server_id' => (int)$s['id'], 'name' => $s['name']]);
}

// ══════════════════════════════════════════════════════════════════
//  Agente (token)
// ══════════════════════════════════════════════════════════════════
if (str_starts_with($action, 'agent_')) {
    $tok = $_SERVER['HTTP_X_PK_AGENT_TOKEN'] ?? '';
    if ($tok === '' && preg_match('/Bearer\s+(\S+)/', $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''), $m)) $tok = $m[1];
    if ($tok === '') ai_err(401, 'Token em falta');
    $st = $pdo->prepare("SELECT * FROM aiimg_servers WHERE token_hash=?");
    $st->execute([ai_hash($tok)]);
    $s = $st->fetch();
    if (!$s) ai_err(401, 'Servidor revogado ou desconhecido');
    if ($method !== 'POST') ai_err(405, 'POST');
    $in = ai_body();
    $sid = (int)$s['id'];

    if ($action === 'agent_update') {
        $script = ai_agent_script($s, '');
        header('Content-Type: text/x-python; charset=utf-8');
        header('X-PK-Agent-Sha256: ' . hash('sha256', $script));
        echo $script;
        exit;
    }

    if ($action === 'agent_poll') {   // heartbeat (~30 s)
        $sha = preg_match('/^[0-9a-f]{64}$/', (string)($in['template_sha'] ?? '')) ? $in['template_sha'] : null;
        $ver = mb_substr((string)($in['version'] ?? ''), 0, 20);
        $latest = ai_template_sha();
        $msg = $s['update_msg'];
        $fail = $s['update_fail_sha'];
        if (!empty($in['update_error'])) {
            $fail = $latest;
            $msg = mb_substr('Falhou (' . date('Y-m-d H:i') . '): ' . $in['update_error'], 0, 255);
        } elseif ($sha === $latest && $s['agent_sha'] !== $latest && $s['agent_sha']) {
            $msg = 'Actualizado para v' . $ver . ' em ' . date('Y-m-d H:i');
            $fail = null;
        }
        $pdo->prepare("UPDATE aiimg_servers SET last_seen=NOW(), last_ip=?, agent_version=COALESCE(NULLIF(?,''), agent_version), agent_sha=COALESCE(?, agent_sha),
                       metrics_json=COALESCE(?, metrics_json), update_msg=?, update_fail_sha=?,
                       hostname=COALESCE(NULLIF(?,''), hostname), os_info=COALESCE(NULLIF(?,''), os_info), agent_user=COALESCE(NULLIF(?,''), agent_user) WHERE id=?")
            ->execute([$_SERVER['REMOTE_ADDR'] ?? null, $ver, $sha, ai_clean_metrics($in['metrics'] ?? null), $msg, $fail,
                       mb_substr((string)($in['hostname'] ?? ''), 0, 255), mb_substr((string)($in['os'] ?? ''), 0, 255),
                       mb_substr((string)($in['user'] ?? ''), 0, 100), $sid]);
        $res = ['ok' => true, 'interval' => AI_BEAT_SECS];
        if ($sha !== $latest && $fail !== $latest) {
            $res['update'] = ['version' => ai_latest_version(), 'sha256' => hash('sha256', ai_agent_script($s, '')), 'template_sha' => $latest];
        }
        ai_json($res);
    }
    ai_err(400, 'Acção desconhecida');
}

// ══════════════════════════════════════════════════════════════════
//  Web (sessão PHP)
// ══════════════════════════════════════════════════════════════════
if (session_status() === PHP_SESSION_NONE) session_start();
$uid = (int)($_SESSION['user_id'] ?? 0);
session_write_close();
if (!$uid) ai_err(401, 'Sessão expirada');
if ($method === 'POST' && ($_SERVER['HTTP_X_PK_AIIMAGE'] ?? '') !== '1') ai_err(403, 'Pedido recusado');

$isAdmin = false;
try {
    $st = $pdo->prepare('SELECT 1 FROM admin_users WHERE user_id=? LIMIT 1');
    $st->execute([$uid]);
    $isAdmin = (bool)$st->fetchColumn();
} catch (PDOException $e) {}

function ai_server(PDO $pdo, int $id, int $uid, bool $isAdmin, bool $manage = true): array {
    $st = $pdo->prepare("SELECT * FROM aiimg_servers WHERE id=?");
    $st->execute([$id]);
    $s = $st->fetch();
    if (!$s) ai_err(404, 'Servidor não encontrado');
    if ($manage && (int)$s['owner_id'] !== $uid && !$isAdmin) ai_err(403, 'Só o dono ou um administrador pode fazer isto');
    return $s;
}
function ai_names(PDO $pdo): array {
    try { return $pdo->query("SELECT user_id, username FROM user_tokens")->fetchAll(PDO::FETCH_KEY_PAIR); }
    catch (PDOException $e) { return []; }
}
function ai_public(array $s, int $uid, array $names, bool $isAdmin): array {
    $manage = (int)$s['owner_id'] === $uid || $isAdmin;
    $latest = ai_template_sha();
    $out = [
        'id' => (int)$s['id'], 'name' => $s['name'], 'notes' => (string)$s['notes'], 'run_as' => (string)($s['run_as'] ?? ''),
        'owner' => $names[(int)$s['owner_id']] ?? ('user' . $s['owner_id']), 'mine' => (int)$s['owner_id'] === $uid, 'can_manage' => $manage,
        'paired' => (bool)$s['token_hash'],
        'online' => $s['token_hash'] && $s['last_seen'] && (time() - strtotime($s['last_seen'])) < AI_ONLINE_SECS,
        'hostname' => $s['hostname'], 'os' => $s['os_info'], 'agent_user' => $s['agent_user'], 'agent_version' => $s['agent_version'],
        'up_to_date' => $s['agent_sha'] === $latest,
        'update_failed' => $s['update_fail_sha'] === $latest,
        'update_msg' => $s['update_msg'],
        'metrics' => $s['metrics_json'] ? json_decode($s['metrics_json'], true) : null,
        'last_ip' => $s['last_ip'], 'last_seen' => $s['last_seen'], 'paired_at' => $s['paired_at'],
    ];
    if ($manage && $s['pair_code']) {
        $url = ai_base_url() . '?action=installer&code=' . rawurlencode($s['pair_code']);
        $dl = "curl -fsSL '$url' -o pk_aiimage_agent.py";
        $u = (string)($s['run_as'] ?? '');
        $out += [
            'installer_url' => $url, 'pair_expires' => $s['pair_expires'],
            'cmd_install' => $u !== '' ? "$dl && sudo python3 pk_aiimage_agent.py --install --user $u" : "$dl && python3 pk_aiimage_agent.py --install",
            'cmd_run' => "$dl && python3 pk_aiimage_agent.py",
        ];
    }
    return $out;
}
function ai_new_pair_code(PDO $pdo, int $id): void {
    $pdo->prepare("UPDATE aiimg_servers SET pair_code=?, pair_expires=NOW() + INTERVAL " . AI_PAIR_HOURS . " HOUR WHERE id=?")
        ->execute([ai_rand(24), $id]);
}

$in = $method === 'POST' ? ai_body() : [];

switch ($action) {
    case 'list': {
        $names = ai_names($pdo);
        $rows = $pdo->query("SELECT * FROM aiimg_servers ORDER BY owner_id=$uid DESC, name")->fetchAll();
        ai_json(['servers' => array_map(fn($s) => ai_public($s, $uid, $names, $isAdmin), $rows),
                 'latest_version' => ai_latest_version(), 'pk_cpu' => ai_pk_cpu(), 'is_admin' => $isAdmin]);
    }
    case 'pk_cpu':
        ai_json(['pk_cpu' => ai_pk_cpu()]);
    case 'create': {
        if ($method !== 'POST') ai_err(405, 'POST');
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') ai_err(400, 'Dá um nome ao servidor');
        $pdo->prepare("INSERT INTO aiimg_servers (owner_id, name, notes, run_as) VALUES (?, ?, ?, ?)")
            ->execute([$uid, mb_substr($name, 0, 120), mb_substr((string)($in['notes'] ?? ''), 0, 20000), ai_valid_user($in['run_as'] ?? '')]);
        $id = (int)$pdo->lastInsertId();
        ai_new_pair_code($pdo, $id);
        ai_json(['server' => ai_public(ai_server($pdo, $id, $uid, $isAdmin), $uid, ai_names($pdo), $isAdmin)]);
    }
    case 'update': {
        if ($method !== 'POST') ai_err(405, 'POST');
        $s = ai_server($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        $name = trim((string)($in['name'] ?? $s['name']));
        if ($name === '') ai_err(400, 'Nome vazio');
        $pdo->prepare("UPDATE aiimg_servers SET name=?, notes=?, run_as=? WHERE id=?")
            ->execute([mb_substr($name, 0, 120), mb_substr((string)($in['notes'] ?? $s['notes']), 0, 20000),
                       array_key_exists('run_as', $in) ? ai_valid_user($in['run_as']) : $s['run_as'], $s['id']]);
        ai_json(['ok' => true]);
    }
    case 'retry_update': {   // depois de uma falha, volta a tentar a mesma versão
        if ($method !== 'POST') ai_err(405, 'POST');
        $s = ai_server($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        $pdo->prepare("UPDATE aiimg_servers SET update_fail_sha=NULL, update_msg=? WHERE id=?")
            ->execute(['Nova tentativa pedida em ' . date('Y-m-d H:i'), $s['id']]);
        ai_json(['ok' => true]);
    }
    case 'repair': {
        if ($method !== 'POST') ai_err(405, 'POST');
        $s = ai_server($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        $pdo->prepare("UPDATE aiimg_servers SET token_hash=NULL WHERE id=?")->execute([$s['id']]);
        ai_new_pair_code($pdo, (int)$s['id']);
        ai_json(['server' => ai_public(ai_server($pdo, (int)$s['id'], $uid, $isAdmin), $uid, ai_names($pdo), $isAdmin)]);
    }
    case 'revoke': {
        if ($method !== 'POST') ai_err(405, 'POST');
        $s = ai_server($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        $pdo->prepare("UPDATE aiimg_servers SET token_hash=NULL, pair_code=NULL, pair_expires=NULL WHERE id=?")->execute([$s['id']]);
        ai_json(['ok' => true]);
    }
    case 'delete': {
        if ($method !== 'POST') ai_err(405, 'POST');
        $s = ai_server($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        $pdo->prepare("DELETE FROM aiimg_servers WHERE id=?")->execute([$s['id']]);
        ai_json(['ok' => true]);
    }
}
ai_err(400, 'Acção desconhecida');

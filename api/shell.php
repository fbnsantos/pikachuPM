<?php
// api/shell.php — Shell remota (relay HTTP) entre o PK e agentes Python em PCs Linux.
//
// Fluxo:
//   1. Web: "Novo emparelhamento" (create) → dispositivo pendente com pair_code (válido 24h, uso único).
//   2. PC:  descarrega o instalador (?action=installer&code=…) e corre-o → `pair` troca o código por
//           um token permanente (só o hash fica na BD) guardado em ~/.config/pk-shell/agent.json.
//   3. Agente faz long-poll (`agent_poll`) e recebe: sessões a abrir, input, resize, fechos.
//      Envia o output do PTY com `agent_output`.
//   4. Browser (xterm.js) abre sessão (`open`), envia teclas (`input`) e faz long-poll do output (`output`).
//
// Autenticação:
//   • Web    → só sessão PHP (tokens da PWA NÃO dão acesso a shells). POST exige header X-PK-Shell: 1.
//   • Agente → "Authorization: Bearer <token>" ou "X-PK-Agent-Token: <token>".
// Permissões: dispositivo partilhado (shared=1, por omissão) → qualquer utilizador do PK vê e abre shells
// (cada um com a sua sessão, registada no histórico). Privado → só o dono. Editar/re-emparelhar: dono;
// revogar/apagar/actualizar: dono ou admin. O instalador (pair_code) só é mostrado ao dono e aos admins.
// Se o browser deixar de ler o output durante 90 s a sessão é fechada (fecha o PTY no PC).

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
date_default_timezone_set('Europe/Lisbon');

const SH_ONLINE_SECS   = 45;     // agente considerado online se fez poll há menos de X s
const SH_AGENT_HOLD    = 20;     // long-poll do agente (≥ 1.2 pede até SH_HOLD_MAX com `wait`; ver shell_lib.php)
const SH_VIEW_HOLD     = 15;     // long-poll do browser
const SH_VIEWER_GONE   = 90;     // sem leitura do browser → fecha sessão
const SH_IDLE_SECS     = 7200;   // sessão sem actividade → fecha
const SH_PAIR_HOURS    = 24;
const SH_MAX_CHUNK     = 262144; // bytes por bloco

function sh_err(int $code, string $msg): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}
function sh_json($data): void {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function sh_body(): array {
    $b = json_decode(file_get_contents('php://input'), true);
    return is_array($b) ? $b : [];
}
function sh_b64(string $s): string {
    $d = base64_decode($s, true);
    if ($d === false) sh_err(400, 'Dados inválidos');
    if (strlen($d) > SH_MAX_CHUNK) sh_err(413, 'Bloco demasiado grande');
    return $d;
}
function sh_hash(string $t): string { return hash('sha256', $t); }
function sh_rand(int $bytes): string { return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '='); }

require_once __DIR__ . '/shell_lib.php';
require_once __DIR__ . '/../config.php';
// actualização automática dos agentes antigos (sem shells abertas). Desligar no config.php: $shell_auto_update = false;
$SH_AUTO_UPDATE = !isset($shell_auto_update) || (bool)$shell_auto_update;
try {
    $pdo = new PDO("mysql:host=$db_host;dbname=$db_name;charset=utf8mb4", $db_user, $db_pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (PDOException $e) {
    sh_err(500, 'Erro de ligação à base de dados');
}

// ── Schema ───────────────────────────────────────────────────────
$pdo->exec("CREATE TABLE IF NOT EXISTS shell_devices (
    id INT AUTO_INCREMENT PRIMARY KEY,
    owner_id INT NOT NULL,
    name VARCHAR(120) NOT NULL,
    notes TEXT NULL,
    pair_code VARCHAR(64) NULL,
    pair_expires DATETIME NULL,
    token_hash CHAR(64) NULL,
    hostname VARCHAR(255) NULL,
    os_info VARCHAR(255) NULL,
    agent_user VARCHAR(100) NULL,
    agent_version VARCHAR(20) NULL,
    last_ip VARCHAR(64) NULL,
    last_seen DATETIME NULL,
    paired_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_token (token_hash),
    UNIQUE KEY uk_pair (pair_code),
    INDEX idx_owner (owner_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
// colunas acrescentadas depois da 1.ª versão
foreach ([
    'run_as'           => "VARCHAR(64) NULL AFTER notes",
    'update_requested' => "TINYINT(1) NOT NULL DEFAULT 0",
    'update_msg'       => "VARCHAR(255) NULL",
    'shared'           => "TINYINT(1) NOT NULL DEFAULT 1",   // 1 = todos os utilizadores do PK podem abrir a shell
    'update_offered_at'=> "DATETIME NULL",                  // última vez que o agent_poll ofereceu a actualização
    'agent_stats'      => "TEXT NULL",                      // estatísticas do agente ≥ 1.2 (pedidos/h, CPU, threads…)
] as $col => $def) {
    $st = $pdo->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='shell_devices' AND COLUMN_NAME=?");
    $st->execute([$col]);
    if (!$st->fetchColumn()) $pdo->exec("ALTER TABLE shell_devices ADD COLUMN `$col` $def");
}
$pdo->exec("CREATE TABLE IF NOT EXISTS shell_sessions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    device_id INT NOT NULL,
    user_id INT NOT NULL,
    status ENUM('pending','open','closing','closed') NOT NULL DEFAULT 'pending',
    term_cols SMALLINT NOT NULL DEFAULT 80,
    term_rows SMALLINT NOT NULL DEFAULT 24,
    resize_pending TINYINT(1) NOT NULL DEFAULT 0,
    exit_info VARCHAR(255) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    last_activity DATETIME NULL,
    viewer_seen DATETIME NULL,
    closed_at DATETIME NULL,
    INDEX idx_dev (device_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$st = $pdo->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='shell_sessions' AND COLUMN_NAME='close_sent'");
$st->execute();
if (!$st->fetchColumn()) $pdo->exec("ALTER TABLE shell_sessions ADD COLUMN close_sent DATETIME NULL");   // último envio do pedido de fecho ao agente
$pdo->exec("CREATE TABLE IF NOT EXISTS shell_io (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    session_id INT NOT NULL,
    dir ENUM('in','out') NOT NULL,
    data MEDIUMBLOB NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_sess (session_id, dir, id)
) ENGINE=InnoDB");

function sh_base_url(): string {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
          || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    return ($https ? 'https' : 'http') . '://' . $host . $_SERVER['SCRIPT_NAME'];
}

const SH_TEMPLATE = __DIR__ . '/../assets/shell/pk_shell_agent.py';

function sh_latest_version(): string {
    static $v = null;
    if ($v === null) {
        $v = preg_match('/^VERSION\s*=\s*"([^"]+)"/m', (string)@file_get_contents(SH_TEMPLATE), $m) ? $m[1] : '0';
    }
    return $v;
}

// Script do agente personalizado para um dispositivo (instalador ou actualização remota)
function sh_agent_script(array $dev, string $pairCode): string {
    $tpl = @file_get_contents(SH_TEMPLATE);
    if ($tpl === false) sh_err(500, 'Template do agente em falta');
    return strtr($tpl, [
        '__PK_API_URL__'   => sh_base_url(),
        '__PK_PAIR_CODE__' => $pairCode,
        '__PK_DEVICE__'    => preg_replace('/[^\w .\-]/u', '', $dev['name']),
        '__PK_RUN_AS__'    => (string)($dev['run_as'] ?? ''),
    ]);
}

function sh_valid_user(?string $u): ?string {
    $u = trim((string)$u);
    if ($u === '') return null;
    if (!preg_match('/^[a-z_][a-z0-9_.-]{0,31}$/', $u)) sh_err(400, 'Nome de utilizador Linux inválido (minúsculas, números, _ . -)');
    return $u;
}

function sh_close_session(PDO $pdo, int $sid, string $info): void {
    $pdo->prepare("UPDATE shell_sessions SET status='closed', closed_at=NOW(), exit_info=COALESCE(exit_info, ?) WHERE id=? AND status<>'closed'")
        ->execute([mb_substr($info, 0, 255), $sid]);
    $pdo->prepare("DELETE FROM shell_io WHERE session_id=? AND dir='in'")->execute([$sid]);
}

// Limpeza barata (corre em pedidos do agente e do browser)
function sh_housekeeping(PDO $pdo): void {
    // sessões cujo browser desapareceu ou inactivas → pedir fecho ao agente
    $pdo->exec("UPDATE shell_sessions SET status='closing', exit_info=COALESCE(exit_info,'Janela do browser fechada')
                WHERE status IN ('pending','open') AND viewer_seen < NOW() - INTERVAL " . SH_VIEWER_GONE . " SECOND");
    $pdo->exec("UPDATE shell_sessions SET status='closing', exit_info=COALESCE(exit_info,'Sessão inactiva')
                WHERE status IN ('pending','open') AND last_activity < NOW() - INTERVAL " . SH_IDLE_SECS . " SECOND");
    // fecho pedido há mais de 10 min e o agente nunca confirmou (agente ≤ 1.1 com o PTY preso) → dá-se como fechada;
    // continua a ir no «close» das respostas, mas sem acordar o long-poll
    $pdo->exec("UPDATE shell_sessions SET status='closed', closed_at=NOW(), exit_info=COALESCE(exit_info,'O agente não confirmou o fecho')
                WHERE status='closing' AND close_sent < NOW() - INTERVAL 10 MINUTE");
    // agente offline há muito → sessões dele ficam fechadas
    $pdo->exec("UPDATE shell_sessions s JOIN shell_devices d ON d.id=s.device_id
                SET s.status='closed', s.closed_at=NOW(), s.exit_info=COALESCE(s.exit_info,'Agente desligado')
                WHERE s.status<>'closed' AND (d.last_seen IS NULL OR d.last_seen < NOW() - INTERVAL 120 SECOND)
                  AND s.created_at < NOW() - INTERVAL 120 SECOND");
    // dados de sessões fechadas há mais de 5 min
    $pdo->exec("DELETE io FROM shell_io io JOIN shell_sessions s ON s.id=io.session_id
                WHERE s.status='closed' AND s.closed_at < NOW() - INTERVAL 5 MINUTE");
    $pdo->exec("DELETE FROM shell_sessions WHERE status='closed' AND closed_at < NOW() - INTERVAL 30 DAY");
}

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// ══════════════════════════════════════════════════════════════════
//  Instalador e emparelhamento (sem sessão; autenticados pelo pair_code)
// ══════════════════════════════════════════════════════════════════
if ($action === 'installer') {
    $code = (string)($_GET['code'] ?? '');
    $st = $pdo->prepare("SELECT * FROM shell_devices WHERE pair_code=? AND pair_expires > NOW()");
    $st->execute([$code]);
    $dev = $code !== '' ? $st->fetch() : null;
    if (!$dev) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo "Código de emparelhamento inválido ou expirado.\n"; exit; }
    $script = sh_agent_script($dev, $code);
    header('Content-Type: text/x-python; charset=utf-8');
    header('Content-Disposition: attachment; filename="pk_shell_agent.py"');
    echo $script;
    exit;
}

if ($action === 'pair') {
    if ($method !== 'POST') sh_err(405, 'POST');
    $in = sh_body();
    $code = (string)($in['code'] ?? '');
    $st = $pdo->prepare("SELECT id, name FROM shell_devices WHERE pair_code=? AND pair_expires > NOW()");
    $st->execute([$code]);
    $dev = $code !== '' ? $st->fetch() : null;
    if (!$dev) sh_err(404, 'Código de emparelhamento inválido, já usado ou expirado. Cria um novo no PK.');
    $token = 'pkd_' . sh_rand(32);
    $pdo->prepare("UPDATE shell_devices SET token_hash=?, pair_code=NULL, pair_expires=NULL, paired_at=NOW(), last_seen=NOW(),
                   hostname=?, os_info=?, agent_user=?, agent_version=?, last_ip=? WHERE id=?")
        ->execute([sh_hash($token), mb_substr((string)($in['hostname'] ?? ''), 0, 255), mb_substr((string)($in['os'] ?? ''), 0, 255),
                   mb_substr((string)($in['user'] ?? ''), 0, 100), mb_substr((string)($in['version'] ?? ''), 0, 20),
                   $_SERVER['REMOTE_ADDR'] ?? null, $dev['id']]);
    sh_json(['token' => $token, 'device_id' => (int)$dev['id'], 'name' => $dev['name']]);
}

// ══════════════════════════════════════════════════════════════════
//  Agente (token do dispositivo)
// ══════════════════════════════════════════════════════════════════
if (str_starts_with($action, 'agent_')) {
    $tok = $_SERVER['HTTP_X_PK_AGENT_TOKEN'] ?? '';
    if ($tok === '' && preg_match('/Bearer\s+(\S+)/', $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''), $m)) $tok = $m[1];
    if ($tok === '') sh_err(401, 'Token em falta');
    $st = $pdo->prepare("SELECT *, TIMESTAMPDIFF(SECOND, update_offered_at, NOW()) AS offered_ago FROM shell_devices WHERE token_hash=?");
    $st->execute([sh_hash($tok)]);
    $dev = $st->fetch();
    if (!$dev) sh_err(401, 'Dispositivo revogado ou desconhecido');
    $did = (int)$dev['id'];
    if ($method !== 'POST') sh_err(405, 'POST');
    $in = sh_body();
    $touch = $pdo->prepare("UPDATE shell_devices SET last_seen=NOW(), last_ip=? WHERE id=?");
    $touch->execute([$_SERVER['REMOTE_ADDR'] ?? null, $did]);

    if ($action === 'agent_output') {
        $ins = $pdo->prepare("INSERT INTO shell_io (session_id, dir, data) VALUES (?, 'out', ?)");
        $own = $pdo->prepare("SELECT status FROM shell_sessions WHERE id=? AND device_id=?");
        $act = $pdo->prepare("UPDATE shell_sessions SET last_activity=NOW() WHERE id=?");
        foreach (($in['chunks'] ?? []) as $c) {
            $sid = (int)($c['sid'] ?? 0);
            $own->execute([$sid, $did]);
            $stt = $own->fetchColumn();
            if (!$stt || $stt === 'closed') continue;
            $data = sh_b64((string)($c['data'] ?? ''));
            if ($data === '') continue;
            $ins->bindValue(1, $sid, PDO::PARAM_INT);
            $ins->bindValue(2, $data, PDO::PARAM_LOB);
            $ins->execute();
            $act->execute([$sid]);
        }
        foreach (($in['closed'] ?? []) as $c) {
            $sid = (int)($c['sid'] ?? 0);
            $own->execute([$sid, $did]);
            if ($own->fetchColumn()) sh_close_session($pdo, $sid, (string)($c['info'] ?? 'Sessão terminada'));
        }
        sh_json(['ok' => true]);
    }

    if ($action === 'agent_update') {   // devolve o script actual (actualização remota)
        $script = sh_agent_script($dev, '');
        header('Content-Type: text/x-python; charset=utf-8');
        header('X-PK-Agent-Sha256: ' . hash('sha256', $script));
        echo $script;
        exit;
    }

    if ($action === 'agent_poll') {
        if (!empty($in['hostname'])) {
            $ver = mb_substr((string)($in['version'] ?? ''), 0, 20);
            $pdo->prepare("UPDATE shell_devices SET hostname=?, os_info=?, agent_user=?, agent_version=? WHERE id=?")
                ->execute([mb_substr((string)$in['hostname'], 0, 255), mb_substr((string)($in['os'] ?? ''), 0, 255),
                           mb_substr((string)($in['user'] ?? ''), 0, 100), $ver, $did]);
            $dev['agent_version'] = $ver;
            if ($dev['update_requested'] && $ver === sh_latest_version()) {
                $pdo->prepare("UPDATE shell_devices SET update_requested=0, update_msg=? WHERE id=?")
                    ->execute(['Actualizado para v' . $ver . ' em ' . date('Y-m-d H:i'), $did]);
                $dev['update_requested'] = 0;
            }
        }
        if (!empty($in['update_error'])) {
            $pdo->prepare("UPDATE shell_devices SET update_requested=0, update_msg=? WHERE id=?")
                ->execute([mb_substr('Falhou: ' . $in['update_error'], 0, 255), $did]);
            $dev['update_requested'] = 0;
        }
        if (($stats = sh_clean_stats($in['stats'] ?? null)) !== null) {
            $pdo->prepare("UPDATE shell_devices SET agent_stats=? WHERE id=?")
                ->execute([json_encode($stats + ['at' => date('Y-m-d H:i:s')], JSON_UNESCAPED_UNICODE), $did]);
        }
        sh_housekeeping($pdo);
        $acks = is_array($in['ack'] ?? null) ? $in['ack'] : [];
        $agentSessions = array_values(array_filter(array_map('intval', is_array($in['sessions'] ?? null) ? $in['sessions'] : [])));
        $hold = sh_poll_hold($in);
        // confirma input já recebido
        $delIn = $pdo->prepare("DELETE FROM shell_io WHERE session_id=? AND dir='in' AND id<=?");
        foreach ($acks as $sid => $last) $delIn->execute([(int)$sid, (int)$last]);

        // sessões abertas no PK que o agente já não tem (reiniciou / perdeu a resposta) → fechar
        if ($hold > 0) {
            $q = $pdo->prepare("SELECT id, TIMESTAMPDIFF(SECOND, last_activity, NOW()) AS idle FROM shell_sessions WHERE device_id=? AND status='open'");
            $q->execute([$did]);
            foreach (sh_lost_sessions($q->fetchAll(), $agentSessions) as $sid) {
                sh_close_session($pdo, $sid, 'Sessão perdida pelo agente (reiniciou?)');
            }
        }

        // actualização: pedida no PK ou automática (agente antigo), só quando o agente não tem shells abertas
        $upd = sh_update_decision($dev, (bool)$agentSessions, sh_latest_version(), $SH_AUTO_UPDATE && $hold > 0);
        if ($upd['fail'] !== null) {
            $pdo->prepare("UPDATE shell_devices SET update_requested=0, update_msg=? WHERE id=?")
                ->execute([mb_substr('Falhou: ' . $upd['fail'], 0, 255), $did]);
        } elseif ($upd['offer']) {
            $pdo->prepare("UPDATE shell_devices SET update_requested=1, update_offered_at=NOW()" . ($upd['auto'] ? ", update_msg=?" : "") . " WHERE id=?")
                ->execute($upd['auto'] ? ['Automática em ' . date('Y-m-d H:i') . ' (v' . ($dev['agent_version'] ?: '?') . ' → v' . sh_latest_version() . ')', $did] : [$did]);
            $script = sh_agent_script($dev, '');
            sh_json(['open' => [], 'input' => [], 'resize' => [], 'close' => [],
                     'update' => ['version' => sh_latest_version(), 'sha256' => hash('sha256', $script)]]);
        }

        @set_time_limit($hold + 15);
        ignore_user_abort(false);
        $deadline = microtime(true) + $hold;
        $tick = sh_poll_tick_us($agentSessions);
        $qOpen  = $pdo->prepare("SELECT id, term_cols, term_rows FROM shell_sessions WHERE device_id=? AND status='pending'");
        $qClose = $pdo->prepare("SELECT id, TIMESTAMPDIFF(SECOND, close_sent, NOW()) AS sent_ago FROM shell_sessions WHERE device_id=? AND status='closing'");
        $qLive  = $pdo->prepare("SELECT id, status, resize_pending, term_cols, term_rows FROM shell_sessions WHERE device_id=? AND status IN ('open','closing','closed') AND id IN (" . ($agentSessions ? implode(',', $agentSessions) : '0') . ")");
        $opened = [];
        do {
            $res = ['open' => [], 'input' => [], 'resize' => [], 'close' => []];
            $qOpen->execute([$did]);
            foreach ($qOpen->fetchAll() as $s) {
                $res['open'][] = ['sid' => (int)$s['id'], 'cols' => (int)$s['term_cols'], 'rows' => (int)$s['term_rows']];
                $opened[] = (int)$s['id'];
                $pdo->prepare("UPDATE shell_sessions SET status='open', last_activity=NOW() WHERE id=?")->execute([$s['id']]);
            }
            $qClose->execute([$did]);
            $closing = $qClose->fetchAll();
            foreach ($closing as $s) $res['close'][] = (int)$s['id'];
            $closeNew = sh_close_wakes($closing);
            $qLive->execute([$did]);
            $seen = [];
            foreach ($qLive->fetchAll() as $s) {
                $seen[(int)$s['id']] = true;
                if ($s['status'] === 'closed' && !in_array((int)$s['id'], $res['close'])) $res['close'][] = (int)$s['id'];
                if ($s['resize_pending']) {
                    $res['resize'][] = ['sid' => (int)$s['id'], 'cols' => (int)$s['term_cols'], 'rows' => (int)$s['term_rows']];
                    $pdo->prepare("UPDATE shell_sessions SET resize_pending=0 WHERE id=?")->execute([$s['id']]);
                }
            }
            // sessões que o agente tem abertas mas que a BD já não conhece → fechar (vão na resposta, mas não
            // acordam o long-poll: um agente que não as consegue fechar não fica em ciclo)
            foreach ($agentSessions as $sid) if (empty($seen[$sid]) && !in_array($sid, $res['close'])) $res['close'][] = $sid;
            $inSids = sh_input_sessions($agentSessions, $opened);
            if ($inSids) {
                $qIn = $pdo->query("SELECT io.id, io.session_id, io.data FROM shell_io io JOIN shell_sessions s ON s.id=io.session_id
                                    WHERE s.device_id=" . $did . " AND s.status='open' AND io.dir='in' AND io.session_id IN (" . implode(',', $inSids) . ")
                                    ORDER BY io.id LIMIT 500");
                foreach ($qIn->fetchAll() as $r) {
                    $res['input'][] = ['id' => (int)$r['id'], 'sid' => (int)$r['session_id'], 'data' => base64_encode($r['data'])];
                }
            }
            if ($res['open'] || $res['input'] || $res['resize'] || $closeNew) break;
            if (connection_aborted()) exit;
            usleep($tick);
        } while (microtime(true) < $deadline);
        if ($res['close']) {
            $pdo->exec("UPDATE shell_sessions SET close_sent=NOW() WHERE device_id=" . $did . " AND status='closing' AND id IN (" . implode(',', array_map('intval', $res['close'])) . ")");
        }
        $touch->execute([$_SERVER['REMOTE_ADDR'] ?? null, $did]);
        sh_json($res);
    }
    sh_err(400, 'Acção desconhecida');
}

// ══════════════════════════════════════════════════════════════════
//  Web (sessão PHP)
// ══════════════════════════════════════════════════════════════════
if (session_status() === PHP_SESSION_NONE) session_start();
$uid = (int)($_SESSION['user_id'] ?? 0);
session_write_close();
if (!$uid) sh_err(401, 'Sessão expirada');
if ($method === 'POST' && ($_SERVER['HTTP_X_PK_SHELL'] ?? '') !== '1') sh_err(403, 'Pedido recusado');

$isAdmin = false;
try {
    $st = $pdo->prepare('SELECT 1 FROM admin_users WHERE user_id=? LIMIT 1');
    $st->execute([$uid]);
    $isAdmin = (bool)$st->fetchColumn();
} catch (PDOException $e) {}

function sh_device(PDO $pdo, int $id, int $uid, bool $isAdmin, string $need = 'manage'): array {
    $st = $pdo->prepare("SELECT * FROM shell_devices WHERE id=?");
    $st->execute([$id]);
    $d = $st->fetch();
    if (!$d) sh_err(404, 'Dispositivo não encontrado');
    $owner = (int)$d['owner_id'] === $uid;
    $ok = match ($need) {
        'owner'  => $owner,
        'shell'  => $owner || (int)$d['shared'] === 1,
        'view'   => $owner || $isAdmin || (int)$d['shared'] === 1,
        default  => $owner || $isAdmin,   // manage
    };
    if (!$ok) sh_err(403, 'Sem permissão para este dispositivo');
    return $d;
}
function sh_session(PDO $pdo, int $sid, int $uid): array {
    $st = $pdo->prepare("SELECT * FROM shell_sessions WHERE id=? AND user_id=?");
    $st->execute([$sid, $uid]);
    $s = $st->fetch();
    if (!$s) sh_err(404, 'Sessão não encontrada');
    return $s;
}
function sh_pairing_info(array $d): array {
    if (!$d['pair_code']) return [];
    $url = sh_base_url() . '?action=installer&code=' . rawurlencode($d['pair_code']);
    $dl = "curl -fsSL '$url' -o pk_shell_agent.py";
    $u = (string)($d['run_as'] ?? '');
    return [
        'installer_url' => $url,
        'pair_expires'  => $d['pair_expires'],
        // com utilizador definido: serviço de sistema (sudo) que corre como esse utilizador
        'cmd_install'   => $u !== '' ? "$dl && sudo python3 pk_shell_agent.py --install --user $u"
                                     : "$dl && python3 pk_shell_agent.py --install",
        'cmd_run'       => $u !== '' ? "curl -fsSL '$url' -o /tmp/pk_shell_agent.py && sudo -H -u $u python3 /tmp/pk_shell_agent.py"
                                     : "$dl && python3 pk_shell_agent.py",
    ];
}
function sh_public(array $d, int $uid, array $names, bool $isAdmin = false): array {
    $mine = (int)$d['owner_id'] === $uid;
    $online = $d['token_hash'] && $d['last_seen'] && (time() - strtotime($d['last_seen'])) < SH_ONLINE_SECS;
    return [
        'id' => (int)$d['id'], 'name' => $d['name'], 'notes' => (string)$d['notes'],
        'owner_id' => (int)$d['owner_id'], 'owner' => $names[(int)$d['owner_id']] ?? ('user' . $d['owner_id']),
        'mine' => $mine, 'shared' => (bool)($d['shared'] ?? 1),
        'can_shell' => (bool)$d['token_hash'] && ($mine || (int)($d['shared'] ?? 1) === 1),
        'can_manage' => $mine || $isAdmin,
        'paired' => (bool)$d['token_hash'], 'online' => $online,
        'hostname' => $d['hostname'], 'os' => $d['os_info'], 'agent_user' => $d['agent_user'],
        'agent_version' => $d['agent_version'], 'last_ip' => $d['last_ip'],
        'run_as' => (string)($d['run_as'] ?? ''),
        'update_requested' => (bool)($d['update_requested'] ?? 0), 'update_msg' => $d['update_msg'] ?? null,
        'outdated' => $d['token_hash'] && $d['agent_version'] && version_compare($d['agent_version'], sh_latest_version(), '<'),
        'last_seen' => $d['last_seen'], 'paired_at' => $d['paired_at'], 'created_at' => $d['created_at'],
        'agent_stats' => !empty($d['agent_stats']) ? json_decode((string)$d['agent_stats'], true) : null,
        'active_sessions' => (int)($d['active_sessions'] ?? 0),
    ] + (($mine || $isAdmin) ? sh_pairing_info($d) : []);
}
function sh_names(PDO $pdo): array {
    try { return $pdo->query("SELECT user_id, username FROM user_tokens")->fetchAll(PDO::FETCH_KEY_PAIR); }
    catch (PDOException $e) { return []; }
}
function sh_new_pair_code(PDO $pdo, int $id): void {
    $pdo->prepare("UPDATE shell_devices SET pair_code=?, pair_expires=NOW() + INTERVAL " . SH_PAIR_HOURS . " HOUR WHERE id=?")
        ->execute([sh_rand(24), $id]);
}

$in = $method === 'POST' ? sh_body() : [];

switch ($action) {
    case 'devices': {
        sh_housekeeping($pdo);
        $sql = "SELECT d.*, (SELECT COUNT(*) FROM shell_sessions s WHERE s.device_id=d.id AND s.status IN ('pending','open')) AS active_sessions
                FROM shell_devices d " . ($isAdmin ? '' : 'WHERE d.owner_id=' . $uid . ' OR d.shared=1') . " ORDER BY d.owner_id=$uid DESC, d.name";
        $names = sh_names($pdo);
        $out = array_map(fn($d) => sh_public($d, $uid, $names, $isAdmin), $pdo->query($sql)->fetchAll());
        sh_json(['devices' => $out, 'is_admin' => $isAdmin, 'me' => $uid, 'online_secs' => SH_ONLINE_SECS,
                 'latest_version' => sh_latest_version()]);
    }
    case 'create': {
        if ($method !== 'POST') sh_err(405, 'POST');
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') sh_err(400, 'Dá um nome ao computador');
        $pdo->prepare("INSERT INTO shell_devices (owner_id, name, notes, run_as, shared) VALUES (?, ?, ?, ?, ?)")
            ->execute([$uid, mb_substr($name, 0, 120), mb_substr((string)($in['notes'] ?? ''), 0, 20000), sh_valid_user($in['run_as'] ?? ''), array_key_exists('shared', $in) ? (!empty($in['shared']) ? 1 : 0) : 1]);
        $id = (int)$pdo->lastInsertId();
        sh_new_pair_code($pdo, $id);
        sh_json(['device' => sh_public(sh_device($pdo, $id, $uid, $isAdmin), $uid, sh_names($pdo), $isAdmin)]);
    }
    case 'update': {
        if ($method !== 'POST') sh_err(405, 'POST');
        $d = sh_device($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin, 'owner');
        $name = trim((string)($in['name'] ?? $d['name']));
        if ($name === '') sh_err(400, 'Nome vazio');
        $pdo->prepare("UPDATE shell_devices SET name=?, notes=?, run_as=?, shared=? WHERE id=?")
            ->execute([mb_substr($name, 0, 120), mb_substr((string)($in['notes'] ?? $d['notes']), 0, 20000),
                       array_key_exists('run_as', $in) ? sh_valid_user($in['run_as']) : $d['run_as'],
                       array_key_exists('shared', $in) ? (!empty($in['shared']) ? 1 : 0) : (int)$d['shared'], $d['id']]);
        if (array_key_exists('shared', $in) && empty($in['shared'])) {   // tornou-se privado → fecha shells de outros
            $st = $pdo->prepare("SELECT id FROM shell_sessions WHERE device_id=? AND user_id<>? AND status IN ('pending','open')");
            $st->execute([$d['id'], $uid]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $sid)
                $pdo->prepare("UPDATE shell_sessions SET status='closing', exit_info='Computador deixou de ser partilhado' WHERE id=?")->execute([$sid]);
        }
        sh_json(['ok' => true]);
    }
    case 'update_agent': {   // pede ao agente que descarregue a versão actual do script
        if ($method !== 'POST') sh_err(405, 'POST');
        $d = sh_device($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        if (!$d['token_hash']) sh_err(409, 'O computador ainda não foi emparelhado');
        $cancel = !empty($in['cancel']);
        $pdo->prepare("UPDATE shell_devices SET update_requested=?, update_msg=?, update_offered_at=NULL WHERE id=?")
            ->execute([$cancel ? 0 : 1, $cancel ? null : 'Pedida em ' . date('Y-m-d H:i') . ' (v' . sh_latest_version() . ')', $d['id']]);
        sh_json(['ok' => true]);
    }
    case 'repair': {   // novo código: invalida o token actual (desliga o agente)
        if ($method !== 'POST') sh_err(405, 'POST');
        $d = sh_device($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin, 'owner');
        $pdo->prepare("UPDATE shell_devices SET token_hash=NULL WHERE id=?")->execute([$d['id']]);
        foreach ($pdo->query("SELECT id FROM shell_sessions WHERE device_id=" . (int)$d['id'] . " AND status<>'closed'")->fetchAll(PDO::FETCH_COLUMN) as $sid)
            sh_close_session($pdo, (int)$sid, 'Dispositivo re-emparelhado');
        sh_new_pair_code($pdo, (int)$d['id']);
        sh_json(['device' => sh_public(sh_device($pdo, (int)$d['id'], $uid, $isAdmin), $uid, sh_names($pdo), $isAdmin)]);
    }
    case 'revoke': {   // corta o acesso sem gerar código novo
        if ($method !== 'POST') sh_err(405, 'POST');
        $d = sh_device($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        $pdo->prepare("UPDATE shell_devices SET token_hash=NULL, pair_code=NULL, pair_expires=NULL WHERE id=?")->execute([$d['id']]);
        foreach ($pdo->query("SELECT id FROM shell_sessions WHERE device_id=" . (int)$d['id'] . " AND status<>'closed'")->fetchAll(PDO::FETCH_COLUMN) as $sid)
            sh_close_session($pdo, (int)$sid, 'Acesso revogado');
        sh_json(['ok' => true]);
    }
    case 'delete': {
        if ($method !== 'POST') sh_err(405, 'POST');
        $d = sh_device($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        $pdo->prepare("DELETE io FROM shell_io io JOIN shell_sessions s ON s.id=io.session_id WHERE s.device_id=?")->execute([$d['id']]);
        $pdo->prepare("DELETE FROM shell_sessions WHERE device_id=?")->execute([$d['id']]);
        $pdo->prepare("DELETE FROM shell_devices WHERE id=?")->execute([$d['id']]);
        sh_json(['ok' => true]);
    }
    case 'open': {
        if ($method !== 'POST') sh_err(405, 'POST');
        $d = sh_device($pdo, (int)($in['device_id'] ?? 0), $uid, $isAdmin, 'shell');
        if (!$d['token_hash']) sh_err(409, 'O computador ainda não foi emparelhado');
        if (!$d['last_seen'] || time() - strtotime($d['last_seen']) >= SH_ONLINE_SECS) sh_err(409, 'O agente está offline');
        $cols = max(20, min(500, (int)($in['cols'] ?? 80)));
        $rows = max(5, min(200, (int)($in['rows'] ?? 24)));
        $pdo->prepare("INSERT INTO shell_sessions (device_id, user_id, term_cols, term_rows, last_activity, viewer_seen) VALUES (?,?,?,?,NOW(),NOW())")
            ->execute([$d['id'], $uid, $cols, $rows]);
        sh_json(['session_id' => (int)$pdo->lastInsertId()]);
    }
    case 'input': {
        if ($method !== 'POST') sh_err(405, 'POST');
        $s = sh_session($pdo, (int)($in['session_id'] ?? 0), $uid);
        if (!in_array($s['status'], ['pending', 'open'])) sh_err(409, 'Sessão fechada');
        $data = sh_b64((string)($in['data'] ?? ''));
        if ($data !== '') {
            $st = $pdo->prepare("INSERT INTO shell_io (session_id, dir, data) VALUES (?, 'in', ?)");
            $st->bindValue(1, (int)$s['id'], PDO::PARAM_INT);
            $st->bindValue(2, $data, PDO::PARAM_LOB);
            $st->execute();
            $pdo->prepare("UPDATE shell_sessions SET last_activity=NOW() WHERE id=?")->execute([$s['id']]);
        }
        sh_json(['ok' => true]);
    }
    case 'resize': {
        if ($method !== 'POST') sh_err(405, 'POST');
        $s = sh_session($pdo, (int)($in['session_id'] ?? 0), $uid);
        $pdo->prepare("UPDATE shell_sessions SET term_cols=?, term_rows=?, resize_pending=1 WHERE id=?")
            ->execute([max(20, min(500, (int)($in['cols'] ?? 80))), max(5, min(200, (int)($in['rows'] ?? 24))), $s['id']]);
        sh_json(['ok' => true]);
    }
    case 'close': {
        if ($method !== 'POST') sh_err(405, 'POST');
        $s = sh_session($pdo, (int)($in['session_id'] ?? 0), $uid);
        if ($s['status'] === 'pending') sh_close_session($pdo, (int)$s['id'], 'Fechada pelo utilizador');
        elseif ($s['status'] === 'open')
            $pdo->prepare("UPDATE shell_sessions SET status='closing', exit_info='Fechada pelo utilizador' WHERE id=?")->execute([$s['id']]);
        sh_json(['ok' => true]);
    }
    case 'output': {   // GET long-poll
        $sid = (int)($_GET['session_id'] ?? 0);
        $since = (int)($_GET['since'] ?? 0);
        sh_session($pdo, $sid, $uid);
        $pdo->prepare("DELETE FROM shell_io WHERE session_id=? AND dir='out' AND id<=?")->execute([$sid, $since]);
        @set_time_limit(SH_VIEW_HOLD + 15);
        $deadline = microtime(true) + SH_VIEW_HOLD;
        $qOut = $pdo->prepare("SELECT id, data FROM shell_io WHERE session_id=? AND dir='out' AND id>? ORDER BY id LIMIT 400");
        $qSt  = $pdo->prepare("SELECT status, exit_info FROM shell_sessions WHERE id=?");
        $seen = $pdo->prepare("UPDATE shell_sessions SET viewer_seen=NOW() WHERE id=?");
        $n = 0;
        do {
            if ($n++ % 25 === 0) $seen->execute([$sid]);
            $qOut->execute([$sid, $since]);
            $rows = $qOut->fetchAll();
            $qSt->execute([$sid]);
            $s = $qSt->fetch();
            if ($rows || $s['status'] === 'closed') break;
            if (connection_aborted()) exit;
            usleep(150000);
        } while (microtime(true) < $deadline);
        sh_json([
            'chunks' => array_map(fn($r) => ['id' => (int)$r['id'], 'data' => base64_encode($r['data'])], $rows),
            'status' => $s['status'], 'exit_info' => $s['exit_info'],
        ]);
    }
    case 'history': {
        $d = sh_device($pdo, (int)($_GET['device_id'] ?? 0), $uid, $isAdmin, 'view');
        $names = sh_names($pdo);
        $st = $pdo->prepare("SELECT id, user_id, status, created_at, closed_at, exit_info FROM shell_sessions WHERE device_id=? ORDER BY id DESC LIMIT 30");
        $st->execute([$d['id']]);
        sh_json(['sessions' => array_map(fn($r) => $r + ['user' => $names[(int)$r['user_id']] ?? ''], $st->fetchAll())]);
    }
}
sh_err(400, 'Acção desconhecida');

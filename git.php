<?php
// git.php — Actualizar o PK: diagnóstico da ligação, git pull, ou carregamento de um pk.bundle.
// Qualquer pedido ao URL faz o git pull (como o webhook do GitHub). A página, o diagnóstico e o bundle são só
// para administradores (git.php?auto=0 para abrir sem actualizar; "Actualizar" e "Aplicar" pedem a password).
// Autónomo de propósito (não depende do index.php), para funcionar mesmo com um tab partido.

ini_set('session.gc_maxlifetime', 86400);   // como no login.php, para não expirar sessões dos outros
ini_set('session.cookie_lifetime', 86400);
session_start();
header('X-Frame-Options: DENY');
header('Cache-Control: no-store');

const GU_HOME    = '/home/criisadmin';     // HOME usado pelo git (mantido da versão anterior)
const GU_BRANCH  = 'main';
const GU_PROXIES = ['proxy.inesctec.pt' => [3128, 8080, 80, 8000]];   // só para o diagnóstico

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function gu_stop(int $code, string $html): void {
    http_response_code($code);
    exit('<!DOCTYPE html><meta charset="utf-8"><title>Actualizar PK</title><p style="font:16px sans-serif">' . $html . '</p>');
}

// ── Actualização sem sessão (webhook do GitHub ou abrir o URL) ───
// Só traz a última versão do próprio repositório (pull --ff-only). Quem não tem sessão vê apenas o
// resultado; diagnóstico e carregamento de bundle continuam só para administradores.
if (isset($_SERVER['HTTP_X_GITHUB_EVENT']) || (!isset($_SESSION['username']) && !isset($_POST['action']))) {
    define('GU_PLAIN', true);
    session_write_close();
    header('Content-Type: text/plain; charset=utf-8');
    set_time_limit(0);
    ignore_user_abort(true);   // o GitHub desliga ao fim de 10 s; a actualização continua
    if (!gu_lock()) { http_response_code(409); exit("Já há uma actualização a correr.\n"); }
    ob_start();                // os detalhes dos comandos não saem para fora
    $ok = update_auto();
    ob_end_clean();
    error_log('PK git.php (sem sessão): ' . ($ok ? 'na versão ' . git_val(['rev-parse', 'HEAD']) : 'falhou'));
    if (!$ok) http_response_code(500);
    exit($ok ? 'OK — versão ' . git_val(['rev-parse', '--short', 'HEAD']) . "\n" : "Falhou — entra no PK como administrador e abre esta página para ver porquê.\n");
}

// ── Acesso ───────────────────────────────────────────────────────
if (!isset($_SESSION['username'])) gu_stop(401, 'Precisas de <a href="login.php">iniciar sessão</a> no PK e voltar a abrir esta página.');
require __DIR__ . '/config.php';
try {
    $pdo = new PDO("mysql:host=$db_host;dbname=$db_name;charset=utf8mb4", $db_user, $db_pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $st = $pdo->prepare('SELECT 1 FROM admin_users WHERE user_id=? LIMIT 1');
    $st->execute([$_SESSION['user_id'] ?? 0]);
    if (!$st->fetchColumn()) gu_stop(403, 'Só administradores do PK podem usar esta página.');
} catch (PDOException $e) {
    gu_stop(500, 'Sem ligação à base de dados: não é possível confirmar quem és. Actualiza por SSH.');
}
if (empty($_SESSION['gu_csrf'])) $_SESSION['gu_csrf'] = bin2hex(random_bytes(20));
$csrf = $_SESSION['gu_csrf'];

// Confirma a password (local ou Redmine); as falhas contam para o limite do login
function gu_password_ok(PDO $pdo, string $pass): ?string {
    $user = $_SESSION['username'];
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $st = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE (username=? OR ip_address=?) AND success=0 AND attempted_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)');
    $st->execute([$user, $ip]);
    if ($st->fetchColumn() >= 5) return 'Demasiadas tentativas falhadas. Aguarda 15 minutos.';
    if (!empty($_SESSION['is_local_user'])) {
        $st = $pdo->prepare('SELECT password_hash FROM user_tokens WHERE username=? AND is_local_user=1');
        $st->execute([$user]);
        $ok = password_verify($pass, (string)$st->fetchColumn());
    } else {
        $ok = isset($_SESSION['password']) && hash_equals((string)$_SESSION['password'], $pass);
    }
    if ($ok) return null;
    $pdo->prepare('INSERT INTO login_attempts (username, ip_address, success) VALUES (?,?,0)')->execute([$user, $ip]);
    return 'Password incorrecta.';
}

// ── Saída em directo ─────────────────────────────────────────────
function out(string $text, string $cls = ''): void {
    $text = preg_replace('~((?:https?|ssh)://)[^/@\s]+@~', '$1***@', $text);   // nunca mostrar credenciais de URLs
    if (defined('GU_PLAIN')) { echo $text; return; }   // webhook: texto simples, enviado só no fim (para o código HTTP contar)
    echo $cls ? '<span class="' . $cls . '">' . h($text) . '</span>' : h($text);
    @ob_flush(); flush();
}
function line(string $text, string $cls = ''): void { out($text . "\n", $cls); }
function step(string $text): void { line("\n▶ $text", 'step'); }

/** Corre um comando (sem shell), mostra a saída à medida que chega e mata-o ao fim de $timeout s. */
function run(array $cmd, int $timeout, ?string &$output = null, bool $show = true, string $cwd = __DIR__): int {
    static $hasTimeout = null;
    $hasTimeout ??= is_executable('/usr/bin/timeout') || is_executable('/bin/timeout');
    if ($show) line('$ ' . implode(' ', $cmd), 'cmd');
    $full = $hasTimeout ? array_merge(['timeout', '-k', '5', (string)$timeout], $cmd) : $cmd;   // timeout mata também os filhos
    $env = array_merge(getenv(), [
        'HOME' => GU_HOME, 'GIT_TERMINAL_PROMPT' => '0', 'LC_ALL' => 'C.UTF-8',
        'GIT_CONFIG_COUNT' => '1', 'GIT_CONFIG_KEY_0' => 'safe.directory', 'GIT_CONFIG_VALUE_0' => __DIR__,
    ]);
    $p = proc_open($full, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $cwd, $env);
    $output = '';
    if (!is_resource($p)) { line('Não foi possível executar o comando.', 'err'); return 127; }
    stream_set_blocking($pipes[1], false);
    $start = $last = time();
    $exit = null;
    while (true) {
        $r = [$pipes[1]]; $w = $e = null;
        if (@stream_select($r, $w, $e, 1) > 0) {
            $chunk = (string)fread($pipes[1], 8192);
            if ($chunk !== '') {
                $output .= $chunk;
                if ($show) out(str_replace("\r", "\n", $chunk));
                $last = time();
            }
        }
        $s = proc_get_status($p);
        if (!$s['running']) { $exit = $s['exitcode']; break; }
        if (time() - $start > $timeout + 10) { proc_terminate($p, 9); $exit = 124; break; }
        if ($show && time() - $last >= 5) { line('   … a aguardar (' . (time() - $start) . ' s de ' . $timeout . ')', 'dim'); $last = time(); }
    }
    while (($chunk = fread($pipes[1], 8192)) !== false && $chunk !== '') { $output .= $chunk; if ($show) out(str_replace("\r", "\n", $chunk)); }
    fclose($pipes[1]); proc_close($p);
    if ($show) {
        if ($exit === 0) line('✔ concluído em ' . (time() - $start) . ' s', 'ok');
        elseif ($exit === 124 || $exit === 137) line("✘ sem resposta ao fim de $timeout s — interrompido", 'err');
        else line("✘ falhou (código $exit)", 'err');
    }
    return $exit;
}
function git(array $args, ?string &$output = null, bool $show = false, int $timeout = 30): int {
    return run(array_merge(['git'], $args), $timeout, $output, $show);
}
function git_val(array $args): string { return git($args, $o) === 0 ? trim($o) : ''; }

// ── Diagnóstico ──────────────────────────────────────────────────
function tcp_test(string $host, int $port, int $timeout = 8): bool {
    $t = microtime(true);
    $s = @fsockopen($host, $port, $errno, $errstr, $timeout);
    if ($s) { fclose($s); line(sprintf('✔ ligação directa a %s:%d (%d ms)', $host, $port, (microtime(true) - $t) * 1000), 'ok'); return true; }
    line("✘ sem ligação directa a $host:$port — " . ($errstr ?: "sem resposta em $timeout s"), 'err');
    return false;
}
function proxy_test(string $phost, int $pport, string $host): bool {
    $s = @fsockopen($phost, $pport, $errno, $errstr, 6);
    if (!$s) { line("✘ proxy $phost:$pport — " . ($errstr ?: 'sem resposta'), 'err'); return false; }
    stream_set_timeout($s, 8);
    fwrite($s, "CONNECT $host:443 HTTP/1.1\r\nHost: $host:443\r\n\r\n");
    $status = trim((string)fgets($s, 512));
    fclose($s);
    $ok = (bool)preg_match('~^HTTP/\S+ 200~', $status);
    line(($ok ? '✔' : '✘') . " proxy $phost:$pport → $host: " . ($status ?: 'sem resposta') . (str_contains($status, ' 407') ? ' (pede autenticação)' : ''), $ok ? 'ok' : 'err');
    return $ok;
}
function remote_target(string $url): ?array {
    if (preg_match('~^(https?|ssh)://(?:[^/@]+@)?([^/:]+)(?::(\d+))?~', $url, $m))
        return [$m[1], $m[2], (int)($m[3] ?? 0) ?: ['https' => 443, 'http' => 80, 'ssh' => 22][$m[1]]];
    if (preg_match('~^(?:[^/@]+@)?([^/:]+):~', $url, $m)) return ['ssh', $m[1], 22];
    return null;
}
function diagnose(): void {
    step('Servidor');
    line('Utilizador do processo: ' . (function_exists('posix_geteuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '?') : get_current_user()));
    line('Pasta: ' . __DIR__);
    line('Pasta .git com escrita: ' . (is_writable(__DIR__ . '/.git') ? 'sim' : 'NÃO — o git não vai conseguir actualizar'), is_writable(__DIR__ . '/.git') ? '' : 'err');
    line('Espaço livre: ' . round((disk_free_space(__DIR__) ?: 0) / 1048576) . ' MB');
    git(['--version'], $o, true);
    git(['status', '--short', '--branch', '--untracked-files=no'], $o, true);
    git(['log', '-1', '--format=%h %ad %s', '--date=iso'], $o, true);

    step('Ligação ao repositório');
    $url = git_val(['remote', 'get-url', 'origin']);
    $proxy = git_val(['config', '--get', 'http.proxy']) ?: (getenv('https_proxy') ?: (getenv('HTTPS_PROXY') ?: ''));
    line('origin: ' . ($url ?: '(não configurado)'));
    line('Proxy configurado: ' . ($proxy ?: 'nenhum'));
    $t = remote_target($url);
    if (!$t) { line('Não percebo o endereço do origin.', 'err'); return; }
    [$proto, $host, $port] = $t;
    $ips = gethostbynamel($host);
    line($ips ? "✔ DNS: $host → " . implode(', ', $ips) : "✘ DNS: não resolve $host", $ips ? 'ok' : 'err');
    $direct = tcp_test($host, $port);

    if ($proxy && preg_match('~^(?:\w+://)?(?:[^/@]+@)?([^/:]+):(\d+)~', $proxy, $m)) proxy_test($m[1], (int)$m[2], $host);
    elseif (!$direct && $proto === 'https') {
        line('À procura de um proxy que funcione…', 'dim');
        foreach (GU_PROXIES as $ph => $ports) {
            if (!gethostbynamel($ph)) { line("✘ $ph não resolve", 'err'); continue; }
            foreach ($ports as $pp) if (proxy_test($ph, $pp, $host)) {
                line("\nO proxy $ph:$pp chega ao repositório. Para o usar, no servidor:", 'ok');
                line('sudo -u www-data git -C ' . __DIR__ . " config http.proxy http://$ph:$pp", 'cmd');
                break 2;
            }
        }
    }

    step('Teste real do git (ls-remote)');
    $ok = git(['ls-remote', '--heads', 'origin', GU_BRANCH], $o, true, 25) === 0;

    step('Registo npm (só preciso para compilar o PKMT)');
    tcp_test('registry.npmjs.org', 443);

    step('Resultado');
    line($ok ? '✔ O servidor consegue falar com o repositório: podes usar "Actualizar pela rede".'
             : '✘ O servidor não consegue falar com o repositório: usa o carregamento do pk.bundle.', $ok ? 'ok' : 'err');
}

// ── Actualização ─────────────────────────────────────────────────
function show_new(string $from, string $to): int {
    $n = (int)git_val(['rev-list', '--count', "$from..$to"]);
    if ($n) {
        step("$n commit(s) novo(s)");
        git(['log', '--format=%h %ad %s', '--date=short', '-n', '50', "$from..$to"], $o, true);
        git(['diff', '--stat=100', "$from..$to"], $o, true);
    }
    return $n;
}
function build_pkmt(): void {
    foreach ([['npm', 'install'], ['npm', 'run', 'build']] as $cmd) {
        step('PKMT: ' . implode(' ', $cmd));
        if (run($cmd, 300, $o, true, __DIR__ . '/PKMT') !== 0) return;
    }
}
function update_pull(): bool {
    $before = git_val(['rev-parse', 'HEAD']);
    step('git pull');
    if (git(['pull', '--ff-only', '--progress', 'origin', GU_BRANCH], $o, true, 120) !== 0) {
        if (preg_match('/timed out|Could not resolve|Failed to connect|unable to access/i', $o) || $o === '') line('Parece um problema de ligação: corre "Testar ligação".', 'err');
        return false;
    }
    if (!show_new($before, 'HEAD')) line('Já estava na versão mais recente.', 'ok');
    return true;
}
function update_bundle(string $file, bool $apply): bool {
    step('Verificar o ficheiro');
    if (git(['bundle', 'verify', $file], $o, true, 60) !== 0) {
        line('Não é um bundle válido, ou depende de commits que o servidor não tem (cria-o com: git bundle create ~/pk.bundle main).', 'err');
        return false;
    }
    if (git(['fetch', '--progress', $file, 'refs/heads/' . GU_BRANCH], $o, true, 120) !== 0) return false;
    if (!show_new('HEAD', 'FETCH_HEAD')) { line('O ficheiro não traz nada de novo em relação ao servidor.', 'ok'); return true; }
    if (git(['merge-base', '--is-ancestor', 'HEAD', 'FETCH_HEAD'], $o) !== 0) {
        line('O servidor tem commits que não estão no ficheiro: não dá para avançar sem juntar. Nada foi alterado.', 'err');
        return false;
    }
    if (!$apply) { line("\nSó verificação: nada foi alterado. Para instalar, escolhe o ficheiro outra vez e carrega em Aplicar.", 'ok'); return true; }
    step('Aplicar');
    return git(['merge', '--ff-only', 'FETCH_HEAD'], $o, true, 120) === 0;
}

// Só se há ligação; como a versão anterior compilava o PKMT, aqui compila-se quando ele muda
function update_auto(): bool {
    step('A contactar o repositório');
    if (git(['rev-parse', '--abbrev-ref', 'HEAD'], $branch) !== 0 || trim($branch) !== GU_BRANCH) {
        line('O servidor não está no ramo ' . GU_BRANCH . ' (ou o git não responde). Nada foi alterado.', 'err');
        return false;
    }
    if (git(['ls-remote', '--heads', 'origin', GU_BRANCH], $o, true, 20) !== 0) {
        line('Sem ligação ao repositório: nada foi actualizado. Usa "Testar ligação" ou carrega um pk.bundle.', 'err');
        return false;
    }
    $before = git_val(['rev-parse', 'HEAD']);
    if (!update_pull()) return false;
    if (git_val(['diff', '--name-only', $before, 'HEAD', '--', 'PKMT'])) build_pkmt();
    return true;
}
/** Uma actualização de cada vez (o cadeado solta-se quando o pedido termina). */
function gu_lock(): bool {
    static $f;
    $f = fopen(sys_get_temp_dir() . '/pk-update-' . md5(__DIR__) . '.lock', 'c');
    return $f && flock($f, LOCK_EX | LOCK_NB);
}

// ── Página ───────────────────────────────────────────────────────
$action = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['action'] ?? '') : '';
$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) $error = 'O ficheiro é maior do que o servidor aceita (post_max_size = ' . ini_get('post_max_size') . ').';
    elseif (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) $error = 'A página expirou: volta a tentar.';
    elseif (in_array($action, ['pull', 'check', 'apply'], true)) $error = gu_password_ok($pdo, (string)($_POST['password'] ?? ''));
    elseif ($action !== 'test') $error = 'Acção desconhecida.';
    if (!$error && ($action === 'check' || $action === 'apply')) {
        $err = $_FILES['bundle']['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($err === UPLOAD_ERR_NO_FILE) $error = 'Escolhe o ficheiro pk.bundle.';
        elseif ($err === UPLOAD_ERR_INI_SIZE) $error = 'O ficheiro é maior do que o servidor aceita (upload_max_filesize = ' . ini_get('upload_max_filesize') . ').';
        elseif ($err !== UPLOAD_ERR_OK) $error = "O envio falhou (erro $err).";
    }
}
// Abrir a página actualiza logo (a sessão de administrador já foi confirmada acima)
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['auto'] ?? '1') !== '0') $action = 'auto';
session_write_close();   // não prender o resto do PK enquanto isto corre
?>
<!DOCTYPE html>
<html lang="pt">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Actualizar PK</title>
<style>
body { font:15px system-ui, sans-serif; max-width:960px; margin:24px auto; padding:0 16px; color:#212529; }
fieldset { border:1px solid #dee2e6; border-radius:8px; margin:0 0 12px; padding:12px 16px; }
legend { font-weight:600; }
button { padding:6px 14px; border-radius:6px; border:1px solid #0d6efd; background:#0d6efd; color:#fff; cursor:pointer; }
button.alt { background:#fff; color:#0d6efd; }
button:disabled { opacity:.5; cursor:wait; }
input[type=password] { padding:5px 8px; }
.meta { color:#6c757d; font-size:.88em; }
pre { background:#1e1e1e; color:#d4d4d4; padding:12px; border-radius:8px; white-space:pre-wrap; word-break:break-all; font-size:13px; }
pre .step { color:#8ab4f8; font-weight:700; } pre .cmd { color:#c9a0ff; } pre .ok { color:#6fdc8c; } pre .err { color:#ff8389; } pre .dim { color:#8a8a8a; }
.error { background:#f8d7da; color:#842029; padding:10px 14px; border-radius:8px; }
</style>
</head>
<body>
<h2>Actualizar o PK</h2>
<p class="meta"><a href="index.php">← voltar ao PK</a> · versão no servidor: <code><?= h(git_val(['log', '-1', '--format=%h — %s']) ?: 'desconhecida (git não responde)') ?></code></p>
<?php if ($error): ?><p class="error"><?= h($error) ?></p><?php endif; ?>

<form method="post">
  <fieldset><legend>1. Testar ligação</legend>
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <p class="meta">Não altera nada: mostra o estado do repositório, DNS, ligação directa, proxy e um teste real do git.</p>
    <button name="action" value="test">Testar ligação</button>
  </fieldset>
</form>

<form method="post">
  <fieldset><legend>2. Actualizar pela rede (git pull)</legend>
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <p><label>A tua password do PK: <input type="password" name="password" required autocomplete="current-password"></label>
       <label><input type="checkbox" name="pkmt" value="1"> compilar também o PKMT (npm)</label></p>
    <button name="action" value="pull">Actualizar</button>
  </fieldset>
</form>

<form method="post" enctype="multipart/form-data">
  <fieldset><legend>3. Actualizar com um pk.bundle (sem internet no servidor)</legend>
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <p class="meta">No teu computador, dentro do repositório e com as alterações em commit:</p>
    <pre>git pull
git bundle create ~/pk.bundle <?= h(GU_BRANCH) ?></pre>
    <p><input type="file" name="bundle" accept=".bundle" required> <span class="meta">máximo <?= h(ini_get('upload_max_filesize')) ?></span></p>
    <p><label>A tua password do PK: <input type="password" name="password" required autocomplete="current-password"></label>
       <label><input type="checkbox" name="pkmt" value="1"> compilar também o PKMT (npm)</label></p>
    <button name="action" value="check" class="alt">Verificar (não altera)</button>
    <button name="action" value="apply">Aplicar</button>
  </fieldset>
</form>

<?php if ($action !== '' && !$error): ?>
<h3>Progresso</h3>
<pre id="log"><?php
    set_time_limit(0);
    ignore_user_abort(true);                       // fechar a página não interrompe um merge a meio
    if (function_exists('apache_setenv')) @apache_setenv('no-gzip', '1');
    @ini_set('zlib.output_compression', '0');
    while (ob_get_level()) ob_end_flush();
    echo str_repeat(' ', 4096), "\n";              // força o browser a começar a mostrar

    if (!gu_lock()) {
        line('Já há uma actualização a correr. Espera que termine.', 'err');
    } else {
        line('Início: ' . date('Y-m-d H:i:s') . ' · ' . $_SESSION['username']);
        if ($action === 'test') {
            diagnose();
        } elseif (git_val(['rev-parse', '--abbrev-ref', 'HEAD']) !== GU_BRANCH) {
            line('O servidor não está no ramo ' . GU_BRANCH . ' (ou o git não responde). Nada foi alterado.', 'err');
        } else {
            $file = null;
            if ($action === 'auto') {
                $ok = update_auto();
            } elseif ($action === 'pull') {
                $ok = update_pull();
            } else {
                $file = tempnam(sys_get_temp_dir(), 'pkbundle');
                $ok = move_uploaded_file($_FILES['bundle']['tmp_name'], $file) && update_bundle($file, $action === 'apply');
                @unlink($file);
            }
            if ($ok && $action !== 'check') {
                error_log('PK actualizado por ' . $_SESSION['username'] . ' (' . $action . '): ' . git_val(['rev-parse', 'HEAD']));
                if (!empty($_POST['pkmt'])) build_pkmt();
            }
            step($ok ? 'Terminado' : 'Terminado com erros');
            git(['log', '-1', '--format=versão actual: %h %ad %s', '--date=iso'], $o, true);
        }
    }
    line('Fim: ' . date('H:i:s'));
?></pre>
<script>document.getElementById('log').scrollIntoView();</script>
<?php endif; ?>
<script>
// evita envios repetidos (depois do submit, para o valor do botão seguir no pedido)
document.querySelectorAll('form').forEach(f => f.addEventListener('submit', () => setTimeout(() => document.querySelectorAll('button').forEach(b => b.disabled = true), 0)));
</script>
</body>
</html>

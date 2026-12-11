<?php
// api/s3.php — Infraestrutura → Object Storage (S3): explorar buckets S3-compatíveis (ex: Object Storage on-premises do INESC TEC).
//
// Ligações em s3_connections (endpoint, região, bucket opcional, prefixo raiz opcional, access key, secret cifrada com
// bk_encrypt de api/broker_lib.php). A secret nunca vai para o browser: o PK assina (SigV4, api/s3_lib.php) e faz proxy
// das listagens, downloads (stream) e uploads; "link temporário" devolve um URL pré-assinado.
//
// Autenticação: sessão PHP; POST exige header X-PK-S3: 1 (upload multipart incluído).
// Permissões: ligação partilhada (default) → todos os utilizadores do tab a usam; privada → só o dono.
// Ficheiros: o PK NUNCA apaga nem substitui objectos (sem DELETE; upload recusa chaves existentes).
// "Só leitura" bloqueia também upload/criar pasta. Editar/apagar a ligação (só o registo no PK) = dono ou admin.

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

require_once __DIR__ . '/broker_lib.php';   // bk_err, bk_json, bk_body, bk_encrypt, bk_decrypt
require_once __DIR__ . '/s3_lib.php';
require_once __DIR__ . '/../config.php';
try {
    $pdo = new PDO("mysql:host=$db_host;dbname=$db_name;charset=utf8mb4", $db_user, $db_pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (PDOException $e) {
    bk_err(500, 'Erro de ligação à base de dados');
}

$pdo->exec("CREATE TABLE IF NOT EXISTS s3_connections (
    id INT AUTO_INCREMENT PRIMARY KEY,
    owner_id INT NOT NULL,
    name VARCHAR(120) NOT NULL,
    endpoint VARCHAR(255) NOT NULL,
    region VARCHAR(64) NOT NULL DEFAULT 'us-east-1',
    bucket VARCHAR(63) NULL,
    root_prefix VARCHAR(512) NULL,
    access_key VARCHAR(255) NOT NULL,
    secret_enc VARCHAR(600) NULL,
    path_style TINYINT(1) NOT NULL DEFAULT 1,
    verify_tls TINYINT(1) NOT NULL DEFAULT 1,
    readonly TINYINT(1) NOT NULL DEFAULT 0,
    shared TINYINT(1) NOT NULL DEFAULT 1,
    notes TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// Migrações e cache do espaço ocupado por bucket
function s3_add_col(PDO $pdo, string $table, string $col, string $def): void {
    $st = $pdo->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?");
    $st->execute([$table, $col]);
    if (!$st->fetchColumn()) $pdo->exec("ALTER TABLE $table ADD COLUMN $col $def");
}
s3_add_col($pdo, 's3_connections', 'quota_bytes', 'BIGINT NULL');
$pdo->exec("CREATE TABLE IF NOT EXISTS s3_usage (
    conn_id INT NOT NULL,
    bucket VARCHAR(63) NOT NULL,
    bytes BIGINT NOT NULL DEFAULT 0,
    objects BIGINT NOT NULL DEFAULT 0,
    bucket_quota BIGINT NULL,
    user_quota BIGINT NULL,
    source VARCHAR(10) NOT NULL DEFAULT 'list',
    partial TINYINT(1) NOT NULL DEFAULT 0,
    error VARCHAR(500) NULL,
    computed_at DATETIME NOT NULL,
    cont_token TEXT NULL,
    PRIMARY KEY (conn_id, bucket)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
s3_add_col($pdo, 's3_usage', 'cont_token', 'TEXT NULL');
const S3_USAGE_TTL = 3600;   // segundos até recalcular sozinho

if (session_status() === PHP_SESSION_NONE) session_start();
$uid = (int)($_SESSION['user_id'] ?? 0);
session_write_close();
if (!$uid) bk_err(401, 'Sessão expirada');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'POST' && ($_SERVER['HTTP_X_PK_S3'] ?? '') !== '1') bk_err(403, 'Pedido recusado');
$isAdmin = false;
try {
    $st = $pdo->prepare('SELECT 1 FROM admin_users WHERE user_id=? LIMIT 1');
    $st->execute([$uid]);
    $isAdmin = (bool)$st->fetchColumn();
} catch (PDOException $e) {}

function s3_conn(PDO $pdo, int $id, int $uid, bool $isAdmin, bool $manage = false): array {
    $st = $pdo->prepare("SELECT * FROM s3_connections WHERE id=?");
    $st->execute([$id]);
    $c = $st->fetch();
    $mine = $c && (int)$c['owner_id'] === $uid;
    if (!$c || (!$c['shared'] && !$mine && !$isAdmin)) bk_err(404, 'Ligação não encontrada');
    if ($manage && !$mine && !$isAdmin) bk_err(403, 'Só o dono ou um administrador pode alterar esta ligação');
    $c['secret'] = bk_decrypt($c['secret_enc']) ?? '';
    $c['root_prefix'] = (string)$c['root_prefix'];
    return $c;
}
function s3_public(array $c, int $uid, bool $isAdmin): array {
    $mine = (int)$c['owner_id'] === $uid;
    return ['id' => (int)$c['id'], 'name' => $c['name'], 'endpoint' => $c['endpoint'], 'region' => $c['region'], 'bucket' => (string)$c['bucket'],
            'root_prefix' => (string)$c['root_prefix'], 'access_key' => $c['access_key'], 'has_secret' => !empty($c['secret_enc']),
            'path_style' => (bool)$c['path_style'], 'verify_tls' => (bool)$c['verify_tls'], 'readonly' => (bool)$c['readonly'],
            'shared' => (bool)$c['shared'], 'notes' => (string)$c['notes'], 'quota_bytes' => $c['quota_bytes'] !== null ? (int)$c['quota_bytes'] : null,
            'mine' => $mine, 'can_manage' => $mine || $isAdmin];
}
// Bucket pedido: o fixo da ligação ou o escolhido (se a ligação não fixar)
function s3_bucket_of(array $c, $b): string {
    if (!empty($c['bucket'])) return $c['bucket'];
    return s3_valid_bucket((string)$b);
}
// Garante que a chave fica dentro do prefixo raiz da ligação
function s3_scoped(array $c, string $key): string {
    $root = $c['root_prefix'];
    if ($root !== '' && !str_starts_with($key, $root)) bk_err(403, 'Fora da pasta permitida nesta ligação');
    return $key;
}
function s3_writable(array $c): void { if ($c['readonly']) bk_err(403, 'Ligação só de leitura'); }
function s3_fail(array $r): void { bk_err($r['status'] === 403 ? 403 : ($r['status'] === 404 ? 404 : 502), s3_error_msg($r)); }

$action = $_GET['action'] ?? '';
$in = ($method === 'POST' && str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) ? bk_body() : [];

switch ($action) {
    case 'list': {
        $rows = $pdo->query("SELECT * FROM s3_connections ORDER BY name")->fetchAll();
        $rows = array_values(array_filter($rows, fn($c) => $c['shared'] || (int)$c['owner_id'] === $uid || $isAdmin));
        bk_json(['connections' => array_map(fn($c) => s3_public($c, $uid, $isAdmin), $rows), 'is_admin' => $isAdmin,
                 'max_upload' => min(s3_ini_bytes('upload_max_filesize'), s3_ini_bytes('post_max_size'))]);
    }
    case 'save': {
        if ($method !== 'POST') bk_err(405, 'POST');
        $id = (int)($in['id'] ?? 0);
        $old = $id ? s3_conn($pdo, $id, $uid, $isAdmin, true) : null;
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') bk_err(400, 'Dá um nome à ligação');
        $ep = rtrim(trim((string)($in['endpoint'] ?? '')), '/');
        if (!preg_match('~^https?://[A-Za-z0-9.\-]+(:\d{1,5})?(/[\w\-./]*)?$~', $ep)) bk_err(400, 'Endpoint inválido (ex: https://objectstorage.exemplo.pt)');
        $region = trim((string)($in['region'] ?? '')) ?: 'us-east-1';
        if (!preg_match('/^[\w-]{1,64}$/', $region)) bk_err(400, 'Região inválida');
        $bucket = trim((string)($in['bucket'] ?? ''));
        if ($bucket !== '') s3_valid_bucket($bucket);
        $root = trim((string)($in['root_prefix'] ?? ''), '/');
        if ($root !== '') { s3_valid_key($root); $root .= '/'; }
        if ($root !== '' && $bucket === '') bk_err(400, 'A pasta raiz exige um bucket fixo');
        $ak = trim((string)($in['access_key'] ?? ''));
        if (!preg_match('/^[\x21-\x7e]{3,255}$/', $ak)) bk_err(400, 'Access key inválida');
        $sk = (string)($in['secret_key'] ?? '');
        if ($sk === '' && !$old) bk_err(400, 'Falta a secret key');
        $enc = $sk === '' ? $old['secret_enc'] : bk_encrypt($sk);
        if ($enc === null) bk_err(500, 'Não foi possível cifrar a secret key');
        $quota = s3_parse_size((string)($in['quota'] ?? ''));
        $vals = [mb_substr($name, 0, 120), $ep, $region, $bucket ?: null, $root ?: null, $ak, $enc, !empty($in['path_style']) ? 1 : 0,
                 !empty($in['verify_tls']) ? 1 : 0, !empty($in['readonly']) ? 1 : 0, !empty($in['shared']) ? 1 : 0, mb_substr((string)($in['notes'] ?? ''), 0, 5000), $quota];
        if ($old) {
            $pdo->prepare("UPDATE s3_connections SET name=?, endpoint=?, region=?, bucket=?, root_prefix=?, access_key=?, secret_enc=?, path_style=?, verify_tls=?, readonly=?, shared=?, notes=?, quota_bytes=? WHERE id=?")
                ->execute([...$vals, $id]);
            // endpoint/bucket/pasta mudaram → espaço calculado deixa de valer
            if ($old['endpoint'] !== $ep || (string)$old['bucket'] !== $bucket || $old['root_prefix'] !== $root)
                $pdo->prepare("DELETE FROM s3_usage WHERE conn_id=?")->execute([$id]);
        } else {
            $pdo->prepare("INSERT INTO s3_connections (name, endpoint, region, bucket, root_prefix, access_key, secret_enc, path_style, verify_tls, readonly, shared, notes, quota_bytes, owner_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
                ->execute([...$vals, $uid]);
            $id = (int)$pdo->lastInsertId();
        }
        bk_json(['id' => $id]);
    }
    case 'delete': {
        if ($method !== 'POST') bk_err(405, 'POST');
        $c = s3_conn($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin, true);
        $pdo->prepare("DELETE FROM s3_connections WHERE id=?")->execute([$c['id']]);
        $pdo->prepare("DELETE FROM s3_usage WHERE conn_id=?")->execute([$c['id']]);
        bk_json(['ok' => true]);
    }

    // ── Espaço ocupado / livre ───────────────────────────────────
    // GET ?id[&refresh=1] — usa a cache (s3_usage, 1 h); recalcula o que faltar/expirou, ~8 s por pedido
    case 'usage': {
        $c = s3_conn($pdo, (int)($_GET['id'] ?? 0), $uid, $isAdmin);
        if ($c['bucket']) $buckets = [$c['bucket']];
        else {
            $r = s3_request($c, 'GET', '');
            if ($r['status'] !== 200) s3_fail($r);
            $buckets = array_column(s3_parse_buckets($r['body']), 'name');
        }
        $st = $pdo->prepare("SELECT * FROM s3_usage WHERE conn_id=?");
        $st->execute([$c['id']]);
        $cache = [];
        foreach ($st->fetchAll() as $u) $cache[$u['bucket']] = $u;
        $refresh = !empty($_GET['refresh']);
        // pedidos curtos (~8 s): o browser mostra o progresso e volta a pedir; a listagem continua de onde ficou (cont_token)
        @set_time_limit(60);
        $deadline = microtime(true) + 8;
        $save = $pdo->prepare("REPLACE INTO s3_usage (conn_id, bucket, bytes, objects, bucket_quota, user_quota, source, partial, error, cont_token, computed_at) VALUES (?,?,?,?,?,?,?,?,?,?,NOW())");
        $rows = []; $pending = false; $userQuota = null;
        foreach ($buckets as $b) {
            $u = $cache[$b] ?? null;
            $stale = !$u || $refresh || ($u['partial'] && !$u['error']) || time() - strtotime($u['computed_at']) > S3_USAGE_TTL;
            if ($stale && microtime(true) < $deadline) {
                // cálculo parcial anterior → continua de onde ficou (a não ser que se peça recalcular)
                $resume = $u && $u['partial'] && !$refresh && !empty($u['cont_token']) ? ['bytes' => $u['bytes'], 'objects' => $u['objects'], 'token' => $u['cont_token']] : null;
                $n = s3_bucket_usage($c, $b, $c['root_prefix'], $deadline, $resume);
                // cálculo parcial não substitui um valor completo anterior
                if (!($n['partial'] && $u && !$u['partial'])) {
                    $save->execute([$c['id'], $b, $n['bytes'], $n['objects'], $n['bucket_quota'], $n['user_quota'], $n['source'], $n['partial'] ? 1 : 0, $n['error'] ? mb_substr($n['error'], 0, 500) : null, $n['token']]);
                    $u = ['bucket' => $b, 'bytes' => $n['bytes'], 'objects' => $n['objects'], 'bucket_quota' => $n['bucket_quota'], 'user_quota' => $n['user_quota'],
                          'source' => $n['source'], 'partial' => $n['partial'] ? 1 : 0, 'error' => $n['error'], 'computed_at' => date('Y-m-d H:i:s')];
                }
            } elseif ($stale) $pending = true;
            if (!$u) { $rows[] = ['bucket' => $b, 'pending' => true]; continue; }
            if ($u['partial'] && !$u['error']) $pending = true;   // com erro pára (o botão recalcular recomeça)
            $rows[] = ['bucket' => $b, 'bytes' => (int)$u['bytes'], 'objects' => (int)$u['objects'],
                       'bucket_quota' => $u['bucket_quota'] !== null ? (int)$u['bucket_quota'] : null, 'source' => $u['source'],
                       'partial' => (bool)$u['partial'], 'error' => $u['error'], 'computed_at' => $u['computed_at']];
            $userQuota = $u['user_quota'] !== null ? (int)$u['user_quota'] : ($userQuota ?? null);
        }
        $used = array_sum(array_map(fn($r) => $r['bytes'] ?? 0, $rows));
        // quota: a definida na ligação manda; senão a da conta no Ceph RGW; senão soma das quotas dos buckets (se todos tiverem)
        $bq = array_map(fn($r) => $r['bucket_quota'] ?? null, $rows);
        $quota = $c['quota_bytes'] !== null ? (int)$c['quota_bytes'] : ($userQuota ?? (!in_array(null, $bq, true) && $bq ? array_sum($bq) : null));
        $qsrc = $c['quota_bytes'] !== null ? 'pk' : (isset($userQuota) ? 'rgw-user' : ($quota !== null ? 'rgw-bucket' : null));
        bk_json(['buckets' => $rows, 'used' => $used, 'quota' => $quota, 'quota_source' => $qsrc,
                 'free' => $quota !== null ? max(0, $quota - $used) : null, 'pending' => $pending, 'root' => $c['root_prefix']]);
    }

    // ── Explorar ─────────────────────────────────────────────────
    case 'buckets': {
        $c = s3_conn($pdo, (int)($_GET['id'] ?? 0), $uid, $isAdmin);
        if ($c['bucket']) bk_json(['buckets' => [['name' => $c['bucket'], 'created' => '']], 'fixed' => true]);
        $r = s3_request($c, 'GET', '');
        if ($r['status'] !== 200) s3_fail($r);
        bk_json(['buckets' => s3_parse_buckets($r['body']), 'fixed' => false]);
    }
    case 'ls': {
        $c = s3_conn($pdo, (int)($_GET['id'] ?? 0), $uid, $isAdmin);
        $bucket = s3_bucket_of($c, $_GET['bucket'] ?? '');
        $prefix = (string)($_GET['prefix'] ?? '');
        if ($prefix === '') $prefix = $c['root_prefix'];
        if ($prefix !== '') { s3_valid_key($prefix); s3_scoped($c, $prefix); }
        $q = ['list-type' => '2', 'delimiter' => '/', 'max-keys' => '1000', 'encoding-type' => 'url'];
        if ($prefix !== '') $q['prefix'] = $prefix;
        if (!empty($_GET['token'])) $q['continuation-token'] = (string)$_GET['token'];
        $r = s3_request($c, 'GET', $bucket, '', $q);
        if ($r['status'] !== 200) s3_fail($r);
        $l = s3_parse_list($r['body']);
        // encoding-type=url: chaves vêm codificadas como form-urlencoded (espaço = +), evita caracteres inválidos em XML
        $l['folders'] = array_map('urldecode', $l['folders']);
        foreach ($l['files'] as &$f) $f['key'] = urldecode($f['key']);
        unset($f);
        $l['files'] = array_values(array_filter($l['files'], fn($f) => $f['key'] !== $prefix));   // marcador da própria pasta
        bk_json($l + ['bucket' => $bucket, 'prefix' => $prefix, 'root' => $c['root_prefix']]);
    }
    case 'download': {   // GET ?id&bucket&key[&inline=1] — stream pelo PK
        $c = s3_conn($pdo, (int)($_GET['id'] ?? 0), $uid, $isAdmin);
        $bucket = s3_bucket_of($c, $_GET['bucket'] ?? '');
        $key = s3_scoped($c, s3_valid_key((string)($_GET['key'] ?? '')));
        $name = basename($key);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        // inline só para tipos que o browser mostra sem executar código
        $safe = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp',
                 'pdf' => 'application/pdf', 'txt' => 'text/plain', 'log' => 'text/plain', 'csv' => 'text/plain', 'md' => 'text/plain',
                 'json' => 'text/plain', 'yaml' => 'text/plain', 'yml' => 'text/plain', 'mp4' => 'video/mp4', 'webm' => 'video/webm', 'mp3' => 'audio/mpeg'];
        $inline = !empty($_GET['inline']) && isset($safe[$ext]);
        @set_time_limit(0);
        while (ob_get_level()) ob_end_clean();
        $sent = false;
        $r = s3_request($c, 'GET', $bucket, $key, [], ['timeout' => 0, 'sink' => function ($chunk, $status, $h) use (&$sent, $inline, $safe, $ext, $name) {
            if (!$sent) {
                header('Content-Type: ' . ($inline ? $safe[$ext] . ($safe[$ext] === 'text/plain' ? '; charset=utf-8' : '') : 'application/octet-stream'));
                if (isset($h['content-length'])) header('Content-Length: ' . (int)$h['content-length']);
                header("Content-Disposition: " . ($inline ? 'inline' : 'attachment') . "; filename=\"" . preg_replace('/[^\w.\-]/', '_', $name) . "\"; filename*=UTF-8''" . rawurlencode($name));
                // sandbox bloqueia o visualizador de PDF do browser; nos outros tipos impede qualquer script
                header("Content-Security-Policy: " . ($ext === 'pdf' ? '' : 'sandbox; ') . "default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'; object-src 'self'");
                $sent = true;
            }
            echo $chunk;
            flush();
            return !connection_aborted();
        }]);
        if (!$sent) {
            if ($r['status'] === 200) { header('Content-Type: application/octet-stream'); header('Content-Length: 0'); header('Content-Disposition: attachment; filename="' . preg_replace('/[^\w.\-]/', '_', $name) . '"'); exit; }
            s3_fail($r);
        }
        exit;
    }
    case 'presign': {
        $c = s3_conn($pdo, (int)($_GET['id'] ?? 0), $uid, $isAdmin);
        $bucket = s3_bucket_of($c, $_GET['bucket'] ?? '');
        $key = s3_scoped($c, s3_valid_key((string)($_GET['key'] ?? '')));
        $exp = max(60, min(604800, (int)($_GET['expires'] ?? 3600)));
        bk_json(['url' => s3_presign($c, 'GET', $bucket, $key, $exp, ['response-content-disposition' => "attachment; filename*=UTF-8''" . rawurlencode(basename($key))]),
                 'expires' => date('Y-m-d H:i', time() + $exp)]);
    }
    case 'upload': {   // POST multipart: id, bucket, prefix, relpath (opcional, para pastas), file
        if ($method !== 'POST') bk_err(405, 'POST');
        $c = s3_conn($pdo, (int)($_POST['id'] ?? 0), $uid, $isAdmin);
        s3_writable($c);
        $bucket = s3_bucket_of($c, $_POST['bucket'] ?? '');
        $f = $_FILES['file'] ?? null;
        if (!$f || $f['error'] !== UPLOAD_ERR_OK) {
            $e = $f['error'] ?? -1;
            bk_err(400, in_array($e, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'Ficheiro maior que o limite do PHP (upload_max_filesize/post_max_size)' : 'Upload falhou (código ' . $e . ')');
        }
        $prefix = (string)($_POST['prefix'] ?? '');
        if ($prefix !== '') s3_valid_key($prefix);
        $rel = trim(str_replace('\\', '/', (string)($_POST['relpath'] ?? '')), '/') ?: $f['name'];
        $key = s3_scoped($c, s3_valid_key($prefix . $rel));
        $type = preg_match('~^[\w.+-]+/[\w.+-]+$~', (string)$f['type']) ? $f['type'] : 'application/octet-stream';
        // nunca substituir (substituir = perder o ficheiro anterior): só escreve se a chave não existir
        $h = s3_request($c, 'HEAD', $bucket, $key);
        if ($h['status'] === 200) bk_err(409, 'Já existe "' . $rel . '" — o PK não substitui ficheiros; muda o nome.');
        if ($h['status'] !== 404) s3_fail($h);
        @set_time_limit(0);
        $r = s3_request($c, 'PUT', $bucket, $key, [], ['upload' => $f['tmp_name'], 'headers' => ['content-type' => $type], 'timeout' => 0]);
        if ($r['status'] !== 200) s3_fail($r);
        bk_json(['ok' => true, 'key' => $key]);
    }
    case 'mkdir': {
        if ($method !== 'POST') bk_err(405, 'POST');
        $c = s3_conn($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        s3_writable($c);
        $bucket = s3_bucket_of($c, $in['bucket'] ?? '');
        $name = trim((string)($in['name'] ?? ''), '/');
        if ($name === '' || str_contains($name, '/')) bk_err(400, 'Nome de pasta inválido');
        $key = s3_scoped($c, s3_valid_key((string)($in['prefix'] ?? '') . $name . '/'));
        $h = s3_request($c, 'HEAD', $bucket, $key);
        if ($h['status'] === 200) bk_err(409, 'Essa pasta já existe');
        $r = s3_request($c, 'PUT', $bucket, $key, [], ['body' => '', 'headers' => ['content-type' => 'application/x-directory']]);
        if ($r['status'] !== 200) s3_fail($r);
        bk_json(['ok' => true, 'key' => $key]);
    }
    case 'test': {
        $c = s3_conn($pdo, (int)($_GET['id'] ?? 0), $uid, $isAdmin);
        $r = $c['bucket'] ? s3_request($c, 'GET', $c['bucket'], '', ['list-type' => '2', 'max-keys' => '1'] + ($c['root_prefix'] !== '' ? ['prefix' => $c['root_prefix']] : []))
                          : s3_request($c, 'GET', '');
        if ($r['status'] !== 200) s3_fail($r);
        bk_json(['ok' => true, 'msg' => 'Ligação OK' . ($c['bucket'] ? ' (bucket ' . $c['bucket'] . ')' : ' — ' . count(s3_parse_buckets($r['body'])) . ' bucket(s)')]);
    }
}
bk_err(400, 'Acção desconhecida');

function s3_ini_bytes(string $k): int {
    $v = trim((string)ini_get($k));
    $n = (int)$v;
    switch (strtolower(substr($v, -1))) { case 'g': $n *= 1024; case 'm': $n *= 1024; case 'k': $n *= 1024; }
    return $n ?: PHP_INT_MAX;
}

<?php
// api/presence_lib.php — quem está ligado ao PK e logins falhados (contadores do cabeçalho).
// Usado por index.php, logout.php e api/presence.php. Só guarda o sha256 do id da sessão, nunca o id.

const PK_PRESENCE_ONLINE  = 180;    // s: "ligado" = página aberta (sinal a cada 60 s)
const PK_PRESENCE_SESSION = 86400;  // s: igual ao SESSION_TIMEOUT de index.php

function pk_presence_init(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS user_presence (
        sid_hash CHAR(64) NOT NULL PRIMARY KEY,
        user_id INT NOT NULL,
        last_seen INT NOT NULL
    )");
}

/** Marca a sessão como activa e limpa as que já expiraram. */
function pk_presence_touch(PDO $pdo, string $sid, int $uid, ?int $now = null): void {
    $now = $now ?? time();
    $pdo->prepare("REPLACE INTO user_presence (sid_hash, user_id, last_seen) VALUES (?, ?, ?)")
        ->execute([hash('sha256', $sid), $uid, $now]);
    $pdo->prepare("DELETE FROM user_presence WHERE last_seen < ?")->execute([$now - PK_PRESENCE_SESSION]);
}

function pk_presence_leave(PDO $pdo, string $sid): void {
    $pdo->prepare("DELETE FROM user_presence WHERE sid_hash = ?")->execute([hash('sha256', $sid)]);
}

/** Utilizadores distintos (várias janelas ou browsers contam uma vez). failed = null se não der para saber. */
function pk_presence_counts(PDO $pdo, ?int $now = null): array {
    $now = $now ?? time();
    $n = function (int $since) use ($pdo): int {
        $st = $pdo->prepare("SELECT COUNT(DISTINCT user_id) FROM user_presence WHERE last_seen >= ?");
        $st->execute([$since]);
        return (int)$st->fetchColumn();
    };
    $failed = null;
    try {   // a tabela é criada pelo setup_database.php
        $failed = (int)$pdo->query("SELECT COUNT(*) FROM login_attempts WHERE success = 0 AND attempted_at > DATE_SUB(NOW(), INTERVAL 24 HOUR)")->fetchColumn();
    } catch (Exception $e) { error_log('Logins falhados: ' . $e->getMessage()); }
    return ['online' => $n($now - PK_PRESENCE_ONLINE), 'sessions' => $n($now - PK_PRESENCE_SESSION), 'failed' => $failed];
}

function pk_presence_is_admin(PDO $pdo, int $uid): bool {
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM admin_users WHERE user_id = ?");
        $st->execute([$uid]);
        return (int)$st->fetchColumn() > 0;
    } catch (Exception $e) { return false; }   // sem a tabela ninguém é administrador
}

/** Quem está por trás de "ligados / autenticados": uma linha por utilizador, o sinal mais recente primeiro. */
function pk_presence_users(PDO $pdo, ?int $now = null): array {
    $now = $now ?? time();
    $st = $pdo->prepare("SELECT p.user_id, MAX(t.username) AS username, MAX(t.full_name) AS full_name, MAX(p.last_seen) AS last_seen, COUNT(*) AS sessions
        FROM user_presence p LEFT JOIN user_tokens t ON t.user_id = p.user_id
        WHERE p.last_seen >= ? GROUP BY p.user_id ORDER BY MAX(p.last_seen) DESC, p.user_id");
    $st->execute([$now - PK_PRESENCE_SESSION]);
    return array_map(fn($r) => [
        'name'     => trim((string)$r['full_name']) ?: ((string)$r['username'] ?: 'Utilizador ' . $r['user_id']),
        'username' => (string)$r['username'],
        'online'   => (int)$r['last_seen'] >= $now - PK_PRESENCE_ONLINE,
        'ago'      => max(0, $now - (int)$r['last_seen']),
        'sessions' => (int)$r['sessions'],
    ], $st->fetchAll(PDO::FETCH_ASSOC));
}

/** Logins falhados das últimas 24 h, o mais recente primeiro. Só para administradores: tem IPs e o que foi escrito como nome. */
function pk_presence_failed(PDO $pdo, int $max = 200): array {
    $rows = $pdo->query("SELECT id, username, ip_address, success, UNIX_TIMESTAMP(attempted_at) AS ts FROM login_attempts
        WHERE attempted_at > DATE_SUB(NOW(), INTERVAL 24 HOUR) ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
    $key = fn($u) => mb_strtolower(trim((string)$u));
    $known = array_flip(array_map($key, $pdo->query("SELECT username FROM user_tokens")->fetchAll(PDO::FETCH_COLUMN)));   // comparado aqui: as tabelas podem ter collations diferentes
    $in = $o = [];
    foreach ($rows as $r) {
        $k = $key($r['username']);
        if ((int)$r['success']) { $in[$k] = true; continue; }
        if (count($o) < $max) $o[] = ['username' => (string)$r['username'], 'ip' => (string)$r['ip_address'], 'at' => (int)$r['ts'], 'known' => isset($known[$k]), 'later_ok' => isset($in[$k])];
    }
    return $o;
}

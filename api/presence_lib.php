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

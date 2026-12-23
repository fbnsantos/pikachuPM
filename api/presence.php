<?php
// api/presence.php — sinal de presença da página aberta; devolve os contadores do cabeçalho.
// GET ?list=users → quem está ligado/autenticado; ?list=failed → logins falhados em 24 h (só administradores).
// read_and_close: não bloqueia nem prolonga a sessão (o logout às 24 h conta desde a última página).
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
session_start(['read_and_close' => true]);
if (!isset($_SESSION['username'], $_SESSION['user_id'])
    || time() - (int)($_SESSION['ultima_atividade'] ?? 0) > 86400) {
    http_response_code(401);
    exit('{"error":"Sessão expirada"}');
}
include_once __DIR__ . '/../config.php';
require_once __DIR__ . '/presence_lib.php';
try {
    $pdo = new PDO("mysql:host=$db_host;dbname=$db_name;charset=utf8mb4", $db_user, $db_pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $list = $_GET['list'] ?? '';
    if ($list === 'users') exit(json_encode(['users' => pk_presence_users($pdo)], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    if ($list === 'failed') {
        if (!pk_presence_is_admin($pdo, (int)$_SESSION['user_id'])) {
            http_response_code(403);
            exit('{"error":"Só os administradores vêem as tentativas de login"}');
        }
        exit(json_encode(['failed' => pk_presence_failed($pdo)], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }
    pk_presence_touch($pdo, session_id(), (int)$_SESSION['user_id']);
    echo json_encode(pk_presence_counts($pdo));
} catch (Exception $e) {
    error_log('Presença: ' . $e->getMessage());
    http_response_code(500);
    echo '{"error":"Contadores indisponíveis"}';
}

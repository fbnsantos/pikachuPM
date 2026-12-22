<?php
session_start();
// Deixar de contar como ligado no cabeçalho
if (isset($_SESSION['username'])) {
    try {
        include_once __DIR__ . '/config.php';
        require_once __DIR__ . '/api/presence_lib.php';
        $pdo = new PDO("mysql:host=$db_host;dbname=$db_name;charset=utf8mb4", $db_user, $db_pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        pk_presence_leave($pdo, session_id());
    } catch (Exception $e) {
        error_log('Presença no logout: ' . $e->getMessage());
    }
}
session_destroy();
header('Location: index.php');
exit;
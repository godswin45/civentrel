<?php
require_once __DIR__ . '/../src/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$isAuthenticated = !empty($_SESSION['user_id']) || !empty($_SESSION['employee_id']);

if (!$isAuthenticated) {
    http_response_code(401);
    echo json_encode([
        'status' => 'unauthenticated',
        'message' => 'Session expired or not logged in',
        'redirect' => '../login.php?reason=timeout',
    ]);
    exit;
}

$_SESSION['LAST_ACTIVITY'] = time();

echo json_encode([
    'status' => 'success',
    'last_activity' => $_SESSION['LAST_ACTIVITY'],
    'remaining' => 300,
]);

<?php
require_once __DIR__ . '/auth_check.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['success' => false, 'error' => 'Method not allowed'], 405);
}

$username = trim($_POST['username'] ?? '');
$password = $_POST['password'] ?? '';

if (ADMIN_PASSWORD_HASH === '') {
    json_response(['success' => false, 'error' => 'Login disabled: set a password with "php bin/set_password.php" on the server.'], 503);
}
if (hash_equals(ADMIN_USERNAME, $username) && password_verify($password, ADMIN_PASSWORD_HASH)) {
    session_regenerate_id(true);
    $_SESSION['authenticated'] = true;
    $_SESSION['user']          = $username;
    json_response(['success' => true, 'redirect' => BASE_URL . '/dashboard.php']);
} else {
    json_response(['success' => false, 'error' => 'Invalid username or password'], 401);
}

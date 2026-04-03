<?php
require_once __DIR__ . '/config.php';

session_start([
    'cookie_path' => getCookiePath()
]);

$_SESSION = [];

if (isset($_COOKIE[session_name()])) {
    setcookie(session_name(), '', time() - 3600, getCookiePath());
}

session_destroy();

header('Location: login.php');
exit;

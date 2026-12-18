<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');

// The public WordPress account menu points to /logout.php via a GET link.
// Never end a session on GET: forward to the customer logout page, which
// uses a CSRF-protected POST to perform the actual logout.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    header('Location: /customer-logout.php', true, 303);
    exit;
}

// Preserve the existing administrator logout contract (POST + CSRF).
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method not allowed');
}
if (!verify_csrf()) {
    http_response_code(403);
    exit('Invalid session token');
}

if (auth()) {
    audit($pdo, 'logout', (int) $_SESSION['uid']);
}
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $p = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
}
session_destroy();
header('Location: /login.php', true, 303);
exit;

<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    // WordPress customer menu links here with GET. Render a same-origin POST
    // form carrying the existing session CSRF token; GET never logs out.
    $token = htmlspecialchars(csrf(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    header('Content-Type: text/html; charset=utf-8');
    header('Referrer-Policy: no-referrer');
    echo '<!doctype html><html lang="el"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<meta name="robots" content="noindex,nofollow">'
       . '<title>Αποσύνδεση | WebNexus</title>'
       . '<link rel="stylesheet" href="/assets/css/customer-logout.css?v=1">'
       . '<script src="/assets/js/customer-logout.js?v=1" defer></script>'
       . '</head><body><main><h1>Αποσύνδεση</h1>'
       . '<p>Ολοκληρώνεται η αποσύνδεσή σου από το WebNexus Portal…</p>'
       . '<form id="wn-customer-logout-form" method="post" action="/customer-logout.php">'
       . '<input type="hidden" name="csrf" value="' . $token . '">'
       . '<button type="submit">Αποσύνδεση τώρα</button></form>'
       . '<p><a href="https://webnexus.gr/">Επιστροφή στο WebNexus</a></p>'
       . '</main></body></html>';
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method not allowed');
}
if (!verify_csrf()) {
    http_response_code(403);
    exit('Invalid session token');
}
if (!empty($_SESSION['uid']) && ($_SESSION['role'] ?? '') === 'client') {
    try { audit($pdo, 'customer.logout', (int)$_SESSION['uid']); }
    catch (Throwable $e) { error_log('Customer logout audit failed'); }
}
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires' => time() - 42000,
        'path' => $params['path'] ?: '/',
        'domain' => $params['domain'],
        'secure' => (bool)$params['secure'],
        'httponly' => (bool)$params['httponly'],
        'samesite' => $params['samesite'] ?? 'Lax',
    ]);
}
session_destroy();
header('Location: /customer-login.php?logged_out=1', true, 303);
exit;

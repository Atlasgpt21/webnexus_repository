<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST'); http_response_code(405); exit('Method Not Allowed');
}
// This endpoint records a shopping intent only; it never places an order or contacts IPHOST.
// The strict origin check is the CSRF protection for this dedicated cross-subdomain handoff.
$origin = rtrim((string)($_SERVER['HTTP_ORIGIN'] ?? ''), '/');
if ($origin !== 'https://webnexus.gr' && $origin !== 'https://www.webnexus.gr') {
    http_response_code(403); exit('Forbidden origin');
}
$domain = strtolower(trim((string)($_POST['domain'] ?? '')));
if (strlen($domain) < 4 || strlen($domain) > 253 || !preg_match('/\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+\z/D', $domain) || str_contains($domain, '..')) {
    http_response_code(422); exit('Invalid domain');
}
foreach (explode('.', $domain) as $label) {
    if (strlen($label) > 63) { http_response_code(422); exit('Invalid domain'); }
}
$_SESSION['wn_pending_domain'] = $domain;
$client = !empty($_SESSION['uid']) && ($_SESSION['role'] ?? '') === 'client';
if ($client) {
    header('Location: /domain-store.php?resume=1', true, 303);
} else {
    $next = (string)($_POST['next'] ?? 'login');
    header('Location: ' . ($next === 'register' ? '/customer-register.php' : '/customer-login.php?return=%2Fdomain-store.php'), true, 303);
}
exit;

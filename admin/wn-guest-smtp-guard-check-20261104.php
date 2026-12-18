<?php
declare(strict_types=1);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit('Method not allowed.');
}
if (strtolower((string)($_SERVER['HTTP_HOST'] ?? '')) !== 'portal.webnexus.gr'
    || empty($_SERVER['HTTPS']) || strtolower((string)$_SERVER['HTTPS']) === 'off') {
    http_response_code(404);
    exit('Not found.');
}
require __DIR__ . '/../includes/bootstrap.php';
require_auth();
if (!admin()) {
    http_response_code(403);
    exit('Forbidden.');
}
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header('Content-Type: text/plain; charset=UTF-8');

$file = __DIR__ . '/../includes/website-guest-live-outbox.php';
if (!is_file($file) || !is_readable($file)) {
    http_response_code(500);
    exit("SMTP guard file: MISSING_OR_UNREADABLE\n");
}
$content = file_get_contents($file);
if ($content === false) {
    http_response_code(500);
    exit("SMTP guard file: READ_FAILED\n");
}
$hash = hash('sha256', str_replace("\r\n", "\n", $content));
$expected = '925e9f0ec3b450f878ca74e0b7dffc19feb750cf37aba8de7d7bae8153221aef';
echo 'SMTP guard file: ', hash_equals($expected, $hash) ? 'MATCH' : 'DIFFERENT', "\n";
echo "Comparison normalizes CRLF to LF. No database or SMTP access was made.\n";

<?php
declare(strict_types=1);
if (PHP_SAPI === 'cli') {
    if (!defined('WN_GUEST_SMTP_DIAGNOSTIC_TEST') || WN_GUEST_SMTP_DIAGNOSTIC_TEST !== true
        || !isset($pdo) || !($pdo instanceof PDO) || $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
        throw new RuntimeException('An isolated local test fixture is required.');
    }
} else {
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
    require_once __DIR__ . '/../includes/website-guest-live-smtp-config.php';
    header('Cache-Control: no-store, private');
    header('X-Robots-Tag: noindex, nofollow');
    header('Content-Type: text/plain; charset=UTF-8');
}
echo 'SMTP transport switch: ', getenv('WN_GUEST_REAL_SMTP_TRANSPORT_ENABLED') === 'yes' ? 'ENABLED' : 'DISABLED', "\n";
echo 'Socket support: ', function_exists('stream_socket_client') ? 'PRESENT' : 'MISSING', "\n";
try {
    $config = wn_guest_live_smtp_config($pdo);
    $host = $config['host'] ?? null;
    $port = $config['port'] ?? null;
    $security = $config['security'] ?? null;
    $username = $config['username'] ?? null;
    $password = $config['password'] ?? null;
    $valid = is_string($host) && strlen($host) <= 253
        && preg_match('/\A[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?\z/D', $host) === 1
        && !str_contains($host, '..') && is_int($port) && $port >= 1 && $port <= 65535
        && in_array($security, ['ssl', 'starttls'], true)
        && is_string($username) && $username !== '' && !preg_match('/[\x00-\x1f\x7f]/', $username)
        && is_string($password) && $password !== '' && !preg_match('/[\x00-\x1f\x7f]/', $password);
    unset($config, $host, $port, $security, $username, $password);
    echo 'SMTP setting format: ', $valid ? 'PASS' : 'HOLD', "\n";
} catch (Throwable $e) {
    error_log('Guest SMTP diagnostic configuration check failed: ' . get_class($e));
    echo "SMTP setting format: HOLD\n";
}
echo "No SMTP connection, message, provider request or database modification was made.\n";
echo "These checks cannot establish whether the earlier message was delivered or why the attempt was uncertain.\n";

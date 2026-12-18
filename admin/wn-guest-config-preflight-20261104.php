<?php
declare(strict_types=1);
if (PHP_SAPI === 'cli') {
    if (!defined('WN_GUEST_CONFIG_TEST') || WN_GUEST_CONFIG_TEST !== true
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
    require_once __DIR__ . '/../includes/r22-production-secret.php';
    require_once __DIR__ . '/../includes/r22-pilot17-activation.php';
    require_once __DIR__ . '/../includes/revolut-r2h5-settlement-coordinator.php';
    header('Cache-Control: no-store, private');
    header('X-Robots-Tag: noindex, nofollow');
    header('Content-Type: text/plain; charset=UTF-8');
}
$key = getenv('WN_GUEST_LIVE_MAIL_KEY_HEX');
$mailKeyReady = is_string($key) && preg_match('/\A[a-f0-9]{64}\z/D', $key) === 1;
unset($key);
echo 'Mail encryption key format: ', $mailKeyReady ? 'PRESENT' : 'NOT_READY', "\n";
try {
    $config = wn_guest_live_smtp_config($pdo);
    unset($config);
    echo "SMTP configuration: PRESENT\n";
} catch (Throwable $e) {
    error_log('Guest configuration preflight SMTP check failed: ' . get_class($e));
    echo "SMTP configuration: NOT_READY\n";
}
try {
    $cardPrerequisites = getenv('WN_R22_PRODUCTION_ENABLED') === 'yes'
        && getenv('WN_R22_GENERAL_CHECKOUT_ENABLED') === 'yes'
        && !WnR22Pilot17Activation::requested()
        && WnR2H54SettlementCoordinator::checkoutSettlementEnabled()
        && WnR22ProductionSecret::read() !== null
        && function_exists('curl_init');
    echo 'Existing card prerequisites: ', $cardPrerequisites ? 'PRESENT' : 'NOT_READY', "\n";
} catch (Throwable $e) {
    error_log('Guest configuration preflight card check failed: ' . get_class($e));
    echo "Existing card prerequisites: NOT_READY\n";
}
echo "No email sent, provider contacted or payment attempted. Presence does not prove credentials work or key backup exists.\n";

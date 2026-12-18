<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
require __DIR__ . '/website-delivery-selftest.php';
ob_end_clean();
function e($value): string { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function csrf(): string { return 'synthetic-csrf'; }
function verify_csrf(): bool { return ($_POST['csrf'] ?? '') === csrf(); }
function require_auth(): void {}
function admin(): bool { return true; }
function delivery_fixture_header(string $header, bool $replace = true, int $code = 0): void {}
function delivery_fixture_response(int $code): void { $GLOBALS['delivery_fixture_status'] = $code; }
putenv('WN_GUEST_LIVE_ADMIN_ENABLED=yes');
putenv('WN_WEBSITE_MONTHLY_ENABLED=no');
$_SESSION = ['uid' => 1];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_POST = [];
$_GET = [];
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
set_error_handler(static function (int $severity, string $message): never { throw new ErrorException($message, 0, $severity); });
$render = static function (string $relative) use (&$pdo): string {
    $path = dirname(__DIR__) . DIRECTORY_SEPARATOR . $relative;
    $source = file_get_contents($path);
    $source = str_replace("require __DIR__ . '/../includes/bootstrap.php';", '', $source, $count);
    if ($count !== 1) throw new RuntimeException('Unexpected page bootstrap.');
    $source = str_replace(['__DIR__', 'header(', 'http_response_code('], [var_export(dirname($path), true), 'delivery_fixture_header(', 'delivery_fixture_response('], substr($source, 5));
    ob_start();
    try { eval($source); return (string)ob_get_clean(); }
    catch (Throwable $exception) { ob_end_clean(); throw $exception; }
};
$closedHtml = $render('admin' . DIRECTORY_SEPARATOR . 'website-guest-live.php');
feature_check(str_contains($closedHtml, 'Η παράδοση ολοκληρώθηκε στις') && str_contains($closedHtml, 'οικονομικό υπόλοιπο δεν διαγράφεται'),
    'Completed delivery is visible without erasing the financial balance');
$pdo->exec('DELETE FROM wn_website_deliveries WHERE guest_order_id=' . (int)$unlinked['id']);
$pdo->exec("UPDATE orders SET status='processing' WHERE id=" . $deliveryPortalId);
$openHtml = $render('admin' . DIRECTORY_SEPARATOR . 'website-guest-live.php');
libxml_use_internal_errors(true);
$dom = new DOMDocument();
$dom->loadHTML('<?xml encoding="UTF-8">' . $openHtml);
$xpath = new DOMXPath($dom);
feature_check($xpath->query('//form[input[@name="action" and @value="complete_delivery"]]/input[@name="order_id" and @value="' . (int)$unlinked['id'] . '"]')->length === 1,
    'Unclosed linked order exposes a CSRF-protected delivery form');
feature_check($xpath->query('//form[input[@name="action" and @value="complete_delivery"]]/input[@name="csrf"]')->length > 0
    && str_contains($openHtml, 'name="delivery_checked"'), 'Delivery form requires confirmation and CSRF');
$pdo->exec('DROP TABLE wn_website_deliveries');
$installHtml = $render('admin' . DIRECTORY_SEPARATOR . 'website-guest-live.php');
feature_check(str_contains($installHtml, 'value="install_delivery"') && !str_contains($installHtml, 'value="complete_delivery"'),
    'Missing delivery extension shows backup-attested installation, not an unsafe close action');
ob_start();
require __DIR__ . '/financial-receipts-selftest.php';
ob_end_clean();
$_GET = ['range' => 'custom', 'from' => '2026-11-01', 'to' => '2026-11-30'];
$financeHtml = $render('admin' . DIRECTORY_SEPARATOR . 'financial-overview.php');
feature_check(str_contains($financeHtml, '245,00 €') && str_contains($financeHtml, '40,00 €')
    && str_contains($financeHtml, 'Δεν υπολογίζονται'), 'Finance page renders exact receipts and unallocated cash, without fabricated profit');
feature_check(!str_contains($financeHtml, 'SAFE TEST MODE') && !str_contains($financeHtml, '1.000.000,00'),
    'Finance page excludes legacy fake ledger totals and misleading test branding');
$pdo->exec('DROP TABLE payments');
$unavailable = $render('admin' . DIRECTORY_SEPARATOR . 'financial-overview.php');
feature_check(str_contains($unavailable, 'Δεν εμφανίζονται πλασματικά μηδενικά') && !str_contains($unavailable, 'finance-kpis')
    && $GLOBALS['delivery_fixture_status'] === 503,
    'Unavailable financial storage renders an explicit error, not success-shaped zeros');
$directory = getenv('WN_DELIVERY_UI_FIXTURE_DIR');
if (is_string($directory) && $directory !== '') {
    foreach (['delivery-open.html' => $openHtml, 'delivery-closed.html' => $closedHtml, 'finance.html' => $financeHtml] as $name => $html) {
        if (file_put_contents($directory . DIRECTORY_SEPARATOR . $name, $html) === false) throw new RuntimeException('Cannot write synthetic fixture.');
    }
}
restore_error_handler();
echo "Delivery/finance page checks passed; synthetic data, no production changes.\n";

<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
require __DIR__ . '/offer-customer-cash-deletion-selftest.php';
ob_end_clean();
function e($value): string { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function csrf(): string { return 'synthetic-csrf'; }
function verify_csrf(): bool { return ($_POST['csrf'] ?? '') === csrf(); }
function require_auth(): void {}
function admin(): bool { return true; }
function provider_get(PDO $pdo, string $provider, string $key, string $default = ''): string { return $default; }
function paypal_configured(PDO $pdo): bool { return true; }
function offer_fixture_header(string $header, bool $replace = true, int $code = 0): void {}
set_error_handler(static function (int $severity, string $message): never { throw new ErrorException($message, 0, $severity); });
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
foreach (['customer_type TEXT', 'phone TEXT', "country_code TEXT DEFAULT 'GR'"] as $column) $pdo->exec('ALTER TABLE customer_profiles ADD COLUMN ' . $column);
foreach (['created_at TEXT', 'valid_until TEXT', 'notes TEXT', 'public_token TEXT', 'subtotal_net TEXT', 'vat_total TEXT', 'sent_at TEXT'] as $column) $pdo->exec('ALTER TABLE quotes ADD COLUMN ' . $column);
foreach (['active INTEGER DEFAULT 1', 'price_monthly TEXT'] as $column) $pdo->exec('ALTER TABLE hosting_packages ADD COLUMN ' . $column);
$publicToken = hash('sha256', 'synthetic-public-quote');
$pdo->prepare("UPDATE quotes SET public_token=?,subtotal_net='30.00',vat_total='0.00',created_at='2026-11-10',valid_until='2099-12-31' WHERE id=101")->execute([$publicToken]);
$pdo->exec("INSERT INTO quotes(id,user_id,created_by,status,quote_number,total_gross,deposit_amount,created_at) VALUES(104,2,1,'draft','SYNTHETIC-DELETABLE','0.00','0.00','2026-11-10')");
putenv('WN_GUEST_LIVE_PUBLIC_ENABLED=yes');
putenv('WN_GUEST_LIVE_ADMIN_ENABLED=yes');
putenv('WN_WEBSITE_MONTHLY_ENABLED=no');
$_SESSION = ['uid' => 1];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_POST = [];
$render = static function (string $relative, array $get) use ($pdo): string {
    $_GET = $get;
    $path = dirname(__DIR__) . DIRECTORY_SEPARATOR . $relative;
    $source = file_get_contents($path);
    $source = preg_replace("~require __DIR__\\s*\\.\\s*'[^']*includes/bootstrap\\.php';~", '', $source, 1, $count);
    if ($count !== 1) throw new RuntimeException('Expected exactly one page bootstrap.');
    $source = str_replace(['__DIR__', 'header('], [var_export(dirname($path), true), 'offer_fixture_header('], substr($source, 5));
    ob_start();
    try { eval($source); return (string)ob_get_clean(); }
    catch (Throwable $exception) { ob_end_clean(); throw $exception; }
};
$pages = [];
$pages['guest-admin.html'] = $render('admin' . DIRECTORY_SEPARATOR . 'website-guest-live.php', []);
$pages['guest-cash.html'] = $render('website-guest-live.php', ['s' => wn_guest_live_access_issue($cashToken, time()), 'method' => 'bank']);
$pages['quote-cash.html'] = $render('quote.php', ['t' => $publicToken, 'payment' => 'paypal_return', 'token' => 'forged']);
$pages['quote-admin.html'] = $render('admin' . DIRECTORY_SEPARATOR . 'quote.php', ['id' => 101]);
$pages['quotes.html'] = $render('admin' . DIRECTORY_SEPARATOR . 'quotes.php', []);
$pages['quote-new.html'] = $render('admin' . DIRECTORY_SEPARATOR . 'quote-new.php', []);
$pdo->exec('DELETE FROM wn_website_subdomain_attempts WHERE order_id=' . (int)$unlinked['id']);
putenv('WN_WEBSITE_SUBDOMAIN_ENABLED=yes');
$pages['subdomain-cash.html'] = $render('admin' . DIRECTORY_SEPARATOR . 'website-subdomain.php', ['order_id' => (int)$unlinked['id']]);
feature_check(str_contains($pages['subdomain-cash.html'], 'name="action" value="create"')
    && str_contains($pages['subdomain-cash.html'], 'είσπραξη παραμένει ανεπιβεβαίωτη'), 'Linked unpaid cash order exposes explicit subdomain creation without claiming payment');
$pdo->exec('UPDATE orders SET user_id=4 WHERE id=(SELECT portal_order_id FROM wn_guest_live_client_links WHERE order_id=' . (int)$unlinked['id'] . ')');
$invalidCashHtml = $render('admin' . DIRECTORY_SEPARATOR . 'website-subdomain.php', ['order_id' => (int)$unlinked['id']]);
feature_check(!str_contains($invalidCashHtml, 'name="action" value="create"')
    && str_contains($invalidCashHtml, 'χρειάζεται έλεγχο'), 'Inconsistent cash linkage hides subdomain creation and reports an error');
foreach ($pages as $name => $html) {
    feature_check(substr_count($html, '<!doctype html>') === 1 && substr_count($html, '<body') === 1
        && ($name === 'quote-cash.html' || substr_count($html, '<main') === 1), $name . ' has one document and content region');
}
feature_check(str_contains($pages['guest-admin.html'], 'name="existing_client_id"') && str_contains($pages['guest-admin.html'], 'data-guest-aade')
    && str_contains($pages['guest-admin.html'], 'website-guest-customer.js'), 'Guest admin exposes customer selection and AADE controls');
libxml_use_internal_errors(true);
foreach (['guest-cash.html', 'quote-cash.html'] as $name) {
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $pages[$name]);
    $xpath = new DOMXPath($dom);
    feature_check($xpath->query('//button[@name="action" and (@value="card" or @value="verify")] | //input[@name="action" and (@value="paypal" or @value="bank")]')->length === 0,
        $name . ' has no payment-start controls, including forged method/PayPal return parameters');
    feature_check(!str_contains($pages[$name], 'Location:') && str_contains($pages[$name], 'μετρητ'), $name . ' displays cash terms, not a payment redirect');
}
$adminDom = new DOMDocument();
@$adminDom->loadHTML($pages['quote-admin.html']);
$xpath = new DOMXPath($adminDom);
feature_check($xpath->query('//header[@class="security-top"]')->length === 1
    && $xpath->query('//a[contains(@href,"offer-cash.php")]')->length === 1, 'Cash management link is in the single quote document, outside JavaScript');
feature_check($xpath->query('//input[@name="action" and (@value="mark_accepted" or @value="confirm_deposit" or @value="convert_order")]')->length === 0,
    'Cash quote hides legacy bank confirmation and conversion actions');
$listDom = new DOMDocument();
@$listDom->loadHTML($pages['quotes.html']);
$xpath = new DOMXPath($listDom);
feature_check($xpath->query('//form[input[@name="action" and @value="delete_quote"]]/input[@name="quote_id" and @value="104"]')->length === 1
    && $xpath->query('//form[input[@name="action" and @value="delete_quote"]]/input[@name="quote_id" and @value="101"]')->length === 0,
    'Only unused draft has a deletion form; accepted cash quote remains protected');
$directory = getenv('WN_OFFER_UI_FIXTURE_DIR');
if (is_string($directory) && $directory !== '') {
    if (!is_dir($directory)) throw new RuntimeException('Create the fixture output directory first.');
    foreach ($pages as $name => $html) {
        if (file_put_contents($directory . DIRECTORY_SEPARATOR . $name, $html) === false) throw new RuntimeException('Cannot write synthetic fixture.');
    }
}
restore_error_handler();
echo "Offer page rendering passed; synthetic data, no email, AADE or payment network calls.\n";

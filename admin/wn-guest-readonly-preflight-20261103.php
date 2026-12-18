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
header('Content-Type: text/html; charset=UTF-8');

$baseline = [
    'includes/bank-receipts.php' => '524172c93800750e9e5b86b72ffc15bd8b645353dc53f6476b42b0b12a15eea5',
    'includes/bank-transfer-confirmation.php' => '5d53e7978d6109f884ca9c9dba4a8ae77c2a625cb4f4b443ae728f206372097a',
    'admin/order.php' => '007a36972effe5872db8969fb34d0f93d67123395d7f0a36aa96e0522b96320d',
    'admin/payment.php' => '4cd187155453b42ba66e9795d21dd6a66f5da091055c162e1c48f53e9535b7c6',
    'includes/revolut-r2h5-settlement-coordinator.php' => 'ef499b0ee19b6ecf49a5477cf0b5262d08847534f36e142836e93c94fb499233',
];
$integration = [];
foreach ($baseline as $name => $expected) {
    $path = __DIR__ . '/../' . $name;
    if (!is_file($path)) {
        $integration[$name] = 'MISSING';
        continue;
    }
    $digest = hash_file('sha256', $path);
    if ($digest === false) {
        error_log('Guest production preflight: cannot hash ' . $name);
        $integration[$name] = 'ERROR';
    } else {
        $integration[$name] = hash_equals($expected, $digest) ? 'MATCH' : 'DIFFERENT';
    }
}

$guestFiles = [
    'admin/website-guest-live.php',
    'website-guest-live.php',
    'includes/website-guest-live-revolut.php',
    'includes/website-guest-live-order-guard.php',
    'customer-website-monthly-pay.php',
    'admin/website-monthly-review.php',
];
$fileStatus = [];
foreach ($guestFiles as $name) {
    $fileStatus[$name] = is_file(__DIR__ . '/../' . $name) ? 'PRESENT' : 'ABSENT';
}

$tables = [
    'wn_guest_live_offers', 'wn_guest_live_orders', 'wn_guest_live_mail_outbox',
    'wn_guest_live_card_attempts', 'wn_guest_live_bank_credits', 'wn_guest_live_audit',
    'wn_guest_live_client_links', 'wn_guest_live_mail_test_once',
    'wn_website_monthly_subscriptions', 'wn_website_monthly_periods',
    'wn_website_monthly_reconciliation_audit', 'wn_website_monthly_mail_outbox',
];
$tableStatus = array_fill_keys($tables, 'UNKNOWN');
$tableError = false;
try {
    $placeholders = implode(',', array_fill(0, count($tables), '?'));
    $statement = $pdo->prepare('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . $placeholders . ')');
    $statement->execute($tables);
    $present = $statement->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        $tableStatus[$table] = in_array($table, $present, true) ? 'PRESENT' : 'ABSENT';
    }
} catch (Throwable $exception) {
    error_log('Guest production preflight metadata failed: ' . get_class($exception));
    $tableError = true;
}
?>
<!doctype html>
<html lang="el"><head><meta charset="utf-8"><title>Guest production read-only preflight</title></head><body>
<h1>Guest production read-only preflight</h1>
<p>Μόνο ανάγνωση: σύγκριση με το τοπικό αρχείο αναφοράς και έλεγχος ύπαρξης αρχείων και πινάκων.
Δεν ελέγχονται πλήρως το schema, τα δεδομένα, οι ρυθμίσεις, οι πληρωμές ή η ετοιμότητα παραγωγής.</p>
<h2>Σύγκριση κοινών αρχείων με το αρχείο αναφοράς</h2>
<p>MATCH: ίδια bytes. DIFFERENT: απαιτείται σύγκριση με την τρέχουσα παραγωγική έκδοση πριν από αντικατάσταση.</p>
<ul><?php foreach ($integration as $name => $status): ?><li><?= e($name) ?>: <?= e($status) ?></li><?php endforeach; ?></ul>
<h2>Ύπαρξη νέων αρχείων</h2>
<ul><?php foreach ($fileStatus as $name => $status): ?><li><?= e($name) ?>: <?= e($status) ?></li><?php endforeach; ?></ul>
<h2>Ύπαρξη πινάκων</h2>
<?php if ($tableError): ?><p>Αποτυχία ανάγνωσης μεταδεδομένων βάσης. Ελέγξτε το server error log.</p><?php endif; ?>
<ul><?php foreach ($tableStatus as $name => $status): ?><li><?= e($name) ?>: <?= e($status) ?></li><?php endforeach; ?></ul>
<p>Αφαιρέστε αυτό το προσωρινό αρχείο μετά τον έλεγχο.</p>
</body></html>

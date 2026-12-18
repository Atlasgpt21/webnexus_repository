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

$files = [
    'admin/website-guest-live.php' => '440dbd1b4248379cda2fccc42cbf4e04fa55b3176b618d4f815c6a25e275aee4',
    'website-guest-live.php' => '69e828351cb34d8a33faa64429229f9e979236c8e07fdab3625e0fc5a57635fb',
    'assets/js/guest-live-link.js' => '71600b0184efaa9507d818be43e397df67a79be63d1159c023e1177a1b68b7b7',
    'assets/img/guest-offer-signature-logo.jpg' => 'aefa531ecb0083913ec7d13c627237fea615f7afa2d17b3d3a180cb4571be2a3',
    'includes/website-guest-live-bank.php' => 'ab8a1c7c3c8102a8e7d771df868e46e35fb815c2343eea619ff83312bf931dd3',
    'includes/website-guest-live-card.php' => 'aca246e87515b578e805143cc4f1319f8ae7e5a91a1148d72f89d3ff56ed7570',
    'includes/website-guest-live-link.php' => '5b2eb4de4293bc6eb95b6a03e96dcfa07d745516ce0a5978a663938f78eb935e',
    'includes/website-guest-live-mail-test.php' => 'fd0a8897df2b29e14a6e3f58457716d0eb0449dc8b60e7b32b15df3419f84b76',
    'includes/website-guest-live-mail.php' => 'dad0d41d0e5f4085143c6f6f540f50f221b0c358d6d9584708bb337eba7944a3',
    'includes/website-guest-live-order.php' => '7688006ad2ac34276638d04c4ecb93c1be95fdeaabdb5e4b992a4a4f42ca8575',
    'includes/website-guest-live-order-guard.php' => 'bcfb5766ef9cb92e9149351c6dc614e9afa9150d2bf0022782e0adcf15e1cfa3',
    'includes/website-guest-live-outbox.php' => 'cca35a76991626cb97380f2ffbfd7707e6c4d5cb5036278a500870b7f97e3bd4',
    'includes/website-guest-live-revolut.php' => 'ad8f8983132d9fa26011110d2b3a9db4f8e6ff6afe6ff5ee4291ac47b18ad00d',
    'includes/website-guest-live-smtp-config.php' => '11d7b24b04011ca6b49bf39adf488a131b103bbd40fd68fbb91840d0ada79967',
    'includes/website-guest-offer-preview-pdf.php' => '5998e27e663c3d24350c8991f6ee2d5c12ad420df84c8fa5141ff197e4f28328',
    'includes/website-guest-offer-preview.php' => '7c452e80b1e0e421df6ae8269a207f3571108dfe95c397a09057b929fe0dd63b',
    'includes/website-guest-offer-smtp-transport.php' => '051eace4122269a28c81463c0e2ec2d328ebd2a87af3a7eb28766c285ca19f6f',
    'includes/website-guest-offer-terms.php' => 'f26e46bd555f4b60387f329a94dac21e0263c1319fc27f093cb4718dc2c05f32',
    'includes/website-guest-offer-validation.php' => '31d8e698c6082699639c16479b83e311815702abc8991802f7830bcdbadf7345',
    'includes/website-saas-draft.php' => '7a45381de46f3e6867677b73a8f7f8476252cab2f33817b13cfaee4da6ca34c1',
    'includes/website-saas-template.php' => '903c90ac010b2b8c586b49f63b269b8b6d71ef81871159080b3edb1419ddd791',
];
$fileStatus = [];
foreach ($files as $name => $expected) {
    $path = __DIR__ . '/../' . $name;
    if (!is_file($path)) {
        $fileStatus[$name] = file_exists($path) ? 'CONFLICT' : 'ABSENT';
        continue;
    }
    $hash = hash_file('sha256', $path);
    if ($hash === false) {
        error_log('Guest release preflight cannot hash ' . $name);
        $fileStatus[$name] = 'ERROR';
    } else {
        $fileStatus[$name] = hash_equals($expected, $hash) ? 'MATCH' : 'DIFFERENT';
    }
}
$directories = [];
foreach (['includes/guest-offer-mail-deps', 'includes/guest-offer-pdf-deps'] as $name) {
    $directories[$name] = file_exists(__DIR__ . '/../' . $name) ? 'PRESENT_REVIEW' : 'ABSENT';
}
$runtime = [];
foreach (['pdo_mysql', 'mbstring', 'openssl', 'curl', 'dom'] as $extension) {
    $runtime[$extension] = extension_loaded($extension) ? 'PRESENT' : 'MISSING';
}
$runtime['PHP >= 8.0'] = PHP_VERSION_ID >= 80000 ? 'PASS' : 'HOLD';
$runtime['assets/css/customer-billing.css'] = is_readable(__DIR__ . '/../assets/css/customer-billing.css') ? 'PRESENT' : 'MISSING';

$columns = [
    'users' => ['id', 'email', 'name', 'role', 'status'],
    'orders' => ['id', 'user_id', 'created_by', 'status', 'payment_status', 'provisioning_status', 'order_source', 'total', 'currency'],
    'order_items' => ['id', 'order_id', 'item_type', 'description', 'quantity', 'unit_gross', 'unit_net', 'vat_pct', 'vat_amount', 'provider_cost', 'billing_type', 'pricing_mode'],
    'payments' => ['id', 'order_id', 'user_id', 'gateway', 'gateway_reference', 'amount', 'fee_amount', 'currency', 'status', 'mode', 'paid_at'],
    'audit_log' => ['id', 'user_id', 'event', 'ip', 'meta', 'created_at'],
    'notifications' => ['id'],
    'provider_settings' => ['provider', 'setting_key', 'setting_value', 'is_secret'],
    'wn_bank_transfer_credits' => ['id', 'order_id', 'bank_reference', 'amount_minor', 'credited_on', 'payment_id', 'customer_id'],
    'wn_bank_receipts' => ['id', 'customer_id', 'bank_reference', 'amount_minor', 'credited_on', 'evidence', 'confirmed_by'],
    'wn_bank_receipt_allocations' => ['receipt_id', 'order_id', 'credit_reference'],
    'wn_revolut_checkout_attempts' => ['id', 'order_id', 'user_id', 'provider_order_id', 'amount_minor', 'currency', 'status'],
    'wn_revolut_production_transactions' => ['id', 'provider', 'environment', 'provider_order_id', 'webnexus_order_id', 'amount_minor', 'currency', 'merchant_reference', 'state'],
];
$unique = [
    'payments' => [['gateway', 'gateway_reference']],
    'wn_bank_transfer_credits' => [['bank_reference']],
    'wn_bank_receipts' => [['bank_reference']],
    'wn_bank_receipt_allocations' => [['receipt_id', 'order_id'], ['credit_reference']],
    'wn_revolut_production_transactions' => [['provider', 'environment', 'provider_order_id']],
];
$dbChecks = [];
try {
    $names = array_keys($columns);
    $marks = implode(',', array_fill(0, count($names), '?'));
    $q = $pdo->prepare('SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . $marks . ')');
    $q->execute($names);
    $engines = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) $engines[$row['TABLE_NAME']] = $row['ENGINE'];
    $q = $pdo->prepare('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . $marks . ')');
    $q->execute($names);
    $actualColumns = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) $actualColumns[$row['TABLE_NAME']][] = $row['COLUMN_NAME'];
    $q = $pdo->prepare('SELECT TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, NON_UNIQUE, SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . $marks . ')');
    $q->execute($names);
    $indexes = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $table = $row['TABLE_NAME'];
        $index = $row['INDEX_NAME'];
        if ((int)$row['NON_UNIQUE'] !== 0 || $row['SUB_PART'] !== null || !is_string($row['COLUMN_NAME'])) {
            $indexes[$table][$index]['invalid'] = true;
        } else {
            $indexes[$table][$index]['columns'][(int)$row['SEQ_IN_INDEX']] = $row['COLUMN_NAME'];
        }
    }
    foreach ($columns as $table => $required) {
        $dbChecks[$table . ' / InnoDB'] = strcasecmp((string)($engines[$table] ?? ''), 'InnoDB') === 0 ? 'PASS' : 'HOLD';
        $dbChecks[$table . ' / checked columns'] = array_diff($required, $actualColumns[$table] ?? []) === [] ? 'PASS' : 'HOLD';
        foreach ($unique[$table] ?? [] as $key) {
            $found = false;
            foreach ($indexes[$table] ?? [] as $index) {
                if (!empty($index['invalid'])) continue;
                $parts = $index['columns'] ?? [];
                ksort($parts);
                if (array_values($parts) === $key) $found = true;
            }
            $dbChecks[$table . ' / UNIQUE (' . implode(', ', $key) . ')'] = $found ? 'PASS' : 'HOLD';
        }
    }
} catch (Throwable $exception) {
    error_log('Guest release preflight metadata failed: ' . get_class($exception));
    $dbChecks = ['Database metadata' => 'ERROR'];
}
?>
<!doctype html>
<html lang="el"><head><meta charset="utf-8"><title>Guest release preflight</title></head><body>
<h1>Guest release preflight</h1>
<p>Μόνο ανάγνωση. Δεν ελέγχονται όλα τα πεδία και constraints, τα δεδομένα, η πραγματική αποστολή, οι πληρωμές ή η επαναφορά backup. Τα PASS δεν αποτελούν έγκριση παραγωγής.</p>
<h2>Αρχεία υποψήφιας έκδοσης</h2>
<p>ABSENT: δεν υπάρχει. MATCH: ίδια bytes. DIFFERENT ή CONFLICT: μη γίνει αντικατάσταση χωρίς ξεχωριστό έλεγχο.</p>
<ul><?php foreach ($fileStatus as $name => $status): ?><li><?= e($name) ?>: <?= e($status) ?></li><?php endforeach; ?></ul>
<h2>Κατάλογοι εξαρτήσεων</h2>
<p>PRESENT_REVIEW: μην αντικαταστήσετε ή συγχωνεύσετε τον υπάρχοντα κατάλογο χωρίς έλεγχο.</p>
<ul><?php foreach ($directories as $name => $status): ?><li><?= e($name) ?>: <?= e($status) ?></li><?php endforeach; ?></ul>
<h2>Περιβάλλον</h2>
<ul><?php foreach ($runtime as $name => $status): ?><li><?= e($name) ?>: <?= e($status) ?></li><?php endforeach; ?></ul>
<h2>Έλεγχοι υποσυνόλου schema</h2>
<ul><?php foreach ($dbChecks as $name => $status): ?><li><?= e($name) ?>: <?= e($status) ?></li><?php endforeach; ?></ul>
<p>Αφαιρέστε αυτό το προσωρινό αρχείο μετά τον έλεγχο.</p>
</body></html>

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
$flags = [
    'WN_GUEST_LIVE_OFFERS_ENABLED', 'WN_GUEST_LIVE_ADMIN_ENABLED', 'WN_GUEST_LIVE_PUBLIC_ENABLED',
    'WN_GUEST_LIVE_CARD_ENABLED', 'WN_GUEST_LIVE_BANK_ENABLED', 'WN_GUEST_LIVE_LINK_ENABLED',
    'WN_GUEST_LIVE_MAIL_SEND', 'WN_GUEST_LIVE_TEST', 'WN_GUEST_LIVE_SANDBOX_ENABLED',
    'WN_GUEST_LIVE_TEST_MAIL_ENABLED', 'WN_WEBSITE_MONTHLY_ENABLED', 'WN_WEBSITE_MONTHLY_PAYMENT_PAGE_ENABLED',
];
$active = array_filter($flags, static fn(string $flag): bool => getenv($flag) === 'yes');
?>
<!doctype html>
<html lang="el"><head><meta charset="utf-8"><title>Guest flags preflight</title></head><body>
<h1>Guest flags preflight</h1>
<p>Μόνο ανάγνωση. Δεν εμφανίζονται κλειδιά, κωδικοί ή άλλες ρυθμίσεις.</p>
<p>Νέα guest και μηνιαία flags: <strong><?= $active ? 'REVIEW' : 'ALL_DISABLED' ?></strong></p>
<ul><?php foreach ($flags as $flag): ?><li><?= e($flag) ?>: <?= getenv($flag) === 'yes' ? 'ENABLED' : 'DISABLED' ?></li><?php endforeach; ?></ul>
<p>Μην αλλάξετε κοινές ρυθμίσεις πληρωμών. Αφαιρέστε αυτό το προσωρινό αρχείο μετά τον έλεγχο.</p>
</body></html>

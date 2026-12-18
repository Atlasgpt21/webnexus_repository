<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    throw new RuntimeException('CLI and PDO SQLite are required.');
}
function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function csrf(): string { return 'fixture-csrf'; }
function verify_csrf(): bool { return ($_POST['csrf'] ?? '') === csrf(); }
function require_auth(): void {}
function admin(): bool { return true; }
function fixture_guest_page_header(string $value, bool $replace = true, int $responseCode = 0): void {
    $GLOBALS['guest_page_headers'][] = $value;
}
function provider_get(PDO $pdo, string $provider, string $key, string $default = ''): string {
    return $GLOBALS['fixtureBank'][$key] ?? $default;
}
ob_start();
require __DIR__ . '/website-guest-live-outbox-selftest.php';
ob_end_clean();
require_once __DIR__ . '/../includes/website-guest-live-order-guard.php';
live_outbox_expect(wn_guest_live_portal_order_is_managed($pdo, (int)$cardLink['portal_order_id']), 'Linked guest portal orders must use the guest workflow.');
live_outbox_expect(!wn_guest_live_portal_order_is_managed($pdo, 999999), 'Unrelated orders must not be routed to the guest workflow.');
live_outbox_expect(wn_guest_live_portal_payment_order($pdo, (int)$cardLink['portal_payment_id']) === (int)$cardLink['portal_order_id'], 'Linked guest payments must not use legacy test reconciliation.');
live_outbox_expect(wn_guest_live_portal_payment_order($pdo, 999999) === null, 'Unrelated payments must not be routed to the guest workflow.');
putenv('WN_GUEST_LIVE_PUBLIC_ENABLED=yes');
putenv('WN_GUEST_LIVE_ADMIN_ENABLED=yes');
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = [];
$_POST = [];
$_SESSION = [];
$pdo->exec("ALTER TABLE users ADD COLUMN name TEXT DEFAULT 'Synthetic client'");
$pdo->exec("CREATE TABLE customer_profiles (user_id INTEGER PRIMARY KEY,company_name TEXT,tax_id TEXT,tax_office TEXT,billing_address TEXT,billing_number TEXT,billing_city TEXT,billing_postcode TEXT)");
function live_page_source(string $path, string $bootstrap): string
{
    $source = file_get_contents($path);
    if (!is_string($source) || !str_contains($source, $bootstrap)) throw new RuntimeException('Expected bootstrap not found.');
    $source = str_replace($bootstrap, '', $source);
    return str_replace('__DIR__', var_export(dirname($path), true), substr($source, 5));
}
$public = live_page_source(dirname(__DIR__) . '/website-guest-live.php', "require __DIR__ . '/includes/bootstrap.php';");
$public = str_replace('header(', 'fixture_guest_page_header(', $public);
$admin = live_page_source(dirname(__DIR__) . '/admin/website-guest-live.php', "require __DIR__ . '/../includes/bootstrap.php';");
set_error_handler(static function (int $severity, string $message): never {
    throw new ErrorException($message, 0, $severity);
});
$render = static function (string $source) use ($pdo): string {
    ob_start();
    try {
        eval($source);
        return (string)ob_get_clean();
    } catch (Throwable $exception) {
        ob_end_clean();
        throw $exception;
    }
};
$html = $render($public);
$stagingCsp = array_values(array_filter($GLOBALS['guest_page_headers'] ?? [], static fn(string $header): bool => str_starts_with($header, 'Content-Security-Policy:')));
live_outbox_expect(count($stagingCsp) === 1 && str_contains($stagingCsp[0], "form-action 'self' https://sandbox-checkout.revolut.com")
    && !str_contains($stagingCsp[0], 'https://checkout.revolut.com') && str_contains($stagingCsp[0], "script-src 'self'"),
    'Staging form redirects must permit only the Sandbox checkout without weakening scripts.');
live_outbox_expect(str_contains($html, 'guest-live-link.js') && str_contains($html, 'name="token"') && str_contains($html, 'fixture-csrf'), 'Public access must use a CSRF-protected fragment exchange.');
$pageInput = $input;
$pageInput['customer_name'] = 'Synthetic <script>';
$pageToken = hash('sha256', 'live-page-token');
wn_guest_live_offer_create($pdo, 1, $pageInput, hash('sha256', 'live-page-request'), $pageToken);
$handle = wn_guest_live_access_issue($pageToken, time());
$_GET = ['s' => $handle];
$html = $render($public);
live_outbox_expect(str_contains($html, 'Synthetic &lt;script&gt;') && !str_contains($html, 'Synthetic <script>'), 'Public offer must escape customer content.');
live_outbox_expect(str_contains($html, '50,01 €') && str_contains($html, 'Αποδοχή προσφοράς') && !str_contains($html, $pageToken)
    && !str_contains($html, 'Ο πρώτος μήνας πληρώνεται ολόκληρος'), 'Public offer must display the exact amount without the removed wording or disclosing the token.');
$monthlyPageToken = hash('sha256', 'live-page-monthly-token');
wn_guest_live_offer_create($pdo, 1, $monthly, hash('sha256', 'live-page-monthly-request'), $monthlyPageToken);
$_GET = ['s' => wn_guest_live_access_issue($monthlyPageToken, time())];
$monthlyHtml = $render($public);
live_outbox_expect(!str_contains($monthlyHtml, 'Ο πρώτος μήνας πληρώνεται ολόκληρος')
    && !str_contains($monthlyHtml, 'Ο πρώτος μήνας είναι δωρεάν')
    && str_contains($monthlyHtml, 'Αρχικό πληρωτέο ποσό: 15,75 €'), 'Monthly-only offers must retain the full initial amount without the removed wording.');
$_GET = ['s' => $handle];
$pageOrder = wn_guest_live_accept($pdo, $pageToken);
$html = $render($public);
live_outbox_expect(str_contains($html, 'Επίλεξε τρόπο πληρωμής') && str_contains($html, 'Πληρωμή με κάρτα')
    && str_contains($html, 'Αν έχεις ήδη καταθέσει, μην πληρώσεις και με κάρτα')
    && str_contains($html, 'name="action" value="card"')
    && !str_contains($html, 'Έλεγχος πληρωμής κάρτας') && !str_contains($html, 'Αποδοχή προσφοράς'), 'Accepted order must offer payment choices without a premature verification action.');
live_outbox_expect(str_contains($html, 'μην πραγματοποιήσεις τραπεζική κατάθεση'), 'Staging must not request real deposits.');
putenv('WN_GUEST_LIVE_CARD_ENABLED=no');
$html = $render($public);
live_outbox_expect(str_contains($html, 'Οι τρόποι πληρωμής δεν είναι διαθέσιμοι') && !str_contains($html, 'method=bank')
    && !str_contains($html, 'Πληρωμή με κάρτα'), 'Disabled payment methods must not be offered.');
putenv('WN_GUEST_LIVE_CARD_ENABLED=yes');
$_SERVER['HTTP_HOST'] = 'portal.webnexus.gr';
putenv('WN_GUEST_LIVE_OFFERS_ENABLED=yes');
putenv('WN_GUEST_LIVE_BANK_ENABLED=yes');
$GLOBALS['guest_page_headers'] = [];
$fixtureBank = ['iban' => 'TEST IBAN', 'beneficiary' => 'Synthetic <beneficiary>', 'bank_name' => 'Test bank'];
$html = $render($public);
$liveCsp = array_values(array_filter($GLOBALS['guest_page_headers'], static fn(string $header): bool => str_starts_with($header, 'Content-Security-Policy:')));
live_outbox_expect(count($liveCsp) === 1 && str_contains($liveCsp[0], "form-action 'self' https://checkout.revolut.com https://merchant.revolut.com")
    && !str_contains($liveCsp[0], 'sandbox-checkout.revolut.com') && str_contains($liveCsp[0], "script-src 'self'"),
    'Production form redirects must permit only live checkout hosts without weakening scripts.');
live_outbox_expect(str_contains($html, 'Τραπεζική κατάθεση') && !str_contains($html, 'TEST IBAN'), 'Bank details must be shown only after choosing bank transfer.');
$_GET['method'] = 'bank';
$html = $render($public);
live_outbox_expect(str_contains($html, 'TEST IBAN') && str_contains($html, 'Synthetic &lt;beneficiary&gt;')
    && str_contains($html, 'WN-GUEST-' . $pageOrder['id']) && str_contains($html, '50,01 €')
    && str_contains($html, 'Αιτιολογία κατάθεσης (κωδικός παραγγελίας)'), 'Bank instructions must use escaped configured details and the exact order reference and amount.');
$fixtureBank = [];
$html = $render($public);
live_outbox_expect(str_contains($html, 'Τα στοιχεία κατάθεσης δεν είναι διαθέσιμα') && !str_contains($html, 'IBAN:'), 'Incomplete bank settings must not be presented as payment instructions.');
$_SERVER['HTTP_HOST'] = 'staging-portal.webnexus.gr';
$returnToken = hash('sha256', 'live-page-return-token');
wn_guest_live_offer_create($pdo, 1, $pageInput, hash('sha256', 'live-page-return-request'), $returnToken);
wn_guest_live_accept($pdo, $returnToken);
$returnProvider = new LiveCardFake();
$returnProvider->id = 'abcdef01-1234-1234-1234-123456789abc';
wn_guest_live_card_start($pdo, $returnToken, $returnProvider);
$_SESSION['wn_guest_live_card_return'] = wn_guest_live_access_issue($returnToken, time());
$_GET = ['revolut_return' => '1'];
$providerConstruction = '$provider = wn_guest_live_test_mode() ? new WnGuestLiveSandbox() : new WnGuestLiveRevolut();';
if (substr_count($public, $providerConstruction) !== 2) throw new RuntimeException('Expected card provider construction not found.');
$publicWithProvider = str_replace($providerConstruction, '$provider = $GLOBALS["fixtureReturnProvider"];', $public);
$GLOBALS['fixtureReturnProvider'] = $returnProvider;
$returnProvider->state = 'pending';
$html = $render($publicWithProvider);
live_outbox_expect(str_contains($html, 'Έλεγχος πληρωμής κάρτας') && str_contains($html, 'Συνέχεια πληρωμής με κάρτα')
    && str_contains($html, 'Η πληρωμή δεν επιβεβαιώθηκε ακόμη')
    && !str_contains($html, $returnToken) && !str_contains($html, 'method=bank'), 'An unverified card return must warn and restore the existing attempt without exposing its token or offering bank transfer.');
$_GET = ['s' => $_SESSION['wn_guest_live_card_return'], 'method' => 'bank'];
$_SERVER['HTTP_HOST'] = 'portal.webnexus.gr';
$fixtureBank = ['iban' => 'TEST IBAN', 'beneficiary' => 'Synthetic beneficiary'];
$html = $render($public);
live_outbox_expect(!str_contains($html, 'IBAN:') && str_contains($html, 'Μην πραγματοποιήσεις τραπεζική κατάθεση'), 'A bank URL must not bypass an existing card attempt.');
$_SERVER['HTTP_HOST'] = 'staging-portal.webnexus.gr';
$returnProvider->state = 'completed';
$_GET = ['revolut_return' => '1'];
$expectedAmount = $returnProvider->amount;
$returnProvider->amount--;
$html = $render($publicWithProvider);
live_outbox_expect(str_contains($html, 'Η πληρωμή δεν επιβεβαιώθηκε ακόμη')
    && !str_contains($html, 'Η αρχική πληρωμή έχει επιβεβαιωθεί'), 'A completed provider response with a mismatched amount must not confirm payment.');
$returnProvider->amount = $expectedAmount;
$html = $render($publicWithProvider);
live_outbox_expect(str_contains($html, 'Η αρχική πληρωμή έχει επιβεβαιωθεί')
    && $returnProvider->calls === 1, 'A completed card return must automatically confirm without creating a second provider order.');
$html = $render($publicWithProvider);
live_outbox_expect(str_contains($html, 'Η αρχική πληρωμή έχει επιβεβαιωθεί')
    && $returnProvider->calls === 1, 'Refreshing a verified card return must remain idempotent.');
$_GET = ['s' => wn_guest_live_access_issue($bankToken, time())];
$html = $render($public);
live_outbox_expect(str_contains($html, 'Η αρχική πληρωμή έχει επιβεβαιωθεί'), 'Confirmed bank payment must be displayed accurately.');
$_GET = ['s' => wn_guest_live_access_issue($zeroToken, time())];
$html = $render($public);
live_outbox_expect(str_contains($html, 'Δεν απαιτείται αρχική πληρωμή') && !str_contains($html, 'Πληρωμή με κάρτα'), 'A zero-cost order must not show a payment action.');
$_GET = [];
$unlinkedToken = hash('sha256', 'live-page-unlinked-token');
wn_guest_live_offer_create($pdo, 1, $zero, hash('sha256', 'live-page-unlinked-request'), $unlinkedToken);
wn_guest_live_accept($pdo, $unlinkedToken);
$html = $render($admin);
live_outbox_expect(str_contains($html, 'Νέα προσφορά') && str_contains($html, 'Χειροκίνητη επιβεβαίωση κατάθεσης')
    && str_contains($html, 'Σύνδεση παραγγελίας') && str_contains($html, 'fixture-csrf'), 'Admin must expose guarded creation, manual bank confirmation and client linking.');
live_outbox_expect(!str_contains($html, '/admin/website-subdomain.php?order_id='), 'Subdomain management must be hidden when disabled.');
putenv('WN_WEBSITE_SUBDOMAIN_ENABLED=yes');
$withSubdomain = $render($admin);
live_outbox_expect(str_contains($withSubdomain, '/admin/website-subdomain.php?order_id=' . (int)$order['id'])
    && !str_contains($withSubdomain, '/admin/website-subdomain.php?order_id=' . (int)$directOrder['id']),
    'Only linked orders must expose subdomain management.');
putenv('WN_WEBSITE_SUBDOMAIN_ENABLED=no');
$dom = new DOMDocument();
$previousLibxmlErrors = libxml_use_internal_errors(true);
$parsed = $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
libxml_clear_errors();
libxml_use_internal_errors($previousLibxmlErrors);
live_outbox_expect($parsed, 'Admin page HTML must be parseable.');
$xpath = new DOMXPath($dom);
$forms = $xpath->query('//form[input[@name="action" and @value="create"]]');
live_outbox_expect($forms !== false && $forms->length === 1, 'Exactly one offer creation form must be present.');
$form = $forms->item(0);
foreach (['csrf', 'request_key', 'offer_token', 'customer_name', 'customer_email', 'requested_subdomain',
    'construction_enabled', 'construction_amount', 'monthly_enabled', 'monthly_amount', 'document_type', 'vat_enabled', 'valid_until'] as $name) {
    $controls = $xpath->query('.//*[@name="' . $name . '"]', $form);
    live_outbox_expect($controls !== false && $controls->length === 1, 'Offer creation control missing or duplicated: ' . $name);
}
live_outbox_expect(str_contains($html, '/assets/css/website-guest-admin.css')
    && str_contains($html, 'Η δημιουργία δεν αποστέλλει αυτόματα email.')
    && str_contains($html, 'Η διαθεσιμότητα δεν ελέγχεται ούτε δεσμεύεται αυτόματα.'),
    'Admin form must load its dedicated styling and retain the operational notices.');
live_outbox_expect(str_contains($html, 'BANK-UNIQUE-001') && str_contains($html, 'Synthetic bank statement evidence, verified.'), 'The guest payment view must expose recorded bank evidence to the administrator.');
$_GET = ['portal_order_id' => (string)$cardLink['portal_order_id']];
$html = $render($admin);
live_outbox_expect(str_contains($html, 'Αρχική παραγγελία portal #' . $cardLink['portal_order_id'])
    && !str_contains($html, 'Αρχική παραγγελία portal #' . $bankLink['portal_order_id']), 'Portal order links must open the matching guest offer only.');
$_GET = [];
$reviewToken = hash('sha256', 'live-page-review-token');
wn_guest_live_offer_create($pdo, 1, $input, hash('sha256', 'live-page-review-request'), $reviewToken);
wn_guest_live_accept($pdo, $reviewToken);
$reviewProvider = new LiveCardFake();
$reviewProvider->uncertain = true;
live_outbox_reject(static fn() => wn_guest_live_card_start($pdo, $reviewToken, $reviewProvider), 'Synthetic uncertain card attempt must require review.');
$html = $render($admin);
live_outbox_expect(str_contains($html, 'Προσπάθεια κάρτας: review') && str_contains($html, 'Έλεγχος στον πάροχο'), 'Admin must see and reconcile an uncertain card attempt.');
$_GET = ['s' => wn_guest_live_access_issue($reviewToken, time())];
$html = $render($public);
live_outbox_expect(str_contains($html, 'Μην επιχειρήσεις δεύτερη πληρωμή ή κατάθεση')
    && !str_contains($html, 'Πληρωμή με κάρτα'), 'A customer must not be offered a second payment during review.');
restore_error_handler();
echo "Live candidate page self-test passed (synthetic data; no real email or payment).\n";

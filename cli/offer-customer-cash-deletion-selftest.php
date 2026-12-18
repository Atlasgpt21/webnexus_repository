<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
require __DIR__ . '/website-guest-live-outbox-selftest.php';
ob_end_clean();
require_once __DIR__ . '/../includes/offer-cash.php';
require_once __DIR__ . '/../includes/quote-deletion.php';
require_once __DIR__ . '/../includes/quotes.php';
function client_ip(): string { return '127.0.0.1'; }
function wn_aade_verify_token(string $token, string $vat): array
{
    return [$token === 'synthetic-signed-token' && $vat === '123456789', ['vat' => $vat, 'name' => 'Verified synthetic company',
        'doy' => 'Synthetic office', 'street' => 'Synthetic street', 'street_no' => '1', 'city' => 'Synthetic city', 'postal_code' => '12345']];
}
$checks = 0;
function feature_check(bool $ok, string $message): void
{
    global $checks;
    if (!$ok) throw new RuntimeException($message);
    echo 'PASS ' . (++$checks) . ': ' . $message . PHP_EOL;
}
function feature_reject(callable $fn, string $message): void
{
    try { $fn(); } catch (RuntimeException | InvalidArgumentException $exception) {
        feature_check(true, $message);
        return;
    }
    throw new LogicException('Expected rejection: ' . $message);
}
$pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'));
$pdo->exec("ALTER TABLE users ADD COLUMN name TEXT DEFAULT 'Synthetic client'");
$pdo->exec("CREATE TABLE customer_profiles(user_id INTEGER PRIMARY KEY,company_name TEXT,tax_id TEXT,tax_office TEXT,billing_address TEXT,billing_number TEXT,billing_city TEXT,billing_postcode TEXT)");
$pdo->exec("INSERT INTO customer_profiles(user_id,company_name,tax_id) VALUES(2,'Original profile','111111111')");
$pdo->exec("CREATE TABLE audit_log(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER,event TEXT,ip TEXT,meta TEXT,created_at TEXT)");
$pdo->exec("CREATE TABLE quotes(id INTEGER PRIMARY KEY,user_id INTEGER,created_by INTEGER,status TEXT,quote_number TEXT,total_gross TEXT,
 payment_order_id INTEGER,converted_order_id INTEGER,accepted_at TEXT,converted_at TEXT,deposit_confirmed_at TEXT,deposit_reference TEXT,deposit_amount TEXT,
 payment_method TEXT DEFAULT 'online')");
$pdo->exec("CREATE TABLE quote_items(id INTEGER PRIMARY KEY AUTOINCREMENT,quote_id INTEGER,item_type TEXT,description TEXT,reference TEXT,
 hosting_package_id INTEGER,quantity TEXT,unit_gross TEXT,unit_net TEXT,vat_pct TEXT,vat_amount TEXT,provider_cost TEXT,billing_type TEXT,billing_interval_months INTEGER,
 pricing_mode TEXT,catalog_unit_gross TEXT,price_override_reason TEXT,sort_order INTEGER DEFAULT 100)");
$pdo->exec("CREATE TABLE quote_events(id INTEGER PRIMARY KEY AUTOINCREMENT,quote_id INTEGER,event TEXT,meta TEXT,created_by INTEGER)");
$pdo->exec("CREATE TABLE hosting_packages(id INTEGER PRIMARY KEY,name TEXT,provider_package TEXT)");
$pdo->exec("CREATE TABLE wn_offer_cash_receipts(id INTEGER PRIMARY KEY AUTOINCREMENT,offer_type TEXT,source_id INTEGER,portal_order_id INTEGER UNIQUE,
 amount_minor INTEGER,receipt_reference TEXT UNIQUE COLLATE NOCASE,received_on TEXT,evidence TEXT,confirmed_by INTEGER,
 UNIQUE(offer_type,source_id))");
feature_check(!wn_guest_customer_storage_ready($pdo), 'Old guest schema is detected without changing it');
$selected = $input;
$selected['existing_client_id'] = '2';
$selected['customer_email'] = 'tampered@example.invalid';
$selected['company_name'] = 'Synthetic offer only';
feature_reject(static fn() => wn_guest_live_offer_create($pdo, 1, $selected, hash('sha256', 'before-schema'), hash('sha256', 'before-token')), 'New customer fields fail explicitly before installation');
$pdo->exec(file_get_contents(__DIR__ . '/../migrations/20261110-guest-offer-customer.sql'));
feature_check(wn_guest_customer_storage_ready($pdo), 'Customer extension installs without modifying existing offers');
$selected['tax_id'] = '123456789';
$selected['wn_aade_token'] = 'synthetic-signed-token';
$selected['company_name'] = 'Untrusted browser company';
$offerId = wn_guest_live_offer_create($pdo, 1, $selected, hash('sha256', 'selected-request'), hash('sha256', 'selected-token'));
$offer = wn_guest_live_load_offer($pdo, hash('sha256', 'selected-token'));
feature_check($offer['customer_email'] === 'client@example.invalid' && $offer['customer_name'] === 'Verified synthetic company', 'Selected customer email and verified AADE name are resolved server-side');
$snapshot = wn_guest_customer_snapshot($offer);
feature_check($snapshot['client_id'] === 2 && $snapshot['source'] === 'aade' && $snapshot['billing']['tax_id'] === '123456789', 'Offer retains customer ID and billing snapshot');
feature_check($pdo->query('SELECT company_name FROM customer_profiles WHERE user_id=2')->fetchColumn() === 'Original profile', 'AADE does not modify the customer profile');
feature_check(str_contains(wn_guest_offer_pdf_html($offer, 'live'), '123456789'), 'PDF contains the billing snapshot');
feature_check(wn_guest_live_offer_create($pdo, 1, $selected, hash('sha256', 'selected-request'), hash('sha256', 'selected-token')) === $offerId, 'Customer offer replay is idempotent');
$changed = $selected;
$changed['existing_client_id'] = '4';
feature_reject(static fn() => wn_guest_live_offer_create($pdo, 1, $changed, hash('sha256', 'selected-request'), hash('sha256', 'selected-token')), 'Changing selected customer on replay is rejected');
$changed = $selected;
$changed['wn_aade_token'] = 'expired';
feature_reject(static fn() => wn_guest_live_offer_create($pdo, 1, $changed, hash('sha256', 'expired'), hash('sha256', 'expired-token')), 'Expired AADE verification cannot be persisted as verified');
$changed = $selected;
$changed['existing_client_id'] = '3';
feature_reject(static fn() => wn_guest_live_offer_create($pdo, 1, $changed, hash('sha256', 'inactive'), hash('sha256', 'inactive-token')), 'Disabled/non-client account is rejected');
$originalSnapshot = $offer['customer_snapshot_json'];
$pdo->prepare('UPDATE wn_guest_live_offers SET customer_snapshot_json=? WHERE id=?')->execute([str_replace('123456789', '999999999', $originalSnapshot), $offerId]);
feature_reject(static fn() => wn_guest_live_load_offer($pdo, hash('sha256', 'selected-token')), 'Billing snapshot tampering invalidates the encrypted email binding');
$pdo->prepare('UPDATE wn_guest_live_offers SET customer_snapshot_json=? WHERE id=?')->execute([$originalSnapshot, $offerId]);
$cash = $input;
$cash['existing_client_id'] = '2';
$cash['payment_method'] = 'cash';
$cashToken = hash('sha256', 'cash-token');
$cashId = wn_guest_live_offer_create($pdo, 1, $cash, hash('sha256', 'cash-request'), $cashToken);
$cashOffer = wn_guest_live_load_offer($pdo, $cashToken);
feature_check(str_contains(wn_guest_live_mail_verified_snapshot($pdo, $cashOffer), 'Content-Type: application/pdf'), 'Cash offer keeps an immutable email and PDF');
$paymentCount = (int)$pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn();
$cashOrder = wn_guest_live_accept($pdo, $cashToken);
$portalId = (int)$pdo->query('SELECT portal_order_id FROM wn_guest_live_client_links WHERE order_id=' . (int)$cashOrder['id'])->fetchColumn();
$cashPortal = $pdo->query('SELECT * FROM orders WHERE id=' . $portalId)->fetch(PDO::FETCH_ASSOC);
feature_check($cashOrder['status'] === 'cash_pending' && $cashPortal['status'] === 'processing' && $cashPortal['payment_status'] === 'unpaid', 'Cash acceptance starts an unpaid implementation order');
feature_check(wn_offer_cash_guest_check($pdo, $cashOffer, $cashOrder), 'Explicitly accepted cash permits implementation without pretending payment');
feature_check((int)$pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn() === $paymentCount, 'Acceptance does not invent a payment');
$orderCount = (int)$pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn();
wn_guest_live_accept($pdo, $cashToken);
feature_check((int)$pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn() === $orderCount, 'Repeated cash acceptance creates no duplicate portal order');
$provider = new LiveCardFake();
feature_reject(static fn() => wn_guest_live_card_start($pdo, $cashToken, $provider), 'Cash offer blocks direct card-start requests');
feature_check($provider->calls === 0, 'No payment provider was called for cash');
feature_reject(static fn() => wn_offer_cash_guest_link($pdo, 1, (int)$cashOrder['id'], 4), 'Selected cash client cannot be reassigned');
$receipt = ['amount' => '50.01', 'receipt_reference' => 'SYNTHETIC-CASH-1', 'received_on' => wn_guest_offer_today(),
    'evidence' => 'Synthetic receipt evidence only, no real money.', 'received_checked' => '1'];
$invalid = $receipt;
$invalid['received_checked'] = '';
feature_reject(static fn() => wn_offer_cash_receipt($pdo, 1, 'guest', (int)$cashOrder['id'], $invalid), 'Receipt requires explicit real-money attestation');
$invalid = $receipt;
$invalid['amount'] = '49.99';
feature_reject(static fn() => wn_offer_cash_receipt($pdo, 1, 'guest', (int)$cashOrder['id'], $invalid), 'Receipt cannot mismatch the initial amount');
$pdo->exec("CREATE TRIGGER reject_cash_audit BEFORE INSERT ON audit_log WHEN NEW.event='offer.cash.received' BEGIN SELECT RAISE(FAIL,'Audit unavailable'); END");
feature_reject(static fn() => wn_offer_cash_receipt($pdo, 1, 'guest', (int)$cashOrder['id'], $receipt), 'Mandatory audit failure rolls back cash confirmation');
feature_check((int)$pdo->query('SELECT COUNT(*) FROM wn_offer_cash_receipts')->fetchColumn() === 0
    && $pdo->query('SELECT payment_status FROM orders WHERE id=' . $portalId)->fetchColumn() === 'unpaid', 'Failed receipt leaves no money or paid state');
$pdo->exec('DROP TRIGGER reject_cash_audit');
wn_offer_cash_receipt($pdo, 1, 'guest', (int)$cashOrder['id'], $receipt);
wn_offer_cash_receipt($pdo, 1, 'guest', (int)$cashOrder['id'], $receipt);
feature_check((int)$pdo->query('SELECT COUNT(*) FROM wn_offer_cash_receipts')->fetchColumn() === 1
    && (int)$pdo->query("SELECT COUNT(*) FROM payments WHERE gateway='cash'")->fetchColumn() === 1, 'Real receipt confirmation is atomic and idempotent');
feature_check(wn_guest_live_public_order($pdo, wn_guest_live_load_offer($pdo, $cashToken))['status'] === 'cash_confirmed', 'Public cash status becomes confirmed only after operator receipt');
$pdo->exec("UPDATE orders SET payment_status='unpaid' WHERE id=" . $portalId);
feature_reject(static fn() => wn_offer_cash_receipt($pdo, 1, 'guest', (int)$cashOrder['id'], $receipt), 'Idempotent receipt cannot mask a corrupted paid order');
$pdo->exec("UPDATE orders SET payment_status='paid' WHERE id=" . $portalId);
$blankClientCash = $cash;
$blankClientCash['existing_client_id'] = '';
$unlinkedToken = hash('sha256', 'unlinked-token');
wn_guest_live_offer_create($pdo, 1, $blankClientCash, hash('sha256', 'unlinked-request'), $unlinkedToken);
$unlinked = wn_guest_live_accept($pdo, $unlinkedToken);
feature_check((int)$pdo->query('SELECT COUNT(*) FROM wn_guest_live_client_links WHERE order_id=' . (int)$unlinked['id'])->fetchColumn() === 0, 'Unregistered cash recipient stays in implementation queue without inventing a client');
wn_offer_cash_guest_link($pdo, 1, (int)$unlinked['id'], 2);
feature_reject(static fn() => wn_offer_cash_receipt($pdo, 1, 'guest', (int)$unlinked['id'], $receipt), 'Duplicate receipt reference cannot credit a second order');

$pdo->exec("ALTER TABLE orders ADD COLUMN created_at TEXT");
foreach (['reference TEXT', 'hosting_package_id INTEGER', 'billing_interval_months INTEGER', 'catalog_unit_gross TEXT', 'price_override_reason TEXT'] as $column) {
    $pdo->exec('ALTER TABLE order_items ADD COLUMN ' . $column);
}
$pdo->exec("INSERT INTO quotes(id,user_id,created_by,status,quote_number,total_gross,payment_method,deposit_amount) VALUES(101,2,1,'sent','SYNTHETIC-Q-101','30.00','cash','0')");
$pdo->exec("INSERT INTO quote_items(quote_id,item_type,description,quantity,unit_gross,unit_net,vat_pct,vat_amount,provider_cost,billing_type) VALUES(101,'custom_service','Synthetic service',1,'30.00','30.00',0,0,0,'one_off')");
feature_reject(static fn() => wn_quote_payment_order($pdo, ['id' => 101]), 'Cash implementation order requires explicit acceptance');
$pdo->exec("CREATE TRIGGER reject_accept_audit BEFORE INSERT ON audit_log WHEN NEW.event='quote.cash.accepted_unpaid' BEGIN SELECT RAISE(FAIL,'Audit unavailable'); END");
feature_reject(static fn() => wn_quote_cash_accept($pdo, 101), 'Cash acceptance failure rolls back both order and acceptance');
feature_check($pdo->query('SELECT status FROM quotes WHERE id=101')->fetchColumn() === 'sent', 'Failed acceptance leaves the offer available for a safe retry');
$pdo->exec('DROP TRIGGER reject_accept_audit');
$generalOrder = wn_quote_cash_accept($pdo, 101);
feature_check($pdo->query('SELECT payment_status FROM orders WHERE id=' . $generalOrder)->fetchColumn() === 'unpaid'
    && $pdo->query('SELECT status FROM orders WHERE id=' . $generalOrder)->fetchColumn() === 'processing', 'General cash quote starts unpaid implementation, not bank-paid provisioning');
feature_check(wn_quote_cash_accept($pdo, 101) === $generalOrder, 'General acceptance reuses its locked payment order');
$generalReceipt = $receipt;
$generalReceipt['amount'] = '30';
$generalReceipt['receipt_reference'] = 'SYNTHETIC-Q-CASH';
wn_offer_cash_receipt($pdo, 1, 'quote', 101, $generalReceipt);
feature_check($pdo->query('SELECT payment_status FROM orders WHERE id=' . $generalOrder)->fetchColumn() === 'paid', 'General cash order becomes paid only after receipt confirmation');

$base = ['status' => 'draft', 'accepted_at' => null, 'deposit_confirmed_at' => null, 'converted_at' => null,
    'payment_order_id' => null, 'converted_order_id' => null, 'deposit_reference' => null, 'deposit_amount' => '0.00'];
feature_check(wn_quote_can_delete($base), 'Unused draft is deletable');
foreach (['status' => 'accepted', 'accepted_at' => '2026-01-01', 'payment_order_id' => 1, 'converted_order_id' => 1,
    'deposit_reference' => 'REF', 'deposit_amount' => '0.01', 'deposit_confirmed_at' => '2026-01-01'] as $field => $value) {
    $guarded = $base;
    $guarded[$field] = $value;
    feature_check(!wn_quote_can_delete($guarded), 'Deletion protects ' . $field);
}
$pdo->exec("INSERT INTO quotes(id,user_id,created_by,status,quote_number,total_gross,deposit_amount) VALUES(102,2,1,'draft','SYNTHETIC-Q-102','30.00','0')");
$pdo->exec("INSERT INTO quote_items(quote_id,description) VALUES(102,'Mistaken item')");
$pdo->exec("INSERT INTO quote_events(quote_id,event) VALUES(102,'created')");
feature_reject(static fn() => wn_quote_delete($pdo, 1, 102, '999', 'Mistaken entry'), 'Deletion requires exact typed quote ID');
feature_reject(static fn() => wn_quote_delete($pdo, 3, 102, '102', 'Mistaken entry'), 'Deletion rejects inactive administrator');
$pdo->exec("CREATE TRIGGER reject_delete_audit BEFORE INSERT ON audit_log WHEN NEW.event='quote.deleted' BEGIN SELECT RAISE(FAIL,'Audit unavailable'); END");
feature_reject(static fn() => wn_quote_delete($pdo, 1, 102, '102', 'Mistaken entry'), 'Audit failure prevents deletion');
feature_check((int)$pdo->query('SELECT COUNT(*) FROM quote_items WHERE quote_id=102')->fetchColumn() === 1, 'Deletion failure retains all quote lines');
$pdo->exec('DROP TRIGGER reject_delete_audit');
wn_quote_delete($pdo, 1, 102, '102', 'Mistaken entry');
feature_check((int)$pdo->query('SELECT COUNT(*) FROM quotes WHERE id=102')->fetchColumn() === 0
    && (int)$pdo->query('SELECT COUNT(*) FROM quote_items WHERE quote_id=102')->fetchColumn() === 0
    && (int)$pdo->query('SELECT COUNT(*) FROM quote_events WHERE quote_id=102')->fetchColumn() === 0, 'Deletion removes only the unused quote, lines and local events');
feature_check((int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE event='quote.deleted'")->fetchColumn() === 1, 'Deletion keeps an independent immutable audit record');
feature_reject(static fn() => wn_quote_payment_order($pdo, ['id' => 102]), 'Stale public request cannot create an orphan order after deletion');
feature_reject(static fn() => wn_quote_delete($pdo, 1, 101, '101', 'Mistaken entry'), 'Accepted paid cash quote cannot be deleted');
require_once __DIR__ . '/../includes/website-subdomain-provisioning.php';
final class OfferCashFakeSubdomain implements WnWebsiteSubdomainProvider
{
    public int $calls = 0;
    public function configured(): bool { return true; }
    public function list(): array { return []; }
    public function create(string $subdomain, string $directory): void { $this->calls++; }
}
final class OfferCashFakeDirectory implements WnWebsiteSubdomainDirectoryGuard
{
    public function prepare(string $parent, string $slug): void {}
    public function verify(string $parent, string $slug): void {}
}
$pdo->exec("CREATE TABLE wn_website_subdomain_attempts(id INTEGER PRIMARY KEY AUTOINCREMENT,order_id INTEGER UNIQUE,subdomain TEXT UNIQUE,
 directory TEXT,expected_root TEXT,state TEXT,requested_by INTEGER,updated_at TEXT DEFAULT CURRENT_TIMESTAMP)");
putenv('WN_WEBSITE_SUBDOMAIN_DIRECTORY=wn-sites');
putenv('WN_WEBSITE_SUBDOMAIN_ABSOLUTE_ROOT=/home/synthetic/public_html/wn-sites');
putenv('WN_WEBSITE_SUBDOMAIN_ENABLED=yes');
$fakeSubdomain = new OfferCashFakeSubdomain();
$paymentsBefore = (int)$pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn();
wn_website_subdomain_create($pdo, 1, (int)$unlinked['id'], $fakeSubdomain, new OfferCashFakeDirectory());
feature_check($fakeSubdomain->calls === 1 && (int)$pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn() === $paymentsBefore,
    'Explicit administrator implementation works for accepted unpaid cash without recording payment');
require_once __DIR__ . '/../includes/website-monthly-periods.php';
$pdo->exec("CREATE TABLE wn_website_monthly_subscriptions(id INTEGER PRIMARY KEY AUTOINCREMENT,guest_order_id INTEGER UNIQUE,client_id INTEGER,
 portal_order_id INTEGER,service_start TEXT,monthly_minor INTEGER,vat_rate INTEGER,currency TEXT,status TEXT,activated_by INTEGER)");
putenv('WN_WEBSITE_MONTHLY_ENABLED=yes');
$monthlyCash = $monthly;
$monthlyCash['payment_method'] = 'cash';
$monthlyCash['existing_client_id'] = '2';
$monthlyCashToken = hash('sha256', 'monthly-cash-token');
wn_guest_live_offer_create($pdo, 1, $monthlyCash, hash('sha256', 'monthly-cash-request'), $monthlyCashToken);
$monthlyCashOrder = wn_guest_live_accept($pdo, $monthlyCashToken);
$now = new DateTimeImmutable('now', new DateTimeZone('Europe/Athens'));
$subscription = wn_website_monthly_activate($pdo, 1, (int)$monthlyCashOrder['id'], $now->format('Y-m-d'), $now);
feature_check($subscription['status'] === 'active' && (int)$subscription['client_id'] === 2
    && (int)$pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn() === $paymentsBefore,
    'Administrator may start the agreed monthly service without inventing initial cash receipt');
echo $checks . " customer/cash/deletion checks passed; synthetic SQLite data, no external calls.\n";

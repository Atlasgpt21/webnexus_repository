<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../includes/financial-receipts.php';
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE users(id INTEGER PRIMARY KEY,name TEXT);
CREATE TABLE orders(id INTEGER PRIMARY KEY,user_id INTEGER,order_source TEXT,payment_status TEXT,status TEXT);
CREATE TABLE payments(id INTEGER PRIMARY KEY,order_id INTEGER,user_id INTEGER,gateway TEXT,gateway_reference TEXT,amount TEXT,fee_amount TEXT,currency TEXT,status TEXT,mode TEXT,paid_at TEXT);
CREATE TABLE wn_bank_receipts(id INTEGER PRIMARY KEY,customer_id INTEGER,bank_reference TEXT,amount_minor INTEGER,credited_on TEXT);
CREATE TABLE wn_bank_receipt_allocations(id INTEGER PRIMARY KEY,receipt_id INTEGER,order_id INTEGER,credit_reference TEXT,amount_minor INTEGER);
CREATE TABLE wn_bank_transfer_credits(id INTEGER PRIMARY KEY,order_id INTEGER,payment_id INTEGER,customer_id INTEGER,bank_reference TEXT,amount_minor INTEGER,credited_on TEXT);
CREATE TABLE wn_offer_cash_receipts(id INTEGER PRIMARY KEY,portal_order_id INTEGER,receipt_reference TEXT,amount_minor INTEGER,received_on TEXT);
CREATE TABLE wn_guest_live_orders(id INTEGER PRIMARY KEY,offer_id INTEGER,status TEXT);
CREATE TABLE wn_guest_live_offers(id INTEGER PRIMARY KEY,customer_email TEXT);
CREATE TABLE wn_guest_live_client_links(order_id INTEGER PRIMARY KEY,client_id INTEGER,portal_order_id INTEGER,portal_payment_id INTEGER);
CREATE TABLE wn_guest_live_bank_credits(id INTEGER PRIMARY KEY,order_id INTEGER,bank_reference TEXT,amount_minor INTEGER,credited_on TEXT);
CREATE TABLE wn_guest_live_card_attempts(id INTEGER PRIMARY KEY,order_id INTEGER,provider_order_id TEXT,amount_minor INTEGER,currency TEXT,state TEXT);
CREATE TABLE wn_guest_live_audit(id INTEGER PRIMARY KEY,order_id INTEGER,event TEXT,created_at TEXT);
CREATE TABLE financial_transactions(id INTEGER PRIMARY KEY,gross_amount TEXT);");
$pdo->exec("INSERT INTO users VALUES(1,'Synthetic finance client');
INSERT INTO orders VALUES(1,1,'admin','paid','processing'),(2,1,'admin','partially_paid','pending_payment'),
 (3,1,'guest_offer','paid','completed'),(4,1,'guest_offer_test','paid','processing'),(5,1,'public_quote','paid','processing'),
 (6,1,'guest_offer','paid','processing'),(7,1,'guest_offer','paid','processing'),(8,1,'checkout','paid','processing');
INSERT INTO wn_bank_receipts VALUES(1,1,'SYNTHETIC-DEPOSIT',10000,'2026-11-09');
INSERT INTO wn_bank_receipt_allocations VALUES(1,1,1,'WN-ALLOC-1',2569),(2,1,2,'WN-ALLOC-2',7431);
INSERT INTO wn_bank_transfer_credits VALUES(1,1,1,1,'WN-ALLOC-1',2569,'2026-11-10'),(2,2,2,1,'WN-ALLOC-2',7431,'2026-11-10');
INSERT INTO payments VALUES(1,1,1,'bank','WN-BANK-1','25.69',0,'EUR','paid','live','2026-11-10'),
 (2,2,1,'bank','WN-BANK-2','74.31',0,'EUR','partially_paid','live',NULL),
 (3,3,1,'cash','WN-CASH-guest-2','50.00',0,'EUR','paid','manual','2026-11-10'),
 (4,4,1,'cash','TEST-CASH','900.00',0,'EUR','paid','manual','2026-11-10'),
 (5,5,1,'paypal','REAL-MODE-SYNTHETIC','20.00',0,'EUR','paid','live','2026-11-10'),
 (6,6,1,'bank_guest','GUEST-BANK-PAYMENT','10.00',0,'EUR','paid','live','2026-11-10'),
 (7,7,1,'revolut','GUEST-CARD-PAYMENT','15.00',0,'EUR','paid','live','2026-11-10'),
 (8,8,1,'safe_test','SIMULATED','999.00',0,'EUR','paid','test','2026-11-10');
INSERT INTO wn_offer_cash_receipts VALUES(1,3,'SYNTHETIC-CASH',5000,'2026-11-08'),(2,4,'TEST-CASH',90000,'2026-11-10');
INSERT INTO wn_guest_live_offers VALUES(1,'fixture@example.test'),(2,'fixture@example.test'),(3,'test@example.invalid');
INSERT INTO wn_guest_live_orders VALUES(1,1,'bank_confirmed'),(2,2,'card_confirmed'),(3,3,'card_confirmed');
INSERT INTO wn_guest_live_client_links VALUES(1,1,6,6),(2,1,7,7);
INSERT INTO wn_guest_live_bank_credits VALUES(1,1,'SYNTHETIC-GUEST-BANK',1000,'2026-11-07');
INSERT INTO wn_guest_live_card_attempts VALUES(1,2,'SYNTHETIC-CARD-ID',1500,'EUR','verified'),(2,3,'SYNTHETIC-TEST-CARD',500000,'EUR','verified');
INSERT INTO wn_guest_live_audit VALUES(1,2,'card_verified','2026-11-06 09:00:00'),(2,3,'card_verified','2026-11-06');
INSERT INTO financial_transactions VALUES(1,'1000000.00');");
$count = 0;
function finance_expect(bool $ok, string $message): void
{
    global $count;
    if (!$ok) throw new RuntimeException($message);
    echo 'PASS ' . (++$count) . ': ' . $message . PHP_EOL;
}
function finance_reject(callable $fn, string $message): void
{
    try { $fn(); } catch (RuntimeException | InvalidArgumentException $exception) { finance_expect(true, $message); return; }
    throw new RuntimeException('Expected explicit rejection: ' . $message);
}
$from = new DateTimeImmutable('2026-11-01');
$to = new DateTimeImmutable('2026-11-30');
$report = wn_finance_receipts($pdo, $from, $to);
finance_expect((int)$report['totals']['amount_minor'] === 19500 && (int)$report['totals']['count'] === 5,
    '100 EUR allocated deposit + 50 cash + 20 live payment + 10 guest bank + 15 guest card = 195 EUR, without double counting');
finance_expect((int)$report['totals']['unallocated_minor'] === 0, 'Allocated money remains part of receipts, not an additional receipt');
finance_expect(count($report['sources']) === 5 && $report['warnings'] === [], 'Available sources are reported explicitly');
$reportDay = wn_finance_receipts($pdo, new DateTimeImmutable('2026-11-08'), new DateTimeImmutable('2026-11-08'));
finance_expect((int)$reportDay['totals']['amount_minor'] === 5000, 'Cash uses real received_on, not later admin confirmation date');
$reportDay = wn_finance_receipts($pdo, new DateTimeImmutable('2026-11-10'), new DateTimeImmutable('2026-11-10'));
finance_expect((int)$reportDay['totals']['amount_minor'] === 2000, 'Allocations and delayed portal linking do not move original receipt dates');
$pdo->exec("INSERT INTO wn_bank_receipts VALUES(2,1,'SYNTHETIC-UNALLOCATED',4000,'2026-11-05')");
$report = wn_finance_receipts($pdo, $from, $to);
finance_expect((int)$report['totals']['amount_minor'] === 23500 && (int)$report['totals']['unallocated_minor'] === 4000, 'Unallocated deposit is included once and shown separately');
$pdo->exec("INSERT INTO wn_bank_transfer_credits VALUES(3,2,2,1,'DIRECT-CREDIT',1000,'2026-11-05')");
$report = wn_finance_receipts($pdo, $from, $to);
finance_expect((int)$report['totals']['amount_minor'] === 24500, 'Direct partial bank credit appears even before order is fully paid');
$pdo->exec("INSERT INTO wn_bank_receipts VALUES(3,1,'direct-credit',1000,'2026-11-05')");
finance_reject(static fn() => wn_finance_receipts($pdo, $from, $to), 'Duplicate bank reference across sources requires reconciliation instead of doubled totals');
$pdo->exec('DELETE FROM wn_bank_receipts WHERE id=3');
$pdo->exec("UPDATE payments SET paid_at=NULL WHERE id=5");
finance_reject(static fn() => wn_finance_receipts($pdo, $from, $to), 'Missing payment date fails explicitly rather than reporting false zero');
$pdo->exec("UPDATE payments SET paid_at='2026-11-10 23:59:59' WHERE id=5");
$pdo->exec("INSERT INTO wn_bank_receipt_allocations VALUES(3,2,2,'EXCESS',4001)");
finance_reject(static fn() => wn_finance_receipts($pdo, $from, $to), 'Overallocated deposit blocks misleading totals');
$pdo->exec('DELETE FROM wn_bank_receipt_allocations WHERE id=3');
finance_reject(static fn() => wn_finance_period(['range' => 'custom', 'from' => '2026-02-30', 'to' => '2026-11-10']), 'Invalid calendar date is not silently normalized');
finance_reject(static fn() => wn_finance_period(['range' => 'custom', 'from' => '2026-11-11', 'to' => '2026-11-10']), 'Reversed custom date range is rejected');
finance_reject(static fn() => wn_finance_period(['range' => ['month']]), 'Array input is rejected without a type warning');
$counts = $pdo->query('SELECT (SELECT COUNT(*) FROM payments)+(SELECT COUNT(*) FROM wn_bank_receipts)+(SELECT COUNT(*) FROM financial_transactions)')->fetchColumn();
wn_finance_receipts($pdo, $from, $to);
finance_expect($counts === $pdo->query('SELECT (SELECT COUNT(*) FROM payments)+(SELECT COUNT(*) FROM wn_bank_receipts)+(SELECT COUNT(*) FROM financial_transactions)')->fetchColumn(), 'Overview is read-only and does not backfill fake ledger transactions');
echo "$count financial receipts checks passed; synthetic SQLite data, no external calls.\n";

<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
require_once dirname(__DIR__).'/includes/revolut-r2h5-settlement-coordinator.php';
if (empty($_SESSION['wn_current_coordinator_csrf'])) $_SESSION['wn_current_coordinator_csrf']=bin2hex(random_bytes(32));
$results=[];
$error=false;
$run=($_SERVER['REQUEST_METHOD']??'')==='POST';
if ($run && (!hash_equals((string)$_SESSION['wn_current_coordinator_csrf'],(string)($_POST['csrf']??'')) ||
    ($_POST['confirm_test_reset']??'')!=='yes')) { http_response_code(403); exit('CSRF or test reset confirmation missing'); }

function wn_current_assert(bool $ok,string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}
function wn_current_case(string $name,callable $test): void
{
    global $results;
    try { $test(); $results[]=['name'=>$name,'ok'=>true]; }
    catch (Throwable $e) {
        error_log('WN current coordinator test failed: '.$name.' / '.get_class($e).' / '.$e->getMessage());
        $results[]=['name'=>$name,'ok'=>false];
    }
}
function wn_current_seed(PDO $db): void
{
    wn_current_assert($db->query('SELECT DATABASE()')->fetchColumn()==='u186672242_wn_rev_test','Wrong database');
    foreach (['wn_revolut_production_settlement_audit','wn_revolut_production_transactions','payments',
        'wn_revolut_checkout_attempts','payment_gateways','orders'] as $table) $db->exec('DELETE FROM `'.$table.'`');
    $db->exec("INSERT INTO orders(id,user_id,total,currency,status,payment_status,provisioning_status) VALUES(1,5,1.00,'EUR','pending_payment','unpaid','not_started')");
    $db->exec("INSERT INTO payment_gateways(gateway,enabled,mode) VALUES('revolut',1,'live')");
    $db->exec("INSERT INTO wn_revolut_checkout_attempts(id,order_id,user_id,provider_order_id,amount_minor,currency,status) VALUES(1,1,5,'11111111-1111-4111-8111-111111111111',100,'EUR','pending')");
}
function wn_current_unchanged(PDO $db): void
{
    foreach (['payments','wn_revolut_production_transactions','wn_revolut_production_settlement_audit'] as $table) {
        wn_current_assert((int)$db->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn()===0,'Unexpected persisted '.$table);
    }
    wn_current_assert($db->query('SELECT payment_status FROM orders WHERE id=1')->fetchColumn()==='unpaid','Order changed');
    wn_current_assert($db->query('SELECT status FROM wn_revolut_checkout_attempts WHERE id=1')->fetchColumn()==='pending','Attempt changed');
}
if ($run) {
    try {
        define('WN_REV_TEST_INTERNAL',true);
        $cfg=require dirname(__DIR__).'/includes/wn-revolut-test-db-config.php';
        wn_current_assert(($cfg['database']??'')==='u186672242_wn_rev_test' &&
            ($cfg['username']??'')==='u186672242_wn_rev_test' && is_string($cfg['password']??null) &&
            $cfg['password']!=='' && $cfg['password']!=='REPLACE_WITH_TEST_DATABASE_PASSWORD','Test configuration unavailable');
        wn_current_assert(($config['db']['name']??'')!==$cfg['database'],'Application and test database must differ');
        $db=new PDO('mysql:host='.$cfg['host'].';dbname='.$cfg['database'].';charset=utf8mb4',
            $cfg['username'],$cfg['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
        wn_current_assert($db->query('SELECT DATABASE()')->fetchColumn()==='u186672242_wn_rev_test','Wrong connection');
        wn_current_assert($db->query('SELECT @@SESSION.foreign_key_checks')->fetchColumn()==1,'Foreign key checks must be enabled');
        $mutex=$db->query("SELECT GET_LOCK('wn_current_coordinator_tests',0)")->fetchColumn();
        wn_current_assert((int)$mutex===1,'Another test run is active');
        try {
            $schema=file_get_contents(__DIR__.'/wn-revolut-fixture/schema.sql');
            wn_current_assert(is_string($schema),'Fixture schema missing');
            foreach (explode(";\n",$schema) as $sql) {
                if (trim($sql)!=='') $db->exec(trim($sql));
            }
            $tables=['orders','payment_gateways','wn_revolut_checkout_attempts','payments',
                'wn_revolut_production_transactions','wn_revolut_production_settlement_audit'];
            $q=$db->prepare('SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (?,?,?,?,?,?)');
            $q->execute($tables);
            $engines=$q->fetchAll(PDO::FETCH_ASSOC);
            wn_current_assert(count($engines)===6,'Missing test tables');
            foreach ($engines as $row) wn_current_assert(strcasecmp((string)$row['ENGINE'],'InnoDB')===0,'Test table is not InnoDB');
            // Reflection exercises the installed private transaction phase with fixtures, never the provider or live entrypoint.
            $method=new ReflectionMethod(WnR2H54SettlementCoordinator::class,'commitCheckoutEvidence');
            wn_current_assert($method->isPrivate(),'Transaction method must remain private');
            $id='11111111-1111-4111-8111-111111111111';
            $e=['environment'=>'live','provider'=>'revolut','provider_state'=>'completed','provider_order_id'=>$id,
                'amount_minor'=>100,'currency'=>'EUR','merchant_reference'=>'WN-1'];
            $commit=static fn(array $evidence): array => $method->invoke(null,$db,$id,$evidence);
            wn_current_case('Public production entrypoint remains locked',function()use($db,$id):void{
                $r=WnR2H54SettlementCoordinator::settleCheckoutAttempt($db,$id);
                wn_current_assert(($r['error']??'')==='production_settlement_locked','Release unexpectedly open');
            });
            wn_current_assert(!WnR2H54SettlementCoordinator::checkoutSettlementEnabled(),'Refusing tests with release open');
            wn_current_case('Installed transaction phase: atomic commit',function()use($db,$commit,$e):void{
                wn_current_seed($db); $r=$commit($e);
                wn_current_assert(($r['ok']??false)&&($r['committed']??false),'Commit failed');
                wn_current_assert(!$db->inTransaction(),'Transaction left open');
                wn_current_assert($db->query('SELECT payment_status FROM orders WHERE id=1')->fetchColumn()==='paid','Order unpaid');
                wn_current_assert($db->query('SELECT provisioning_status FROM orders WHERE id=1')->fetchColumn()==='not_started','Provisioning changed');
                wn_current_assert($db->query('SELECT status FROM wn_revolut_checkout_attempts WHERE id=1')->fetchColumn()==='paid','Attempt unpaid');
                foreach (['payments','wn_revolut_production_transactions','wn_revolut_production_settlement_audit'] as $table) {
                    wn_current_assert((int)$db->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn()===1,'Missing or duplicate '.$table);
                }
            });
            wn_current_case('Replay: exactly one payment and audit',function()use($db,$commit,$e):void{
                wn_current_seed($db); $first=$commit($e); $second=$commit($e);
                wn_current_assert(($first['ok']??false)&&($second['already_processed']??false)&&!$second['committed'],'Replay failed');
                foreach (['payments','wn_revolut_production_transactions','wn_revolut_production_settlement_audit'] as $table) {
                    wn_current_assert((int)$db->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn()===1,'Duplicate '.$table);
                }
            });
            foreach (['amount_minor'=>200,'merchant_reference'=>'WN-999','currency'=>'USD','provider_state'=>'pending',
                'environment'=>'sandbox','provider_order_id'=>'22222222-2222-4222-8222-222222222222'] as $field=>$value) {
                wn_current_case('Reject mismatched '.$field,function()use($db,$commit,$e,$field,$value):void{
                    wn_current_seed($db); $bad=$e; $bad[$field]=$value; $r=$commit($bad);
                    wn_current_assert(!($r['ok']??false),'Mismatch accepted');
                    wn_current_unchanged($db);
                });
            }
            wn_current_case('Reject disabled gateway',function()use($db,$commit,$e):void{
                wn_current_seed($db); $db->exec("UPDATE payment_gateways SET enabled=0 WHERE gateway='revolut'");
                wn_current_assert(!($commit($e)['ok']??false),'Disabled gateway accepted'); wn_current_unchanged($db);
            });
            wn_current_case('Reject changed order owner',function()use($db,$commit,$e):void{
                wn_current_seed($db); $db->exec('UPDATE orders SET user_id=6 WHERE id=1');
                wn_current_assert(!($commit($e)['ok']??false),'Owner mismatch accepted'); wn_current_unchanged($db);
            });
            wn_current_case('Late database failure rolls back every settlement write',function()use($db,$commit,$e):void{
                wn_current_seed($db);
                $db->exec("CREATE TRIGGER wn_current_force_rollback BEFORE INSERT ON wn_revolut_production_settlement_audit FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='wn_current_fixture_rollback'");
                try {
                    $r=$commit($e);
                    wn_current_assert(($r['error']??'')==='settlement_transaction_failed','Expected forced failure');
                    wn_current_assert(!$db->inTransaction(),'Transaction left open');
                    wn_current_unchanged($db);
                } finally { $db->exec('DROP TRIGGER wn_current_force_rollback'); }
            });
            wn_current_seed($db);
        } finally {
            if ($db->inTransaction()) $db->rollBack();
            $db->query("SELECT RELEASE_LOCK('wn_current_coordinator_tests')");
        }
    } catch (Throwable $ex) {
        error_log('WN current coordinator test setup failed: '.get_class($ex).' / '.$ex->getMessage());
        $error=true;
    }
}
?>
<!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Current Coordinator Tests | WebNexus</title><link rel="stylesheet" href="/assets/css/r22-control.css?v=2">
<link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main><header><h1>Current Coordinator — isolated MySQL tests</h1></header><section class="panel">
<p>Τρέχει η ιδιωτική συναλλακτική μέθοδος του εγκατεστημένου coordinator, όχι αντιγραμμένος κώδικας.
Η απόκριση παρόχου είναι fixture. Δεν ελέγχεται πραγματική Revolut πληρωμή, webhook ή concurrency.</p>
<p>Μόνο η βάση u186672242_wn_rev_test. Καθαρίζονται οι έξι πίνακες orders, payment_gateways,
wn_revolut_checkout_attempts, payments, wn_revolut_production_transactions, wn_revolut_production_settlement_audit.
Παραμένει μία ανεξόφλητη test παραγγελία στο τέλος. Δεν αλλάζει καμία production ρύθμιση.</p>
<?php if($error): ?><p><strong>HOLD: setup/cleanup failed. Check the server error log; do not send credentials.</strong></p><?php endif; ?>
<?php if($results): ?><h2><?= count(array_filter($results,static fn(array $r):bool=>$r['ok'])) ?> / <?= count($results) ?> PASS</h2>
<table><tr><th>Test</th><th>Result</th></tr><?php foreach($results as $r): ?><tr><td><?=e($r['name'])?></td><td><?=$r['ok']?'PASS':'FAIL'?></td></tr><?php endforeach; ?></table><?php endif; ?>
<form method="post"><input type="hidden" name="csrf" value="<?=e($_SESSION['wn_current_coordinator_csrf'])?>">
<p><label><input type="checkbox" name="confirm_test_reset" value="yes" required> Επιβεβαιώνω καθαρισμό ΜΟΝΟ των έξι πινάκων της αποκλειστικής test βάσης.</label></p>
<button type="submit">Εκτέλεση απομονωμένων δοκιμών</button></form>
<p>Αφαίρεσε αυτή την προσωρινή σελίδα μετά την ολοκλήρωση των δοκιμών.</p>
</section></main></body></html>

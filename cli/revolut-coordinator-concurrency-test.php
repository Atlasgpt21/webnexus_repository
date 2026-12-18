<?php
declare(strict_types=1);
/** Disposable test DB only. Never bootstraps the application or calls a provider. */
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
ini_set('display_errors','0');
ini_set('log_errors','1');
require_once dirname(__DIR__).'/includes/revolut-r2h5-settlement-coordinator.php';
const WN_CONCURRENCY_DB='u186672242_wn_rev_test';
const WN_CONCURRENCY_ID='11111111-1111-4111-8111-111111111111';

function wn_concurrency_db(): PDO
{
    if (!defined('WN_REV_TEST_INTERNAL')) define('WN_REV_TEST_INTERNAL',true);
    $cfg=require dirname(__DIR__).'/includes/wn-revolut-test-db-config.php';
    if (($cfg['database']??'')!==WN_CONCURRENCY_DB || ($cfg['username']??'')!==WN_CONCURRENCY_DB ||
        !is_string($cfg['password']??null) || $cfg['password']==='' ||
        $cfg['password']==='REPLACE_WITH_TEST_DATABASE_PASSWORD') throw new RuntimeException('isolated_test_configuration_required');
    $db=new PDO('mysql:host='.$cfg['host'].';dbname='.WN_CONCURRENCY_DB.';charset=utf8mb4',
        $cfg['username'],$cfg['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    if ($db->query('SELECT DATABASE()')->fetchColumn()!==WN_CONCURRENCY_DB) throw new RuntimeException('wrong_database');
    $db->exec('SET SESSION innodb_lock_wait_timeout=1');
    return $db;
}
function wn_concurrency_assert(bool $ok,string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}
function wn_concurrency_seed(PDO $db): void
{
    wn_concurrency_assert($db->query('SELECT DATABASE()')->fetchColumn()===WN_CONCURRENCY_DB,'wrong_database');
    foreach (['wn_revolut_production_settlement_audit','wn_revolut_production_transactions','payments',
        'wn_revolut_checkout_attempts','payment_gateways','orders'] as $table) $db->exec('DELETE FROM `'.$table.'`');
    $db->exec("INSERT INTO orders(id,user_id,total,currency,status,payment_status,provisioning_status) VALUES(1,5,1.00,'EUR','pending_payment','unpaid','not_started')");
    $db->exec("INSERT INTO payment_gateways(gateway,enabled,mode) VALUES('revolut',1,'live')");
    $db->exec("INSERT INTO wn_revolut_checkout_attempts(id,order_id,user_id,provider_order_id,amount_minor,currency,status) VALUES(1,1,5,'11111111-1111-4111-8111-111111111111',100,'EUR','pending')");
}
function wn_concurrency_start(float $start): array
{
    $pipes=[];
    $process=proc_open([PHP_BINARY,__FILE__,'--worker',sprintf('%.6F',$start)],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($process)) throw new RuntimeException('worker_start_failed');
    fclose($pipes[0]);
    stream_set_blocking($pipes[1],false);
    stream_set_blocking($pipes[2],false);
    return ['process'=>$process,'out'=>$pipes[1],'err'=>$pipes[2],'stdout'=>'','stderr'=>'','started'=>microtime(true)];
}
function wn_concurrency_finish(array &$worker): array
{
    do {
        $worker['stdout'].=stream_get_contents($worker['out']);
        $worker['stderr'].=stream_get_contents($worker['err']);
        $status=proc_get_status($worker['process']);
        if (!$status['running']) break;
        if (microtime(true)-$worker['started']>12) {
            proc_terminate($worker['process']);
            throw new RuntimeException('worker_timeout');
        }
        usleep(10000);
    } while (true);
    $worker['stdout'].=stream_get_contents($worker['out']);
    $worker['stderr'].=stream_get_contents($worker['err']);
    $result=json_decode(trim($worker['stdout']),true);
    if ($status['exitcode']!==0 || !is_array($result)) {
        error_log('WN concurrency worker stderr: '.substr($worker['stderr'],0,4000));
    }
    wn_concurrency_assert($status['exitcode']===0 && is_array($result),'worker_failed_check_server_log');
    return $result;
}
function wn_concurrency_close(array &$worker): void
{
    $status=proc_get_status($worker['process']);
    if ($status['running']) proc_terminate($worker['process']);
    fclose($worker['out']);
    fclose($worker['err']);
    proc_close($worker['process']);
}
try {
    wn_concurrency_assert(!WnR2H54SettlementCoordinator::checkoutSettlementEnabled(),'release_must_remain_locked');
    $workerMode=($argv[1]??'')==='--worker';
    if (!$workerMode && ($argv!==[$argv[0],'--reset-test-fixtures'])) {
        fwrite(STDERR,"Usage: php revolut-coordinator-concurrency-test.php --reset-test-fixtures\n"); exit(2);
    }
    if ($workerMode) {
        $start=filter_var($argv[2]??null,FILTER_VALIDATE_FLOAT);
        wn_concurrency_assert($start!==false && $start!==null && abs($start-microtime(true))<10,'invalid_worker_start');
        $db=wn_concurrency_db();
        $guard=$db->query("SELECT IS_USED_LOCK('wn_current_coordinator_tests')")->fetchColumn();
        wn_concurrency_assert($guard!==null && $guard!==false,'parent_test_lock_required');
        while (microtime(true)<$start) usleep(1000);
        $method=new ReflectionMethod(WnR2H54SettlementCoordinator::class,'commitCheckoutEvidence');
        wn_concurrency_assert($method->isPrivate(),'transaction_method_not_private');
        $begin=microtime(true);
        $r=$method->invoke(null,$db,WN_CONCURRENCY_ID,['environment'=>'live','provider'=>'revolut',
            'provider_state'=>'completed','provider_order_id'=>WN_CONCURRENCY_ID,
            'amount_minor'=>100,'currency'=>'EUR','merchant_reference'=>'WN-1']);
        $r['elapsed_ms']=(int)round((microtime(true)-$begin)*1000);
        $r['transaction_open']=$db->inTransaction();
        echo json_encode($r,JSON_THROW_ON_ERROR).PHP_EOL;
        exit(0);
    }
    wn_concurrency_assert(function_exists('proc_open'),'proc_open_required_no_test_skipped');
    $db=wn_concurrency_db();
    wn_concurrency_assert((int)$db->query("SELECT GET_LOCK('wn_current_coordinator_tests',0)")->fetchColumn()===1,'another_test_run_active');
    $workers=[];
    try {
        $q=$db->query("SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('orders','payment_gateways','wn_revolut_checkout_attempts','payments','wn_revolut_production_transactions','wn_revolut_production_settlement_audit')");
        $tables=$q->fetchAll(PDO::FETCH_ASSOC);
        wn_concurrency_assert(count($tables)===6,'run_12_case_fixture_setup_first');
        foreach ($tables as $table) wn_concurrency_assert(strcasecmp((string)$table['ENGINE'],'InnoDB')===0,'innodb_required');
        wn_concurrency_assert((int)$db->query('SELECT @@SESSION.foreign_key_checks')->fetchColumn()===1,'foreign_key_checks_required');
        $passed=0;
        wn_concurrency_seed($db);
        $db->beginTransaction();
        $db->query('SELECT id FROM wn_revolut_checkout_attempts WHERE id=1 FOR UPDATE')->fetchColumn();
        try {
            $workers[]=wn_concurrency_start(microtime(true)+0.3);
            $r=wn_concurrency_finish($workers[array_key_last($workers)]);
            wn_concurrency_assert(($r['error']??'')==='settlement_transaction_failed' && $r['elapsed_ms']>=800 &&
                $r['transaction_open']===false,'lock_contention_not_verified');
        } finally { $db->rollBack(); }
        wn_concurrency_assert((int)$db->query('SELECT COUNT(*) FROM payments')->fetchColumn()===0,'payment_after_lock_timeout');
        wn_concurrency_assert($db->query('SELECT payment_status FROM orders WHERE id=1')->fetchColumn()==='unpaid','order_changed_on_timeout');
        echo "PASS: actual coordinator waits for row lock, times out and rolls back\n";
        $passed++;
        foreach ([1,2,3] as $round) {
            wn_concurrency_seed($db);
            $start=microtime(true)+0.8;
            $workers[]=wn_concurrency_start($start); $first=array_key_last($workers);
            $workers[]=wn_concurrency_start($start); $second=array_key_last($workers);
            $a=wn_concurrency_finish($workers[$first]); $b=wn_concurrency_finish($workers[$second]);
            wn_concurrency_assert(($a['ok']??false)&&($b['ok']??false),'parallel_settlement_failed');
            wn_concurrency_assert((int)($a['committed']??false)+(int)($b['committed']??false)===1,'expected_one_commit');
            wn_concurrency_assert((int)($a['already_processed']??false)+(int)($b['already_processed']??false)===1,'expected_one_replay');
            wn_concurrency_assert(!$a['transaction_open'] && !$b['transaction_open'],'worker_transaction_left_open');
            foreach (['payments','wn_revolut_production_transactions','wn_revolut_production_settlement_audit'] as $table) {
                wn_concurrency_assert((int)$db->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn()===1,'duplicate_or_missing_'.$table);
            }
            wn_concurrency_assert($db->query('SELECT payment_status FROM orders WHERE id=1')->fetchColumn()==='paid','order_unpaid');
            wn_concurrency_assert($db->query('SELECT provisioning_status FROM orders WHERE id=1')->fetchColumn()==='not_started','provisioning_changed');
            echo 'PASS: parallel workers round '.$round." / one commit, one replay, one payment\n";
            $passed++;
        }
        wn_concurrency_seed($db);
        echo json_encode(['status'=>'PASS','passed'=>$passed,'database'=>'isolated_test_only',
            'provider_calls'=>0,'production_activated'=>false],JSON_THROW_ON_ERROR).PHP_EOL;
    } finally {
        if ($db->inTransaction()) $db->rollBack();
        foreach ($workers as &$worker) wn_concurrency_close($worker);
        unset($worker);
        $db->query("SELECT RELEASE_LOCK('wn_current_coordinator_tests')");
    }
} catch (Throwable $e) {
    error_log('WN isolated concurrency test failed: '.get_class($e).' / '.$e->getMessage());
    fwrite(STDERR,"HOLD: concurrency test failed; inspect server error log privately. No launch approval.\n");
    exit(2);
}

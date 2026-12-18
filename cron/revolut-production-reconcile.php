<?php
declare(strict_types=1);
/** WebNexus: bounded, CLI-only, fail-closed production payment reconciliation.
 * No IPHOST operations. Default is read-only. Never print credentials.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (array_diff(array_slice($argv,1),['--execute']) !== [] || count($argv)>2) {
    fwrite(STDERR,"Usage: php revolut-production-reconcile.php [--execute]\n"); exit(2);
}
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/revolut-r2h5-settlement-coordinator.php';
require_once dirname(__DIR__).'/includes/r22-production-client.php';
if (!isset($pdo) || !($pdo instanceof PDO)) { fwrite(STDERR,"database_unavailable\n"); exit(2); }
$execute = in_array('--execute', $argv, true);
$approved = getenv('WN_REVOLUT_SETTLEMENT_APPROVED') === 'yes';
$cronEnabled = getenv('WN_REVOLUT_RECONCILIATION_ENABLED') === 'yes';
$settlementReady = WnR2H54SettlementCoordinator::reconciliationExecutionEnabled();
function wn_reconcile_heartbeat(PDO $pdo,string $state): void {
    $q=$pdo->prepare("INSERT INTO provider_settings(provider,setting_key,setting_value,is_secret,updated_by,updated_at)
        VALUES('pointer_monitor','revolut_reconcile',?,0,NULL,NOW())
        ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value),is_secret=0,updated_by=NULL,updated_at=NOW()");
    $q->execute([$state.':'.WnR22SharedRuntime::fingerprint()]);
}
if ($execute) {
    $clientReady=WnR22ProductionClient::configured() && function_exists('curl_init');
    try { wn_reconcile_heartbeat($pdo,$clientReady?($settlementReady?'started':'locked_ready'):'client_unready'); }
    catch (Throwable $e) {
        error_log('WN reconciliation heartbeat failed: '.get_class($e));
        fwrite(STDERR,"reconciliation_heartbeat_failed\n"); exit(2);
    }
    if (!$clientReady) { fwrite(STDERR,"reconciliation_client_unready\n"); exit(2); }
}
if ($execute && (!$approved || !$cronEnabled || !$settlementReady)) {
    fwrite(STDERR,"settlement_locked\n"); exit(3);
}
$locked=false;
$exitCode=0;
try {
    $lock=$pdo->prepare('SELECT GET_LOCK(?,0)');
    $lock->execute(['wn_revolut_production_reconcile_v1']);
    $lockResult=$lock->fetchColumn();
    if ($lockResult===null || $lockResult===false) throw new RuntimeException('reconciliation_lock_unavailable');
    if ((int)$lockResult===0) {
        echo json_encode(['mode'=>$execute?'execute':'dry_run','status'=>'already_running'],JSON_UNESCAPED_SLASHES).PHP_EOL;
        exit(0);
    }
    if ((int)$lockResult!==1) throw new RuntimeException('unexpected_reconciliation_lock_result');
    $locked=true;
    // Restrict to persisted provider identities. Never create new provider orders.
    $pilotId=WnR22Pilot17Activation::enabled() ? WnR22Pilot17Activation::orderId() : null;
    $sql="SELECT a.id,a.order_id,a.provider_order_id,a.updated_at FROM wn_revolut_checkout_attempts a INNER JOIN orders o ON o.id=a.order_id WHERE a.status='pending' AND a.provider_order_id IS NOT NULL AND a.provider_order_id<>'' AND o.status='pending_payment' AND o.payment_status='unpaid' AND o.provisioning_status='not_started' AND a.updated_at < DATE_SUB(NOW(),INTERVAL 2 MINUTE)";
    if ($pilotId!==null) $sql.=" AND a.order_id=?";
    $q=$pdo->prepare($sql." ORDER BY a.updated_at ASC,a.id ASC LIMIT 20");
    $q->execute($pilotId===null ? [] : [$pilotId]);
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);
    $counts=['candidates'=>count($rows),'settled'=>0,'already_processed'=>0,'held'=>0];
    $defer=$pdo->prepare("UPDATE wn_revolut_checkout_attempts SET updated_at=NOW() WHERE id=? AND status='pending' AND updated_at=?");
    foreach ($rows as $row) {
        $id=(string)$row['provider_order_id'];
        if (!preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD',$id)) {
            $counts['held']++;
            error_log('WN reconciliation held attempt '.(int)$row['id'].' reason invalid_provider_id');
            if ($execute) $defer->execute([(int)$row['id'],$row['updated_at']]);
            continue;
        }
        if (!$execute) continue;
        // Coordinator performs independent authenticated Revolut GET and atomic DB commit.
        $result=WnR2H54SettlementCoordinator::settleCheckoutAttempt($pdo,strtolower($id));
        if (($result['ok']??false)===true) {
            $key=($result['already_processed']??false)?'already_processed':'settled'; $counts[$key]++;
        } else {
            $counts['held']++;
            error_log('WN reconciliation held attempt '.(int)$row['id'].' reason '.preg_replace('/[^a-z0-9_]/','',(string)($result['error']??'unknown')));
            $defer->execute([(int)$row['id'],$row['updated_at']]);
        }
    }
    echo json_encode(['mode'=>$execute?'execute':'dry_run','approved'=>$approved,'cron_enabled'=>$cronEnabled,'settlement_ready'=>$settlementReady,'counts'=>$counts],JSON_UNESCAPED_SLASHES).PHP_EOL;
    $exitCode=$counts['held']>0?1:0;
} catch (Throwable $e) {
    error_log('WN production reconciliation failed: '.get_class($e));
    fwrite(STDERR,"reconciliation_failed\n");
    $exitCode=2;
} finally {
    if ($locked) {
        try {
            $release=$pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute(['wn_revolut_production_reconcile_v1']);
            if ((int)$release->fetchColumn()!==1) throw new RuntimeException('reconciliation_lock_release_failed');
        } catch (Throwable $e) {
            error_log('WN production reconciliation lock release failed: '.get_class($e));
            fwrite(STDERR,"lock_release_failed\n");
            $exitCode=2;
        }
    }
}
if ($execute) {
    try { wn_reconcile_heartbeat($pdo,$exitCode===0?'completed':'attention'); }
    catch (Throwable $e) {
        error_log('WN reconciliation heartbeat failed: '.get_class($e));
        fwrite(STDERR,"reconciliation_heartbeat_failed\n"); $exitCode=2;
    }
}
exit($exitCode);

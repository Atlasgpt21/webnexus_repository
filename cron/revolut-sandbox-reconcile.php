<?php
declare(strict_types=1);
/** WebNexus: sandbox-only unattended reconciliation. CLI ONLY. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('display_errors', '0');
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/revolut-sandbox-client.php';
require_once dirname(__DIR__).'/includes/revolut-stage7-settlement.php';
if (!WnRevolutSandboxClient::keyConfigured()) { fwrite(STDERR,"Sandbox credentials unavailable\n"); exit(2); }
$lockName = 'webnexus_revolut_sandbox_reconcile_v1';
$lock = $pdo->prepare('SELECT GET_LOCK(?,0)');
$lock->execute([$lockName]);
if ((int)$lock->fetchColumn() !== 1) { echo "Already running\n"; exit(0); }
try {
    // A bounded batch; no new attempts, no live endpoints and no provisioning.
    $q = $pdo->query("SELECT a.id, a.webnexus_order_id, a.provider_order_id, a.amount_minor, a.currency, a.attempt_reference
        FROM wn_revolut_sandbox_payment_attempts a
        JOIN orders o ON o.id=a.webnexus_order_id
        WHERE a.state='provider_pending' AND o.status='pending_payment' AND o.payment_status='unpaid'
          AND a.provider_order_id IS NOT NULL
        ORDER BY a.id ASC LIMIT 30");
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    $counts = ['processing'=>0,'settled'=>0,'review'=>0,'error'=>0];
    foreach ($rows as $a) {
        $providerId = (string)$a['provider_order_id'];
        if (!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD',$providerId)) { $counts['review']++; continue; }
        try {
            $remote = WnRevolutSandboxClient::retrieveSandboxOrder($providerId);
            if (!($remote['ok']??false) || !hash_equals(strtolower($providerId),strtolower((string)($remote['id']??''))) ||
                ($remote['currency']??'') !== (string)$a['currency'] || (int)($remote['amount']??-1) !== (int)$a['amount_minor'] ||
                !is_string($remote['reference']??null) || !hash_equals((string)$a['attempt_reference'],(string)$remote['reference'])) {
                $counts['error']++; continue;
            }
            $state = (string)($remote['state']??'');
            if ($state === 'completed') {
                // Existing battle-tested provider-verified, transaction-locked sandbox settlement.
                $outcome = WnRevolutStage7Settlement::handle($pdo,$providerId);
                if (in_array($outcome,['paid','already_paid'],true)) $counts['settled']++;
                else $counts['review']++;
            } elseif (in_array($state,['pending','processing','authorised'],true)) {
                $counts['processing']++;
            } else {
                // Do NOT release payment lock from order state alone; manual review of child payments required.
                $counts['review']++;
            }
        } catch (Throwable $e) {
            error_log('WN sandbox cron reconciliation exception: '.get_class($e));
            $counts['error']++;
        }
    }
    echo 'Sandbox reconciliation: '.json_encode($counts,JSON_UNESCAPED_SLASHES)."\n";
    if ($counts['review']>0 || $counts['error']>0) error_log('WN sandbox reconciliation attention: '.json_encode($counts));
} finally {
    $unlock = $pdo->prepare('SELECT RELEASE_LOCK(?)');
    $unlock->execute([$lockName]);
}

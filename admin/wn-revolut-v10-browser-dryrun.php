<?php
declare(strict_types=1);
/** WebNexus R10 browser reconciliation preview: SELECT-only, no provider requests. */
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
header('Content-Type: text/html; charset=UTF-8');
require_once dirname(__DIR__).'/includes/revolut-r2h5-settlement-coordinator.php';
function wn_v10_e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
$approved = getenv('WN_REVOLUT_SETTLEMENT_APPROVED') === 'yes';
$reconcileEnabled = getenv('WN_REVOLUT_RECONCILIATION_ENABLED') === 'yes';
$settlementReady = WnR2H54SettlementCoordinator::PRODUCTION_SETTLEMENT_ENABLED
    && WnR2H5AtomicGuard::SETTLEMENT_ENABLED
    && getenv('WN_R22_PRODUCTION_ENABLED') === 'yes'
    && getenv('WN_R22_GENERAL_CHECKOUT_ENABLED') === 'yes';
$rows=[]; $error=null; $total=0; $invalid=0;
try {
    // Exactly the v10 CLI selection conditions; strictly SELECT, no transaction or API calls.
    $sql="SELECT a.id,a.order_id,a.provider_order_id,a.updated_at FROM wn_revolut_checkout_attempts a INNER JOIN orders o ON o.id=a.order_id WHERE a.status='pending' AND a.provider_order_id IS NOT NULL AND a.provider_order_id<>'' AND o.status='pending_payment' AND o.payment_status='unpaid' AND o.provisioning_status='not_started' AND a.updated_at < DATE_SUB(NOW(),INTERVAL 2 MINUTE) ORDER BY a.id ASC LIMIT 20";
    $rows=$pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $total=count($rows);
    foreach ($rows as $r) {
        if (!preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD',(string)$r['provider_order_id'])) $invalid++;
    }
} catch (Throwable $ex) {
    error_log('WN v10 browser dry-run failed: '.get_class($ex));
    $error='Ο έλεγχος βάσης δεν ολοκληρώθηκε. Ελέγξτε την εγκατάσταση και τα server logs.';
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus | Revolut v10 Dry Run</title><style>
body{margin:0;background:#f4f7fb;color:#182338;font:15px/1.5 system-ui,-apple-system,Segoe UI,sans-serif}.wrap{max-width:960px;margin:40px auto;padding:0 18px}.panel{background:#fff;border:1px solid #dce3ef;border-radius:14px;padding:24px;margin:16px 0;box-shadow:0 5px 18px #1b2d4810}h1{font-size:25px;margin:0 0 8px}h2{font-size:18px;margin:0 0 14px}.muted{color:#58687e}.lock{font-weight:700;color:#8c4a00}.ok{color:#087c54;font-weight:700}.error{color:#a11c32;font-weight:700}table{width:100%;border-collapse:collapse}th,td{padding:11px;text-align:left;border-bottom:1px solid #e5eaf2}th{background:#f7f9fc}.scroll{overflow:auto}.tag{padding:3px 8px;border-radius:7px;background:#eaf0f9}a{color:#2459b3}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap">
<div class="panel"><h1>Revolut Reconciliation v10 — Browser Dry Run</h1><p class="muted">Μόνο ανάγνωση από τη βάση. Δεν γίνεται επικοινωνία με τη Revolut, settlement, αλλαγή παραγγελίας ή IPHOST Create.</p><p class="lock">LIVE Settlement: Δεν ενεργοποιείται από αυτή τη σελίδα.</p></div>
<div class="panel"><h2>Κατάσταση ασφαλιστικών δικλίδων</h2><table><tbody>
<tr><th>Settlement approval (environment)</th><td><?= $approved ? 'YES' : 'NO — LOCKED' ?></td></tr>
<tr><th>Reconciliation enabled (environment)</th><td><?= $reconcileEnabled ? 'YES' : 'NO — LOCKED' ?></td></tr>
<tr><th>Coordinator + Atomic Guard + Checkout gates</th><td><?= $settlementReady ? 'READY FLAGS' : 'LOCKED' ?></td></tr>
<tr><th>Τρόπος λειτουργίας</th><td><span class="tag">READ ONLY</span></td></tr>
</tbody></table></div>
<div class="panel"><h2>Υποψήφιες εκκρεμείς συναλλαγές (έως 20)</h2>
<?php if ($error !== null): ?><p class="error"><?= wn_v10_e($error) ?></p>
<?php else: ?><p>Υποψήφιες: <strong><?= $total ?></strong> · Μη έγκυρα Provider IDs: <strong><?= $invalid ?></strong></p>
<?php if ($total): ?><div class="scroll"><table><thead><tr><th>Attempt</th><th>WebNexus Order</th><th>Provider ID</th><th>Updated</th><th>Έλεγχος</th></tr></thead><tbody>
<?php foreach ($rows as $r): $valid=(bool)preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD',(string)$r['provider_order_id']); $id=(string)$r['provider_order_id']; ?>
<tr><td><?= (int)$r['id'] ?></td><td>#<?= (int)$r['order_id'] ?></td><td><?= wn_v10_e(strlen($id)>12?substr($id,0,8).'…'.substr($id,-4):'[invalid]') ?></td><td><?= wn_v10_e($r['updated_at']) ?></td><td class="<?= $valid?'ok':'error' ?>"><?= $valid?'VALID FORMAT':'INVALID FORMAT' ?></td></tr>
<?php endforeach; ?></tbody></table></div><?php else: ?><p class="muted">Δεν βρέθηκαν υποψήφιες συναλλαγές σύμφωνα με τα φίλτρα του v10. Αυτό δεν αποδεικνύει ότι όλες οι πληρωμές έχουν διεκπεραιωθεί.</p><?php endif; ?>
<?php endif; ?></div>
<div class="panel"><p class="muted">Η προεπισκόπηση δεν επιβεβαιώνει κατάσταση πληρωμής στη Revolut. Δεν αποδεικνύει ότι το LIVE Settlement είναι έτοιμο. Δεν περιέχει κουμπί εκτέλεσης.</p><a href="/admin/">Επιστροφή στη διαχείριση</a></div>
</main></body></html>

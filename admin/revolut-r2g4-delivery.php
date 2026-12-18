<?php
declare(strict_types=1);
/** R2G.4: authenticated, read-only Sandbox webhook delivery monitor. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/revolut-sandbox-receiver-switch.php';
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
function r2g4_h(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
$enabled = WnRevolutSandboxReceiverSwitch::enabled();
$error = null;
$summary = ['total'=>0,'latest_id'=>0,'completed'=>0,'received'=>0];
$events = [];
try {
    $q = $pdo->query("SELECT COUNT(*) AS total, COALESCE(MAX(id),0) AS latest_id, COALESCE(SUM(event_type='ORDER_COMPLETED'),0) AS completed, COALESCE(SUM(processing_status='received'),0) AS received FROM wn_revolut_webhook_events WHERE environment='sandbox'");
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) throw new RuntimeException('Missing audit summary');
    foreach ($summary as $key => $_) $summary[$key] = (int)($row[$key] ?? 0);
    $q = $pdo->query("SELECT id, event_type, processing_status, received_at FROM wn_revolut_webhook_events WHERE environment='sandbox' ORDER BY id DESC LIMIT 15");
    $events = $q->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $error = 'Audit database unavailable or schema mismatch.'; }
// Baseline is scoped to the current authenticated browser session, and never modifies the DB.
if (!isset($_SESSION['wn_r2g4_baseline'])) {
    $_SESSION['wn_r2g4_baseline'] = $summary['latest_id'];
}
$baseline = (int)$_SESSION['wn_r2g4_baseline'];
$newCount = 0;
if ($error === null) {
    try {
        $q = $pdo->prepare("SELECT COUNT(*) FROM wn_revolut_webhook_events WHERE environment='sandbox' AND id > :baseline");
        $q->bindValue(':baseline', $baseline, PDO::PARAM_INT);
        $q->execute();
        $newCount = (int)$q->fetchColumn();
    } catch (Throwable $e) { $error = 'Unable to read new event count.'; }
}
$baselineToken = $_SESSION['wn_r2g4_baseline_csrf'] ?? null;
if (!is_string($baselineToken)) {
    $baselineToken = bin2hex(random_bytes(24));
    $_SESSION['wn_r2g4_baseline_csrf'] = $baselineToken;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!hash_equals($baselineToken, (string)($_POST['csrf'] ?? ''))) { http_response_code(403); exit('Invalid CSRF'); }
    if (($_POST['action'] ?? '') === 'set_baseline' && $error === null) {
        $_SESSION['wn_r2g4_baseline'] = $summary['latest_id'];
        header('Location: revolut-r2g4-delivery.php', true, 303);
        exit;
    }
    http_response_code(400); exit('Invalid action');
}
?><!doctype html>
<html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>WebNexus · R2G.4 Delivery Monitor</title>
<style>
:root{color-scheme:dark}*{box-sizing:border-box}body{margin:0;background:#081523;color:#e9f4ff;font:15px system-ui,-apple-system,Segoe UI,sans-serif;line-height:1.55}.wrap{max-width:1080px;margin:36px auto;padding:0 18px}.muted{color:#a7bdcf}.top{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}.top a,a{color:#81d3fa}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(175px,1fr));gap:12px}.card{background:#11283d;border:1px solid #2a4b64;border-radius:16px;padding:20px;margin:16px 0}.metric{font-size:29px;font-weight:800;margin:5px 0}.label{color:#afc7d9;font-size:13px}.pass{color:#86e6b4}.hold{color:#ffce85}.actions{display:flex;flex-wrap:wrap;gap:12px;align-items:center}button,.btn{background:#138bb4;color:white;border:0;border-radius:9px;padding:11px 16px;font-weight:700;text-decoration:none;cursor:pointer}button.secondary{background:#34516a}table{border-collapse:collapse;width:100%}th,td{text-align:left;border-bottom:1px solid #2c4a60;padding:10px 8px}th{color:#b2c8d9;font-size:13px}.scroll{overflow-x:auto}.small{font-size:13px}h1{font-size:27px;margin:12px 0 3px}h2{font-size:18px;margin:0 0 14px}
</style><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><div class="top"><a href="revolut-payments.php">← Revolut payments</a><span class="muted">Sandbox · read-only delivery audit</span></div>
<h1>R2G.4 — Webhook Delivery Monitor</h1><p class="muted">Εμφανίζει μόνο πραγματικές εγγραφές του Portal. Δεν δημιουργεί ή αποστέλλει δοκιμαστικά webhooks.</p>
<?php if ($error !== null): ?><section class="card"><strong class="hold"><?=r2g4_h($error)?></strong></section><?php endif; ?>
<div class="grid">
<div class="card"><div class="label">Receiver</div><div class="metric <?=$enabled?'pass':'hold'?>"><?=$enabled?'ENABLED':'DISABLED'?></div></div>
<div class="card"><div class="label">Σύνολο Sandbox events</div><div class="metric"><?=$error===null?$summary['total']:'—'?></div></div>
<div class="card"><div class="label">Νέα από την έναρξη παρακολούθησης</div><div class="metric <?=$newCount>0?'pass':''?>"><?=$error===null?$newCount:'—'?></div></div>
<div class="card"><div class="label">ORDER_COMPLETED events</div><div class="metric"><?=$error===null?$summary['completed']:'—'?></div></div>
</div>
<section class="card"><h2>Παρακολούθηση πραγματικής παράδοσης</h2><p>Αν η Revolut παραδώσει επιτυχώς ένα έγκυρα υπογεγραμμένο Sandbox webhook, θα εμφανιστεί νέα εγγραφή εδώ. Το πλήθος των νέων εγγραφών μετριέται από το σημείο αναφοράς της τρέχουσας συνεδρίας.</p>
<div class="actions"><a class="btn" href="revolut-r2g4-delivery.php">Refresh audit</a><form method="post"><input type="hidden" name="csrf" value="<?=r2g4_h($baselineToken)?>"><input type="hidden" name="action" value="set_baseline"><button class="secondary" type="submit" <?=$error!==null?'disabled':''?>>Ορισμός τωρινού σημείου αναφοράς</button></form></div>
<p class="muted small">Σημείο αναφοράς: audit ID <?= $baseline ?>. Δεν γίνεται διαγραφή ή μεταβολή δεδομένων. Ο έλεγχος GET στον receiver δεν καταγράφει webhook.</p></section>
<section class="card"><h2>Τελευταία 15 Sandbox συμβάντα</h2><div class="scroll"><table><thead><tr><th>Audit ID</th><th>Τύπος συμβάντος</th><th>Κατάσταση</th><th>Παραλαβή (ώρα server)</th></tr></thead><tbody>
<?php foreach ($events as $ev): ?><tr><td><?= (int)$ev['id'] ?></td><td><?=r2g4_h((string)$ev['event_type'])?></td><td><?=r2g4_h((string)$ev['processing_status'])?></td><td><?=r2g4_h((string)$ev['received_at'])?></td></tr><?php endforeach; ?>
<?php if (!$events): ?><tr><td colspan="4" class="muted">Δεν υπάρχουν ακόμη καταγεγραμμένα Sandbox events.</td></tr><?php endif; ?>
</tbody></table></div></section>
<section class="card"><h2>Περιορισμοί και ασφάλεια</h2><p>Η εμφάνιση μιας εγγραφής επιβεβαιώνει ότι ο receiver την αποδέχθηκε και την αποθήκευσε. Δεν αποδεικνύει μόνη της την προέλευση χωρίς συσχέτιση με τη Revolut, ούτε επιβεβαιώνει εξόφληση παραγγελίας. Η αποθήκευση επαναλαμβανόμενου ίδιου payload δεν δημιουργεί δεύτερη εγγραφή.</p><p class="pass"><strong>Payment settlement / Pointer provisioning: LOCKED — audit only.</strong></p></section>
</main><script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>

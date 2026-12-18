<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
require_once __DIR__.'/../includes/r22-production-storage.php';
require_once __DIR__.'/../includes/revolut-r2h5-settlement-coordinator.php';
require_once __DIR__.'/../includes/revolut-production-webhook-audit.php';
require_once __DIR__.'/../includes/r22-production-client.php';
$storage = WnR22ProductionStorage::inspect($pdo);
$checks = $storage['checks'];
$checks[] = ['label'=>'LIVE API credential configured (not an API connection test)', 'ok'=>WnR22ProductionClient::configured()];
$checks[] = ['label'=>'LIVE webhook signing secret configured', 'ok'=>WnRevolutProductionWebhookAudit::signingSecret() !== null];
$checks[] = ['label'=>'Audit receiver enabled (not delivery evidence)', 'ok'=>WnRevolutProductionWebhookAudit::enabled()];
$releaseOpen = WnR2H54SettlementCoordinator::checkoutSettlementEnabled();
$cronOpen = WnR2H54SettlementCoordinator::reconciliationExecutionEnabled();
?>
<!doctype html>
<html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Production Storage Preflight | WebNexus</title>
<link rel="stylesheet" href="/assets/css/r22-control.css?v=2">
<link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301">
</head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main><header><h1>Production Storage Preflight</h1>
<p>Μόνο ανάγνωση της συνδεδεμένης βάσης και της τοπικής ρύθμισης. Χωρίς κλήσεις Revolut, χρέωση, migration ή κατοχύρωση domain.</p></header>
<section class="panel">
<p><strong>Storage prerequisites: <?= $storage['ok'] ? 'PASS' : 'HOLD' ?></strong></p>
<p>Checkout / settlement release: <strong><?= $releaseOpen ? 'OPEN' : 'LOCKED' ?></strong></p>
<p>Reconciliation execution: <strong><?= $cronOpen ? 'OPEN' : 'LOCKED' ?></strong></p>
<p>Το HOLD του gateway είναι αναμενόμενο όσο το Revolut παραμένει disabled/test. Μην αλλάξεις ρυθμίσεις για να πρασινίσει η αναφορά.</p>
<p>Ελέγχονται InnoDB, παρουσία στηλών και πλήρη UNIQUE indexes. Δεν πιστοποιούνται τύποι στηλών, defaults, triggers, rollback, concurrency, πραγματική παράδοση webhook ή επιτυχής LIVE πληρωμή. Ακόμη και όλα PASS δεν σημαίνουν άδεια παραγωγής.</p>
<table><thead><tr><th>Έλεγχος</th><th>Αποτέλεσμα</th></tr></thead><tbody>
<?php foreach ($checks as $check): ?>
<tr><td><?= e($check['label']) ?></td><td><?= $check['ok'] ? 'PASS' : 'HOLD' ?></td></tr>
<?php endforeach; ?>
</tbody></table>
</section><section class="panel"><h2>Εκκρεμότητες πριν από τον πρώτο πελάτη</h2>
<ul>
<li>Έλεγχος production schema και δοκιμές του πραγματικού coordinator σε απομονωμένη MySQL: rollback, επανάληψη και ταυτόχρονα αιτήματα.</li>
<li>Σύνδεση της σελίδας πελάτη με τη LIVE ροή. Η υπάρχουσα σελίδα επιστροφής παραμένει Sandbox-only.</li>
<li>Εγκατάσταση και επαλήθευση περιοδικού reconciliation, ώστε η επιβεβαίωση να μη βασίζεται στην επιστροφή του browser.</li>
<li>Ελεγχόμενη LIVE πληρωμή μόνο με χωριστή έγκριση, πραγματικό signed webhook και μία μόνο εγγραφή πληρωμής.</li>
<li>Ξεχωριστή επαλήθευση registrar, τιμολόγησης και ασφαλούς domain provisioning.</li>
<li>Επιβεβαίωση backup/restore, monitoring, διαδικασίας αποτυχίας/refund και ελέγχου πρόσβασης. Αλλαγή του προηγουμένως κοινοποιημένου FTP password.</li>
</ul>
<p><a href="/admin/r22-production-webhooks.php">Production Webhooks</a></p>
</section></main></body></html>

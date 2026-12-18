<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/pointer-manual-reconciliation.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'");
$orderId=filter_var($_GET['order_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
$error=''; $message=''; $items=[]; $checks=[];
try {
    $checks=WnPointerManualReconciliation::storageChecks($pdo);
    if ($orderId) {
        $q=$pdo->prepare("SELECT oi.id,oi.reference,o.status,o.payment_status,o.provisioning_status FROM order_items oi JOIN orders o ON o.id=oi.order_id WHERE o.id=? AND oi.item_type='domain_registration' ORDER BY oi.id");
        $q->execute([$orderId]); $items=$q->fetchAll(PDO::FETCH_ASSOC);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET')==='POST') {
        if (!verify_csrf()) throw new RuntimeException('Η συνεδρία έληξε. Ανανέωσε τη σελίδα.');
        $itemId=filter_var($_POST['item_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
        if (!$orderId || !$itemId) throw new RuntimeException('Επίλεξε παραγγελία και domain.');
        $result=WnPointerManualReconciliation::confirm($pdo,(int)$_SESSION['uid'],$orderId,$itemId,$_POST);
        $message=$result['already_confirmed'] ? 'Η ίδια επιβεβαίωση είχε ήδη καταγραφεί.' : 'Η χειροκίνητη κατοχύρωση καταγράφηκε και η παραγγελία ολοκληρώθηκε.';
        $q->execute([$orderId]); $items=$q->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {
    error_log('WN Pointer manual reconciliation: '.get_class($e).' order '.$orderId);
    $error=($e instanceof RuntimeException || $e instanceof InvalidArgumentException) && !($e instanceof PDOException)
        ? $e->getMessage() : 'Ο έλεγχος απέτυχε. Έλεγξε τα server logs και την εγκατάσταση. Δεν υποβλήθηκε αγορά.';
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Χειροκίνητη κατοχύρωση Pointer | WebNexus</title><link rel="stylesheet" href="/assets/css/r22-control.css?v=2"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"><link rel="stylesheet" href="/assets/css/iphost-manual-control.css?v=20261029-4"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="manual-control">
 <header><small>WEBNEXUS · POINTER · MANUAL RECONCILIATION</small><h1>Χειροκίνητη κατοχύρωση Pointer</h1><p>Μόνο για ήδη ολοκληρωμένη αγορά Pointer με αβέβαιη παλιά εγγραφή IPHOST. Καμία κλήση σε καταχωρητή, αγορά ή χρέωση.</p></header>
 <?php if ($error): ?><section class="panel" role="alert"><?=e($error)?></section><?php endif; ?>
 <?php if ($message): ?><section class="panel" role="status"><?=e($message)?></section><?php endif; ?>
 <section class="panel"><h2>Προϋποθέσεις αποθήκευσης</h2><table><tbody><?php foreach ($checks as $check): ?><tr><td><?=e($check['label'])?></td><td><?=$check['ok']?'PASS':'HOLD'?></td></tr><?php endforeach; ?></tbody></table><p>Αν υπάρχει HOLD δεν γίνεται αλλαγή. Απαιτείται μία εγγραφή domain διάρκειας 24 μηνών και πλήρης τεκμηριωμένη τραπεζική πληρωμή.</p></section>
 <section class="panel"><form method="get"><label>Παραγγελία # <input name="order_id" type="number" min="1" value="<?=$orderId?:''?>" required></label><button>Φόρτωση</button></form>
 <?php if ($orderId && !$items): ?><p>Δεν βρέθηκε domain registration.</p><?php endif; ?>
 <?php foreach ($items as $item): ?>
 <h2><?=e($item['reference'])?></h2><p>Item #<?=(int)$item['id']?> · <?=e($item['status'])?> / <?=e($item['payment_status'])?> / <?=e($item['provisioning_status'])?></p>
 <form method="post">
  <input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="item_id" value="<?=(int)$item['id']?>">
  <label>Πληκτρολόγησε το ακριβές domain <input name="domain" required maxlength="253"></label>
  <label>Ημερομηνία κατοχύρωσης Pointer <input type="date" name="registered_at" required></label>
  <label>Ημερομηνία λήξης Pointer <input type="date" name="expires_at" required></label>
  <label>Πού βρίσκεται η επιβεβαίωση Pointer και πώς ελέγχθηκαν domain, κάτοχος και ημερομηνίες; <textarea name="pointer_evidence" minlength="20" maxlength="2000" required></textarea></label>
  <label>Ποια είναι η πηγή της ενημέρωσης για την παλιά εγγραφή IPHOST; <textarea name="iphost_evidence" minlength="20" maxlength="2000" required></textarea></label>
  <p>Μην εισάγεις κωδικούς, στοιχεία κάρτας ή προσωπικά στοιχεία. Η τεκμηρίωση είναι δήλωση διαχειριστή, όχι αυτόματη επιβεβαίωση API.</p>
  <label><input type="checkbox" name="checked_pointer" value="1" required> Έλεγξα στην Pointer ότι το domain έχει ήδη κατοχυρωθεί και οι ημερομηνίες είναι σωστές.</label>
  <label><input type="checkbox" name="checked_owner" value="1" required> Έλεγξα ότι ο κάτοχος είναι ο σωστός πελάτης και η διάρκεια συμφωνεί.</label>
  <label><input type="checkbox" name="checked_iphost" value="1" required> Γνωρίζω ότι η παλιά εγγραφή IPHOST είναι αβέβαιη και παραμένει αμετάβλητη. Δεν θα γίνει νέα αγορά μέσω IPHOST.</label>
  <button type="submit">Επιβεβαίωση χειροκίνητης κατοχύρωσης και ολοκλήρωση παραγγελίας</button>
 </form>
 <?php endforeach; ?></section>
</main></body></html>

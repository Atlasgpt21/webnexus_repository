<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/pointer-manual-completion.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'");
$error=''; $message=''; $items=[];
try {
    if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
        if (!verify_csrf()) throw new RuntimeException('Η συνεδρία έληξε. Ανανέωσε τη σελίδα.');
        $itemId=filter_var($_POST['item_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (!$itemId) throw new InvalidArgumentException('Μη έγκυρο domain παραγγελίας.');
        $created=WnPointerManualCompletion::confirm($pdo,(int)$_SESSION['uid'],$itemId,$_POST);
        $message=$created?'Η χειροκίνητη κατοχύρωση καταγράφηκε.':'Η ίδια επιβεβαίωση είχε ήδη καταγραφεί.';
    }
    $q=$pdo->query("SELECT m.id,m.order_id,m.order_item_id,m.domain,m.state,m.created_at,
        s.registrant_json,s.registration_months,s.nameserver1,s.nameserver2,n.state AS mail_state,n.error_code
        FROM wn_pointer_manual_orders m
        JOIN orders o ON o.id=m.order_id AND o.order_source='pointer_manual'
        JOIN domain_registration_snapshots s ON s.order_id=m.order_id AND s.order_item_id=m.order_item_id AND s.registrar_provider='pointer'
        LEFT JOIN wn_pointer_notice_outbox n ON n.order_id=m.order_id
        ORDER BY (m.state='awaiting_purchase') DESC,m.id DESC LIMIT 100");
    $items=$q->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('Pointer manual orders: '.get_class($e));
    $error=($e instanceof RuntimeException || $e instanceof InvalidArgumentException) && !($e instanceof PDOException)
        ? $e->getMessage() : 'Η σελίδα δεν είναι διαθέσιμη. Έλεγξε τα server logs και την εγκατάσταση.';
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Παραγγελίες Pointer | WebNexus</title><link rel="stylesheet" href="/assets/css/r22-control.css?v=2"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"><link rel="stylesheet" href="/assets/css/iphost-manual-control.css?v=20261029-4"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="manual-control">
 <header><small>WEBNEXUS · POINTER · ΧΕΙΡΟΚΙΝΗΤΗ ΑΓΟΡΑ</small><h1>Πληρωμένες παραγγελίες domain</h1><p>Η σελίδα δεν κάνει αγορά. Έλεγξε εκ νέου τη διαθεσιμότητα και τα στοιχεία πριν αγοράσεις από την Pointer.</p></header>
 <?php if ($error): ?><section class="panel" role="alert"><?=e($error)?></section><?php endif; ?>
 <?php if ($message): ?><section class="panel" role="status"><?=e($message)?></section><?php endif; ?>
 <?php if (!$items && !$error): ?><section class="panel"><p>Δεν υπάρχουν εγγραφές.</p></section><?php endif; ?>
 <?php foreach ($items as $item): $registrant=json_decode((string)$item['registrant_json'],true); ?>
 <section class="panel">
  <h2><?=e($item['domain'])?> · παραγγελία #<?=(int)$item['order_id']?></h2>
  <p>Κατάσταση: <?=e($item['state'])?> · Email: <?=e($item['mail_state']??'missing')?><?=!empty($item['error_code'])?' ('.e($item['error_code']).')':''?></p>
  <p>Το smtp_accepted σημαίνει ότι ο SMTP server αποδέχθηκε το μήνυμα, όχι ότι παραδόθηκε. Το uncertain απαιτεί χειροκίνητο έλεγχο πριν από νέα αποστολή.</p>
  <p>Διάρκεια: <?=(int)$item['registration_months']?> μήνες · Nameservers: <?=e($item['nameserver1'])?>, <?=e($item['nameserver2'])?></p>
  <?php if (is_array($registrant)): ?><dl><?php foreach ($registrant as $key=>$value): if (!is_scalar($value) && $value!==null) continue; ?><dt><?=e((string)$key)?></dt><dd><?=e((string)$value)?></dd><?php endforeach; ?></dl><?php else: ?><p role="alert">Μη έγκυρα στοιχεία κατόχου. Απαιτείται έλεγχος.</p><?php endif; ?>
  <?php if ($item['state']==='awaiting_purchase' && is_array($registrant)): ?>
  <form method="post">
   <input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="item_id" value="<?=(int)$item['order_item_id']?>">
   <label>Πληκτρολόγησε το ακριβές domain <input name="domain" maxlength="253" required></label>
   <label>Ημερομηνία κατοχύρωσης <input type="date" name="registered_at" required></label>
   <label>Ημερομηνία λήξης <input type="date" name="expires_at" required></label>
   <label>Τεκμηρίωση ελέγχου της αγοράς και του κατόχου <textarea name="evidence" minlength="20" maxlength="2000" required></textarea></label>
   <p>Μην εισάγεις κωδικούς, στοιχεία κάρτας ή προσωπικά στοιχεία στην τεκμηρίωση.</p>
   <label><input type="checkbox" name="checked_pointer" value="1" required> Επιβεβαίωσα στην Pointer την ήδη ολοκληρωμένη κατοχύρωση και τις ημερομηνίες.</label>
   <label><input type="checkbox" name="checked_owner" value="1" required> Επιβεβαίωσα τον κάτοχο και τη διάρκεια.</label>
   <button type="submit">Καταγραφή επιβεβαιωμένης κατοχύρωσης</button>
  </form>
  <?php endif; ?>
 </section>
 <?php endforeach; ?>
</main></body></html>

<?php
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
function wn_invoice_esc($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
$notice=''; $error='';
try { $pdo->query('SELECT order_id FROM wn_manual_invoicing LIMIT 1'); }
catch (Throwable $e) { http_response_code(503); exit('Η παρακολούθηση τιμολόγησης χρειάζεται πρώτα την εγκατάσταση του migrations/wn_manual_invoicing.sql μέσω phpMyAdmin.'); }
if ($_SERVER['REQUEST_METHOD']==='POST') {
 if (!verify_csrf()) { $error='Η συνεδρία έληξε. Ανανεώστε τη σελίδα.'; }
 else {
  $oid=filter_var($_POST['order_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  $action=(string)($_POST['action']??'');
  $number=trim((string)($_POST['document_number']??''));
  $date=trim((string)($_POST['document_date']??''));
  if (!$oid || !in_array($action,['mark','undo'],true)) $error='Μη έγκυρη ενέργεια.';
  elseif ($action==='mark' && (mb_strlen($number)>100 || !preg_match('/^\d{4}-\d{2}-\d{2}$/',$date) || !checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)))) $error='Συμπληρώστε έγκυρη ημερομηνία και αριθμό παραστατικού (έως 100 χαρακτήρες).';
  else try {
   $pdo->beginTransaction();
   $s=$pdo->prepare("SELECT id FROM orders WHERE id=? AND payment_status IN ('paid','settled','test_paid') FOR UPDATE");$s->execute([$oid]);
   if (!$s->fetchColumn()) throw new RuntimeException('Μόνο εξοφλημένες παραγγελίες μπορούν να σημανθούν.');
   if ($action==='mark') {
    $s=$pdo->prepare("INSERT INTO wn_manual_invoicing(order_id,status,document_number,document_date,marked_by,marked_at) VALUES (?,'invoiced',?,?,?,NOW()) ON DUPLICATE KEY UPDATE status='invoiced',document_number=VALUES(document_number),document_date=VALUES(document_date),marked_by=VALUES(marked_by),marked_at=NOW()");
    $s->execute([$oid,$number?:null,$date,(int)$_SESSION['uid']]);
   } else {
    $s=$pdo->prepare("UPDATE wn_manual_invoicing SET status='pending',document_number=NULL,document_date=NULL,marked_by=?,marked_at=NOW() WHERE order_id=?");
    $s->execute([(int)$_SESSION['uid'],$oid]);
   }
   audit($pdo,'manual_invoicing_'.($action==='mark'?'marked':'reverted'),(int)$_SESSION['uid'],['order_id'=>$oid,'document_number'=>$action==='mark'?$number:null]);
   $pdo->commit(); header('Location: /admin/invoicing.php?saved=1'); exit;
  } catch(Throwable $e) { if($pdo->inTransaction())$pdo->rollBack(); $error=$e instanceof RuntimeException?$e->getMessage():'Αποτυχία αποθήκευσης.'; }
 }
}
$filter=(string)($_GET['filter']??'pending'); if(!in_array($filter,['pending','invoiced','all'],true))$filter='pending';
$page=max(1,min(100000,(int)($_GET['page']??1)));$per=20;
$where="o.payment_status IN ('paid','settled','test_paid')";
if($filter==='pending')$where.=" AND (mi.status IS NULL OR mi.status='pending')";
if($filter==='invoiced')$where.=" AND mi.status='invoiced'";
$from=' FROM orders o LEFT JOIN users u ON u.id=o.user_id LEFT JOIN wn_manual_invoicing mi ON mi.order_id=o.id ';
$s=$pdo->query('SELECT COUNT(*)'.$from.' WHERE '.$where);$count=(int)$s->fetchColumn();
$pages=max(1,(int)ceil($count/$per));$page=min($page,$pages);$offset=($page-1)*$per;
$s=$pdo->query('SELECT o.id,o.total,o.currency,o.payment_status,o.created_at,u.name,u.email,mi.status invoice_status,mi.document_number,mi.document_date'.$from.' WHERE '.$where.' ORDER BY o.id DESC LIMIT '.$per.' OFFSET '.$offset);$rows=$s->fetchAll(PDO::FETCH_ASSOC);
$pending=(int)$pdo->query("SELECT COUNT(*) FROM orders o LEFT JOIN wn_manual_invoicing mi ON mi.order_id=o.id WHERE o.payment_status IN ('paid','settled','test_paid') AND (mi.status IS NULL OR mi.status='pending')")->fetchColumn();
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Τιμολόγηση | WebNexus</title><link rel="stylesheet" href="/assets/css/webnexus-premium-global.css?v=9.0.0"><link rel="stylesheet" href="/assets/css/wn-invoicing-101.css?v=101"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>

<?php $nav=[['⌂','Επισκόπηση','/admin/'],['♙','Πελάτες','/admin/customers.php'],['▣','Παραγγελίες','/admin/orders.php'],['◉','Πληρωμές','/admin/payments.php'],['▤','Τιμολόγηση','/admin/invoicing.php'],['◎','Domains','/admin/domain-pricing.php'],['▤','Υπηρεσίες','/admin/hosting-packages.php'],['▥','Οικονομικά','/admin/financial-overview.php'],['◷','Ανανεώσεις','/admin/renewals.php'],['♧','HPF Club Sites','/admin/hpf-clubs.php'],['♧','Πάροχοι','/admin/providers.php'],['⚙','Ρυθμίσεις πληρωμών','/admin/payment-settings.php'],['♢','Ειδοποιήσεις','/admin/notifications.php'],['✚','Υγεία συστήματος','/admin/system-health.php'],['⚑','Beta Control','/admin/beta-control.php']]; ?>
<aside class="sidebar"><a class="brand" href="/admin/">Web<span>Nexus</span><small>ADMINISTRATION PORTAL</small></a><nav class="menu" aria-label="Μενού διαχείρισης"><?php foreach($nav as [$icon,$label,$url]): ?><a class="<?= $url==='/admin/invoicing.php'?'active':'' ?>" href="<?=wn_invoice_esc($url)?>"><span class="symbol"><?=wn_invoice_esc($icon)?></span><?=wn_invoice_esc($label)?></a><?php endforeach ?></nav></aside>
<div class="shell"><header class="topbar"><strong>WebNexus · Διαχείριση</strong><div class="topright"><a href="/admin/">Αρχική</a><form method="post" action="/logout.php"><input type="hidden" name="csrf" value="<?=wn_invoice_esc(csrf())?>"><button class="logout" type="submit">Αποσύνδεση ↗</button></form></div></header>
<section class="hero"><div class="eyebrow">WEBNEXUS / ADMIN AREA</div><h1>Παρακολούθηση τιμολόγησης</h1><p>Χειροκίνητη σήμανση παραστατικών που εκδίδεις στην ΑΑΔΕ · Χωρίς διασύνδεση myDATA</p></section>
<main class="content"><div class="wn-invoice-stats"><article class="wn-invoice-stat"><small>ΕΚΚΡΕΜΟΤΗΤΕΣ ΤΙΜΟΛΟΓΗΣΗΣ</small><strong><?= $pending ?></strong><span>Εξοφλημένες παραγγελίες χωρίς σήμανση</span></article><article class="wn-invoice-stat"><small>ΕΜΦΑΝΙΖΟΜΕΝΕΣ ΕΓΓΡΑΦΕΣ</small><strong><?= $count ?></strong><span>Σύμφωνα με το επιλεγμένο φίλτρο</span></article><article class="wn-invoice-stat"><small>ΛΕΙΤΟΥΡΓΙΑ</small><strong class="wn-invoice-safe">SAFE</strong><span>Καμία έκδοση ή διαβίβαση παραστατικού</span></article></div>
<?php if($error):?><p class="wn-invoice-alert"><?=wn_invoice_esc($error)?></p><?php endif;?><?php if(isset($_GET['saved'])):?><p class="wn-invoice-success">Η σήμανση αποθηκεύτηκε επιτυχώς.</p><?php endif;?>
<section class="wn-invoice-card"><div class="wn-invoice-heading"><div><div class="wn-invoice-eyebrow">BILLING OPERATIONS</div><h2>Παραστατικά ΑΑΔΕ</h2><p>Κάθε παραγγελία εμφανίζεται μία φορά. Οι δοκιμαστικές πληρωμές Sandbox περιλαμβάνονται και δεν αποτελούν πραγματικές πωλήσεις.</p></div><nav class="wn-invoice-nav" aria-label="Φίλτρα τιμολόγησης"><a class="<?=$filter==='pending'?'selected':''?>" href="?filter=pending">Μη τιμολογημένα</a><a class="<?=$filter==='invoiced'?'selected':''?>" href="?filter=invoiced">Τιμολογημένα</a><a class="<?=$filter==='all'?'selected':''?>" href="?filter=all">Όλα</a></nav></div>
<div class="wn-invoice-scroll"><table class="wn-invoice-table"><thead><tr><th>Παραγγελία</th><th>Πελάτης</th><th>Ποσό</th><th>Κατάσταση</th><th>Παραστατικό / Ενέργεια</th></tr></thead><tbody>
<?php foreach($rows as $r):$done=$r['invoice_status']==='invoiced';?><tr><td><a class="wn-invoice-link" href="/admin/order.php?id=<?=(int)$r['id']?>">#<?=(int)$r['id']?></a><div class="wn-invoice-muted"><?=wn_invoice_esc($r['created_at'])?></div></td><td><strong><?=wn_invoice_esc($r['name']??'—')?></strong><div class="wn-invoice-muted"><?=wn_invoice_esc($r['email']??'')?></div></td><td><strong><?=number_format((float)$r['total'],2,',','.')?> €</strong></td><td><span class="wn-invoice-badge <?=$done?'done':''?>"><?=$done?'Τιμολογήθηκε':'Μη τιμολογημένο'?></span></td><td><?php if($done):?><div><strong><?=wn_invoice_esc($r['document_number']?:'Χωρίς αριθμό')?></strong> · <?=wn_invoice_esc($r['document_date']??'')?></div><form method="post" class="wn-invoice-form"><input type="hidden" name="csrf" value="<?=wn_invoice_esc(csrf())?>"><input type="hidden" name="order_id" value="<?=(int)$r['id']?>"><input type="hidden" name="action" value="undo"><button class="wn-invoice-btn secondary" onclick="return confirm('Να αναιρεθεί η σήμανση;')">Αναίρεση</button></form><?php else:?><form method="post" class="wn-invoice-form"><input type="hidden" name="csrf" value="<?=wn_invoice_esc(csrf())?>"><input type="hidden" name="order_id" value="<?=(int)$r['id']?>"><input type="hidden" name="action" value="mark"><input class="wn-invoice-input" name="document_number" maxlength="100" placeholder="Αριθμός παραστατικού"><input class="wn-invoice-input" type="date" name="document_date" value="<?=date('Y-m-d')?>" required><button class="wn-invoice-btn">Σήμανση ΟΚ</button></form><?php endif;?></td></tr><?php endforeach;?><?php if(!$rows):?><tr><td colspan="5" class="wn-invoice-empty">Δεν υπάρχουν εγγραφές για αυτό το φίλτρο.</td></tr><?php endif;?></tbody></table></div>
<div class="wn-invoice-pagination"><span>Σύνολο: <?=$count?></span><div><?php if($page>1):?><a href="?filter=<?=wn_invoice_esc($filter)?>&page=<?=$page-1?>">← Προηγούμενη</a><?php endif;?><span><?=$page?> / <?=$pages?></span><?php if($page<$pages):?><a href="?filter=<?=wn_invoice_esc($filter)?>&page=<?=$page+1?>">Επόμενη →</a><?php endif;?></div></div></section></main></div></body></html>
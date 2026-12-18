<?php
require __DIR__.'/../includes/bootstrap.php';require_auth();if(!admin()){http_response_code(403);exit('Forbidden');}
require_once __DIR__.'/../includes/quote-deletion.php';
header('Cache-Control: no-store, private');
$deleteError='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(!verify_csrf())throw new RuntimeException('Η συνεδρία έληξε. Ανανέωσε τη σελίδα.');
  $id=filter_var($_POST['quote_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(($_POST['action']??'')!=='delete_quote'||!$id||!is_string($_POST['confirm_id']??null)||!is_string($_POST['reason']??null))throw new InvalidArgumentException('Μη έγκυρο αίτημα διαγραφής.');
  wn_quote_delete($pdo,(int)$_SESSION['uid'],$id,$_POST['confirm_id'],$_POST['reason']);
  $_SESSION['quote_delete_notice']='Η προσφορά #'.$id.' διαγράφηκε. Η ενέργεια καταγράφηκε στο ιστορικό ελέγχου.';
  header('Location: /admin/quotes.php',true,303);exit;
 }catch(Throwable $exception){
  error_log('Quote deletion failed: '.get_class($exception));
  http_response_code($exception instanceof PDOException?503:422);
  $deleteError=$exception instanceof PDOException?'Η διαγραφή απέτυχε στην αποθήκευση. Δεν ολοκληρώθηκε καμία αλλαγή.':$exception->getMessage();
 }
}
$deleteNotice=$_SESSION['quote_delete_notice']??'';unset($_SESSION['quote_delete_notice']);
try{$pdo->query('SELECT id FROM quotes LIMIT 1');}catch(Throwable $e){header('Location:/migrate.php');exit;}
$rows=$pdo->query("SELECT q.*,u.name,u.email,(SELECT COUNT(*) FROM quote_items i WHERE i.quote_id=q.id) items FROM quotes q JOIN users u ON u.id=q.user_id ORDER BY q.id DESC LIMIT 150")->fetchAll();
$total=count($rows);$sDraft=0;$sOpen=0;$sDone=0;$sCash=0;
foreach($rows as $r){$st=(string)$r['status'];$pm=($r['payment_method']??'online');if($st==='draft')$sDraft++;if(in_array($st,['sent','accepted','awaiting_deposit','deposit_confirmed'],true))$sOpen++;if($st==='converted')$sDone++;if($pm==='cash')$sCash++;}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Προσφορές | WebNexus</title><link rel="stylesheet" href="/assets/css/webnexus-v2.css?v=0.4.0-beta-r20.7.1"><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"><link rel="stylesheet" href="/assets/css/wn-customers-premium.css?v=5"></head><body class="security-page wn-admin-customers">
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<header class="security-top"><img src="/assets/img/webnexus-logo-official.png" alt="WebNexus"><a href="/">← Dashboard</a></header>
<main class="security-content beta-content wn-cust-app">
<header class="wn-cust-head"><div class="wn-cust-head-text"><div class="eyebrow"><span></span> SALES · ΠΡΟΣΦΟΡΕΣ</div><h1>Προσφορές</h1><p class="security-lead">Δημιούργησε και στείλε προσφορές από το Portal. Ο πελάτης αποδέχεται ηλεκτρονικά και πληρώνει με κάρτα (Revolut), μετρητά ή τραπεζική κατάθεση.</p></div><div class="wn-cust-head-action"><a class="wn-cust-btn" href="/admin/quote-new.php">+ Νέα προσφορά</a></div></header>
<?php if($deleteError!==''):?><div class="alert" role="alert"><?=e($deleteError)?></div><?php endif;?>
<?php if($deleteNotice!==''):?><div class="security-ok" role="status"><?=e($deleteNotice)?></div><?php endif;?>
<section class="wn-cust-stats" aria-label="Σύνοψη προσφορών"><article class="wn-cust-stat"><span class="wn-cust-stat-ico" aria-hidden="true">📄</span><div><strong><?=$total?></strong><small>Σύνολο προσφορών</small></div></article><article class="wn-cust-stat"><span class="wn-cust-stat-ico" aria-hidden="true">✏️</span><div><strong><?=$sDraft?></strong><small>Πρόχειρα</small></div></article><article class="wn-cust-stat"><span class="wn-cust-stat-ico" aria-hidden="true">📨</span><div><strong><?=$sOpen?></strong><small>Σε εκκρεμότητα</small></div></article><article class="wn-cust-stat"><span class="wn-cust-stat-ico" aria-hidden="true">✅</span><div><strong><?=$sDone?></strong><small>Ολοκληρωμένες</small></div></article></section>
<section class="wn-cust-panel"><div class="wn-cust-toolbar"><div><h2>Προσφορές</h2><span class="wn-cust-count" id="wn-cust-count"><?=$total?></span></div><input type="search" id="wn-cust-search" class="wn-cust-search" placeholder="Αναζήτηση: αριθμός, πελάτης, email, κατάσταση…" autocomplete="off" aria-label="Αναζήτηση προσφορών"></div>
<div class="wn-admin-customer-table"><table><thead><tr><th>Προσφορά</th><th>Πελάτης</th><th>Γραμμές</th><th>Σύνολο</th><th>Κατάσταση</th><th>Ισχύει έως</th><th>Ενέργειες</th></tr></thead><tbody id="wn-cust-rows">
<?php foreach($rows as $r):$st=(string)$r['status'];$stLabel=strtoupper(str_replace('_',' ',$st));$search=mb_strtolower(trim(($r['quote_number']??'').' '.$r['name'].' '.$r['email'].' '.$stLabel.' '.($r['payment_method']??'online')),'UTF-8');?><tr data-search="<?=e($search)?>"><td><a class="r17-link" href="/admin/quote.php?id=<?=(int)$r['id']?>"><strong><?=e($r['quote_number']?:('#'.$r['id']))?></strong></a><small><?=e($r['created_at'])?></small></td>
<td><strong><?=e($r['name'])?></strong><small><?=e($r['email'])?></small></td><td><?=(int)$r['items']?></td><td><strong><?=number_format((float)$r['total_gross'],2,',','.')?> €</strong><small>VAT incl.</small></td>
<td><span class="wn-cust-badge is-<?=e($st)?>"><?=e($stLabel)?></span><?php if(($r['payment_method']??'online')==='cash'):?><small>Μετρητά · η αποδοχή δεν είναι είσπραξη</small><?php endif;?></td><td><?=e($r['valid_until']?:'—')?></td>
<td><?php if(wn_quote_can_delete($r)):?><details><summary>Διαγραφή</summary>
<p>Οριστική διαγραφή προσφοράς #<?=(int)$r['id']?> και των γραμμών της. Ο παλιός σύνδεσμος παύει να λειτουργεί. Η ενέργεια καταγράφεται στο audit.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="delete_quote"><input type="hidden" name="quote_id" value="<?=(int)$r['id']?>">
<label>Γράψε τον αριθμό <?=(int)$r['id']?> <input name="confirm_id" inputmode="numeric" required pattern="<?=(int)$r['id']?>"></label>
<label>Αιτία διαγραφής <input name="reason" required minlength="5" maxlength="500" placeholder="Π.χ. λανθασμένη καταχώριση"></label>
<button type="submit">Οριστική διαγραφή</button></form></details>
<?php else:?><small>Προστατευμένη προσφορά</small><?php endif;?></td></tr><?php endforeach;?>
<?php if(!$rows):?><tr><td colspan="7">Δεν υπάρχουν προσφορές ακόμη.</td></tr><?php endif;?>
</tbody></table></div><div class="wn-cust-empty" id="wn-cust-empty" hidden>Δεν βρέθηκαν προσφορές για την αναζήτησή σας.</div></section>
</main>
<script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script><script defer src="/assets/js/wn-customers-premium.js?v=4"></script></body></html>
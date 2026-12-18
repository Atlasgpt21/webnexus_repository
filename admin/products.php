<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';require_auth();if(!admin()){http_response_code(403);exit('Forbidden');}
require_once __DIR__.'/../includes/wn-products.php';
header('Cache-Control: no-store, private');
try{
  $msg='';$good=false;
try{wn_products_ensure_schema();}catch(Throwable $e){$msg='Ο κατάλογος προϊόντων δεν είναι διαθέσιμος: '.$e->getMessage();}
if($_SERVER['REQUEST_METHOD']==='POST'){
  if(!verify_csrf())$msg='Η συνεδρία έληξε. Ανανέωσε τη σελίδα.';
  else try{
    if((string)($_POST['action']??'')==='delete'){
      wn_product_delete((int)($_POST['id']??0));
      header('Location: /admin/products.php?deleted=1',true,303);exit;
    }
    wn_product_save((int)$_SESSION['uid'],$_POST);
    header('Location: /admin/products.php?saved=1',true,303);exit;
  }catch(Throwable $e){ error_log('Products save failed: '.get_class($e).': '.$e->getMessage().' in '.$e->getFile().':'.$e->getLine()); $msg='Σφάλμα: '.htmlspecialchars($e->getMessage(),ENT_QUOTES,'UTF-8');}
}
$notice='';
if(isset($_GET['saved']))$notice='Το προϊόν αποθηκεύτηκε.';
if(isset($_GET['deleted']))$notice='Το προϊόν διαγράφηκε.';
$editId=(int)($_GET['edit']??0);
$edit=$editId>0?wn_products_find($editId):null;
$products=wn_products_all(false);
$cur=['id'=>0,'name'=>'','description'=>'','category'=>'service','price_gross'=>'','vat_pct'=>'24','billing_type'=>'one_off','billing_interval_months'=>'12','active'=>1,'sort_order'=>100];
if(is_array($edit))$cur=array_merge($cur,$edit);
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Προϊόντα | WebNexus</title><link rel="stylesheet" href="/assets/css/webnexus-v2.css?v=0.4.0-beta-r20.7.1"><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"><link rel="stylesheet" href="/assets/css/wn-customers-premium.css?v=5"></head><body class="security-page wn-admin-customers">
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<header class="security-top"><img src="/assets/img/webnexus-logo-official.png" alt="WebNexus"><a href="/admin/quotes.php">← Προσφορές</a></header><main class="security-content beta-content wn-cust-app">
<header class="wn-cust-head"><div class="wn-cust-head-text"><div class="eyebrow"><span></span> SALES · ΚΑΤΑΛΟΓΟΣ</div><h1>Προϊόντα προσφορών</h1><p class="security-lead">Ο κατάλογος εμφανίζεται στον οδηγό δημιουργίας προσφοράς. Επίλεξε προϊόν για αυτόματη συμπλήρωση περιγραφής, τιμής και τύπου χρέωσης.</p></div></header>
<?php if($msg!==''):?><div class="<?=$good?'security-ok':'alert'?>" role="<?=$good?'status':'alert'?>"><?=e($msg)?></div><?php endif;?>
<?php if($notice!==''):?><div class="security-ok" role="status"><?=e($notice)?></div><?php endif;?>
<section class="wn-cust-panel"><div class="wn-cust-toolbar"><div><h2><?=$editId>0?'Επεξεργασία προϊόντος':'Νέο προϊόν'?></h2></div></div><form method="post"><div class="wn-cust-form"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><?php if($editId>0):?><input type="hidden" name="id" value="<?=$editId?>"><?php endif;?>
<label class="wn-cust-full">Όνομα προϊόντος<span>π.χ. Πακέτο ΙΚΕ (SaaS) ή Συνδρομή ClubPilot.</span><input name="name" required maxlength="190" value="<?=e((string)$cur['name'])?>"></label>
<label class="wn-cust-full">Περιγραφή (προαιρετικό)<span>Συμπληρώνεται αυτόματα στην περιγραφή της γραμμής.</span><textarea name="description"><?=e((string)$cur['description'])?></textarea></label>
<label>Κατηγορία<span>saas / subscription / service…</span><input name="category" maxlength="60" value="<?=e((string)$cur['category'])?>"></label>
<label>Τιμή με ΦΠΑ (€)<span>Η προτεινόμενη λιανική τιμή ανά μονάδα.</span><input name="price_gross" inputmode="decimal" value="<?=e((string)$cur['price_gross'])?>"></label>
<label>ΦΠΑ (%)<span>24 για υπηρεσίες, 0 όπου δεν εφαρμόζεται.</span><input name="vat_pct" inputmode="decimal" value="<?=e((string)$cur['vat_pct'])?>"></label>
<label>Τύπος χρέωσης<span>one_off ή recurring (συνδρομή).</span><select name="billing_type" id="wn-billing-type"><option value="one_off" <?=$cur['billing_type']==='one_off'?'selected':''?>>One-off</option><option value="recurring" <?=$cur['billing_type']==='recurring'?'selected':''?>>Recurring (συνδρομή)</option></select></label>
<div id="wn-billing-interval-wrap"<?= $cur['billing_type']!=='recurring' ? ' class="wn-hidden"' : '' ?>><label>Κύκλος (μήνες)<span>Για recurring: π.χ. 12 για ετήσια, 1 για μηνιαία.</span><input name="billing_interval_months" type="number" min="1" max="120" value="<?=e((string)$cur['billing_interval_months'])?>"></label></div>
<label>Σειρά<span>Μικρότερος αριθμός = πιο πάνω.</span><input name="sort_order" type="number" value="<?=e((string)$cur['sort_order'])?>"></label>
<label class="wn-cust-full wn-cust-check"><input type="checkbox" name="active" value="1" <?=!empty($cur['active'])?'checked':''?>> Ενεργό (ορατό στην προσφορά)</label>
<div class="wn-cust-form-actions wn-cust-full"><a class="wn-cust-btn secondary" href="/admin/products.php">Καθαρισμός</a><button class="wn-cust-btn" type="submit">Αποθήκευση προϊόντος →</button></div>
</div></form></section>
<section class="wn-cust-panel"><div class="wn-cust-toolbar"><div><h2>Κατάλογος</h2><span class="wn-cust-count" id="wn-cust-count"><?=count($products)?></span></div><input type="search" id="wn-cust-search" class="wn-cust-search" placeholder="Αναζήτηση προϊόντος…" autocomplete="off" aria-label="Αναζήτηση προϊόντων"></div>
<div class="wn-admin-customer-table"><table><thead><tr><th>Προϊόν</th><th>Κατηγορία</th><th>Τιμή</th><th>Χρέωση</th><th>Κατάσταση</th><th>Ενέργειες</th></tr></thead><tbody id="wn-cust-rows">
<?php foreach($products as $p):$search=mb_strtolower(trim(($p['name']??'').' '.($p['category']??'')),'UTF-8');?><tr data-search="<?=e($search)?>"><td><strong><?=e($p['name'])?></strong><?php if(!empty($p['description'])):?><small><?=e($p['description'])?></small><?php endif;?></td><td><?=e($p['category']?:'—')?></td><td><strong><?=number_format((float)$p['price_gross'],2,',','.')?> €</strong><small>ΦΠΑ <?=e(rtrim(rtrim(number_format((float)$p['vat_pct'],2,',',''),'0'),','))?>%</small></td><td><?=($p['billing_type']==='recurring'?'Recurring · '.(int)$p['billing_interval_months'].' μήνες':'One-off')?></td><td><?php if(!empty($p['active'])):?><span class="wn-cust-badge is-converted">Ενεργό</span><?php else:?><span class="wn-cust-badge is-draft">Ανενεργό</span><?php endif;?></td><td><span class="wnp-actions"><a class="r17-link" href="/admin/products.php?edit=<?=(int)$p['id']?>"><strong>Επεξεργασία</strong></a><form method="post" class="wnp-del"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?=(int)$p['id']?>"><button type="submit" class="wn-cust-del" data-confirm="Οριστική διαγραφή του προϊόντος «<?=e($p['name'])?>»;">Διαγραφή</button></form></span></td></tr><?php endforeach;?>
<?php if(!$products):?><tr><td colspan="6">Δεν υπάρχουν προϊόντα. Πρόσθεσε το πρώτο από τη φόρμα.</td></tr><?php endif;?>
</tbody></table></div><div class="wn-cust-empty" id="wn-cust-empty" hidden>Δεν βρέθηκαν προϊόντα.</div></section>
</main>
<script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script><script defer src="/assets/js/wn-customers-premium.js?v=4"></script></body></html>
<?php }catch(Throwable $e){ http_response_code(500); echo '<pre>Σφάλμα: '.htmlspecialchars($e->getMessage(),ENT_QUOTES,'UTF-8').' in '.$e->getFile().':'.$e->getLine().'</pre>'; exit; } ?>
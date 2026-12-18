<?php
require __DIR__.'/../includes/bootstrap.php';require_auth();if(!admin()){http_response_code(403);exit('Forbidden');}
require_once __DIR__.'/../includes/wn-products.php';
global $pdo;
try{
$msg='';
$cashAvailable=wn_offer_cash_ready($pdo);
$customers=$pdo->query("SELECT u.id,u.name,u.email,p.company_name FROM users u LEFT JOIN customer_profiles p ON p.user_id=u.id WHERE u.role='client' AND u.status='active' ORDER BY COALESCE(NULLIF(p.company_name,''),u.name),u.name")->fetchAll();
$catalogProducts=wn_products_all(true);
$newMode=(string)($_POST['customer_mode']??'existing')==='new';
$cid=(int)($_POST['customer_id']??0);
if($_SERVER['REQUEST_METHOD']==='POST'){
 if(!verify_csrf())$msg='Security validation failed.';else try{
  $newMode=(string)($_POST['customer_mode']??'existing')==='new';
  if($newMode){
    $name=trim((string)($_POST['new_name']??''));$email=strtolower(trim((string)($_POST['new_email']??'')));$company=trim((string)($_POST['new_company']??''));$tax=trim((string)($_POST['new_tax_id']??''));$phone=trim((string)($_POST['new_phone']??''));
    if($name===''||$email===''||!filter_var($email,FILTER_VALIDATE_EMAIL))throw new RuntimeException('Συμπλήρωσε όνομα και έγκυρο email για τον νέο πελάτη.');
    $s=$pdo->prepare('SELECT id FROM users WHERE email=? LIMIT 1');$s->execute([$email]);if($s->fetchColumn())throw new RuntimeException('Υπάρχει ήδη λογαριασμός με αυτό το email.');
    $tempPlain=bin2hex(random_bytes(32));$hash=password_hash($tempPlain,defined('PASSWORD_ARGON2ID')?PASSWORD_ARGON2ID:PASSWORD_DEFAULT);
    $pdo->prepare("INSERT INTO users(name,email,password_hash,role,status,created_at) VALUES(?,?,?,'client','active',NOW())")->execute([$name,$email,$hash]);$cid=(int)$pdo->lastInsertId();
    $ctype=empty($tax)?'individual':'business';$pdo->prepare("INSERT INTO customer_profiles(user_id,customer_type,company_name,tax_id,phone) VALUES(?,?,?,?,?)")->execute([$cid,$ctype,$company?:null,$tax?:null,$phone?:null]);
    $_SESSION['wn_quote_new_customer']=['name'=>$name,'email'=>$email,'temp_pass'=>$tempPlain];
  }else{
    $cid=(int)($_POST['customer_id']??0);$s=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='client' AND status='active'");$s->execute([$cid]);if(!$s->fetch())throw new RuntimeException('Επίλεξε έναν ενεργό πελάτη.');
  }
  $valid=trim((string)($_POST['valid_until']??''))?:date('Y-m-d',strtotime('+15 days'));
  $notes=trim((string)($_POST['notes']??''));$token=bin2hex(random_bytes(32));
  $method=$_POST['payment_method']??'online';
  if(!in_array($method,['online','cash'],true)||($method==='cash'&&!$cashAvailable))throw new RuntimeException('Ο τρόπος πληρωμής δεν είναι διαθέσιμος. Εγκατάστησε την επέκταση μετρητών από τις προσφορές ιστοσελίδας.');
  $pdo->beginTransaction();
  $pdo->prepare("INSERT INTO quotes(user_id,created_by,status,valid_until,notes,public_token) VALUES(?,?,'draft',?,?,?)")->execute([$cid,(int)$_SESSION['uid'],$valid,$notes?:null,$token]);
  $id=(int)$pdo->lastInsertId();
  if($method==='cash')$pdo->prepare("UPDATE quotes SET payment_method='cash' WHERE id=?")->execute([$id]);
  $pidArr=$_POST['product_id']??[];$qtyArr=$_POST['quantity']??[];$sort=100;$added=0;
  if(is_array($pidArr)){foreach($pidArr as $idx=>$pidRaw){$pid=(int)$pidRaw;if($pid<=0)continue;$prod=wn_products_find($pid);if(!$prod||empty($prod['active']))throw new RuntimeException('Το επιλεγμένο προϊόν δεν είναι διαθέσιμο (ενδέχεται να έχει απενεργοποιηθεί).');$qraw=is_array($qtyArr)?($qtyArr[$idx]??'1'):'1';$qty=max(.01,(float)str_replace(',','.',(string)$qraw));$vat=(float)$prod['vat_pct'];if($vat<0||$vat>100)$vat=24;$gross=(float)$prod['price_gross'];if($gross<0)throw new RuntimeException('Μη έγκυρη τιμή προϊόντος.');$net=$vat>0?round($gross/(1+$vat/100),2):$gross;$va=round($gross-$net,2);$billing=($prod['billing_type']??'one_off')==='recurring'?'recurring':'one_off';$interval=$billing==='recurring'?max(1,(int)$prod['billing_interval_months']):null;$desc=$prod['name'].(!empty($prod['description'])?' — '.$prod['description']:'');$pdo->prepare('INSERT INTO quote_items(quote_id,item_type,description,quantity,billing_type,billing_interval_months,catalog_unit_gross,unit_gross,unit_net,vat_pct,vat_amount,provider_cost,sort_order) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$id,'custom_service',$desc,$qty,$billing,$interval,(float)$prod['price_gross'],$gross,$net,$vat,$va,0,$sort]);$sort++;$added++;}if($added>0){wn_quote_recalc($pdo,$id);wn_quote_event($pdo,$id,'item_added',(int)$_SESSION['uid'],['type'=>'catalog_products','count'=>$added]);}}
  $num=wn_quote_num($id);$pdo->prepare('UPDATE quotes SET quote_number=? WHERE id=?')->execute([$num,$id]);wn_quote_event($pdo,$id,'created',(int)$_SESSION['uid']);audit($pdo,'quote.created',(int)$_SESSION['uid'],['quote_id'=>$id,'number'=>$num]);$pdo->commit();header('Location:/admin/quote.php?id='.$id);exit;
 }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();$msg=$e->getMessage();}
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Νέα προσφορά | WebNexus</title><link rel="stylesheet" href="/assets/css/webnexus-v2.css?v=0.4.0-beta-r20.7.1"><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"><link rel="stylesheet" href="/assets/css/wn-customers-premium.css?v=5"></head><body class="security-page wn-admin-customers">
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<header class="security-top"><img src="/assets/img/webnexus-logo-official.png" alt="WebNexus"><a href="/admin/quotes.php">← Προσφορές</a></header><main class="security-content beta-content wn-cust-app">
<header class="wn-cust-head"><div class="wn-cust-head-text"><div class="eyebrow"><span></span> ΝΕΑ ΕΜΠΟΡΙΚΗ ΠΡΟΣΦΟΡΑ</div><h1>Νέα προσφορά</h1><p class="security-lead">Ξεκίνα με τον πελάτη και την ισχύ της προσφοράς. Προϊόντα, υπηρεσίες και τιμές προστίθενται στο επόμενο βήμα.</p></div></header>
<?php if($msg):?><div class="alert"><?=e($msg)?></div><?php endif;?>
<section class="wn-cust-panel"><form method="post"><div class="wn-cust-form"><input type="hidden" name="csrf" value="<?=e(csrf())?>">
<label>Τρόπος πληρωμής<span>Πώς θα πληρώσει ο πελάτης κατά την αποδοχή.</span><select name="payment_method"><option value="online">Κάρτα (Revolut) / Τραπεζική κατάθεση</option><option value="cash" <?=$cashAvailable?'':'disabled'?>>Μετρητά — καταχώριση είσπραξης από τον διαχειριστή</option></select></label>
<label class="wn-cust-full">Πελάτης<span>Ο πελάτης της προσφοράς. Αν δεν υπάρχει ακόμα στον portal, θα δημιουργηθεί λογαριασμός με προσωρινό κωδικό που θα σου εμφανιστεί μία φορά.</span>
<label style="display:inline-flex;align-items:center;gap:6px;margin-right:18px"><input type="radio" name="customer_mode" value="existing" <?=(!$newMode)?'checked':''?>> Υπάρχων πελάτης</label><label style="display:inline-flex;align-items:center;gap:6px"><input type="radio" name="customer_mode" value="new" <?=$newMode?'checked':''?>> Νέος πελάτης (δεν έχει λογαριασμό)</label></label>
<div class="wn-cust-full" id="wn-customer-existing-wrap"><label>Υπάρχων πελάτης<span>Επιλέξε από τους καταχωρημένους πελάτες του portal.</span><select name="customer_id"><option value="">Επίλεξε πελάτη…</option><?php foreach($customers as $c):?><option value="<?=$c['id']?>" <?=$cid==$c['id']?'selected':''?>><?=e(($c['company_name']?:$c['name']).' · '.$c['email'])?></option><?php endforeach;?></select></label></div>
<div class="wn-cust-full wn-new-customer-wrap" id="wn-new-customer-wrap"><label>Όνομα πελάτη<span>Ονοματεπώνυμο ή επωνυμία.</span><input name="new_name" value="<?=e($_POST['new_name']??'')?>"></label>
<label>Email πελάτη<span>Η προσφορά και η επικοινωνία θα στέλλονται εδώ.</span><input name="new_email" type="email" value="<?=e($_POST['new_email']??'')?>"></label>
<label>Επωνυμία / Εταιρεία<span>Προαιρετικό.</span><input name="new_company" value="<?=e($_POST['new_company']??'')?>"></label>
<label>ΑΦΜ<span>Προαιρετικό (αν υπάρχει → επιχειρηματικός πελάτης).</span><div style="display:flex;gap:6px"><input name="new_tax_id" value="<?=e($_POST['new_tax_id']??'')?>"><button type="button" class="wn-cust-btn" id="wn-aade-lookup" style="padding:9px 12px">ΑΑΔΕ</button></div><small id="wn-aade-status" style="color:#6b7a93;font-size:11.5px"></small></label>
<label>Τηλέφωνο<span>Προαιρετικό.</span><input name="new_phone" value="<?=e($_POST['new_phone']??'')?>"></label>
</div>
<div class="wn-cust-full wnp-wrap"><label>Προϊόντα προσφοράς<span>Πρόσθεσε ένα ή περισσότερα προϊόντα (π.χ. WEBNEXUS ΙΚΕ + τη μηνιαία του συνδρομή, ή άλλο προϊόν + μηνιαία συνδρομή).</span></label>
<div class="wnp-list" id="wnp-list">
<div class="wnp-row"><select name="product_id[]" class="wnp-product" required><option value="">— Επίλεξε προϊόν —</option><?php foreach($catalogProducts as $p):?><option value="<?=$p['id']?>"><?=e($p['name'])?><?php if(($p['billing_type']??'')==='recurring'):?> · <?=(int)$p['billing_interval_months']?> μήνες<?php endif;?> · <?=number_format((float)$p['price_gross'],2,',','.')?> €</option><?php endforeach;?></select><input name="quantity[]" class="wnp-qty" type="number" min="0.01" step="0.01" value="1" aria-label="Ποσότητα"><button type="button" class="wnp-remove" aria-label="Αφαίρεση">Αφαίρεση</button></div>
</div>
<button type="button" class="wn-cust-btn secondary wnp-add" id="wnp-add">+ Προσθήκη προϊόντος</button>
</div>
<label>Ισχύει έως<span>Προεπιλογή: 15 ημέρες.</span><input type="date" name="valid_until" value="<?=date('Y-m-d',strtotime('+15 days'))?>"></label>
<label class="wn-cust-full">Σημειώσεις / όροι προσφοράς<span>Προαιρετικά: scope, χρόνος παράδοσης, τρόπος πληρωμής ή ειδικοί όροι. Θα εμφανίζονται στην προσφορά.</span><textarea name="notes" placeholder="π.χ. Η προσφορά περιλαμβάνει σχεδιασμό, ανάπτυξη και παράδοση της ιστοσελίδας…"></textarea></label>
<div class="wn-cust-hint wn-cust-full"><b>Οι τιμές παραμένουν πλήρως επεξεργάσιμες.</b>Για Hosting το Portal προτείνει την τρέχουσα τιμή καταλόγου. Μπορείς να ορίσεις οποιαδήποτε τελική τιμή για τη συγκεκριμένη προσφορά χωρίς να αλλάζει ο δημόσιος τιμοκατάλογος. (Τα domains δεν περιλαμβάνονται σε προσφορά — ο πελάτης τα παραγγέλνει από το Domain Store με κάρτα.)</div>
<div class="wn-cust-form-actions wn-cust-full"><a class="wn-cust-btn secondary" href="/admin/quotes.php">Ακύρωση</a><button class="wn-cust-btn" type="submit">Δημιουργία & άνοιγμα →</button></div>
</div></form></section></main><script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script><script defer src="/assets/js/wn-quote-new.js?v=3"></script></body></html>
<?php }catch(Throwable $e){ http_response_code(500); echo '<pre>Σφάλμα: '.htmlspecialchars($e->getMessage(),ENT_QUOTES,'UTF-8').' in '.$e->getFile().':'.$e->getLine().'</pre>'; exit; } ?>
<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';require_auth();if(!admin()){http_response_code(403);exit('Forbidden');}
ob_start();
try {
require_once __DIR__.'/../includes/admin-customer-create.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
try{$pdo->query('SELECT vat_verified FROM customer_profiles LIMIT 1');}catch(Throwable $e){header('Location: /migrate.php');exit;}
$msg='';$good=false;$createdId=0;
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
 if(!verify_csrf())$msg='Η συνεδρία έληξε. Ανανέωσε τη σελίδα.';
 else try{
  $createdId=wn_admin_customer_create($pdo,(int)$_SESSION['uid']);
  $_SESSION['wn_admin_customer_created']=$createdId;
  header('Location: /admin/customers.php',true,303);exit;
 }catch(Throwable $e){
  error_log('WN admin customer creation failed: '.get_class($e));
  $msg=$e instanceof RuntimeException && !($e instanceof PDOException)
   ?$e->getMessage():'Ο πελάτης δεν δημιουργήθηκε. Ελέγξτε τα server logs και την εγκατάσταση Customer 360.';
 }
}
if(isset($_SESSION['wn_admin_customer_created'])){
 $createdId=(int)$_SESSION['wn_admin_customer_created'];unset($_SESSION['wn_admin_customer_created']);
 $good=true;$msg='Ο πελάτης δημιουργήθηκε με πλήρη στοιχεία. Δεν έγινε κατοχύρωση, χρέωση ή δημιουργία επαφής στην IPHOST.';
}
$c=array_fill_keys(['name','email','company_name','tax_id','tax_office','legal_form','billing_address','billing_number','billing_city','billing_postcode','billing_region',
 'ip_contact_first','ip_contact_last','ip_trade_name','ip_occupation'],'');
$c['customer_type']='individual';$c['country_code']='GR';
if(!$good && (($_SERVER['REQUEST_METHOD']??'GET')==='POST')){
 foreach($c as $key=>$value)if(is_string($_POST[$key]??null))$c[$key]=$_POST[$key];
 if(!in_array($c['customer_type'],['individual','business'],true))$c['customer_type']='individual';
 foreach(['telephones','mobiles','faxes'] as $kind){
  $raw=is_string($_POST['ip_'.$kind]??null)?$_POST['ip_'.$kind]:'';
  $c['ip_'.$kind.'_json']=json_encode(preg_split('/[\r\n,;]+/u',$raw,-1,PREG_SPLIT_NO_EMPTY)?:[],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
 }
}
$rows=$pdo->query("SELECT u.id,u.name,u.email,u.status,p.customer_type,p.company_name,p.tax_id,p.phone,p.country_code,p.vat_verified,p.vat_verified_source,(SELECT COUNT(*) FROM orders o WHERE o.user_id=u.id) order_count,(SELECT COUNT(*) FROM invoices i WHERE i.user_id=u.id) invoice_count FROM users u LEFT JOIN customer_profiles p ON p.user_id=u.id WHERE u.role='client' ORDER BY u.id DESC LIMIT 200")->fetchAll();
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Customers | WebNexus</title><link rel="stylesheet" href="/assets/css/webnexus-v2.css?v=0.4.0-beta-r18.2"><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/wn-customer360-v25.css?v=25"><link rel="stylesheet" href="/assets/wn-customer360-v28.css?v=28"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"><link rel="stylesheet" href="/assets/css/admin-customer-create.css?v=20261029-1"><link rel="stylesheet" href="/assets/css/wn-customers-premium.css?v=5"></head><body class="security-page wn-admin-customers">
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<header class="security-top"><img src="/assets/img/webnexus-logo-official.png" alt="WebNexus"><a href="/">← Dashboard</a></header>
<?php $total=count($rows);$biz=0;$verified=0;$withOrders=0;foreach($rows as $r){if(($r['customer_type']??'')==='business')$biz++;if(!empty($r['vat_verified']))$verified++;if((int)($r['order_count']??0)>0)$withOrders++;}?>
<main class="security-content beta-content wn-cust-app">
<header class="wn-cust-head"><div class="wn-cust-head-text"><div class="eyebrow"><span></span> CRM · CUSTOMER 360</div><h1>Πελάτες</h1><p class="security-lead">Πλήρη στοιχεία πελάτη, επικοινωνίας και τιμολόγησης, με επαλήθευση ΑΑΔΕ για ελληνικές επιχειρήσεις.</p></div><div class="wn-cust-head-action"><button type="button" id="wn-customer-create-toggle" class="wn-cust-btn" data-label="+ Νέος πελάτης" aria-expanded="false" aria-controls="wn-customer-create">+ Νέος πελάτης</button></div></header>
<?php if($msg):?><div class="<?=$good?'security-ok':'alert'?>" role="<?=$good?'status':'alert'?>"><?=e($msg)?>
<?php if($createdId):?><p><a href="/admin/customer.php?id=<?=$createdId?>">Άνοιγμα νέου πελάτη #<?=$createdId?></a> · <a href="/customer-recover.php">Ανάκτηση / ορισμός κωδικού από τον πελάτη</a></p><?php endif;?></div><?php endif;?>
<section class="wn-cust-stats" aria-label="Σύνοψη πελατών"><article class="wn-cust-stat"><span class="wn-cust-stat-ico" aria-hidden="true">👥</span><div><strong><?=$total?></strong><small>Σύνολο πελατών</small></div></article><article class="wn-cust-stat"><span class="wn-cust-stat-ico" aria-hidden="true">🏢</span><div><strong><?=$biz?></strong><small>Εταιρείες</small></div></article><article class="wn-cust-stat"><span class="wn-cust-stat-ico" aria-hidden="true">✅</span><div><strong><?=$verified?></strong><small>Επαληθευμένοι (ΑΑΔΕ)</small></div></article><article class="wn-cust-stat"><span class="wn-cust-stat-ico" aria-hidden="true">🛒</span><div><strong><?=$withOrders?></strong><small>Με παραγγελίες</small></div></article></section>
<section class="wn22-card wn-cust-create" id="wn-customer-create"<?php if(!($msg && !$good)):?> hidden<?php endif;?>><div class="wn22-hero"><small>NEW CUSTOMER · ADMIN</small><h2>Δημιουργία πελάτη</h2><p>Τα ίδια πλήρη πεδία με την εγγραφή πελάτη, χωρίς δεύτερη καταχώριση.</p></div>
<?php wn_customer_editor($c,0,false,true);?></section>
<section class="wn-cust-panel"><div class="wn-cust-toolbar"><div><h2>Καταχωρισμένοι πελάτες</h2><span class="wn-cust-count" id="wn-cust-count"><?=$total?></span></div><input type="search" id="wn-cust-search" class="wn-cust-search" placeholder="Αναζήτηση: όνομα, email, ΑΦΜ, εταιρεία…" autocomplete="off" aria-label="Αναζήτηση πελατών"></div>
<div class="wn-admin-customer-table"><table><thead><tr><th>Customer</th><th>Type</th><th>VAT / Billing</th><th>Orders</th><th>Invoices</th><th>Status</th></tr></thead><tbody id="wn-cust-rows">
<?php foreach($rows as $r):$search=mb_strtolower(trim(($r['name']??'').' '.($r['email']??'').' '.($r['tax_id']??'').' '.($r['company_name']??'')),'UTF-8');?><tr data-search="<?=e($search)?>"><td><a class="r17-link" href="/admin/customer.php?id=<?=(int)$r['id']?>"><strong><?=e($r['name'])?></strong></a><small><?=e($r['email'])?><?=!empty($r['phone'])?' · '.e($r['phone']):''?></small></td><td><?=e(ucfirst($r['customer_type']??'—'))?><?=!empty($r['company_name'])?'<small>'.e($r['company_name']).'</small>':''?></td><td><?=e($r['tax_id']??'—')?><?php if($r['vat_verified']):?><small class="r17-ok">✓ Verified · <?=e(strtoupper((string)$r['vat_verified_source']))?></small><?php else:?><small>Not verified</small><?php endif;?></td><td><?=(int)$r['order_count']?></td><td><?=(int)$r['invoice_count']?></td><td><span class="r17-status status-<?=e($r['status'])?>"><?=e(wn_status_label($r['status']))?></span></td></tr><?php endforeach;?>
</tbody></table></div><div class="wn-cust-empty" id="wn-cust-empty" hidden>Δεν βρέθηκαν πελάτες για την αναζήτησή σας.</div></section>
</main><script defer src="/assets/wn-customer360-v28.js?v=31"></script><script defer src="/assets/js/wn-customers-premium.js?v=4"></script></body></html>
<?php
ob_end_flush();
}catch(Throwable $failure){
 ob_end_clean();
 http_response_code(500);
 header('Content-Type: text/html; charset=utf-8');
 header('Cache-Control: no-store, private');
 $reference=strtoupper(bin2hex(random_bytes(4)));
 $details=['reference'=>$reference,'type'=>get_class($failure),'file'=>basename($failure->getFile()),'line'=>$failure->getLine()];
 $required=['includes/admin-customer-create.php','includes/wn-customer360-shared.php','includes/wn-iphost-auto-sync.php','includes/iphost-domain.php','includes/iphost-contact-payload.php','data/iphost-countries-reference.json'];
 $details['missing_files']=[];
 foreach($required as $file)if(!is_file(dirname(__DIR__).'/'.$file))$details['missing_files'][]=$file;
 if($failure instanceof PDOException)$details['sqlstate']=(string)$failure->getCode();
 error_log('WN admin customers failure '.json_encode($details,JSON_UNESCAPED_SLASHES));
 echo '<!doctype html><html lang="el"><meta charset="utf-8"><title>Έλεγχος εγκατάστασης πελατών</title><h1>Η σελίδα πελατών δεν φορτώθηκε</h1><p>Διαγνωστικά διαθέσιμα μόνο σε συνδεδεμένο διαχειριστή. Στείλε τον παρακάτω κωδικό και τα στοιχεία ελέγχου. Δεν εμφανίζονται δεδομένα πελατών ή διαπιστευτήρια.</p><pre>'.
  htmlspecialchars(json_encode($details,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').
  '</pre><p><a href="/admin/">Επιστροφή στη διαχείριση</a></p></html>';
}
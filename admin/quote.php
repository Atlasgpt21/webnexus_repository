<?php
require __DIR__.'/../includes/bootstrap.php';require_auth();if(!admin()){http_response_code(403);exit('Forbidden');}require_once __DIR__.'/../includes/wn-products.php';
try{
$id=(int)($_GET['id']??$_POST['id']??0);$msg='';$good=false;
function q_price(PDO $pdo,string $type,string $ref,int $pkg):array{if($type==='hosting'){$s=$pdo->prepare('SELECT id,name,provider_package,price_monthly,provider_cost_monthly,vat_pct FROM hosting_packages WHERE id=? AND active=1');$s->execute([$pkg]);$r=$s->fetch();if(!$r)throw new RuntimeException('Select an active hosting package.');return [(float)$r['price_monthly'],(float)($r['provider_cost_monthly']??0),(float)($r['vat_pct']??24),'Hosting · '.$r['name'],$r];}$ref=wn_domain_normalize($ref);$tld=wn_catalog_tld($pdo,$ref);if(!$tld)throw new RuntimeException('Enter a valid domain.');$s=$pdo->prepare('SELECT registration_price,renewal_price,transfer_price,provider_registration_cost,provider_renewal_cost,provider_transfer_cost FROM domain_pricing WHERE tld=? AND active=1');$s->execute([$tld]);$r=$s->fetch();if(!$r)throw new RuntimeException('No active pricing for '.$tld);$map=['domain_registration'=>['registration_price','provider_registration_cost','Domain registration'],'domain_transfer'=>['transfer_price','provider_transfer_cost','Domain transfer'],'domain_renewal'=>['renewal_price','provider_renewal_cost','Domain renewal']];[$a,$b,$d]=$map[$type];if($r[$a]===null)throw new RuntimeException('No catalog price for this domain action.');return [(float)$r[$a],(float)($r[$b]??0),wn_domain_vat_pct($pdo),$d.' · '.$ref,null];}
if($_SERVER['REQUEST_METHOD']==='POST'){if(!verify_csrf())$msg='Security validation failed.';else try{$q=wn_quote_load($pdo,$id);$a=(string)($_POST['action']??'');if(in_array($q['status'],['converted'],true))throw new RuntimeException('Converted quotes are locked.');
$locked=in_array($q['status'],['accepted','awaiting_deposit','deposit_confirmed','converted'],true);
if(($q['payment_method']??'online')==='cash'&&in_array($a,['confirm_deposit','convert_order','mark_accepted'],true))throw new RuntimeException('Προσφορά μετρητών: ο πελάτης αποδέχεται από τον σύνδεσμο. Η πραγματική είσπραξη καταγράφεται χωριστά από τη διαχείριση μετρητών.');
if($locked && in_array($a,['add_item','add_product_item','update_item','delete_item'],true))throw new RuntimeException('Paid/deposit-confirmed quotes are locked. Create a new quote for commercial changes.');
if($a==='add_item'){if(!in_array($q['status'],['draft','sent','accepted','awaiting_deposit','deposit_confirmed'],true))throw new RuntimeException('Quote cannot be edited.');$type=(string)($_POST['item_type']??'custom_service');if(in_array($type,['domain_registration','domain_transfer','domain_renewal','existing_domain'],true))throw new RuntimeException('Τα domains δεν περιλαμβάνονται σε προσφορά. Ο πελάτης παραγγέλνει το domain από το Domain Store με πληρωμή κάρτας.');$desc=trim((string)($_POST['description']??''));$ref=trim((string)($_POST['reference']??''));$pkg=(int)($_POST['hosting_package_id']??0);$qty=max(.01,(float)str_replace(',','.',(string)($_POST['quantity']??'1')));$billing=(string)($_POST['billing_type']??'one_off');$interval=$billing==='recurring'?max(1,(int)($_POST['billing_interval_months']??12)):null;$catalog=null;$cost=0;$vat=24;$meta=null;if($type==='custom_service'){if(!$desc)throw new RuntimeException('Enter a description.');}elseif($type==='existing_domain'){$ref=wn_domain_normalize($ref);if(!$ref)throw new RuntimeException('Enter the existing domain.');if(!$desc)$desc='Existing domain · '.$ref;$vat=0;}else{[$catalog,$cost,$vat,$auto,$meta]=q_price($pdo,$type,$ref,$pkg);if($type==='domain_registration'){$ref=wn_domain_normalize($ref);[$avOk,$available,$avErr]=pointer_exact_domain_availability($pdo,$ref);if(!$avOk)throw new RuntimeException($avErr?:'Live domain availability check failed. Try again before adding the domain.');if(!$available)throw new RuntimeException('The domain '.$ref.' is not available and was not added to the quote.');$auto='Domain registration · '.$ref;}if(!$desc)$desc=$auto;if($type==='hosting'){$months=max(1,(int)($_POST['billing_interval_months']??12));$billing='one_off';$interval=$months;$catalog=round($catalog*$months,2);$cost=round($cost*$months,2);$desc.=' · '.$months.' months';}}
$raw=trim((string)($_POST['unit_gross']??''));$gross=$raw!==''?(float)str_replace(',','.',$raw):($catalog??0);if($gross<0)throw new RuntimeException('Price cannot be negative.');$net=$vat>0?round($gross/(1+$vat/100),2):$gross;$va=round($gross-$net,2);$pdo->prepare('INSERT INTO quote_items(quote_id,item_type,description,reference,domain_action,hosting_package_id,quantity,billing_type,billing_interval_months,catalog_unit_gross,unit_gross,unit_net,vat_pct,vat_amount,provider_cost,sort_order) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,100)')->execute([$id,$type,$desc,$ref?:null,str_starts_with($type,'domain_')?$type:null,$pkg?:null,$qty,$billing,$interval,$catalog,$gross,$net,$vat,$va,$cost]);wn_quote_recalc($pdo,$id);wn_quote_event($pdo,$id,'item_added',(int)$_SESSION['uid'],['type'=>$type,'gross'=>$gross]);$good=true;$msg='Item added.';
}elseif($a==='add_product_item'){$allowed=['draft','sent','accepted','awaiting_deposit','deposit_confirmed','converted'];if(!in_array($q['status'],$allowed,true))throw new RuntimeException('Quote cannot be edited. Current status: '.strtoupper(str_replace('_',' ',$q['status'])));$pid=(int)($_POST['product_id']??0);$qty=max(.01,(float)str_replace(',','.',(string)($_POST['quantity']??'1')));$prod=wn_products_find($pdo,$pid);if(!$prod||empty($prod['active']))throw new RuntimeException('Το προϊόν δεν είναι διαθέσιμο.');$vat=(float)$prod['vat_pct'];if($vat<0||$vat>100)$vat=24;$gross=(float)$prod['price_gross'];if($gross<0)throw new RuntimeException('Μη έγκυρη τιμή προϊόντος.');$net=$vat>0?round($gross/(1+$vat/100),2):$gross;$va=round($gross-$net,2);$billing=($prod['billing_type']??'one_off')==='recurring'?'recurring':'one_off';$interval=$billing==='recurring'?max(1,(int)$prod['billing_interval_months']):null;$desc=$prod['name'].(!empty($prod['description'])?' — '.$prod['description']:'');$pdo->prepare('INSERT INTO quote_items(quote_id,item_type,description,quantity,billing_type,billing_interval_months,catalog_unit_gross,unit_gross,unit_net,vat_pct,vat_amount,provider_cost,sort_order) VALUES(?,?,?,?,?,?,?,?,?,?,?,0,100)')->execute([$id,'custom_service',$desc,$qty,$billing,$interval,(float)$prod['price_gross'],$gross,$net,$vat,$va]);wn_quote_recalc($pdo,$id);wn_quote_event($pdo,$id,'item_added',(int)$_SESSION['uid'],['type'=>'catalog_product','product_id'=>$pid,'gross'=>$gross]);$good=true;$msg='Το προϊόν «'.$prod['name'].'» προστέθηκε στην προσφορά.';}
elseif($a==='update_item'){$iid=(int)($_POST['item_id']??0);$desc=trim((string)($_POST['description']??''));$qty=max(.01,(float)str_replace(',','.',(string)($_POST['quantity']??'1')));$gross=(float)str_replace(',','.',(string)($_POST['unit_gross']??'0'));if(!$desc)throw new RuntimeException('Description is required.');if($gross<0)throw new RuntimeException('Price cannot be negative.');$s=$pdo->prepare('SELECT vat_pct FROM quote_items WHERE id=? AND quote_id=?');$s->execute([$iid,$id]);$row=$s->fetch();if(!$row)throw new RuntimeException('Quote item not found.');$vat=(float)$row['vat_pct'];$net=$vat>0?round($gross/(1+$vat/100),2):$gross;$va=round($gross-$net,2);$pdo->prepare('UPDATE quote_items SET description=?,quantity=?,unit_gross=?,unit_net=?,vat_amount=? WHERE id=? AND quote_id=?')->execute([$desc,$qty,$gross,$net,$va,$iid,$id]);wn_quote_recalc($pdo,$id);wn_quote_event($pdo,$id,'item_updated',(int)$_SESSION['uid'],['item_id'=>$iid,'gross'=>$gross]);$good=true;$msg='Item updated.';
}elseif($a==='delete_item'){$iid=(int)$_POST['item_id'];$pdo->prepare('DELETE FROM quote_items WHERE id=? AND quote_id=?')->execute([$iid,$id]);wn_quote_recalc($pdo,$id);wn_quote_event($pdo,$id,'item_removed',(int)$_SESSION['uid'],['item_id'=>$iid]);$good=true;$msg='Item removed.';
}elseif($a==='mark_accepted'){$pdo->prepare("UPDATE quotes SET status='awaiting_deposit',accepted_at=COALESCE(accepted_at,NOW()) WHERE id=?")->execute([$id]);wn_quote_event($pdo,$id,'accepted_admin',(int)$_SESSION['uid']);$good=true;$msg='Quote marked accepted and is now awaiting bank deposit.';
}elseif($a==='confirm_deposit'){$amount=(float)str_replace(',','.',(string)$_POST['deposit_amount']);if($amount<=0)throw new RuntimeException('Enter the bank deposit amount.');$refp=trim((string)($_POST['deposit_reference']??''));$pdo->prepare("UPDATE quotes SET status='deposit_confirmed',deposit_confirmed_at=NOW(),deposit_amount=?,deposit_reference=? WHERE id=?")->execute([$amount,$refp?:null,$id]);wn_quote_event($pdo,$id,'bank_deposit_confirmed',(int)$_SESSION['uid'],['amount'=>$amount,'reference'=>$refp]);audit($pdo,'quote.bank_deposit.confirmed',(int)$_SESSION['uid'],['quote_id'=>$id,'amount'=>$amount]);$good=true;$msg='Bank deposit confirmed. Quote can now be converted to an order.';
}elseif($a==='send_email'){$q=wn_quote_load($pdo,$id);if(!$q['items'])throw new RuntimeException('Add at least one item before sending.');$acc=wn_mail_account($pdo,'sales')?:wn_mail_account($pdo,'info');if(!$acc||(int)$acc['enabled']!==1||!wn_mail_ready($pdo,$acc['mailbox_key']))throw new RuntimeException('Enable and configure sales@ or info@ in Mail Center first.');$url=wn_quote_public_url($q);$html=wn_quote_email_html($q);wn_smtp_send(wn_mail_cfg($pdo,$acc['mailbox_key']),$acc['email'],$acc['display_name'],[$q['customer_email']],[],'WebNexus · Προσφορά '.$q['quote_number'],$html,[],['html'=>true]);$pdo->prepare("UPDATE quotes SET status=IF(status='draft','sent',status),sent_at=NOW() WHERE id=?")->execute([$id]);wn_quote_event($pdo,$id,'email_sent',(int)$_SESSION['uid'],['to'=>$q['customer_email'],'mailbox'=>$acc['mailbox_key']]);audit($pdo,'quote.email.sent',(int)$_SESSION['uid'],['quote_id'=>$id,'to'=>$q['customer_email']]);$good=true;$msg='Quote sent successfully from the Portal.';
}elseif($a==='convert_order'){if($q['status']!=='deposit_confirmed')throw new RuntimeException('Confirm the bank deposit before converting to an order.');if((float)$q['deposit_amount']+0.009<(float)$q['total_gross'])throw new RuntimeException('The confirmed deposit is lower than the quote total.');foreach($q['items'] as $checkItem){if(($checkItem['item_type']??'')!=='domain_registration')continue;$checkDomain=wn_domain_normalize((string)($checkItem['reference']??''));[$checkOk,$checkAvailable,$checkErr]=pointer_exact_domain_availability($pdo,$checkDomain);if(!$checkOk)throw new RuntimeException('Final availability check failed for '.$checkDomain.': '.($checkErr?:'Pointer unavailable.').' The order was not created.');if(!$checkAvailable)throw new RuntimeException('The domain '.$checkDomain.' is no longer available. The order was not created. Review the quote before continuing.');audit($pdo,'domain.availability.pre_order',(int)$_SESSION['uid'],['quote_id'=>$id,'domain'=>$checkDomain,'available'=>true]);}if(!empty($q['payment_order_id'])){$oid=(int)$q['payment_order_id'];$pdo->beginTransaction();$pdo->prepare("UPDATE orders SET status='processing',payment_status='paid',provisioning_status='ready' WHERE id=? AND user_id=?")->execute([$oid,(int)$q['user_id']]);$ps=$pdo->prepare("SELECT id FROM payments WHERE order_id=? AND gateway='bank_transfer' ORDER BY id DESC LIMIT 1");$ps->execute([$oid]);$pid=(int)($ps->fetchColumn()?:0);if($pid)$pdo->prepare("UPDATE payments SET status='paid',amount=?,gateway_reference=?,paid_at=NOW(),reconciliation_status='reconciled',reconciled_at=NOW() WHERE id=?")->execute([(float)$q['deposit_amount'],$q['deposit_reference']?:('QUOTE-'.$q['quote_number']),$pid]);else $pdo->prepare("INSERT INTO payments(order_id,user_id,gateway,gateway_reference,amount,fee_amount,currency,status,mode,paid_at) VALUES(?,?,'bank_transfer',?,?,0,'EUR','paid','manual',NOW())")->execute([$oid,(int)$q['user_id'],$q['deposit_reference']?:('QUOTE-'.$q['quote_number']),(float)$q['deposit_amount']]);$its=$pdo->prepare('SELECT id,item_type,description,reference FROM order_items WHERE order_id=?');$its->execute([$oid]);$jq=$pdo->prepare("INSERT IGNORE INTO provisioning_jobs(order_id,item_id,provider,action,payload_json,status,mode,attempts,created_by) VALUES(?,?,?,?,?,'queued','test',0,?)");$acts=['domain_registration'=>['pointer','register_domain'],'domain_transfer'=>['pointer','transfer_domain'],'domain_renewal'=>['pointer','renew_domain'],'hosting'=>['whm','create_account']];foreach($its->fetchAll() as $li){if(!isset($acts[$li['item_type']]))continue;[$pr,$ac]=$acts[$li['item_type']];$jq->execute([$oid,(int)$li['id'],$pr,$ac,json_encode(['description'=>$li['description'],'reference'=>$li['reference'],'source_quote'=>$q['quote_number'],'safe_test'=>true,'paid_via'=>'bank_transfer'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),(int)$_SESSION['uid']]);}$pdo->prepare("UPDATE quotes SET status='converted',converted_order_id=?,converted_at=NOW() WHERE id=?")->execute([$oid,$id]);wn_quote_event($pdo,$id,'converted_to_order',(int)$_SESSION['uid'],['order_id'=>$oid,'payment_method'=>'bank_transfer']);$pdo->commit();audit($pdo,'quote.converted',(int)$_SESSION['uid'],['quote_id'=>$id,'order_id'=>$oid]);$good=true;$msg='Bank payment confirmed. Existing pending Order #'.$oid.' is now paid and ready for TEST provisioning.';}else{$pdo->beginTransaction();$pdo->prepare("INSERT INTO orders(user_id,created_by,status,total,currency,payment_status,provisioning_status,order_source,created_at) VALUES(?,?,'processing',?,'EUR','paid','ready','admin_quote',NOW())")->execute([(int)$q['user_id'],(int)$_SESSION['uid'],(float)$q['total_gross']]);$oid=(int)$pdo->lastInsertId();$ins=$pdo->prepare('INSERT INTO order_items(order_id,item_type,description,reference,hosting_package_id,quantity,unit_gross,unit_net,vat_pct,vat_amount,provider_cost,billing_type,billing_interval_months,pricing_mode,catalog_unit_gross,price_override_reason) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');$jobs=[];foreach($q['items'] as $i){$itype=$i['item_type']==='existing_domain'?'custom_service':$i['item_type'];$ins->execute([$oid,$itype,$i['description'],$i['reference'],$i['hosting_package_id']?:null,$i['quantity'],$i['unit_gross'],$i['unit_net'],$i['vat_pct'],$i['vat_amount'],$i['provider_cost'],$i['billing_type'],$i['billing_interval_months'],$i['catalog_unit_gross']===null?'custom':(((float)$i['catalog_unit_gross']!==(float)$i['unit_gross'])?'override':'catalog'),$i['catalog_unit_gross'],'Quote '.$q['quote_number']]);$itemid=(int)$pdo->lastInsertId();if(in_array($itype,['domain_registration','domain_transfer','domain_renewal','hosting'],true))$jobs[]=[$itemid,$itype,$i];}
$pdo->prepare("INSERT INTO payments(order_id,user_id,gateway,gateway_reference,amount,fee_amount,currency,status,mode,paid_at) VALUES(?,?,'bank_transfer',?, ?,0,'EUR','paid','manual',NOW())")->execute([$oid,(int)$q['user_id'],$q['deposit_reference']?:('QUOTE-'.$q['quote_number']),(float)$q['deposit_amount']]);$jq=$pdo->prepare("INSERT INTO provisioning_jobs(order_id,item_id,provider,action,payload_json,status,mode,attempts,created_by) VALUES(?,?,?,?,?,'queued','test',0,?)");$acts=['domain_registration'=>['pointer','register_domain'],'domain_transfer'=>['pointer','transfer_domain'],'domain_renewal'=>['pointer','renew_domain'],'hosting'=>['whm','create_account']];foreach($jobs as [$itemid,$itype,$i]){[$pr,$ac]=$acts[$itype];$jq->execute([$oid,$itemid,$pr,$ac,json_encode(['description'=>$i['description'],'reference'=>$i['reference'],'source_quote'=>$q['quote_number'],'safe_test'=>true],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),(int)$_SESSION['uid']]);}$pdo->prepare("UPDATE quotes SET status='converted',converted_order_id=?,converted_at=NOW() WHERE id=?")->execute([$oid,$id]);wn_quote_event($pdo,$id,'converted_to_order',(int)$_SESSION['uid'],['order_id'=>$oid]);$pdo->commit();audit($pdo,'quote.converted',(int)$_SESSION['uid'],['quote_id'=>$id,'order_id'=>$oid]);$good=true;$msg='Converted to paid order #'.$oid.'. Provider jobs remain TEST/controlled; no automatic LIVE action was executed.';}}
}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();$msg=$e->getMessage();}}
$q=wn_quote_load($pdo,$id);$packages=$pdo->query("SELECT id,name,provider_package,price_monthly FROM hosting_packages WHERE active=1 AND price_monthly IS NOT NULL ORDER BY name")->fetchAll();$catalogProducts=wn_products_all(true);$events=$pdo->prepare('SELECT * FROM quote_events WHERE quote_id=? ORDER BY id DESC LIMIT 30');$events->execute([$id]);$events=$events->fetchAll();
  $newCustomerBanner='';
if(!empty($_SESSION['wn_quote_new_customer']) && (int)$_SESSION['wn_quote_new_customer']['uid']===(int)$q['user_id']){
  $nc=$_SESSION['wn_quote_new_customer'];unset($_SESSION['wn_quote_new_customer']);
  $newCustomerBanner='<div class="wn-cust-note"><b>Νέος πελάτης δημιουργήθηκε.</b> Όνομα: <?=e($nc["name"])?> · Email: <?=e($nc["email"])?><br>Προσωρινός κωδικός (μιά φορά): <span class="wn-temp-pass"><?=e($nc["temp_pass"])?></span> · Θα πρέπει να του μεταδώσεις αυτόν τον κωδικό για σύνδεση στο portal.</div>';
}
?><!doctype html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=e($q['quote_number'])?> | WebNexus</title>
<link rel="stylesheet" href="/assets/css/webnexus-v2.css?v=0.4.0-beta-r20.7.1">
<style>
.qwrap{max-width:1240px;margin:auto}.qhero{display:flex;justify-content:space-between;gap:20px;align-items:flex-end;margin:18px 0 24px}.qhero h1{margin-bottom:8px}.qmeta{display:flex;gap:9px;flex-wrap:wrap}.pill{border:1px solid #294158;background:#081724;border-radius:999px;padding:7px 11px;color:#a9bbcf;font-size:12px}.pill b{color:#eaf5ff}.q-layout{display:grid;grid-template-columns:minmax(0,1.55fr) minmax(300px,.65fr);gap:18px;align-items:start}.q-card{padding:22px!important}.q-card h2{margin:0}.q-card-head{display:flex;justify-content:space-between;gap:15px;align-items:flex-start;margin-bottom:18px}.q-card-head small{color:#25c7ef;font-weight:800;letter-spacing:1.4px}.line{border:1px solid #20364a;border-radius:15px;padding:16px;margin-bottom:11px;background:#071522}.line-top{display:flex;justify-content:space-between;gap:15px}.line-title{font-weight:800;color:#edf7ff}.line-sub{font-size:12px;color:#8298ae;margin-top:4px}.line-price{text-align:right;white-space:nowrap}.line-price b{font-size:18px}.line-edit{display:grid;grid-template-columns:minmax(0,1fr) 90px 120px auto;gap:8px;margin-top:13px;padding-top:13px;border-top:1px solid #1b3042}.line-edit input{width:100%;box-sizing:border-box}.danger-mini{border:1px solid #7f1d1d;background:#351016;color:#fecaca;border-radius:9px;padding:9px 11px;cursor:pointer}.save-mini{border:1px solid #155e75;background:#0c3341;color:#b9f4ff;border-radius:9px;padding:9px 11px;cursor:pointer;font-weight:800}.builder-tabs{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:18px}.tab{border:1px solid #294158;background:#081724;color:#a9bbcf;padding:10px 13px;border-radius:10px;cursor:pointer;font-weight:750}.tab.active{background:#0b7fd8;border-color:#159eea;color:white}.builder-grid{display:grid;grid-template-columns:1fr 1fr;gap:13px}.builder-grid label{display:block;font-weight:700;color:#dbeafe}.builder-grid label span{display:block;font-size:11px;color:#7890a8;margin:4px 0 7px;font-weight:500}.builder-grid input,.builder-grid select,.builder-grid textarea{width:100%;box-sizing:border-box}.wide{grid-column:1/-1}.pricebox{display:grid;grid-template-columns:1fr 1fr;gap:10px;padding:14px;border:1px solid #24445c;border-radius:13px;background:#06121e}.pricebox .val{font-size:20px;font-weight:850;color:#eaf6ff}.pricebox small{display:block;color:#7890a8}.pricebox .accent{color:#41d8f5}.domain-check{margin-top:8px;padding:10px 12px;border:1px solid #294158;border-radius:10px;background:#06121e;font-size:12px;font-weight:750}.domain-check.checking{color:#9db0c4}.domain-check.available{border-color:#126b59;color:#63e6be;background:#08201e}.domain-check.unavailable,.domain-check.error{border-color:#7f1d1d;color:#fecaca;background:#251017}.summary{position:sticky;top:18px}.sumrow{display:flex;justify-content:space-between;padding:9px 0;color:#9db0c4}.sumtotal{border-top:1px solid #294158;margin-top:6px;padding-top:15px;display:flex;justify-content:space-between;font-size:25px;font-weight:850;color:#eef8ff}.workflow{display:grid;gap:10px}.workflow a,.workflow button{width:100%;box-sizing:border-box;text-align:center}.workflow form{margin:0}.deposit{margin-top:15px;padding-top:15px;border-top:1px solid #24394c}.deposit label{display:block;margin-bottom:10px}.deposit input{width:100%;box-sizing:border-box}.catalog-note{font-size:12px;color:#8096ab;margin-top:10px}.empty{padding:28px;text-align:center;border:1px dashed #294158;border-radius:14px;color:#8298ae}@media(max-width:980px){.q-layout{grid-template-columns:1fr}.summary{position:static}}@media(max-width:700px){.qhero{display:block}.builder-grid,.pricebox{grid-template-columns:1fr}.wide{grid-column:auto}.line-edit{grid-template-columns:1fr 1fr}.line-edit .desc{grid-column:1/-1}}
</style>
<link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242">
<link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920">
<link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930">
<link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301">
<link rel="stylesheet" href="/assets/css/wn-quote-builder.css?v=1">
</head>
<body class="security-page">
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<header class="security-top">
<img src="/assets/img/webnexus-logo-official.png">
<a href="/admin/quotes.php">← Quotes</a>
</header>
<main class="security-content beta-content qwrap">
<?= $newCustomerBanner ?>
<div class="qhero">
<div>
<div class="eyebrow">
<span>
</span> PREMIUM QUOTE BUILDER</div>
<h1><?=e($q['quote_number'])?></h1>
<div class="qmeta">
<span class="pill">
<b><?=e($q['customer_name'])?></b> · <?=e($q['customer_email'])?></span>
<span class="pill">Status: <b><?=e(strtoupper(str_replace('_',' ',$q['status'])))?></b>
</span>
<span class="pill">Ισχύει έως: <b><?=e($q['valid_until']?:'—')?></b>
</span>
</div><?php if(!empty($q['notes'])):?><div class="wn-cust-hint" style="margin-top:12px"><b>Σημειώσεις προσφοράς:</b> <?=nl2br(e($q['notes']))?></div><?php endif;?>
</div>
</div>
<a class="secondary-health-btn" target="_blank" href="/quote.php?t=<?=e($q['public_token'])?>">Preview / PDF ↗</a>
</div><?php if($msg):?><div class="<?=$good?'security-ok':'alert'?>"><?=e($msg)?></div><?php endif;?><div class="q-layout">
<div><?php if(!in_array($q['status'],['accepted','awaiting_deposit','deposit_confirmed','converted'],true)):?><section class="panel q-card">
<div class="q-card-head">
<div>
<small>ADD TO PROPOSAL</small>
<h2>Τι θέλεις να προσθέσεις;</h2>
<p>Το Portal προτείνει την τιμή καταλόγου. Η τελική τιμή της προσφοράς παραμένει δική σου επιλογή.</p>
</div>
</div>
<div class="builder-tabs">
<button type="button" class="tab active" data-type="custom_service">+ Υπηρεσία / Project</button>
<button type="button" class="tab" data-type="hosting">+ Hosting</button>
</div>
<form method="post" id="builder">
<input type="hidden" name="csrf" value="<?=e(csrf())?>">
<input type="hidden" name="id" value="<?=$id?>">
<input type="hidden" name="action" value="add_item">
<input type="hidden" name="item_type" id="item_type" value="custom_service">
<div class="builder-grid">
<label class="wide">Περιγραφή<span>Γράψε ακριβώς αυτό που θέλεις να δει ο πελάτης.</span>
<input name="description" id="description" placeholder="π.χ. Κατασκευή εταιρικής ιστοσελίδας">
</label>
<label id="refwrap" style="display:none">Domain / Αναφορά<span>Για domain γράψε το πλήρες όνομα.</span>
<input name="reference" id="reference" placeholder="example.gr">
<div id="domainAvailability" class="domain-check" style="display:none" aria-live="polite">
</div>
</label>
<label id="pkgwrap" style="display:none">Πακέτο Hosting<span>Η τιμή καταλόγου θα υπολογιστεί αυτόματα.</span>
<select name="hosting_package_id" id="hosting_package_id">
<option value="">Επίλεξε πακέτο…</option><?php foreach($packages as $p):?><option value="<?=$p['id']?>" data-monthly="<?=e((string)$p['price_monthly'])?>"><?=e($p['name'])?> · <?=number_format((float)$p['price_monthly'],2,',','.')?> €/μήνα</option><?php endforeach;?></select>
</label>
<label id="monthsWrap">Διάρκεια / διάστημα<span>Για hosting: μήνες. Για recurring service: κύκλος.</span>
<input name="billing_interval_months" id="months" type="number" min="1" max="120" value="12">
</label>
<label id="billingWrap">Χρέωση<span>One-off ή επαναλαμβανόμενη υπηρεσία.</span>
<select name="billing_type" id="billing_type">
<option value="one_off">One-off</option>
<option value="recurring">Recurring</option>
</select>
</label>
<label>Ποσότητα<span>Συνήθως 1.</span>
<input name="quantity" type="number" min="0.01" step="0.01" value="1">
</label>
<div class="wide pricebox">
<div>
<small>ΠΡΟΤΕΙΝΟΜΕΝΗ ΤΙΜΗ ΚΑΤΑΛΟΓΟΥ</small>
<div class="val" id="catalogPrice">—</div>
<div class="catalog-note" id="priceStatus">Για custom υπηρεσία ορίζεις εσύ την τιμή.</div>
</div>
<label>Τελική τιμή προσφοράς με ΦΠΑ (€)<span>Επεξεργάσιμη. Δεν αλλάζει τον δημόσιο τιμοκατάλογο.</span>
<input name="unit_gross" id="unit_gross" inputmode="decimal" placeholder="π.χ. 650,00">
</label>
</div>
<div class="wide" style="display:flex;justify-content:flex-end">
<button class="primary" id="addItemBtn">Προσθήκη στην προσφορά →</button>
</div>
</div>
</form>
</section>
<section class="panel q-card">
<div class="q-card-head"><div><small>CATALOG · QUICK ADD</small><h2>Γρήγορη προσθήκη προϊόντος</h2></div><span><a href="/admin/products.php">Διαχείριση προϊόντων</a></span></div>
<?php if($catalogProducts):?><form method="post" class="builder-grid">
<input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="action" value="add_product_item">
<label class="wide">Προϊόν καταλόγου<span>Συμπληρώνει αυτόματα περιγραφή, τιμή και τύπο χρέωσης.</span><select name="product_id" required><option value="">Επίλεξε προϊόν…</option><?php foreach($catalogProducts as $p):?><option value="<?=$p['id']?>"><?=e($p['name'])?><?php if(($p['billing_type']??'')==='recurring'):?> · <?=(int)$p['billing_interval_months']?> μήνες<?php endif;?> · <?=number_format((float)$p['price_gross'],2,',','.')?> €</option><?php endforeach;?></select></label>
<label>Ποσότητα<input name="quantity" type="number" min="0.01" step="0.01" value="1"></label>
<div class="wide"><button class="primary" type="submit">Προσθήκη προϊόντος →</button></div>
</form><?php else:?><p>Δεν υπάρχουν καταχωρισμένα προϊόντα. <a href="/admin/products.php">Πρόσθεσε προϊόντα</a> για γρήγορη δημιουργία γραμμών προσφοράς.</p><?php endif;?>
</section><?php endif;?><section class="panel q-card">
<div class="q-card-head">
<div>
<small>PROPOSAL LINES</small>
<h2>Περιεχόμενο προσφοράς</h2>
</div>
<span><?=count($q['items'])?> γραμμές</span>
</div><?php if(!$q['items']):?><div class="empty">Η προσφορά είναι ακόμη κενή. Πρόσθεσε Domain, Hosting ή οποιαδήποτε υπηρεσία.</div><?php endif;?><?php foreach($q['items'] as $i):?><div class="line">
<div class="line-top">
<div>
<div class="line-title"><?=e($i['description'])?></div>
<div class="line-sub"><?=e(str_replace('_',' ',$i['item_type']))?><?php if($i['reference']):?> · <?=e($i['reference'])?><?php endif;?><?php if($i['catalog_unit_gross']!==null):?> · Catalog <?=number_format((float)$i['catalog_unit_gross'],2,',','.')?> €<?php endif;?><?php if($i['billing_type']==='recurring'):?> · Recurring · <?=number_format((float)$i['billing_interval_months']??0,0,',','.')?> μήνες<?php elseif($i['billing_interval_months']):?> · <?=number_format((float)$i['billing_interval_months']??0,0,',','.')?> μήνες<?php endif;?></div>
</div>
<div class="line-price">
<b><?=number_format((float)$i['quantity']*(float)$i['unit_gross'],2,',','.')?> €</b>
<div class="line-sub">VAT incl.</div>
</div>
</div><?php if(!in_array($q['status'],['accepted','awaiting_deposit','deposit_confirmed','converted'],true)):?><form method="post" class="line-edit">
<input type="hidden" name="csrf" value="<?=e(csrf())?>">
<input type="hidden" name="id" value="<?=$id?>">
<input type="hidden" name="action" value="update_item">
<input type="hidden" name="item_id" value="<?=$i['id']?>">
<input class="desc" name="description" value="<?=e($i['description'])?>" aria-label="Description">
<input name="quantity" type="number" min="0.01" step="0.01" value="<?=e((string)$i['quantity'])?>" aria-label="Quantity">
<input name="unit_gross" inputmode="decimal" value="<?=number_format((float)$i['unit_gross'],2,'.','')?>" aria-label="Price">
<button class="save-mini">Save</button>
</form>
<form method="post" class="line-remove">
<input type="hidden" name="csrf" value="<?=e(csrf())?>">
<input type="hidden" name="id" value="<?=$id?>">
<input type="hidden" name="action" value="delete_item">
<input type="hidden" name="item_id" value="<?=$i['id']?>">
<button class="danger-mini">Remove</button>
</form><?php endif;?></div><?php endforeach;?></section>
</div>
<aside>
<section class="panel q-card summary">
<div class="q-card-head">
<div>
<small>QUOTE SUMMARY</small>
<h2>Σύνοψη</h2>
</div>
</div>
<div class="sumrow">
<span>Καθαρή αξία</span>
<b><?=number_format((float)$q['subtotal_net'],2,',','.')?> €</b>
</div>
<div class="sumrow">
<span>ΦΠΑ</span>
<b><?=number_format((float)$q['vat_total'],2,',','.')?> €</b>
</div>
<div class="sumtotal">
<span>Σύνολο</span>
<span><?=number_format((float)$q['total_gross'],2,',','.')?> €</span>
</div>
<div class="workflow"><?php if($q['status']!=='converted'):?>><a class="secondary-health-btn" target="_blank" href="/quote.php?t=<?=e($q['public_token'])?>">Preview / PDF</a>
<form method="post">
<input type="hidden" name="csrf" value="<?=e(csrf())?>">
<input type="hidden" name="id" value="<?=$id?>">
<input type="hidden" name="action" value="send_email">
<button class="primary">Αποστολή με Email</button>
</form><?php if(($q['payment_method']??'online')!=='cash'&&in_array($q['status'],['draft','sent'],true)):?><form method="post">
<input type="hidden" name="csrf" value="<?=e(csrf())?>">
<input type="hidden" name="id" value="<?=$id?>">
<input type="hidden" name="action" value="mark_accepted">
<button class="secondary-health-btn">Mark accepted</button>
</form><?php endif;?><?php endif;?></div><?php if(($q['payment_method']??'online')!=='cash'&&in_array($q['status'],['awaiting_deposit','accepted'],true)):?><div class="deposit">
<h3>Τραπεζική κατάθεση</h3>
<form method="post">
<input type="hidden" name="csrf" value="<?=e(csrf())?>">
<input type="hidden" name="id" value="<?=$id?>">
<input type="hidden" name="action" value="confirm_deposit">
<label>Ποσό (€)<input name="deposit_amount" value="<?=number_format((float)$q['total_gross'],2,'.','')?>" required>
</label>
<label>Αναφορά / σημείωση<input name="deposit_reference" placeholder="Transaction reference">
</label>
<button class="primary">Επιβεβαίωση κατάθεσης →</button>
</form>
</div><?php endif;?><?php if(($q['payment_method']??'online')!=='cash'&&$q['status']==='deposit_confirmed'):?><div class="deposit">
<p>Επιβεβαιωμένη κατάθεση: <b><?=number_format((float)$q['deposit_amount'],2,',','.')?> €</b>
</p>
<form method="post">
<input type="hidden" name="csrf" value="<?=e(csrf())?>">
<input type="hidden" name="id" value="<?=$id?>">
<input type="hidden" name="action" value="convert_order">
<button class="primary">Μετατροπή σε παραγγελία →</button>
</form>
</div><?php endif;?><?php if($q['converted_order_id']):?><div class="deposit">
<a class="secondary-health-btn" href="/admin/order.php?id=<?=$q['converted_order_id']?>">Άνοιγμα Order #<?=$q['converted_order_id']?> →</a>
</div><?php endif;?></section>
</aside>
</div>
<?php if(($q['payment_method']??'online')==='cash'):?><p>Πληρωμή με μετρητά — η αποδοχή δεν αποτελεί είσπραξη. <a href="/admin/offer-cash.php?type=quote&amp;id=<?=(int)$q['id']?>">Διαχείριση πραγματικής είσπραξης</a>
<?php if(!empty($q['payment_order_id'])):?><a href="/admin/order.php?id=<?=(int)$q['payment_order_id']?>">Άνοιγμα παραγγελίας #<?=(int)$q['payment_order_id']?></a><?php endif;?>
</p><?php endif;?>
</main>
<script>
const tabs=[...document.querySelectorAll('.tab')],type=document.getElementById('item_type'),refwrap=document.getElementById('refwrap'),pkgwrap=document.getElementById('pkgwrap'),billingWrap=document.getElementById('billingWrap'),monthsWrap=document.getElementById('monthsWrap'),ref=document.getElementById('reference'),pkg=document.getElementById('hosting_package_id'),months=document.getElementById('months'),gross=document.getElementById('unit_gross'),catalog=document.getElementById('catalogPrice'),statusEl=document.getElementById('priceStatus'),desc=document.getElementById('description'),availability=document.getElementById('domainAvailability'),addBtn=document.getElementById('addItemBtn');let availabilityToken=0,availabilityPassed=false;
function mode(v){type.value=v;tabs.forEach(b=>b.classList.toggle('active',b.dataset.type===v));const domain=v.startsWith('domain_')||v==='existing_domain';refwrap.style.display=domain?'block':'none';pkgwrap.style.display=v==='hosting'?'block':'none';billingWrap.style.display=v==='custom_service'?'block':'none';monthsWrap.style.display=(v==='hosting'||v==='custom_service')?'block':'none';catalog.textContent='—';statusEl.textContent=(v==='custom_service'||v==='existing_domain')?'Δεν υπάρχει υποχρεωτική τιμή καταλόγου. Ορίζεις εσύ την τελική τιμή.':'Συμπλήρωσε τα στοιχεία για αυτόματο υπολογισμό.';if(v==='custom_service')desc.placeholder='π.χ. Κατασκευή εφαρμογής κρατήσεων';if(v==='hosting')desc.placeholder='Προαιρετική περιγραφή — θα δημιουργηθεί αυτόματα';if(domain)desc.placeholder='Προαιρετική περιγραφή — θα δημιουργηθεί αυτόματα';refreshPrice();}
async function refreshPrice(){const v=type.value;if(v==='custom_service'||v==='existing_domain')return;const qs=new URLSearchParams({type:v,reference:ref.value,hosting_package_id:pkg.value,months:months.value});if(v==='hosting'&&!pkg.value)return;if(v.startsWith('domain_')&&!ref.value.includes('.'))return;statusEl.textContent='Υπολογισμός…';try{const r=await fetch('/admin/quote-price.php?'+qs.toString(),{credentials:'same-origin'}),j=await r.json();if(!j.ok)throw new Error(j.error||'Price unavailable');catalog.textContent=Number(j.catalog).toLocaleString('el-GR',{minimumFractionDigits:2,maximumFractionDigits:2})+' €';statusEl.textContent='Τρέχουσα τιμή καταλόγου · μπορείς να την αλλάξεις.';if(!gross.value)gross.value=Number(j.suggested).toFixed(2);}catch(e){catalog.textContent='—';statusEl.textContent=e.message;}}
function resetAvailability(){availabilityPassed=false;availabilityToken++;if(availability){availability.style.display='none';availability.className='domain-check';availability.textContent='';}if(addBtn)addBtn.disabled=false;}
async function checkAvailability(){if(type.value!=='domain_registration'){resetAvailability();return true;}const domain=ref.value.trim().toLowerCase();availabilityPassed=false;if(addBtn)addBtn.disabled=true;if(!domain.includes('.')){availability.style.display='block';availability.className='domain-check error';availability.textContent='Γράψε πλήρες domain, π.χ. example.gr';return false;}const token=++availabilityToken;availability.style.display='block';availability.className='domain-check checking';availability.textContent='Έλεγχος διαθεσιμότητας μέσω Pointer…';try{const r=await fetch('/admin/domain-availability.php?domain='+encodeURIComponent(domain),{credentials:'same-origin',cache:'no-store'}),j=await r.json();if(token!==availabilityToken)return false;if(!j.ok)throw new Error(j.error||'Ο έλεγχος διαθεσιμότητας απέτυχε.');if(j.available){availabilityPassed=true;availability.className='domain-check available';availability.textContent='✓ '+j.domain+' είναι διαθέσιμο τώρα για κατοχύρωση.';if(addBtn)addBtn.disabled=false;return true;}availability.className='domain-check unavailable';availability.textContent='✕ '+j.domain+' δεν είναι διαθέσιμο. Δεν μπορεί να προστεθεί ως νέο domain.';return false;}catch(e){if(token!==availabilityToken)return false;availability.className='domain-check error';availability.textContent='! '+e.message;return false;}}
tabs.forEach(b=>b.addEventListener('click',()=>{mode(b.dataset.type);resetAvailability();if(type.value==='domain_registration'&&ref.value.trim())checkAvailability();}));[pkg,months].forEach(x=>x&&x.addEventListener('change',refreshPrice));ref&&ref.addEventListener('input',()=>{availabilityPassed=false;availabilityToken++;if(type.value==='domain_registration'){availability.style.display='block';availability.className='domain-check checking';availability.textContent='Το domain άλλαξε — απαιτείται νέος έλεγχος.';if(addBtn)addBtn.disabled=true;}refreshPrice();});ref&&ref.addEventListener('blur',()=>{refreshPrice();if(type.value==='domain_registration')checkAvailability();});document.getElementById('builder')?.addEventListener('submit',async e=>{if(type.value!=='domain_registration')return;if(!availabilityPassed){e.preventDefault();const ok=await checkAvailability();if(ok)e.target.requestSubmit();}});if(type)mode('custom_service');
</script>
<script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin">
</script>
<script defer src="/assets/js/wn-status-92.js?v=920">
</script>
<script defer src="/assets/js/wn-visual-fix-93.js?v=930">
</script>
<script defer src="/assets/js/wn-quote-builder.js?v=1"></script>
</body>
</html>
<?php }catch(Throwable $e){ http_response_code(500); echo '<pre>Σφahlμα: '.htmlspecialchars($e->getMessage(),ENT_QUOTES,'UTF-8').' in '.$e->getFile().':'.$e->getLine().'</pre>'; exit; } ?>

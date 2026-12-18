<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');
function wh_e($v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
$logged=!empty($_SESSION['uid'])&&($_SESSION['role']??'')==='client'&&empty($_SESSION['preauth_uid']);
$plans=[];$error='';
try{$plans=$pdo->query("SELECT slug,name,disk_mb,bandwidth_mb,websites_limit,email_accounts,database_limit,price_monthly,price_yearly,price_24_months,price_48_months,currency,public_description FROM hosting_packages WHERE active=1 AND price_monthly IS NOT NULL AND price_yearly IS NOT NULL ORDER BY sort_order,name")->fetchAll(PDO::FETCH_ASSOC);}catch(Throwable $e){error_log('Hosting catalog: '.$e->getMessage());$error='Ο κατάλογος φιλοξενίας δεν είναι προσωρινά διαθέσιμος.';}
$selected=null;
if($_SERVER['REQUEST_METHOD']==='POST'){
 if(!verify_csrf()){$error='Η συνεδρία έληξε. Ανανέωσε τη σελίδα.';}
 else{
  $slug=(string)($_POST['slug']??'');$months=(int)($_POST['months']??0);
  foreach($plans as $p){if(hash_equals((string)$p['slug'],$slug)){$selected=$p;break;}}
  $field=[1=>'price_monthly',12=>'price_yearly',24=>'price_24_months',48=>'price_48_months'][$months]??null;
  if(!$selected||!$field||$selected[$field]===null||($selected['currency']??'EUR')!=='EUR'){$error='Μη διαθέσιμη επιλογή πακέτου ή διάρκειας.';}
  else{
   $_SESSION['wn_hosting_selection']=['slug'=>(string)$selected['slug'],'months'=>$months,'price'=>(string)$selected[$field],'currency'=>'EUR','selected_at'=>time()];
   header('Location: /customer-hosting.php?selected=1',true,303);exit;
  }
 }
}
$choice=$_SESSION['wn_hosting_selection']??null;
if($choice && time()-(int)($choice['selected_at']??0)>1800){unset($_SESSION['wn_hosting_selection']);$choice=null;}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Πακέτα Hosting | WebNexus</title><style>
*{box-sizing:border-box}body{margin:0;background:#f1f5fd;color:#14294a;font:16px/1.6 system-ui,-apple-system,'Segoe UI',sans-serif}header{background:#102b56;color:#fff;padding:18px max(22px,calc((100vw - 1080px)/2));display:flex;justify-content:space-between;gap:12px}header a{color:#fff;text-decoration:none}main{max-width:1080px;margin:42px auto;padding:0 22px}.hero{background:linear-gradient(110deg,#0d244b,#1959ac);border-radius:20px;padding:36px;color:white}.hero h1{margin:0}.hero p{color:#dbe9ff}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(270px,1fr));gap:18px;margin:22px 0}.card,.notice{background:#fff;border:1px solid #dce5f3;border-radius:16px;padding:24px;box-shadow:0 8px 25px #17345c0a}.card h2{margin:0 0 10px}.muted{color:#64758e}.price{font-size:24px;font-weight:800}.btn{border:0;background:#155bd9;color:#fff;text-decoration:none;padding:12px 18px;border-radius:9px;font-weight:700;cursor:pointer;display:inline-block}select{width:100%;padding:11px;border:1px solid #cbd6e5;border-radius:8px;margin:8px 0 14px}.notice{margin:20px 0}.warning{background:#fff7e6}.ok{background:#eaf8f0}small{color:#526780}
</style></head><body><header><strong>WebNexus · Web Hosting</strong><a href="/customer-shop.php">← Αγορά υπηρεσιών</a></header><main><section class="hero"><h1>Επίλεξε Web Hosting</h1><p>Πακέτα και τιμές από τον ενεργό κατάλογο WebNexus.</p></section>
<?php if($error):?><div class="notice warning"><?=wh_e($error)?></div><?php endif;?>
<?php if($choice):?><div class="notice ok"><strong>Η επιλογή σου αποθηκεύτηκε:</strong> <?=wh_e($choice['slug'])?> · <?= (int)$choice['months'] ?> μήνες · <?=wh_e(number_format((float)$choice['price'],2,',','.'))?> €.<p>Η επιλογή δεν αποτελεί παραγγελία ή χρέωση. Η οριστική αγορά Hosting θα είναι διαθέσιμη μετά τη σύνδεση με το ασφαλές checkout.</p><?php if(!$logged):?><a class="btn" href="/customer-login.php?return=%2Fcustomer-hosting.php">Σύνδεση πελάτη</a><?php else:?><a class="btn" href="/customer-dashboard.php">Ο λογαριασμός μου</a><?php endif;?></div><?php endif;?>
<div class="grid"><?php foreach($plans as $p):?><article class="card"><h2><?=wh_e($p['name'])?></h2><p class="muted"><?=wh_e($p['public_description']??'')?></p><p>Χώρος: <?=wh_e($p['disk_mb']??'—')?> MB · Ιστότοποι: <?=wh_e($p['websites_limit']??'—')?></p><p class="price">Από <?=wh_e(number_format((float)$p['price_monthly'],2,',','.'))?> €</p><form method="post"><input type="hidden" name="csrf" value="<?=wh_e(csrf())?>"><input type="hidden" name="slug" value="<?=wh_e($p['slug'])?>"><label>Διάρκεια και συνολική τιμή<select name="months" required><option value="1">1 μήνας — <?=wh_e(number_format((float)$p['price_monthly'],2,',','.'))?> €</option><option value="12">12 μήνες — <?=wh_e(number_format((float)$p['price_yearly'],2,',','.'))?> €</option><?php foreach([24=>'price_24_months',48=>'price_48_months'] as $m=>$f):if($p[$f]!==null):?><option value="<?=$m?>"><?=$m?> μήνες — <?=wh_e(number_format((float)$p[$f],2,',','.'))?> €</option><?php endif;endforeach;?></select></label><button class="btn" type="submit">Επιλογή πακέτου →</button></form></article><?php endforeach;?></div>
<?php if(!$plans):?><div class="notice">Δεν υπάρχουν ενεργά πακέτα Hosting με διαθέσιμες τιμές.</div><?php endif;?><p><small>Η επιλογή αποθηκεύεται προσωρινά στη συνεδρία. Δεν πραγματοποιείται παραγγελία, πληρωμή ή ενεργοποίηση hosting. Το Revolut Production Gate παραμένει κλειστό.</small></p></main></body></html>

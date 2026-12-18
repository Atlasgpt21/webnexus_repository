<?php
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
function esc_wn($x){return htmlspecialchars((string)$x,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function price_wn($v){return $v===null?'—':number_format((float)$v,2,',','.').' €';}
function num_wn($v){return $v!==null&&$v!==''&&is_numeric($v)?(float)$v:null;}
function months_wn($v){if(preg_match('/^\s*(\d+)\s*years?/i',$v,$m))return (int)$m[1]*12;if(preg_match('/^\s*(\d+)\s*months?/i',$v,$m))return (int)$m[1];if(preg_match('/^\s*year\s*$/i',$v))return 12;return null;}
$file=__DIR__.'/../data/iphost-reseller-pricelist.csv';
if(!is_readable($file)){http_response_code(500);exit('Missing reseller pricelist CSV. Install Phase 1 first.');}
$catalog=[];$dbError='';
try {
 $st=$pdo->query('SELECT tld,registration_price,renewal_price,transfer_price,billing_period_months,provider_registration_cost,provider_renewal_cost,provider_transfer_cost,pricing_source,active FROM domain_pricing');
 foreach($st->fetchAll(PDO::FETCH_ASSOC) as $r){$catalog[mb_strtolower(trim($r['tld']),'UTF-8')]=$r;}
} catch(Throwable $e) {$dbError='Cannot read existing domain_pricing catalog. No changes made.';}
$items=[];$counts=['matched'=>0,'special'=>0,'missing'=>0,'incomplete'=>0];
$fh=fopen($file,'r');fgetcsv($fh);
while(($r=fgetcsv($fh))!==false){
 if(count($r)<7)continue;
 $product=trim($r[0]);$plain=preg_match('/^\.[a-z0-9-]+$/i',$product)===1;
 $tld=$plain?strtolower($product):'';
 $existing=$plain?($catalog[$tld]??null):null;
 $costs=array_map('num_wn',array_slice($r,2,5));
 $state=!$plain?'special':(!$existing?'missing':(($costs[0]===null||$costs[1]===null)?'incomplete':'matched'));
 $counts[$state]++;
 $items[]=['product'=>$product,'period'=>$r[1],'months'=>months_wn($r[1]),'costs'=>$costs,'state'=>$state,'tld'=>$tld,'existing'=>$existing];
}
fclose($fh);
$filter=(string)($_GET['filter']??'all');if(!in_array($filter,['all','matched','special','missing','incomplete'],true))$filter='all';
$q=mb_strtolower(trim((string)($_GET['q']??'')),'UTF-8');
$visible=array_values(array_filter($items,static function($x)use($filter,$q){return ($filter==='all'||$x['state']===$filter)&&($q===''||mb_strpos(mb_strtolower($x['product'],'UTF-8'),$q)!==false);}));
$export=($_GET['export']??'')==='csv';
if($export){
 header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename="webnexus-iphost-reconciliation.csv"');
 $out=fopen('php://output','w');fwrite($out,"\xEF\xBB\xBF");
 fputcsv($out,['IPHOST product','Period','Months','Status','Registration cost','Renewal cost','Transfer cost','Reregister cost','Owner change cost','Current WebNexus registration price','Current WebNexus renewal price','Current WebNexus transfer price','Current provider registration cost (Pointer)','Current provider renewal cost (Pointer)','Current provider transfer cost (Pointer)','Pricing source']);
 foreach($visible as $x){$e=$x['existing']??[];fputcsv($out,array_merge([$x['product'],$x['period'],$x['months'],$x['state']],$x['costs'],[$e['registration_price']??'',$e['renewal_price']??'',$e['transfer_price']??'',$e['provider_registration_cost']??'',$e['provider_renewal_cost']??'',$e['provider_transfer_cost']??'',$e['pricing_source']??'']));}
 fclose($out);exit;
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>IPHOST Reconciliation | WebNexus</title><style>
:root{color-scheme:dark}*{box-sizing:border-box}body{background:#0b1325;color:#eaf0ff;font:14px system-ui,sans-serif;margin:0}.wrap{max-width:1500px;margin:30px auto;padding:0 22px}h1{font-size:28px}a{color:#8ec5ff}.notice,.card,.toolbar{background:#17243b;border:1px solid #334761;border-radius:12px;padding:16px;margin:16px 0}.notice{line-height:1.65}.stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(165px,1fr));gap:10px}.card{margin:0}.card b{font-size:25px;display:block}.card span,.muted{color:#b5c5db}.toolbar{display:flex;gap:12px;align-items:end;flex-wrap:wrap}label{display:grid;gap:6px}input,select{background:#fff;color:#111827;border:0;border-radius:7px;padding:10px;min-width:150px}button,.download{background:#397ee9;color:#fff;border:0;border-radius:7px;padding:11px 15px;text-decoration:none;cursor:pointer}.tablewrap{overflow:auto;border:1px solid #34445e;border-radius:10px}table{border-collapse:collapse;width:100%;min-width:1350px}td,th{padding:11px;border-bottom:1px solid #2a3d56;text-align:left;white-space:nowrap}th{background:#1d2d48;position:sticky;top:0}tr:nth-child(even){background:#111f34}.pill{padding:4px 7px;border-radius:5px;background:#344762}.special{color:#ffdfae}.missing{color:#ffc2b7}.matched{color:#a9e9d1}
</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><p><a href="/admin/iphost-pricelist.php">← IPHOST Pricelist</a> · <a href="/admin/domain-pricing.php">Domain Pricing</a></p><h1>IPHOST → WebNexus · Έλεγχος αντιστοίχισης</h1><div class="notice"><strong>SAFE TEST MODE · READ ONLY.</strong> Σύγκριση τιμών του προσωπικού export με τον υφιστάμενο κατάλογο WebNexus. Δεν αλλάζουν κόστος παρόχου, τιμές πώλησης, checkout, παραγγελίες ή εγγραφές στη βάση. <strong>Οι τιμές ΦΠΑ του export δεν έχουν επιβεβαιωθεί.</strong> Η σύγκριση δεν υπολογίζει κέρδος. Οι ειδικές κατηγορίες δεν αντιστοιχίζονται αυτόματα.</div>
<?php if($dbError):?><div class="notice"><?=esc_wn($dbError)?></div><?php endif;?>
<div class="stats"><div class="card"><b><?=count($items)?></b><span>Εγγραφές IPHOST</span></div><div class="card"><b><?=$counts['matched']?></b><span>Απλές αντιστοιχίσεις</span></div><div class="card"><b><?=$counts['special']?></b><span>Ειδικές κατηγορίες</span></div><div class="card"><b><?=$counts['missing']?></b><span>Δεν υπάρχουν στο WebNexus</span></div><div class="card"><b><?=$counts['incomplete']?></b><span>Ελλιπές κόστος</span></div></div>
<form class="toolbar" method="get"><label>Αναζήτηση<input name="q" value="<?=esc_wn($_GET['q']??'')?>" placeholder=".gr / .com"></label><label>Κατάσταση<select name="filter"><?php foreach(['all'=>'Όλες','matched'=>'Αντιστοιχισμένες','special'=>'Ειδικές','missing'=>'Λείπουν από κατάλογο','incomplete'=>'Ελλιπές κόστος'] as $v=>$label):?><option value="<?=$v?>" <?=$filter===$v?'selected':''?>><?=esc_wn($label)?></option><?php endforeach;?></select></label><button type="submit">Φιλτράρισμα</button><a class="download" href="?<?=esc_wn(http_build_query(['q'=>$_GET['q']??'','filter'=>$filter,'export'=>'csv']))?>">Εξαγωγή CSV</a></form>
<p class="muted"><?=count($visible)?> / <?=count($items)?> εγγραφές · Κενό κόστος σημαίνει άγνωστο / μη διαθέσιμο, όχι 0 €.</p><div class="tablewrap"><table><thead><tr><th>IPHOST προϊόν</th><th>Κατάσταση</th><th>Περίοδος</th><th>Κόστος κατοχύρωσης</th><th>Κόστος ανανέωσης</th><th>Κόστος μεταφοράς</th><th>Πώληση WebNexus κατοχύρωσης</th><th>Πώληση WebNexus ανανέωσης</th><th>Πώληση WebNexus μεταφοράς</th><th>Παλαιό κόστος Pointer κατοχύρωσης</th></tr></thead><tbody><?php foreach($visible as $x):$e=$x['existing']??[];?><tr><td><b><?=esc_wn($x['product'])?></b></td><td class="<?=$x['state']?>"><span class="pill"><?=esc_wn(['matched'=>'Αντιστοίχιση','special'=>'Ειδικό — έλεγχος','missing'=>'Λείπει','incomplete'=>'Ελλιπές κόστος'][$x['state']])?></span></td><td><?=esc_wn($x['period'])?></td><td><?=price_wn($x['costs'][0])?></td><td><?=price_wn($x['costs'][1])?></td><td><?=price_wn($x['costs'][2])?></td><td><?=price_wn(num_wn($e['registration_price']??null))?></td><td><?=price_wn(num_wn($e['renewal_price']??null))?></td><td><?=price_wn(num_wn($e['transfer_price']??null))?></td><td><?=price_wn(num_wn($e['provider_registration_cost']??null))?></td></tr><?php endforeach;?></tbody></table></div><p class="muted">Επόμενο βήμα: επιβεβαίωση φορολογικής βάσης και έγκριση αντιστοίχισης ειδικών κατηγοριών πριν από οποιαδήποτε ενεργοποίηση νέου παρόχου.</p></main></body></html>

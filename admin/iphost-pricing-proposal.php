<?php
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
function wn_e($v){return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function wn_money($v){return $v===null?'—':number_format($v,2,',','.').' €';}
function wn_num($v){return $v!==null && $v!=='' && is_numeric($v)?(float)$v:null;}
function wn_months($v){if(preg_match('/^\s*(\d+)\s*years?/i',$v,$m))return (int)$m[1]*12;if(preg_match('/^\s*(\d+)\s*months?/i',$v,$m))return (int)$m[1];if(preg_match('/^\s*year\s*$/i',$v))return 12;return null;}
$file=__DIR__.'/../data/iphost-reseller-pricelist.csv';
if(!is_readable($file)){http_response_code(500);exit('IPHOST CSV not found. Install pricing Phase 1.');}
$markup=filter_input(INPUT_GET,'markup',FILTER_VALIDATE_FLOAT);
if($markup===false||$markup===null)$markup=30;
$markup=max(0,min(300,$markup));
$q=mb_strtolower(trim((string)($_GET['q']??'')),'UTF-8');
$filter=(string)($_GET['filter']??'all');
if(!in_array($filter,['all','eligible','special','missing','incomplete','period'],true))$filter='all';
$existing=[];$dbError='';
try{
 $stmt=$pdo->query('SELECT tld,registration_price,renewal_price,transfer_price,billing_period_months FROM domain_pricing');
 foreach($stmt->fetchAll(PDO::FETCH_ASSOC) as $row){$existing[mb_strtolower(trim($row['tld']),'UTF-8')]=$row;}
}catch(Throwable $e){$dbError='Αδυναμία ανάγνωσης του τρέχοντος καταλόγου. Καμία μεταβολή.';}
$fh=fopen($file,'r');fgetcsv($fh);$rows=[];$counts=['eligible'=>0,'special'=>0,'missing'=>0,'incomplete'=>0,'period'=>0];
while(($r=fgetcsv($fh))!==false){
 if(count($r)<7)continue;
 $product=trim((string)$r[0]);$plain=preg_match('/^\.[a-z0-9-]+$/i',$product)===1;
 $tld=strtolower($product);$current=$plain?($existing[$tld]??null):null;
 $months=wn_months($r[1]);$costs=array_map('wn_num',array_slice($r,2,5));
 if(!$plain)$status='special';
 elseif(!$current)$status='missing';
 elseif($costs[0]===null||$costs[1]===null)$status='incomplete';
 elseif(!$months || (int)$current['billing_period_months']!==$months)$status='period';
 else $status='eligible';
 $counts[$status]++;
 $suggest=array_map(static fn($v)=>$v===null?null:round($v*(1+$markup/100),2),array_slice($costs,0,3));
 $rows[]=['product'=>$product,'months'=>$months,'status'=>$status,'costs'=>$costs,'suggest'=>$suggest,'current'=>$current];
}
fclose($fh);
$visible=array_values(array_filter($rows,static fn($x)=>($filter==='all'||$x['status']===$filter)&&($q===''||mb_strpos(mb_strtolower($x['product'],'UTF-8'),$q)!==false)));
if(($_GET['export']??'')==='csv'){
 header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename="webnexus-iphost-pricing-proposal.csv"');
 $out=fopen('php://output','w');fwrite($out,"\xEF\xBB\xBF");
 fputcsv($out,['Product','Status','Months','IPHOST create cost','IPHOST renew cost','IPHOST transfer cost','Suggested create','Suggested renew','Suggested transfer','Current create','Current renew','Current transfer','Markup percent','Tax basis verified']);
 foreach($visible as $x){$e=$x['current']??[];fputcsv($out,[$x['product'],$x['status'],$x['months'],$x['costs'][0],$x['costs'][1],$x['costs'][2],$x['suggest'][0],$x['suggest'][1],$x['suggest'][2],$e['registration_price']??'',$e['renewal_price']??'',$e['transfer_price']??'',$markup,'NO']);}
 fclose($out);exit;
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>IPHOST Pricing Proposal | WebNexus</title><style>
:root{color-scheme:dark}*{box-sizing:border-box}body{background:#0b1325;color:#eaf0ff;font:14px system-ui,sans-serif;margin:0}.wrap{max-width:1550px;margin:30px auto;padding:0 22px}h1{font-size:27px}a{color:#9ccaff}.notice,.toolbar,.card{background:#17243b;border:1px solid #334761;border-radius:12px;padding:16px;margin:16px 0}.notice{line-height:1.7}.stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px}.card{margin:0}.card b{font-size:25px;display:block}.muted,.card span{color:#b5c5db}.toolbar{display:flex;gap:12px;align-items:end;flex-wrap:wrap}label{display:grid;gap:6px}input,select{background:#fff;color:#111827;border:0;border-radius:7px;padding:10px;min-width:135px}button,.download{background:#397ee9;color:#fff;border:0;border-radius:7px;padding:11px 15px;text-decoration:none;cursor:pointer}.tablewrap{overflow:auto;border:1px solid #34445e;border-radius:10px}table{border-collapse:collapse;width:100%;min-width:1280px}td,th{padding:11px;border-bottom:1px solid #2a3d56;text-align:left;white-space:nowrap}th{background:#1d2d48;position:sticky;top:0}tr:nth-child(even){background:#111f34}.eligible{color:#a9e9d1}.special,.period{color:#ffdfae}.missing,.incomplete{color:#ffc2b7}
</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><p><a href="/admin/iphost-pricing-reconcile.php">← Σύγκριση τιμοκαταλόγων</a> · <a href="/admin/domain-pricing.php">Domain Pricing</a></p><h1>IPHOST → WebNexus · Πρόταση τιμών πώλησης</h1><div class="notice"><strong>SAFE TEST MODE · READ ONLY.</strong> Προτεινόμενες τιμές με προσαύξηση επί του κόστους IPHOST, όχι εγκεκριμένος δημόσιος τιμοκατάλογος. Δεν γίνεται εγγραφή στη βάση, αλλαγή checkout ή αποστολή στην IPHOST.<br><strong>ΦΠΑ: ΜΗ ΕΠΙΒΕΒΑΙΩΜΕΝΟΣ.</strong> Δεν προστίθεται ούτε αφαιρείται ΦΠΑ στον υπολογισμό. Η προσαύξηση δεν ισοδυναμεί με καθαρό περιθώριο κέρδους. Οι ειδικές κατηγορίες, ελλείψεις και ασυμφωνίες διάρκειας εξαιρούνται από αυτόματη αντιστοίχιση.</div>
<?php if($dbError):?><div class="notice"><?=wn_e($dbError)?></div><?php endif;?>
<div class="stats"><?php foreach(['eligible'=>'Συμβατές απλές καταλήξεις','special'=>'Ειδικές κατηγορίες','missing'=>'Λείπουν από WebNexus','incomplete'=>'Ελλιπές κόστος','period'=>'Διαφορετική διάρκεια'] as $key=>$label):?><div class="card"><b><?=$counts[$key]?></b><span><?=wn_e($label)?></span></div><?php endforeach;?></div>
<form class="toolbar" method="get"><label>Αναζήτηση<input name="q" value="<?=wn_e($_GET['q']??'')?>" placeholder=".gr / .com"></label><label>Προσαύξηση %<input name="markup" type="number" step="0.1" min="0" max="300" value="<?=wn_e($markup)?>"></label><label>Κατάσταση<select name="filter"><?php foreach(['all'=>'Όλες','eligible'=>'Συμβατές','special'=>'Ειδικές','missing'=>'Λείπουν','incomplete'=>'Ελλιπές κόστος','period'=>'Διαφορετική διάρκεια'] as $key=>$label):?><option value="<?=$key?>" <?=$filter===$key?'selected':''?>><?=wn_e($label)?></option><?php endforeach;?></select></label><button>Υπολογισμός</button><a class="download" href="?<?=wn_e(http_build_query(['q'=>$_GET['q']??'','filter'=>$filter,'markup'=>$markup,'export'=>'csv']))?>">Εξαγωγή CSV</a></form>
<p class="muted"><?=count($visible)?> / <?=count($rows)?> εγγραφές · Προτεινόμενη τιμή = κόστος × (1 + <?=wn_e($markup)?>%). Κενό κόστος ≠ 0 €.</p><div class="tablewrap"><table><thead><tr><th>Προϊόν</th><th>Κατάσταση</th><th>Μήνες</th><th>Κόστος κατοχύρωσης</th><th>Πρόταση κατοχύρωσης</th><th>Τρέχουσα πώληση</th><th>Κόστος ανανέωσης</th><th>Πρόταση ανανέωσης</th><th>Τρέχουσα ανανέωση</th><th>Κόστος μεταφοράς</th><th>Πρόταση μεταφοράς</th></tr></thead><tbody><?php foreach($visible as $x):$e=$x['current']??[];?><tr><td><b><?=wn_e($x['product'])?></b></td><td class="<?=wn_e($x['status'])?>"><?=wn_e(['eligible'=>'Συμβατό','special'=>'Ειδικό','missing'=>'Λείπει','incomplete'=>'Ελλιπές','period'=>'Διάρκεια'][$x['status']])?></td><td><?=wn_e($x['months']??'—')?></td><td><?=wn_money($x['costs'][0])?></td><td><b><?=wn_money($x['suggest'][0])?></b></td><td><?=wn_money(wn_num($e['registration_price']??null))?></td><td><?=wn_money($x['costs'][1])?></td><td><b><?=wn_money($x['suggest'][1])?></b></td><td><?=wn_money(wn_num($e['renewal_price']??null))?></td><td><?=wn_money($x['costs'][2])?></td><td><?=wn_money($x['suggest'][2])?></td></tr><?php endforeach;?></tbody></table></div></main></body></html>

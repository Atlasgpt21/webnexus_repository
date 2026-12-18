<?php
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
function wn5e($v){return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function wn5money($v){return $v===null?'—':number_format($v,2,',','.').' €';}
function wn5cost($v){return $v!=='' && is_numeric($v)?(float)$v:null;}
function wn5period($v){if(preg_match('/^\s*(\d+)\s*years?/i',$v,$m))return (int)$m[1];if(preg_match('/^\s*year\s*$/i',$v))return 1;return null;}
$csv=__DIR__.'/../data/iphost-reseller-pricelist.csv';
if(!is_readable($csv)){http_response_code(500);exit('IPHOST CSV not found: install Phase 1 first.');}
$rows=[];$fh=fopen($csv,'r');fgetcsv($fh);
while(($r=fgetcsv($fh))!==false){if(count($r)<7)continue;$rows[mb_strtolower(trim($r[0]),'UTF-8')]=['period'=>wn5period($r[1]),'create'=>wn5cost($r[2]),'renew'=>wn5cost($r[3]),'transfer'=>wn5cost($r[4]),'reregister'=>wn5cost($r[5]),'change_owner'=>wn5cost($r[6])];}
fclose($fh);
$domain=mb_strtolower(trim((string)($_GET['domain']??'webnexus.gr')),'UTF-8');$domain=preg_replace('/\.$/u','',$domain);
$markup=is_numeric($_GET['markup']??null)?(float)$_GET['markup']:30;$markup=max(0,min(300,$markup));
$vat=24.0;
$years=filter_input(INPUT_GET,'years',FILTER_VALIDATE_INT);if(!$years)$years=2;
$operation=(string)($_GET['operation']??'create');if(!in_array($operation,['create','renew','transfer','reregister','change_owner'],true))$operation='create';
$error='';$category=null;$match=null;$kind='';$cost=null;$exVat=null;$incVat=null;$supported=false;$note='';
$valid=preg_match('/^(?=.{1,253}$)[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)+$/u',$domain)===1;
if(!$valid || preg_match('/(^|\.)-|-(\.|$)/u',$domain)){$error='Μη έγκυρη μορφή domain. Εισήγαγε πλήρες domain, π.χ. webnexus.gr.';}
else{
 // The CSV contains service labels such as ".gr latin chars", not only bare TLDs.
 // Extract the real DNS suffix from each service label before matching.
 $suffixes=[];
 foreach(array_keys($rows) as $key){
  if(preg_match('/^(\.[^\s]+)(?:\s|$)/u',$key,$m)){
   $suffixes[$m[1]]=true;
  }
 }
 $names=array_keys($suffixes);
 usort($names,static function($a,$b){return mb_strlen($b,'UTF-8')<=>mb_strlen($a,'UTF-8');});
 $suffix=null;$left=null;
 foreach($names as $key){
  $len=mb_strlen($key,'UTF-8');
  if(mb_substr($domain,-$len,null,'UTF-8')===$key && mb_strlen($domain,'UTF-8')>$len){
   $suffix=$key;
   $left=mb_substr($domain,0,mb_strlen($domain,'UTF-8')-$len,'UTF-8');
   break;
  }
 }
 if($suffix===null){$error='Δεν εντοπίστηκε υποστηριζόμενη κατάληξη στον τιμοκατάλογο.';}
 else{
  $label=mb_substr($left,mb_strrpos($left,'.',0,'UTF-8')===false?0:mb_strrpos($left,'.',0,'UTF-8')+1,null,'UTF-8');
  $hasGreek=preg_match('/\p{Greek}/u',$label)===1;$hasOtherNonLatin=preg_match('/[^a-z0-9-]/u',$label)===1 && !$hasGreek;
  $isTwo=mb_strlen($label,'UTF-8')===2;
  // A plain TLD or a generic latin category applies regardless of label length.
  // Two-character premium pricing is used only when an explicit matching row exists.
  if($hasOtherNonLatin){$error='Μη υποστηριζόμενο σύνολο χαρακτήρων: απαιτείται ειδικός έλεγχος IPHOST.';}
  elseif($hasGreek && preg_match('/[a-z]/u',$label)){$error='Μεικτοί ελληνικοί και λατινικοί χαρακτήρες: απαιτείται επιβεβαίωση κατηγορίας.';}
  else{
   $kind=$hasGreek?'greek chars':'latin chars';
   $candidate=$suffix.($isTwo?' 2':'').' '.$kind;
   if(isset($rows[$candidate]))$category=$candidate;
   elseif(!$hasGreek && isset($rows[$suffix.' '.$kind]))$category=$suffix.' '.$kind;
   elseif(!$hasGreek && isset($rows[$suffix]))$category=$suffix;
   else{$error='Δεν υπάρχει ακριβής κατηγορία IPHOST για αυτό το domain. Δεν γίνεται αυθαίρετη αντιστοίχιση.';}
   if($category!==null){
    $match=$rows[$category];$baseYears=$match['period'];
    if($operation==='create'||$operation==='renew'){
     if($baseYears===null || $baseYears<1){$note='Άγνωστη βασική διάρκεια στο export.';}
     elseif($years<$baseYears || $years%$baseYears!==0){$note='Η διάρκεια πρέπει να είναι πολλαπλάσιο της βασικής περιόδου ('.$baseYears.' έτη).';}
     elseif($match[$operation]===null){$note='Το πεδίο κόστους είναι κενό στο export — δεν θεωρείται μηδενικό.';}
     else{
      // For .gr latin chars, retain known duration-specific prices where available.
      if($category==='.gr latin chars' && $years>2){
       $create=[2=>14.8,4=>35.8,6=>56.8,8=>77.8,10=>98.8];
       $renew=[2=>21,4=>42,6=>63,8=>84,10=>105];
       $cost=($operation==='create'?$create:$renew)[$years]??null;
       $note='Ειδική πολυετής τιμή .gr latin chars από προηγούμενα στοιχεία IPHOST.';
      }else{
       $cost=round($match[$operation]*($years/$baseYears),2);
       if($years>$baseYears)$note='Ενδεικτική αναλογική τιμή ('.$years/$baseYears.' × βασικό κόστος). Επιβεβαίωσε την πραγματική χρέωση IPHOST πριν από πώληση.';
      }
      $supported=$cost!==null;
     }
    }else{$cost=$match[$operation];$supported=true;$note='Η τιμή αυτής της ενέργειας προέρχεται από το export· η διάρκεια δεν εφαρμόζεται.';}
    if($cost===null){$supported=false;$note='Το πεδίο κόστους είναι κενό στο export — δεν θεωρείται μηδενικό.';}
    if($supported){$exVat=round($cost*(1+$markup/100),2);$incVat=round($exVat*(1+$vat/100),2);}
   }
  }
 }
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>IPHOST Domain Calculator | WebNexus</title><style>
:root{color-scheme:dark}*{box-sizing:border-box}body{margin:0;background:#0b1325;color:#eaf0ff;font:14px system-ui,sans-serif}.wrap{max-width:1100px;margin:35px auto;padding:0 20px}h1{font-size:28px}a{color:#a9d0ff}.notice,.panel,.result{background:#17243b;border:1px solid #344763;border-radius:12px;padding:18px;margin:17px 0}.notice{line-height:1.65}.form{display:grid;grid-template-columns:2fr 1fr 1fr 1fr auto;gap:12px;align-items:end}.form label{display:grid;gap:7px}.form input,.form select{background:#fff;color:#152036;border:0;border-radius:7px;padding:12px;width:100%}.form button{padding:12px 18px;background:#397ee9;border:0;border-radius:7px;color:white;cursor:pointer}.metrics{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}.metric{border:1px solid #354967;border-radius:10px;padding:18px}.metric b{font-size:25px;display:block;margin-top:8px}.muted{color:#b8c9df}.warn{color:#ffd7a4}.ok{color:#a5ead1}@media(max-width:800px){.form{grid-template-columns:1fr 1fr}.form label:first-child{grid-column:1/-1}.metrics{grid-template-columns:1fr}}
</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><p><a href="/admin/iphost-pricing-proposal.php">← Προτάσεις τιμών</a> · <a href="/admin/domain-pricing.php">Domain Pricing</a></p><h1>IPHOST · Υπολογισμός τιμής ανά domain</h1><div class="notice"><strong>SAFE TEST MODE · READ ONLY</strong><br>Αναγνώριση κατηγορίας IPHOST από το πραγματικό όνομα domain, κόστος από το προσωπικό export και προτεινόμενη τιμή με ΦΠΑ 24%. Δεν αποστέλλεται αίτημα IPHOST, δεν αλλάζει βάση δεδομένων, checkout ή παραγγελίες. Η προσαύξηση 30% επί του κόστους δεν είναι καθαρό περιθώριο κέρδους.</div>
<form class="panel form" method="get"><label>Domain<input name="domain" required value="<?=wn5e($domain)?>" placeholder="webnexus.gr"></label><label>Ενέργεια<select name="operation"><?php foreach(['create'=>'Κατοχύρωση','renew'=>'Ανανέωση','transfer'=>'Μεταφορά','reregister'=>'Επανακατοχύρωση','change_owner'=>'Αλλαγή ιδιοκτήτη'] as $k=>$v):?><option value="<?=$k?>" <?=$operation===$k?'selected':''?>><?=$v?></option><?php endforeach;?></select></label><label>Διάρκεια (έτη)<select name="years"><?php foreach([1,2,3,4,5,6,7,8,9,10] as $y):?><option value="<?=$y?>" <?=$years===$y?'selected':''?>><?=$y?></option><?php endforeach;?></select></label><label>Προσαύξηση %<input type="number" name="markup" min="0" max="300" step="0.1" value="<?=wn5e($markup)?>"></label><button>Υπολογισμός</button></form>
<div class="result"><p><strong>Domain:</strong> <?=wn5e($domain)?></p><?php if($error):?><p class="warn"><?=wn5e($error)?></p><?php else:?><p><strong>Κατηγορία IPHOST:</strong> <?=wn5e($category)?></p><p><strong>Βασική περίοδος export:</strong> <?=wn5e($match['period']??'—')?> έτη</p><?php if($note):?><p class="warn"><?=wn5e($note)?></p><?php endif;?><?php endif;?><div class="metrics"><div class="metric"><span class="muted">Κόστος IPHOST χωρίς ΦΠΑ</span><b><?=wn5money($cost)?></b></div><div class="metric"><span class="muted">Προτεινόμενη πώληση χωρίς ΦΠΑ</span><b><?=wn5money($exVat)?></b></div><div class="metric"><span class="muted">Προτεινόμενη τελική τιμή με ΦΠΑ 24%</span><b><?=wn5money($incVat)?></b></div></div><p class="muted">Οι τιμές IPHOST επιβεβαιώθηκαν ως χωρίς ΦΠΑ από τον λογαριασμό σου. Η τελική τιμή είναι προεπισκόπηση και δεν έχει δημοσιευτεί στο κατάστημα.</p></div></main></body></html>

<?php
/** WebNexus IPHOST pricing administration — staged configuration only. */
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
function iph_e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
function iph_money($n): string { return $n===null ? '—' : number_format((float)$n,2,',','.').' €'; }
function iph_cost($v): ?float { $v=trim((string)$v); return $v!=='' && is_numeric($v) && (float)$v>=0 ? (float)$v : null; }
$csv=__DIR__.'/../data/iphost-reseller-pricelist.csv';
function wn_validate_csv(string $path,array $expected,array &$errors,array &$preview):bool {
 $f=fopen($path,'rb');if(!$f){$errors[]='Αδυναμία ανάγνωσης CSV.';return false;}
 $head=fgetcsv($f);if($head && isset($head[0]))$head[0]=preg_replace('/^\xEF\xBB\xBF/','',$head[0]);
 if($head!==$expected){$errors[]='Μη αναγνωρίσιμες στήλες. Αναμένονται: '.implode(', ',$expected);fclose($f);return false;}
 $seen=[];$n=0;
 while(($r=fgetcsv($f))!==false){$n++;if($r===[null])continue;
  if(count($r)!==7){$errors[]="Γραμμή $n: αναμένονται 7 στήλες.";break;}
  $key=trim($r[0]);$period=trim($r[1]);
  if($key===''||$period===''||strlen($key)>200||strlen($period)>80){$errors[]="Γραμμή $n: μη έγκυρο προϊόν ή περίοδος.";break;}
  $identity=mb_strtolower($key.'|'.$period,'UTF-8');if(isset($seen[$identity])){$errors[]="Διπλή εγγραφή: $key / $period";break;}$seen[$identity]=true;
  foreach(array_slice($r,2) as $v){$v=trim($v);if($v!==''&&(!is_numeric($v)||!is_finite((float)$v)||(float)$v<0||(float)$v>100000)){$errors[]="Γραμμή $n: μη έγκυρη τιμή κόστους.";break 2;}}
  if(count($preview)<8)$preview[]=$r;
  if($n>20000){$errors[]='Υπέρβαση 20.000 εγγραφών.';break;}
 }
 fclose($f);if($n===0)$errors[]='Το CSV είναι κενό.';return !$errors;
}
function wn_xlsx_csv(string $xlsx,string $out,array &$errors):bool {
 if(!class_exists('ZipArchive')||!class_exists('DOMDocument')){$errors[]='Απαιτούνται οι PHP extensions zip και dom.';return false;}
 $z=new ZipArchive();if($z->open($xlsx)!==true){$errors[]='Αδυναμία ανάγνωσης XLSX.';return false;}
 if($z->numFiles>100){$errors[]='Μη αναμενόμενη δομή XLSX.';$z->close();return false;}
 $shared=[];$xml=$z->getFromName('xl/sharedStrings.xml');
 if($xml!==false){$d=new DOMDocument();if(!@$d->loadXML($xml,LIBXML_NONET)){ $errors[]='Μη έγκυρο sharedStrings.xml';$z->close();return false; }$xp=new DOMXPath($d);$xp->registerNamespace('m','http://schemas.openxmlformats.org/spreadsheetml/2006/main');foreach($xp->query('//m:si') as $si){$str='';foreach($xp->query('.//m:t',$si) as $t)$str.=$t->textContent;$shared[]=$str;}}
 $sheet=$z->getFromName('xl/worksheets/sheet1.xml');$z->close();
 if($sheet===false||strlen($sheet)>12000000){$errors[]='Το πρώτο φύλλο δεν βρέθηκε ή είναι υπερβολικά μεγάλο.';return false;}
 $d=new DOMDocument();if(!@$d->loadXML($sheet,LIBXML_NONET)){$errors[]='Μη έγκυρο φύλλο Excel.';return false;}
 $xp=new DOMXPath($d);$xp->registerNamespace('m','http://schemas.openxmlformats.org/spreadsheetml/2006/main');
 $f=fopen($out,'wb');if(!$f){$errors[]='Αδυναμία δημιουργίας προσωρινού CSV.';return false;}
 $count=0;foreach($xp->query('//m:sheetData/m:row') as $row){$values=array_fill(0,7,'');foreach($xp->query('./m:c',$row) as $c){$ref=$c->getAttribute('r');if(!preg_match('/^([A-Z]+)[0-9]+$/',$ref,$m))continue;$col=0;foreach(str_split($m[1]) as $letter)$col=$col*26+ord($letter)-64;$col--;if($col<0||$col>6)continue;$v=$xp->query('./m:v',$c)->item(0);$inline=$xp->query('./m:is',$c)->item(0);$value=$v?$v->textContent:($inline?$inline->textContent:'');if($c->getAttribute('t')==='s'){$index=(int)$value;$value=$shared[$index]??'';}$values[$col]=trim($value);}
 fputcsv($f,$values);$count++;if($count>20001)break;}
 fclose($f);if(!$count){$errors[]='Κενό Excel.';return false;}return true;
}


// Native XLSX import: preview is staged in the administrator session only.
$importNotice=''; $importError=''; $importDiff=[]; $importCount=0;
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
if (!isset($_SESSION['wn_iphost_stage']) || !is_array($_SESSION['wn_iphost_stage'])) $_SESSION['wn_iphost_stage']=null;
if ($_SERVER['REQUEST_METHOD']==='POST' && in_array((string)($_POST['action']??''), ['xlsx_preview','xlsx_commit','xlsx_cancel'],true)) {
 if (!verify_csrf()) { $importError='Η συνεδρία έληξε. Ανανεώστε τη σελίδα.'; }
 elseif ($_POST['action']==='xlsx_cancel') { unset($_SESSION['wn_iphost_stage']); $importNotice='Η προεπισκόπηση ακυρώθηκε.'; }
 elseif ($_POST['action']==='xlsx_preview') {
  unset($_SESSION['wn_iphost_stage']);
  $up=$_FILES['xlsx']??null;
  if (!$up || ($up['error']??-1)!==UPLOAD_ERR_OK || ($up['size']??0)>5*1024*1024 || ($up['size']??0)<1 || strtolower(pathinfo((string)($up['name']??''),PATHINFO_EXTENSION))!=='xlsx' || !is_uploaded_file((string)$up['tmp_name'])) {
   $importError='Επίλεξε έγκυρο αρχείο XLSX έως 5 MB.';
  } else {
   $tmp=tempnam(sys_get_temp_dir(),'wnxlsx_'); $errs=[]; $sample=[];
   if ($tmp===false) $importError='Αδυναμία δημιουργίας προσωρινού αρχείου.';
   else {
    $expected=['Product','Charge Period','create','renew','transfer','reregister','change_owner'];
    if (wn_xlsx_csv($up['tmp_name'],$tmp,$errs) && wn_validate_csv($tmp,$expected,$errs,$sample)) {
     $content=file_get_contents($tmp);
     if ($content===false || strlen($content)>2000000) $importError='Ο κατάλογος υπερβαίνει το επιτρεπτό μέγεθος.';
     else {
      $_SESSION['wn_iphost_stage']=['csv'=>$content,'source_hash'=>is_file($csv)?hash_file('sha256',$csv):'', 'created'=>time()];
      $importNotice='Η προεπισκόπηση είναι έτοιμη. Δεν έχει αλλάξει καμία τιμή.';
     }
    } else $importError=implode(' · ',$errs);
    @unlink($tmp);
   }
  }
 } elseif ($_POST['action']==='xlsx_commit') {
  $stage=$_SESSION['wn_iphost_stage']??null;
  if (!is_array($stage) || time()-(int)($stage['created']??0)>1800 || !isset($stage['csv'])) $importError='Η προεπισκόπηση έληξε. Ανέβασε ξανά το Excel.';
  elseif (!is_file($csv) || !is_readable($csv) || !hash_equals((string)$stage['source_hash'],(string)hash_file('sha256',$csv))) $importError='Ο ενεργός τιμοκατάλογος άλλαξε μετά την προεπισκόπηση. Επανέλαβε τον έλεγχο.';
  else {
   $dir=__DIR__.'/../data/iphost-pricelist-backups';
   if (!is_dir($dir) && !@mkdir($dir,0700,true)) $importError='Δεν δημιουργήθηκε ο φάκελος backup.';
   elseif (!is_writable($dir) || !is_writable(dirname($csv))) $importError='Ανεπαρκή δικαιώματα εγγραφής.';
   else {
    $backup=$dir.'/iphost-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(4)).'.csv';
    $tmp=tempnam(dirname($csv),'.iphost_');
    if ($tmp===false || !copy($csv,$backup)) $importError='Απέτυχε το backup. Δεν έγινε εισαγωγή.';
    elseif (file_put_contents($tmp,$stage['csv'],LOCK_EX)!==strlen($stage['csv']) || !rename($tmp,$csv)) $importError='Απέτυχε η αντικατάσταση του καταλόγου.';
    else { @chmod($csv,0640); $importNotice='Ο τιμοκατάλογος ενημερώθηκε επιτυχώς. Δημιουργήθηκε backup: '.basename($backup); unset($_SESSION['wn_iphost_stage']); if(function_exists('audit')) audit($pdo,'iphost.pricelist.import',(int)$_SESSION['uid'],['backup'=>basename($backup)]); }
    if ($tmp!==false && is_file($tmp)) @unlink($tmp);
   }
  }
 }
}
$stage=$_SESSION['wn_iphost_stage']??null;
if (is_array($stage) && time()-(int)($stage['created']??0)<=1800 && isset($stage['csv'])) {
 $old=[]; $fh=fopen($csv,'rb'); if($fh){fgetcsv($fh);while(($r=fgetcsv($fh))!==false){if(count($r)===7)$old[mb_strtolower(trim($r[0]).'|'.trim($r[1]),'UTF-8')]=$r;}fclose($fh);}
 $stream=fopen('php://temp','w+');fwrite($stream,$stage['csv']);rewind($stream);fgetcsv($stream);
 while(($r=fgetcsv($stream))!==false){if(count($r)!==7)continue;$importCount++;$k=mb_strtolower(trim($r[0]).'|'.trim($r[1]),'UTF-8');if(!isset($old[$k]) || $old[$k]!==$r){if(count($importDiff)<40)$importDiff[]=[$r[0],$r[1],isset($old[$k])?implode(' / ',array_slice($old[$k],2)):'Νέα κατηγορία',implode(' / ',array_slice($r,2))];}unset($old[$k]);}fclose($stream);
 $removedCount=count($old);
} else {unset($_SESSION['wn_iphost_stage']);$stage=null;$removedCount=0;}

$settingsPath=__DIR__.'/../config/iphost-pricing-settings.json';
$message=''; $error='';
$settings=['default_markup'=>30.0,'overrides'=>[]];
if (is_file($settingsPath)) {
  $stored=json_decode((string)file_get_contents($settingsPath),true);
  if(is_array($stored)) $settings=array_replace($settings,$stored);
}
if (!is_array($settings['overrides'])) $settings['overrides']=[];
if (!is_readable($csv)) {http_response_code(503);exit('IPHOST price CSV is unavailable. No pricing changes were made.');}
$fh=fopen($csv,'rb'); if(!$fh){http_response_code(503);exit('Cannot open IPHOST CSV.');}
$header=fgetcsv($fh);$catalog=[];
while(($r=fgetcsv($fh))!==false){
 if(count($r)<7)continue;
 $key=mb_strtolower(trim((string)$r[0]),'UTF-8');
 if(!preg_match('/^\.[^\s,]+(?:\s+(?:2\s+)?(?:latin|greek)\s+chars)?$/u',$key))continue;
 $period=trim((string)$r[1]);
 $years=preg_match('/^(\d+)\s+years?$/i',$period,$m)?(int)$m[1]:(strcasecmp($period,'year')===0?1:0);
 if($years<1)continue;
 $catalog[$key]=['years'=>$years,'create'=>iph_cost($r[2]),'renew'=>iph_cost($r[3]),'transfer'=>iph_cost($r[4]),'reregister'=>iph_cost($r[5]),'change_owner'=>iph_cost($r[6])];
}
fclose($fh);ksort($catalog,SORT_NATURAL);
if($_SERVER['REQUEST_METHOD']==='POST' && in_array((string)($_POST['action']??''), ['default','category'],true)){
 if(!verify_csrf()){$error='Ο έλεγχος ασφαλείας απέτυχε. Ανανεώστε τη σελίδα.';}
 else {
  $action=(string)($_POST['action']??'');
  if($action==='default'){
   $raw=(string)($_POST['default_markup']??'');
   if(!is_numeric($raw)||(float)$raw<0||(float)$raw>300)$error='Η προεπιλεγμένη προσαύξηση πρέπει να είναι 0–300%.';
   else {$settings['default_markup']=(float)$raw;$message='Η προεπιλεγμένη προσαύξηση αποθηκεύτηκε για προεπισκόπηση.';}
  }elseif($action==='category'){
   $key=mb_strtolower(trim((string)($_POST['category']??'')),'UTF-8');
   $raw=trim((string)($_POST['markup']??''));
   if(!isset($catalog[$key]))$error='Άγνωστη κατηγορία IPHOST.';
   elseif($raw!==''&&(!is_numeric($raw)||(float)$raw<0||(float)$raw>300))$error='Η προσαύξηση πρέπει να είναι 0–300% ή κενή.';
   else {
    $settings['overrides'][$key]=['markup'=>$raw===''?null:(float)$raw,'active'=>isset($_POST['active'])];
    $message='Αποθηκεύτηκαν οι ρυθμίσεις της κατηγορίας '. $key .'.';
   }
  }else $error='Μη έγκυρη ενέργεια.';
  if($error===''&&$message!==''){
   $json=json_encode($settings,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
   $dir=dirname($settingsPath);
   if(!is_dir($dir)||!is_writable($dir)){$error='Ο φάκελος config δεν επιτρέπει εγγραφή. Δεν αποθηκεύτηκε αλλαγή.';$message='';}
   else {
    $tmp=tempnam($dir,'.iph_');
    if($tmp===false||file_put_contents($tmp,$json,LOCK_EX)===false||!rename($tmp,$settingsPath)){
     if($tmp!==false&&is_file($tmp))unlink($tmp);
     $error='Αποτυχία αποθήκευσης. Δεν άλλαξε η τιμολόγηση.';$message='';
    }else{ @chmod($settingsPath,0640); if(function_exists('audit'))audit($pdo,'iphost.pricing.preview.save',(int)$_SESSION['uid'],['action'=>$action]); }
   }
  }
 }
}
$q=mb_strtolower(trim((string)($_GET['q']??'')),'UTF-8');
$filter=(string)($_GET['filter']??'all');
$entries=[];$activeCount=0;$pricedCount=0;
foreach($catalog as $key=>$r){
 $override=$settings['overrides'][$key]??[];
 $active=(bool)($override['active']??true);
 if($active)$activeCount++;
 if($r['create']!==null)$pricedCount++;
 if($q!==''&&!str_contains($key,$q))continue;
 if($filter==='active'&&!$active)continue;
 if($filter==='inactive'&&$active)continue;
 if($filter==='unpriced'&&$r['create']!==null)continue;
 $markup=$override['markup']??$settings['default_markup'];
 $entries[$key]=['row'=>$r,'active'=>$active,'markup'=>$markup,'override'=>$override];
}
$page=max(1,(int)($_GET['page']??1));$perPage=20;$total=count($entries);$pages=max(1,(int)ceil($total/$perPage));$page=min($page,$pages);
$entries=array_slice($entries,($page-1)*$perPage,$perPage,true);
function iph_price(?float $cost,float $markup): ?float {return $cost===null?null:round($cost*(1+$markup/100)*1.24,2);}
function iph_page(int $page,string $q,string $filter):string{return '?'.http_build_query(['page'=>$page,'q'=>$q,'filter'=>$filter]);}
?><!doctype html>
<html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Domain Pricing | WebNexus Admin</title>
<link rel="stylesheet" href="../assets/css/wn-domain-pricing-premium.css?v=3"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>

<aside class="sidebar"><div class="logo">Web<span>Nexus</span></div><div class="logo-sub">ADMINISTRATION PORTAL</div><nav class="nav" aria-label="Διαχείριση">
<?php foreach([
['⌂','Επισκόπηση','/admin/'],['♙','Πελάτες','/admin/'],['▣','Παραγγελίες','/admin/'],['◎','Πληρωμές','/admin/'],['▤','Τιμολόγηση','/admin/'],['◉','Domains','/admin/'],['▤','Υπηρεσίες','/admin/'],['▥','Οικονομικά','/admin/'],['◷','Ανανεώσεις','/admin/'],['♧','HPF Club Sites','/admin/'],['♧','Πάροχοι','/admin/'],['⚙','Ρυθμίσεις πληρωμών','/admin/'],['♢','Ειδοποιήσεις','/admin/'],['✚','Υγεία συστήματος','/admin/']
] as $nav):?><a href="<?=iph_e($nav[2])?>" <?=$nav[1]==='Domains'?'class="active"':''?>><span class="ico"><?=iph_e($nav[0])?></span><?=iph_e($nav[1])?></a><?php endforeach;?></nav></aside>
<header class="top"><span>WebNexus · Διαχείριση</span><div><a href="/admin/">Αρχική</a><a href="/admin/domain-monitor.php">Domain Monitoring</a></div></header>
<main class="main"><section class="hero"><div class="eyebrow">WEBNEXUS / DOMAIN COMMERCE / IPHOST</div><h1>Domain Pricing</h1><p>Ενιαίος τιμοκατάλογος IPHOST · Κόστος παρόχου, τιμές λιανικής, ανανεώσεις και διαχείριση προσαύξησης ανά κατηγορία.</p><span class="badge">● SAFE TEST MODE · Μόνο δοκιμαστικές ρυθμίσεις</span></section>
<?php if($error):?><div class="alert" role="alert"><?=iph_e($error)?></div><?php elseif($message):?><div class="success" role="status"><?=iph_e($message)?></div><?php endif;?>
<section class="stats"><div class="stat"><span class="symbol">◈</span><div><small>Κατηγορίες IPHOST</small><strong><?=count($catalog)?></strong></div></div><div class="stat"><span class="symbol">✓</span><div><small>Ενεργές κατηγορίες</small><strong><?=$activeCount?></strong></div></div><div class="stat"><span class="symbol">€</span><div><small>Με κόστος κατοχύρωσης</small><strong><?=$pricedCount?></strong></div></div><div class="stat"><span class="symbol">%</span><div><small>Γενική προσαύξηση</small><strong><?=iph_e($settings['default_markup'])?>%</strong></div></div></section>
<section class="panel"><div class="settings"><div class="description"><h2>Γενικός κανόνας τιμολόγησης</h2><p class="muted">Η προσαύξηση εφαρμόζεται στο κόστος IPHOST χωρίς ΦΠΑ. Στην προεπισκόπηση προστίθεται ΦΠΑ 24%. Κάθε κατηγορία μπορεί να έχει δικό της ποσοστό.</p></div><form class="form-row" method="post"><input type="hidden" name="csrf" value="<?=iph_e(csrf())?>"><input type="hidden" name="action" value="default"><label class="markup">Προεπιλεγμένη προσαύξηση (%)<input class="field" type="number" name="default_markup" min="0" max="300" step="0.01" required value="<?=iph_e($settings['default_markup'])?>"></label><button class="btn" type="submit">Αποθήκευση κανόνα</button></form></div></section>
<section class="panel" id="iphost-xlsx-import">
<div class="panel-head"><div><h2>Ενημέρωση τιμοκαταλόγου IPHOST · Excel (.xlsx)</h2><p class="muted">Επίσημος τιμοκατάλογος reseller χωρίς ΦΠΑ · Ασφαλής προεπισκόπηση, έλεγχος διαφορών και backup πριν την εισαγωγή.</p></div><span class="count">ADMIN · XLSX</span></div>
<?php if($importError):?><div class="alert" role="alert"><?=iph_e($importError)?></div><?php endif;?>
<?php if($importNotice):?><div class="success" role="status"><?=iph_e($importNotice)?></div><?php endif;?>
<form method="post" enctype="multipart/form-data" class="form-row" style="align-items:end;flex-wrap:wrap;gap:14px;margin:18px 0">
<input type="hidden" name="csrf" value="<?=iph_e(csrf())?>"><input type="hidden" name="action" value="xlsx_preview">
<label style="flex:1;min-width:260px;font-weight:600">Αρχείο τιμοκαταλόγου IPHOST (.xlsx)<input class="field" type="file" name="xlsx" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required style="display:block;width:100%;margin-top:8px"></label>
<button class="btn" type="submit">Προεπισκόπηση τιμών</button></form>
<?php if($stage):?>
<div class="note pricing-note"><strong>Έλεγχος: <?=$importCount?> εγγραφές · <?=count($importDiff)?> διαφορές εμφανίζονται (έως 40) · <?=$removedCount?> παλιές εγγραφές απουσιάζουν.</strong><p class="muted">Οι αλλαγές δεν έχουν εφαρμοστεί. Με την επιβεβαίωση αντικαθίσταται ο ενεργός CSV μετά από backup. Η προεπισκόπηση λήγει σε 30 λεπτά.</p></div>
<?php if($importDiff):?><div class="tablewrap"><table><thead><tr><th>Προϊόν</th><th>Περίοδος</th><th>Προηγούμενες τιμές κόστους</th><th>Νέες τιμές κόστους</th></tr></thead><tbody><?php foreach($importDiff as $d):?><tr><?php foreach($d as $v):?><td><?=iph_e($v)?></td><?php endforeach;?></tr><?php endforeach;?></tbody></table></div><?php endif;?>
<div class="form-row" style="margin-top:16px;gap:12px;flex-wrap:wrap"><form method="post" onsubmit="return confirm('Επιβεβαιώνεις την αντικατάσταση του τιμοκαταλόγου IPHOST μετά από backup;')"><input type="hidden" name="csrf" value="<?=iph_e(csrf())?>"><input type="hidden" name="action" value="xlsx_commit"><button class="btn" type="submit">Επιβεβαίωση εισαγωγής</button></form><form method="post"><input type="hidden" name="csrf" value="<?=iph_e(csrf())?>"><input type="hidden" name="action" value="xlsx_cancel"><button class="btn secondary" type="submit">Ακύρωση</button></form></div>
<?php endif;?><p class="muted">Η εισαγωγή ενημερώνει μόνο τον ενεργό τιμοκατάλογο IPHOST. Δεν εκτελεί χρεώσεις ή καταχωρίσεις domain και δεν τροποποιεί υπάρχουσες παραγγελίες.</p>
</section>
<section class="panel"><div class="panel-head"><div><h2>Κατηγορίες IPHOST</h2><p class="muted">Οι τιμές προέρχονται από το CSV. Κενό κόστος σημαίνει μη διαθέσιμη τιμή, όχι μηδενική χρέωση.</p></div><span class="count"><?=number_format($total,0,',','.')?> αποτελέσματα · Σελίδα <?=$page?> / <?=$pages?></span></div>
<form class="form-row pricing-filter-form" method="get"><label class="search">Αναζήτηση κατάληξης<input class="field" type="search" name="q" value="<?=iph_e($q)?>" placeholder=".gr, .com, .eu..."></label><label class="filter">Κατάσταση<select class="field" name="filter"><option value="all" <?=$filter==='all'?'selected':''?>>Όλες</option><option value="active" <?=$filter==='active'?'selected':''?>>Ενεργές</option><option value="inactive" <?=$filter==='inactive'?'selected':''?>>Ανενεργές</option><option value="unpriced" <?=$filter==='unpriced'?'selected':''?>>Χωρίς κόστος κατοχύρωσης</option></select></label><button class="btn" type="submit">Αναζήτηση</button><a class="btn secondary" href="/admin/domain-pricing.php">Καθαρισμός</a></form>
<p class="muted responsive-table-hint">Σύρε τον πίνακα οριζόντια για να δεις όλες τις στήλες.</p>
<div class="tablewrap"><table><thead><tr><th>Κατηγορία</th><th>Περίοδος</th><th>Κόστος κατοχύρωσης</th><th>Λιανική με ΦΠΑ</th><th>Ανανέωση / Λιανική</th><th>Μεταφορά / Λιανική</th><th>Κατάσταση</th><th>Ρυθμίσεις κατηγορίας</th></tr></thead><tbody>
<?php foreach($entries as $key=>$entry):$r=$entry['row'];$m=(float)$entry['markup'];$formId='form_'.md5($key);?><tr><td><strong><?=iph_e($key)?></strong><small>IPHOST</small></td><td><?=$r['years']?> <?=$r['years']===1?'έτος':'έτη'?></td><td><span class="money"><?=iph_money($r['create'])?></span></td><td><strong class="money"><?=iph_money(iph_price($r['create'],$m))?></strong><small>Συμπ. ΦΠΑ 24%</small></td><td><span class="money"><?=iph_money($r['renew'])?></span><small>Λιανική <?=iph_money(iph_price($r['renew'],$m))?></small></td><td><span class="money"><?=iph_money($r['transfer'])?></span><small>Λιανική <?=iph_money(iph_price($r['transfer'],$m))?></small></td><td><span class="tag <?=$entry['active']?'on':'off'?>"><?=$entry['active']?'Ενεργή':'Ανενεργή'?></span></td><td><form id="<?=$formId?>" class="category-form" method="post"><input type="hidden" name="csrf" value="<?=iph_e(csrf())?>"><input type="hidden" name="action" value="category"><input type="hidden" name="category" value="<?=iph_e($key)?>"><input class="field" aria-label="Προσαύξηση <?=iph_e($key)?>" type="number" name="markup" min="0" max="300" step="0.01" placeholder="Default" value="<?=iph_e($entry['override']['markup']??'')?>" title="Κενό = γενικός κανόνας"><label class="check"><input type="checkbox" name="active" <?=$entry['active']?'checked':''?>>On</label><button type="submit" class="btn secondary">Αποθήκευση</button></form></td></tr><?php endforeach;?><?php if(!$entries):?><tr><td class="empty" colspan="8">Δεν βρέθηκαν κατηγορίες με αυτά τα κριτήρια.</td></tr><?php endif;?></tbody></table></div>
<nav class="pager" aria-label="Σελιδοποίηση"><span class="count">Εμφάνιση <?= $total ? (($page-1)*$perPage+1) : 0 ?>–<?=min($page*$perPage,$total)?> από <?=$total?></span><div class="pages"><?php if($page>1):?><a class="page" href="<?=iph_e(iph_page($page-1,$q,$filter))?>">← Προηγούμενη</a><?php endif;?><?php for($p=max(1,$page-2);$p<=min($pages,$page+2);$p++):?><a class="page <?=$p===$page?'current':''?>" <?=$p===$page?'aria-current="page"':''?> href="<?=iph_e(iph_page($p,$q,$filter))?>"><?=$p?></a><?php endfor;?><?php if($page<$pages):?><a class="page" href="<?=iph_e(iph_page($page+1,$q,$filter))?>">Επόμενη →</a><?php endif;?></div></nav></section>
<section class="panel"><h2>Δοκιμαστική λειτουργία — χωρίς δημοσίευση</h2><div class="note pricing-note"><p class="muted">Οι ρυθμίσεις αποθηκεύονται αποκλειστικά στο <code>config/iphost-pricing-settings.json</code> και <strong>δεν</strong> ενημερώνουν τον πίνακα <code>domain_pricing</code>, την αναζήτηση, το checkout ή τις παραγγελίες. Δεν εκτελείται συγχρονισμός Pointer ή κατοχύρωση IPHOST.</p></div><p class="muted">Για ειδικές διάρκειες (.gr: 2, 4, 6 κ.λπ.) και κατηγορίες χωρίς τιμή απαιτείται ξεχωριστή επιβεβαίωση πριν από την εμπορική ενεργοποίηση.</p></section><footer class="foot">WebNexus Portal · Domain Commerce · Safe Test Mode</footer></main></body></html>

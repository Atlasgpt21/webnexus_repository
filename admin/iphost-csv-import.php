<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
if (empty($_SESSION['iphost_import_csrf'])) $_SESSION['iphost_import_csrf'] = bin2hex(random_bytes(32));
$target=__DIR__.'/../data/iphost-reseller-pricelist.csv';
$expected=['Product','Charge Period','create','renew','transfer','reregister','change_owner'];
$message='';$errors=[];$preview=[];$digest='';$ready=false;
function esc($x):string{return htmlspecialchars((string)$x,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function validate_csv(string $path,array $expected,array &$errors,array &$preview):bool {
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
function xlsx_csv(string $xlsx,string $out,array &$errors):bool {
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
$changes=[];$total=0;
if($_SERVER['REQUEST_METHOD']==='POST'){
 if(!hash_equals($_SESSION['iphost_import_csrf'],(string)($_POST['csrf']??'')))$errors[]='Μη έγκυρο CSRF token.';
 elseif(!isset($_FILES['xlsx'])||$_FILES['xlsx']['error']!==UPLOAD_ERR_OK||$_FILES['xlsx']['size']>5*1024*1024||strtolower(pathinfo($_FILES['xlsx']['name'],PATHINFO_EXTENSION))!=='xlsx')$errors[]='Ανεβάστε έγκυρο XLSX έως 5 MB.';
 else{
  $tmp=tempnam(sys_get_temp_dir(),'wnxls');
  if($tmp===false)$errors[]='Αδυναμία προσωρινού αρχείου.';
  else{
   if(xlsx_csv($_FILES['xlsx']['tmp_name'],$tmp,$errors))$ready=validate_csv($tmp,$expected,$errors,$preview);
   if($ready){
    $digest=hash_file('sha256',$tmp);$old=[];
    if(is_readable($target)){$f=fopen($target,'rb');fgetcsv($f);while(($r=fgetcsv($f))!==false)if(count($r)===7)$old[mb_strtolower(trim($r[0]).'|'.trim($r[1]),'UTF-8')]=$r;fclose($f);}
    $f=fopen($tmp,'rb');fgetcsv($f);while(($r=fgetcsv($f))!==false){if(count($r)!==7)continue;$total++;$key=mb_strtolower(trim($r[0]).'|'.trim($r[1]),'UTF-8');if(!isset($old[$key])||$old[$key]!==$r){if(count($changes)<35)$changes[]=[$r[0],$r[1],isset($old[$key])?implode(' / ',array_slice($old[$key],2)):'Νέο',implode(' / ',array_slice($r,2))];}}fclose($f);
    if(($_POST['mode']??'')==='import'){
     if(!is_readable($target))$errors[]='Δεν υπάρχει ενεργός κατάλογος για ασφαλές backup.';
     else{
      $backupDir=__DIR__.'/../data/iphost-pricelist-backups';
      if(!is_dir($backupDir)&&!mkdir($backupDir,0700,true))$errors[]='Αδυναμία φακέλου backup.';
      else{
       $backup=$backupDir.'/iphost-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3)).'.csv';
       if(!copy($target,$backup))$errors[]='Απέτυχε το backup. Δεν έγινε εισαγωγή.';
       else{
        $staged=tempnam(dirname($target),'.iphost-');
        if(!$staged||!copy($tmp,$staged)||!rename($staged,$target)){$errors[]='Απέτυχε η αντικατάσταση.';if($staged&&is_file($staged))unlink($staged);}
        else{$message='Επιτυχής ενημέρωση '.$total.' εγγραφών. Backup: '.basename($backup);$ready=false;}
       }
      }
     }
    }
   }
   @unlink($tmp);
  }
 }
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>IPHOST XLSX Import</title><style>body{background:#0b1325;color:#eaf0ff;font:15px system-ui;margin:0 auto;max-width:1050px;padding:12px 14px}a{color:#8ec5ff}.panel{background:#17243b;border:1px solid #34445e;border-radius:14px;padding:24px;margin:20px 0}input,button{padding:12px;border-radius:8px}button{background:#397ee9;color:white;border:0;cursor:pointer}table{border-collapse:collapse;width:100%;font-size:13px}td,th{padding:9px;border-bottom:1px solid #34445e;text-align:left}.error{color:#ffb4b4}.ok{color:#a6f2bf}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<h2>Εισαγωγή XLSX · IPHOST</h2><div class="panel">Ανεβάστε το αυθεντικό αρχείο Excel της IPHOST. Οι τιμές είναι <b>καθαρές reseller, χωρίς ΦΠΑ</b>. Η εισαγωγή ενημερώνει τον ενεργό CSV κατάλογο που χρησιμοποιούν οι υπάρχουσες οθόνες, αφού δημιουργήσει backup. Δεν πραγματοποιεί πληρωμή, καταχώριση domain ή αλλαγή υφιστάμενων παραγγελιών.<p><b>Προσοχή:</b> Ο φάκελος <code>data/iphost-pricelist-backups</code> πρέπει να προστατεύεται από δημόσια πρόσβαση μέσω ρύθμισης web server.</p></div><?php if($message):?><div class="panel ok"><?=esc($message)?></div><?php endif;?><?php foreach($errors as $error):?><p class="error"><?=esc($error)?></p><?php endforeach;?><form class="panel" method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="<?=esc($_SESSION['iphost_import_csrf'])?>"><label>Αρχείο Excel <input type="file" name="xlsx" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required></label><p><button name="mode" value="preview">Προεπισκόπηση — χωρίς αλλαγές</button> <button name="mode" value="import" onclick="return confirm('Να δημιουργηθεί backup και να ενημερωθεί ο ενεργός κατάλογος IPHOST;')">Επιβεβαίωση εισαγωγής</button></p></form><?php if($ready):?><div class="panel ok">Επιτυχής έλεγχος <?=esc($total)?> εγγραφών. Διαφορές (έως 35): <?=count($changes)?> εμφανίζονται παρακάτω.</div><?php endif;?><?php if($changes):?><div class="panel"><h2>Δείγμα διαφορών</h2><div style="overflow:auto"><table><tr><th>Προϊόν</th><th>Περίοδος</th><th>Παλαιές τιμές</th><th>Νέες τιμές</th></tr><?php foreach($changes as $r):?><tr><?php foreach($r as $v):?><td><?=esc($v)?></td><?php endforeach;?></tr><?php endforeach;?></table></div></div><?php endif;?></body></html>

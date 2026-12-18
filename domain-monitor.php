<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store');
// Read-only RDAP lookup. Never registers, renews or changes a domain.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'rdap_lookup') {
 header('Content-Type: application/json; charset=utf-8');
 $respond = static function(array $body, int $status=200): never { http_response_code($status); echo json_encode($body,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit; };
 try {
  if (!function_exists('verify_csrf') || !verify_csrf($_POST['csrf'] ?? '')) throw new RuntimeException('Η συνεδρία έληξε. Ανανέωσε τη σελίδα.');
  $domain=strtolower(trim((string)($_POST['domain_name']??'')));
  if(strlen($domain)>253 || !preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D',$domain)) throw new RuntimeException('Συμπλήρωσε έγκυρο domain με λατινικούς χαρακτήρες.');
  if(!function_exists('curl_init')) throw new RuntimeException('Η επέκταση cURL δεν είναι διαθέσιμη στον server.');
  // rdap.org provides bootstrap routing to registry RDAP services; the public
  // registry may not publish registrar or expiration for every TLD.
  $url='https://rdap.org/domain/'.rawurlencode($domain);
  $ch=curl_init($url);
  $opts=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>13,CURLOPT_FOLLOWLOCATION=>true,CURLOPT_MAXREDIRS=>3,CURLOPT_USERAGENT=>'WebNexus-DomainMonitor/2.0 (read-only RDAP)',CURLOPT_HTTPHEADER=>['Accept: application/rdap+json, application/json'],CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2];
  if(defined('CURLOPT_PROTOCOLS_STR')) $opts[CURLOPT_PROTOCOLS_STR]='https';
  elseif(defined('CURLOPT_PROTOCOLS')) $opts[CURLOPT_PROTOCOLS]=CURLPROTO_HTTPS;
  if(defined('CURLOPT_REDIR_PROTOCOLS_STR')) $opts[CURLOPT_REDIR_PROTOCOLS_STR]='https';
  elseif(defined('CURLOPT_REDIR_PROTOCOLS')) $opts[CURLOPT_REDIR_PROTOCOLS]=CURLPROTO_HTTPS;
  curl_setopt_array($ch,$opts);
  $raw=curl_exec($ch); $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); $err=curl_error($ch); curl_close($ch);
  if($raw===false || $http<200 || $http>=300) throw new RuntimeException('Δεν ήταν δυνατή η ανάκτηση RDAP για αυτό το domain (HTTP '.($http?:'—').').'.($err?' '.$err:''));
  if(strlen($raw)>1024*1024) throw new RuntimeException('Η απάντηση RDAP είναι υπερβολικά μεγάλη.');
  $data=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
  if(!is_array($data) || (!isset($data['ldhName']) && !isset($data['unicodeName']) && !isset($data['objectClassName']))) throw new RuntimeException('Η υπηρεσία δεν επέστρεψε αναγνωρίσιμα στοιχεία domain.');
  $registrar='';
  foreach(($data['entities']??[]) as $entity){
   if(!is_array($entity) || !in_array('registrar',$entity['roles']??[],true)) continue;
   foreach(($entity['vcardArray'][1]??[]) as $entry){if(is_array($entry) && ($entry[0]??'')==='fn' && is_string($entry[3]??null)){$registrar=trim($entry[3]);break;}}
   if(!$registrar && is_string($entity['handle']??null)) $registrar=trim($entity['handle']);
   if($registrar) break;
  }
  $expiry='';$created='';
  foreach(($data['events']??[]) as $event){
   if(!is_array($event))continue;
   $kind=strtolower((string)($event['eventAction']??'')); $date=(string)($event['eventDate']??'');
   if(!preg_match('/^\d{4}-\d{2}-\d{2}/',$date))continue;
   $date=substr($date,0,10);
   $dt=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
   if(!$dt || $dt->format('Y-m-d')!==$date)continue;
   if(in_array($kind,['expiration','expiry','registration expiration'],true))$expiry=$date;
   if(in_array($kind,['registration','created'],true))$created=$date;
  }
  $respond(['ok'=>true,'domain'=>$domain,'registrar'=>mb_substr($registrar,0,160),'expires_on'=>$expiry,'created_on'=>$created,'source'=>'RDAP','partial'=>($registrar===''||$expiry==='')]);
 } catch(Throwable $e){$respond(['ok'=>false,'message'=>$e->getMessage()],422);}
}

$h=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$error=''; $message='';
try { $pdo->query('SELECT id FROM wn_monitored_domains LIMIT 1'); }
catch(Throwable $e) { http_response_code(503); exit('Domain Monitoring: λείπει ο πίνακας. Εκτέλεσε πρώτα το migrations/wn_monitored_domains.sql στο phpMyAdmin.'); }
if ($_SERVER['REQUEST_METHOD']==='POST') {
 try {
  if(!function_exists('verify_csrf') || !verify_csrf($_POST['csrf']??'')) throw new RuntimeException('Η συνεδρία έληξε. Ανανέωσε τη σελίδα.');
  $action=(string)($_POST['action']??'');
  $id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT);
  if($action==='delete') {
   if(!$id || $id<1) throw new RuntimeException('Μη έγκυρη εγγραφή.');
   $q=$pdo->prepare('DELETE FROM wn_monitored_domains WHERE id=?');$q->execute([$id]);
   $message='Το domain αφαιρέθηκε από την παρακολούθηση.';
  } elseif($action==='save') {
   $domain=strtolower(trim((string)($_POST['domain_name']??'')));
   $registrar=trim((string)($_POST['registrar']??''));
   $expiry=trim((string)($_POST['expires_on']??''));
   $notes=trim((string)($_POST['notes']??''));
   if(strlen($domain)>253 || !preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D',$domain)) throw new RuntimeException('Συμπλήρωσε έγκυρο domain με λατινικούς χαρακτήρες (π.χ. example.gr).');
   if($registrar==='' || mb_strlen($registrar)>160) throw new RuntimeException('Συμπλήρωσε registrar (έως 160 χαρακτήρες).');
   $dt=DateTimeImmutable::createFromFormat('!Y-m-d',$expiry);
   if(!$dt || $dt->format('Y-m-d')!==$expiry) throw new RuntimeException('Συμπλήρωσε έγκυρη ημερομηνία λήξης.');
   if(mb_strlen($notes)>5000) throw new RuntimeException('Οι σημειώσεις είναι πολύ μεγάλες.');
   if($id && $id>0) {
    $q=$pdo->prepare('UPDATE wn_monitored_domains SET domain_name=?,registrar=?,expires_on=?,notes=? WHERE id=?');
    $q->execute([$domain,$registrar,$expiry,$notes,$id]);
   } else {
    $q=$pdo->prepare('INSERT INTO wn_monitored_domains (domain_name,registrar,expires_on,notes) VALUES (?,?,?,?)');
    $q->execute([$domain,$registrar,$expiry,$notes]);
   }
   $message='Το domain αποθηκεύτηκε.';
  } else throw new RuntimeException('Μη έγκυρη ενέργεια.');
 } catch(PDOException $e) { $error=$e->getCode()==='23000'?'Το domain υπάρχει ήδη.':'Η αποθήκευση απέτυχε. Ελέγξτε τα δεδομένα.'; }
   catch(Throwable $e) { $error=$e->getMessage(); }
}
$edit=null;
if(isset($_GET['edit'])) { $id=filter_var($_GET['edit'],FILTER_VALIDATE_INT);if($id){$q=$pdo->prepare('SELECT * FROM wn_monitored_domains WHERE id=?');$q->execute([$id]);$edit=$q->fetch()?:null;} }
$rows=$pdo->query('SELECT *, DATEDIFF(expires_on,CURDATE()) AS days_left FROM wn_monitored_domains ORDER BY expires_on ASC,domain_name ASC')->fetchAll();
$total=count($rows);$expired=0;$soon=0;
foreach($rows as $r){if((int)$r['days_left']<0)$expired++;elseif((int)$r['days_left']<=30)$soon++;}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Domain Monitoring | WebNexus</title><link rel="stylesheet" href="/assets/css/wn-domain-monitor.css?v=1"></head><body>
<header class="top"><a class="brand" href="/admin/">Web<span>Nexus</span> <small>ADMIN</small></a><nav><a href="/admin/">← Αρχική Admin</a><a href="/admin/domain-monitor.php">Domain Monitoring</a></nav></header>
<main><div class="intro"><div><div class="eyebrow">WEBNEXUS / DOMAIN MONITORING</div><h1>Παρακολούθηση Domains</h1><p>Registrar, ημερομηνία λήξης και ανανεώσεις — ανεξάρτητα από πάροχο.</p></div><div class="tag">RDAP + χειροκίνητη επιβεβαίωση</div></div>
<div class="stats"><div><span>Σύνολο domains</span><strong><?= $total ?></strong></div><div><span>Λήγουν σε 30 ημέρες</span><strong><?= $soon ?></strong></div><div><span>Έχουν λήξει</span><strong><?= $expired ?></strong></div></div>
<?php if($error): ?><div class="alert error"><?= $h($error) ?></div><?php endif; ?><?php if($message): ?><div class="alert success"><?= $h($message) ?></div><?php endif; ?>
<div class="layout"><section class="panel"><h2><?= $edit?'Επεξεργασία domain':'Προσθήκη domain' ?></h2><p class="hint">Η καταχώριση δεν πραγματοποιεί αγορά, ανανέωση ή αλλαγή DNS.</p><form method="post"><input type="hidden" name="csrf" value="<?= $h(csrf()) ?>"><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= $h($edit['id']??'') ?>"><label>Domain<input required name="domain_name" placeholder="example.gr" maxlength="253" value="<?= $h($edit['domain_name']??'') ?>"></label><div class="rdap-controls"><button type="button" id="rdap-lookup">Αυτόματη αναζήτηση RDAP</button><span id="rdap-status" role="status" aria-live="polite"></span></div><label>Registrar<input required name="registrar" maxlength="160" placeholder="π.χ. IPHOST, Pointer, GoDaddy" value="<?= $h($edit['registrar']??'') ?>"></label><label>Ημερομηνία λήξης<input required type="date" name="expires_on" value="<?= $h($edit['expires_on']??'') ?>"></label><label>Σημειώσεις (προαιρετικά)<textarea name="notes" rows="3" maxlength="5000" placeholder="Στοιχεία ανανέωσης, λογαριασμός registrar κ.λπ."><?= $h($edit['notes']??'') ?></textarea></label><div class="actions"><button type="submit">Αποθήκευση domain</button><?php if($edit): ?><a href="/admin/domain-monitor.php">Ακύρωση</a><?php endif; ?></div></form></section>
<section class="panel wide"><div class="heading"><div><h2>Τα domains μου</h2><p class="hint">Ταξινόμηση με βάση την ημερομηνία λήξης.</p></div></div><div class="tablewrap"><table><thead><tr><th>Domain</th><th>Registrar</th><th>Λήξη</th><th>Κατάσταση</th><th>Ενέργειες</th></tr></thead><tbody><?php foreach($rows as $r): $d=(int)$r['days_left'];$class=$d<0?'bad':($d<=30?'warn':'good');$label=$d<0?'Έληξε πριν '.abs($d).' ημέρες':($d===0?'Λήγει σήμερα':($d<=30?'Σε '.$d.' ημέρες':'Ενεργό · '.$d.' ημέρες')); ?><tr><td><strong><?= $h($r['domain_name']) ?></strong><?php if($r['notes']): ?><small title="<?= $h($r['notes']) ?>"><?= $h(mb_strimwidth($r['notes'],0,75,'…')) ?></small><?php endif; ?></td><td><?= $h($r['registrar']) ?></td><td><?= $h(date('d/m/Y',strtotime($r['expires_on']))) ?></td><td><span class="pill <?= $class ?>"><?= $h($label) ?></span></td><td class="cellactions"><a href="?edit=<?= (int)$r['id'] ?>">Επεξεργασία</a><form method="post"><input type="hidden" name="csrf" value="<?= $h(csrf()) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="delete" type="submit">Αφαίρεση</button></form></td></tr><?php endforeach; ?><?php if(!$rows): ?><tr><td colspan="5" class="empty">Δεν έχουν καταχωριστεί domains ακόμη.</td></tr><?php endif; ?></tbody></table></div></section></div><footer>Τα στοιχεία RDAP είναι πληροφοριακά και απαιτούν επιβεβαίωση πριν την αποθήκευση. Δεν εκτελείται αυτόματη ανανέωση ή αγορά.</footer></main><script>
(()=>{
 const btn=document.getElementById('rdap-lookup'),status=document.getElementById('rdap-status'),form=btn.closest('form');
 const domain=form.elements.namedItem('domain_name'),registrar=form.elements.namedItem('registrar'),expiry=form.elements.namedItem('expires_on');
 btn.addEventListener('click',async()=>{
  const value=domain.value.trim();if(!value){status.textContent='Συμπλήρωσε πρώτα το domain.';return;}
  btn.disabled=true;status.textContent='Αναζήτηση…';
  try{
   const payload=new FormData();payload.set('action','rdap_lookup');payload.set('csrf',form.elements.namedItem('csrf').value);payload.set('domain_name',value);
   const res=await fetch(window.location.pathname,{method:'POST',body:payload,credentials:'same-origin',headers:{'Accept':'application/json'}});
   const data=await res.json();if(!res.ok||!data.ok)throw new Error(data.message||'Η αναζήτηση απέτυχε.');
   // Never silently replace a saved value; the administrator approves overwrites.
   if(data.registrar && (!registrar.value || confirm('Να αντικατασταθεί ο υπάρχων registrar με «'+data.registrar+'»;')))registrar.value=data.registrar;
   if(data.expires_on && (!expiry.value || confirm('Να αντικατασταθεί η υπάρχουσα ημερομηνία λήξης με '+data.expires_on+';')))expiry.value=data.expires_on;
   status.textContent=data.partial?'Η αναζήτηση ολοκληρώθηκε, αλλά λείπουν ορισμένα στοιχεία. Συμπλήρωσέ τα χειροκίνητα.':'Βρέθηκαν στοιχεία RDAP. Έλεγξέ τα και πάτησε Αποθήκευση.';
  }catch(e){status.textContent=e.message+' Μπορείς να καταχωρίσεις τα στοιχεία χειροκίνητα.';}
  finally{btn.disabled=false;}
 });
})();
</script></body></html>

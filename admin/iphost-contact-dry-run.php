<?php
declare(strict_types=1);
/** Local-only IPHOST contact dry run. Never invokes HTTP or registrar APIs. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'");
function eh($v): string { return htmlspecialchars((string)$v, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
function sv($v): string { return is_string($v)?trim($v):''; }
$order=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:20;
$item=filter_input(INPUT_GET,'item_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
$issues=[];$error='';$notice='';$record=null;$previous=[];$hash='';$payload=[];
try {
 $sql="SELECT oi.id AS item_id,oi.reference,o.payment_status,s.registrant_confirmed,d.draft_json,d.confirmed_at FROM order_items oi JOIN orders o ON o.id=oi.order_id LEFT JOIN domain_registration_snapshots s ON s.order_item_id=oi.id LEFT JOIN iphost_contact_drafts d ON d.order_item_id=oi.id WHERE o.id=? AND oi.item_type='domain_registration'".($item?' AND oi.id=?':'')." ORDER BY oi.id LIMIT 1";
 $q=$pdo->prepare($sql);$q->execute($item?[$order,$item]:[$order]);$record=$q->fetch(PDO::FETCH_ASSOC);
 if(!$record) throw new RuntimeException('Δεν βρέθηκε domain item.');
 $item=(int)$record['item_id'];
 if(!$record['confirmed_at'] || !is_string($record['draft_json'])) throw new RuntimeException('Δεν υπάρχει επιβεβαιωμένο Contact Draft.');
 $data=json_decode($record['draft_json'],true,512,JSON_THROW_ON_ERROR);
 if(!is_array($data)) throw new RuntimeException('Το Draft δεν είναι έγκυρο JSON.');
 $countries=json_decode((string)@file_get_contents(__DIR__.'/../data/iphost-countries-reference.json'),true);
 if(!is_array($countries)) $countries=[];
 $type=sv($data['type']??'');$cc=strtoupper(sv($data['country_code']??''));
 if(!in_array($type,['1','2'],true))$issues[]='Μη έγκυρος τύπος επαφής.';
 foreach(['name','int_name','address','int_address','city','int_city','province','int_province','postcode'] as $f) if(sv($data[$f]??'')==='')$issues[]='Λείπει '.$f;
 foreach($type==='1'?['surname','int_surname']:($type==='2'?['organization','int_organization']:[]) as $f)if(sv($data[$f]??'')==='')$issues[]='Λείπει '.$f;
 if(!filter_var(sv($data['email']??''),FILTER_VALIDATE_EMAIL))$issues[]='Μη έγκυρο email.';
 if(!isset($countries[$cc]['id']))$issues[]='Άγνωστο country_id.';
 foreach(['int_name','int_address','int_city','int_province'] as $f){if(!preg_match('/^[\x20-\x7e]+$/D',sv($data[$f]??'')))$issues[]='Μη λατινική γραφή: '.$f;}
 foreach($type==='1'?['int_surname']:($type==='2'?['int_organization']:[]) as $f)if(!preg_match('/^[\x20-\x7e]+$/D',sv($data[$f]??'')))$issues[]='Μη λατινική γραφή: '.$f;
 $tel=sv($data['telephone']??'');$mob=sv($data['mobile']??'');$pat='/^\+[1-9][0-9]{0,2}\.[0-9]{4,15}$/D';
 if(!$tel&&!$mob)$issues[]='Απαιτείται τηλέφωνο ή κινητό.';
 if($tel&&!preg_match($pat,$tel))$issues[]='Μη έγκυρο τηλέφωνο.';
 if($mob&&!preg_match($pat,$mob))$issues[]='Μη έγκυρο κινητό.';
 if((int)$record['registrant_confirmed']!==1)$issues[]='Μη επιβεβαιωμένο αρχικό snapshot.';
 if($record['payment_status']!=='paid')$issues[]='Η παραγγελία δεν είναι paid.';
 $payload=['type'=>(int)$type,'name'=>sv($data['name']??''),'int_name'=>sv($data['int_name']??''),'surname'=>$type==='1'?sv($data['surname']??''):'','int_surname'=>$type==='1'?sv($data['int_surname']??''):'','organization'=>$type==='2'?sv($data['organization']??''):'','int_organization'=>$type==='2'?sv($data['int_organization']??''):'','email'=>sv($data['email']??''),'address'=>sv($data['address']??''),'int_address'=>sv($data['int_address']??''),'city'=>sv($data['city']??''),'int_city'=>sv($data['int_city']??''),'province'=>sv($data['province']??''),'int_province'=>sv($data['int_province']??''),'postcode'=>sv($data['postcode']??''),'country_id'=>$countries[$cc]['id']??null,'telephones'=>$tel?[$tel]:[],'mobiles'=>$mob?[$mob]:[],'faxes'=>[],'tax_id'=>sv($data['tax_id']??''),'tax_office'=>sv($data['tax_office']??''),'occupation'=>sv($data['occupation']??'')];
 $hash=hash('sha256',json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
 if($_SERVER['REQUEST_METHOD']==='POST'){
  if(!verify_csrf())throw new RuntimeException('Μη έγκυρο CSRF token.');
  if((int)($_POST['item_id']??0)!==$item)throw new RuntimeException('Μη έγκυρο item.');
  if(!hash_equals($hash,(string)($_POST['fingerprint']??'')))throw new RuntimeException('Το Draft άλλαξε. Ανανέωσε τη σελίδα.');
  $status=$issues?'blocked':'simulated';
  $q=$pdo->prepare('INSERT INTO iphost_contact_dry_runs(order_item_id,payload_sha256,result_status,issue_count,created_by) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)');
  $q->execute([$item,$hash,$status,count($issues),(int)($_SESSION['uid']??0)]);
  $notice=$q->rowCount()===1?'Το Dry Run καταγράφηκε τοπικά.':'Το ίδιο Dry Run έχει ήδη καταγραφεί — δεν δημιουργήθηκε δεύτερη εγγραφή.';
 }
 $q=$pdo->prepare('SELECT id,result_status,issue_count,created_at FROM iphost_contact_dry_runs WHERE order_item_id=? ORDER BY id DESC LIMIT 10');$q->execute([$item]);$previous=$q->fetchAll(PDO::FETCH_ASSOC);
} catch(Throwable $e){$error=$e instanceof RuntimeException?$e->getMessage():'Αδυναμία ελέγχου ή καταγραφής. Βεβαιώσου ότι έχει εκτελεστεί το SQL εγκατάστασης.';}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · IPHOST Contact Dry Run</title><style>*{box-sizing:border-box}body{margin:0;background:#f1f5fc;color:#142c4e;font:14px system-ui,Arial}.wrap{max-width:960px;margin:28px auto;padding:0 16px}.hero{padding:29px;border-radius:18px;background:linear-gradient(115deg,#0a1d3b,#1959ae);color:#fff}.hero h1{margin:9px 0}.hero p{color:#d9e9ff;line-height:1.6}.lock{display:inline-block;background:#ffe5e3;color:#9c2424;font-weight:800;border-radius:8px;padding:9px}.panel{background:#fff;border:1px solid #dce6f4;border-radius:15px;padding:22px;margin-top:16px}.muted{color:#607590}.btn{background:#245fd4;color:white;padding:11px 15px;border:0;border-radius:8px;font-weight:700;cursor:pointer}a{color:#1957b7}li{margin:8px 0}.ok{color:#14783e}.bad{color:#a32b2b}table{border-collapse:collapse;width:100%}th,td{border-bottom:1px solid #e0e8f4;text-align:left;padding:10px}code{overflow-wrap:anywhere}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><small>WEBNEXUS · IPHOST · CONTACT PROVISIONING</small><h1>Contact Provisioning — Dry Run</h1><span class="lock">NO HTTP · NO POST /contact · NO DOMAIN REGISTRATION</span><p>Έλεγχος επιβεβαιωμένου προσχεδίου, τοπική καταγραφή και αποτροπή διπλής καταγραφής με SHA-256. Καμία επικοινωνία με την IPHOST.</p></header><p><a href="/admin/iphost-contact-draft.php?order_id=<?= (int)$order ?>&amp;item_id=<?= (int)$item ?>">← Στοιχεία κατόχου</a> · <a href="/admin/orders.php">Παραγγελίες</a></p><section class="panel"><form method="get"><label>Παραγγελία # <input type="number" min="1" name="order_id" value="<?= (int)$order ?>" required></label> <button class="btn" type="submit">Φόρτωση</button></form></section><?php if($error):?><section class="panel bad"><?=eh($error)?></section><?php else: ?><section class="panel"><h2>Παραγγελία #<?= (int)$order ?> · <?=eh($record['reference'])?></h2><p class="muted">Item #<?= (int)$item ?> · <?=eh($record['payment_status'])?> · Draft: <?=eh($record['confirmed_at'])?></p><h3 class="<?= $issues?'bad':'ok' ?>"><?= $issues?'BLOCKED — '.count($issues).' εκκρεμότητες':'VALIDATED — Βασικοί έλεγχοι επιτυχείς' ?></h3><?php if($issues):?><ul><?php foreach($issues as $issue):?><li><?=eh($issue)?></li><?php endforeach ?></ul><?php endif ?><p>Η επιτυχία του Dry Run <strong>δεν επιβεβαιώνει την ταυτότητα επαφής στην IPHOST</strong> και δεν επιτρέπει LIVE δημιουργία.</p><p class="muted">Fingerprint (χωρίς προσωπικά δεδομένα): <code><?=eh($hash)?></code></p><form method="post"><input type="hidden" name="csrf" value="<?=eh(csrf())?>"><input type="hidden" name="item_id" value="<?= (int)$item ?>"><input type="hidden" name="fingerprint" value="<?=eh($hash)?>"><button class="btn" type="submit">Εκτέλεση και καταγραφή Dry Run (μόνο τοπικά)</button></form><?php if($notice):?><p class="ok"><?=eh($notice)?></p><?php endif ?></section><section class="panel"><h3>Ιστορικό τοπικών προσομοιώσεων</h3><?php if(!$previous):?><p class="muted">Δεν υπάρχει καταγραφή ακόμη.</p><?php else:?><table><thead><tr><th>ID</th><th>Αποτέλεσμα</th><th>Εκκρεμότητες</th><th>Ημερομηνία</th></tr></thead><tbody><?php foreach($previous as $entry):?><tr><td><?= (int)$entry['id'] ?></td><td><?=eh($entry['result_status'])?></td><td><?= (int)$entry['issue_count'] ?></td><td><?=eh($entry['created_at'])?></td></tr><?php endforeach ?></tbody></table><?php endif ?></section><?php endif ?></main></body></html>

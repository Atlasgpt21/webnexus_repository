<?php
declare(strict_types=1);
/** WebNexus Phase 3 — read-only IPHOST provisioning control center. No registrar writes. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
$oid=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 20;
$records=[];$error='';$success='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!verify_csrf()) { http_response_code(403); exit('Invalid CSRF'); }
    $itemId=filter_var($_POST['item_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (($_POST['action']??'')!=='create_mock' || !$itemId) {
        $error='Μη έγκυρη ενέργεια.';
    } else {
        try {
            $pdo->beginTransaction();
            $st=$pdo->prepare("SELECT oi.id,oi.order_id,oi.reference,oi.quantity,o.payment_status,o.status,o.currency,s.domain,s.registration_years,s.registrant_json,s.registrant_confirmed,s.nameserver1,s.nameserver2,(SELECT COUNT(*) FROM provisioning_jobs p WHERE p.item_id=oi.id) AS real_jobs FROM order_items oi JOIN orders o ON o.id=oi.order_id LEFT JOIN domain_registration_snapshots s ON s.order_item_id=oi.id WHERE oi.id=? AND oi.order_id=? AND oi.item_type='domain_registration' FOR UPDATE");
            $st->execute([$itemId,$oid]);$item=$st->fetch(PDO::FETCH_ASSOC);
            if (!$item) throw new RuntimeException('Δεν βρέθηκε η καταχώριση domain της παραγγελίας.');
            $domain=strtolower(trim((string)$item['reference']));
            if (!in_array((string)$item['payment_status'],['paid','test_paid'],true) || !in_array((string)$item['status'],['processing','paid'],true)) throw new RuntimeException('Η παραγγελία δεν είναι σε κατάλληλη κατάσταση για δοκιμή.');
            if ((string)$item['currency']!=='EUR' || (int)$item['quantity']!==1 || (int)$item['real_jobs']!==0) throw new RuntimeException('Έλεγχος ασφάλειας: νόμισμα, ποσότητα ή υπάρχουσα εργασία.');
            if (!preg_match('/^(?=.{3,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$domain)) throw new RuntimeException('Μη έγκυρο domain.');
            if (strtolower((string)$item['domain'])!==$domain || (int)$item['registration_years']<1 || trim((string)$item['registrant_json'])==='' || (int)$item['registrant_confirmed']!==1) throw new RuntimeException('Ελλιπές snapshot ή στοιχεία κατόχου.');
            $ns1=trim((string)$item['nameserver1']);$ns2=trim((string)$item['nameserver2']);
            if ($ns1==='' || $ns2==='' || strcasecmp($ns1,$ns2)===0) throw new RuntimeException('Μη έγκυροι nameservers.');
            $st=$pdo->prepare("INSERT INTO iphost_mock_jobs(order_id,item_id,action,status,created_by) VALUES(?,?,'domain_registration','queued',?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)");
            $st->execute([(int)$item['order_id'],$itemId,(int)($_SESSION['uid']??0)]);
            $jobId=(int)$pdo->lastInsertId();
            $st=$pdo->prepare('SELECT COUNT(*) FROM iphost_mock_events WHERE job_id=?');$st->execute([$jobId]);
            if ((int)$st->fetchColumn()===0) {
                $st=$pdo->prepare("INSERT INTO iphost_mock_events(job_id,event_type,old_status,new_status,actor_id) VALUES(?,'created',NULL,'queued',?)");
                $st->execute([$jobId,(int)($_SESSION['uid']??0)]);
            }
            $pdo->commit();
            $success='Η δοκιμαστική εργασία #'.$jobId.' είναι καταχωρισμένη. Δεν πραγματοποιήθηκε κλήση στην IPHOST.';
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error=$ex instanceof RuntimeException?$ex->getMessage():'Η δημιουργία Mock εργασίας απέτυχε. Ελέγξτε τους πίνακες iphost_mock_jobs / iphost_mock_events.';
        }
    }
}

try {
 $sql="SELECT o.id AS order_id,o.status AS order_status,o.payment_status,o.provisioning_status,o.currency,o.total,oi.id AS item_id,oi.item_type,oi.reference,oi.quantity,oi.provider_cost,s.domain AS snapshot_domain,s.registration_years,s.nameserver1,s.nameserver2,s.registrant_confirmed,CASE WHEN s.registrant_json IS NOT NULL AND s.registrant_json<>'' THEN 1 ELSE 0 END AS has_registrant,(SELECT COUNT(*) FROM provisioning_jobs p WHERE p.item_id=oi.id) AS provisioning_jobs,(SELECT COUNT(*) FROM iphost_mock_jobs m WHERE m.item_id=oi.id) AS mock_jobs FROM orders o JOIN order_items oi ON oi.order_id=o.id LEFT JOIN domain_registration_snapshots s ON s.order_item_id=oi.id WHERE o.id=? AND oi.item_type IN ('domain_registration','domain_renewal','domain_transfer') ORDER BY oi.id";
 $stmt=$pdo->prepare($sql);$stmt->execute([$oid]);$records=$stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(Throwable $e) {$error='Δεν ήταν δυνατή η ανάγνωση των στοιχείων. Ελέγξτε ότι έχουν εγκατασταθεί τα migrations του Portal.';}
function p3h($v):string {return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function p3checks(array $r):array {
 $out=[];
 $out['Πληρωμή Sandbox']=in_array((string)$r['payment_status'],['paid','test_paid'],true)?'Εμφανίζεται ως πληρωμένη — απαιτείται ανεξάρτητη επαλήθευση πριν από LIVE':'Δεν εμφανίζεται πληρωμένη';
 $out['Domain']=preg_match('/^(?=.{3,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',strtolower((string)$r['reference']))?'Έγκυρη βασική μορφή':'Χρειάζεται διόρθωση';
 $out['Ποσότητα']=(int)$r['quantity']===1?'1':'Απαιτείται 1';
 $out['Στοιχεία καταχώρισης']=((string)$r['item_type']==='domain_registration' && (string)$r['snapshot_domain']===strtolower((string)$r['reference']) && (int)$r['registration_years']>0)?'Snapshot και διάρκεια υπάρχουν':'Απαιτείται επιβεβαίωση';
 $out['Στοιχεία κατόχου']=((int)$r['has_registrant']===1 && (int)$r['registrant_confirmed']===1)?'Επιβεβαιωμένα στο snapshot':'Λείπουν ή δεν επιβεβαιώθηκαν';
 $n1=trim((string)$r['nameserver1']);$n2=trim((string)$r['nameserver2']);
 $out['Nameservers']=($n1!=='' && $n2!=='' && strcasecmp($n1,$n2)!==0)?'Δύο διαφορετικοί':'Λείπουν ή είναι ίδιοι';
 $out['Προηγούμενες εργασίες']=((int)$r['provisioning_jobs']===0)?'Καμία καταγεγραμμένη':'Υπάρχουν — απαιτείται έλεγχος για διπλή ενέργεια';
 $out['Νόμισμα']=((string)$r['currency']==='EUR')?'EUR':'Απαιτείται έλεγχος';
 return $out;
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus | IPHOST Provisioning</title><style>
:root{font-family:Inter,system-ui,-apple-system,Segoe UI,sans-serif;color:#172d51;background:#f1f5ff}*{box-sizing:border-box}body{margin:0}.wrap{max-width:1120px;margin:46px auto;padding:0 20px}.hero{background:linear-gradient(115deg,#07182f,#1554a4);border-radius:20px;padding:30px;color:white;box-shadow:0 18px 40px #163c7420}.eyebrow{font-size:11px;letter-spacing:2px;text-transform:uppercase;color:#8bc9ff;font-weight:800}h1{font-size:29px;margin:10px 0}h2{font-size:19px;margin:0 0 12px}.hero p{color:#cbdcf1;margin:0;line-height:1.6}.nav{display:flex;flex-wrap:wrap;gap:10px;margin:18px 0}.btn{display:inline-block;border:0;border-radius:10px;background:#e7effe;color:#123a77;text-decoration:none;padding:12px 15px;font-size:13px;font-weight:750;cursor:pointer}.btn.primary{background:linear-gradient(110deg,#1469f7,#6d4bea);color:white}.panel{background:#fff;border:1px solid #dae5f5;border-radius:17px;padding:22px;margin-top:17px;box-shadow:0 12px 25px #14376a09}.grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px}.metric{background:#f3f7fd;border:1px solid #e0eaf8;border-radius:12px;padding:14px}.metric small{display:block;color:#6b809f;margin-bottom:8px}.metric strong{overflow-wrap:anywhere}table{width:100%;border-collapse:collapse;font-size:13px}td{padding:11px 8px;border-bottom:1px solid #e8eef7;vertical-align:top}td:last-child{text-align:right}.notice{padding:13px 15px;border-radius:11px;background:#fff5e8;border:1px solid #f2d5aa;color:#8a5616;margin-top:14px;font-size:13px;line-height:1.6}.ok{color:#067c58}.muted{color:#647a98}.actions{display:flex;gap:9px;flex-wrap:wrap;margin-top:16px}input{border:1px solid #cadbf1;border-radius:9px;padding:11px;font-size:15px;width:100px}label{font-size:13px}.empty{padding:25px;color:#687d9b}@media(max-width:650px){.grid{grid-template-columns:repeat(2,1fr)}.wrap{margin-top:18px}.hero{padding:23px}h1{font-size:23px}}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><div class="eyebrow">WebNexus · IPHOST · Phase 3 · Safe Test</div><h1>Έλεγχος κατοχύρωσης Domain</h1><p>Κεντρική οθόνη ελέγχου παραγγελίας, στοιχείων κατόχου και δοκιμαστικής ροής. Καμία πραγματική καταχώριση, ανανέωση, μεταφορά ή χρέωση δεν εκτελείται από αυτή τη σελίδα.</p></header>
<nav class="nav"><a class="btn" href="/admin/orders.php">← Παραγγελίες</a><a class="btn" href="/admin/iphost-order-readiness.php">Αναλυτικός έλεγχος</a><a class="btn" href="/admin/iphost-provisioning-simulator.php">Προσομοιωτής</a><a class="btn" href="/admin/iphost-mock-queue.php">Δοκιμαστική ουρά</a><a class="btn" href="/admin/iphost-live-locked.php?order_id=<?= (int)$oid ?>">LIVE Registration · Locked Preview</a></nav>
<section class="panel"><form method="get"><label for="order_id">Αριθμός παραγγελίας</label> <input id="order_id" type="number" min="1" name="order_id" value="<?=p3h($oid)?>" required> <button class="btn primary">Έλεγχος παραγγελίας</button></form></section>
<?php if($success):?><section class="panel"><p class="ok"><?=p3h($success)?></p><a class="btn" href="/admin/iphost-mock-queue.php">Προβολή Mock Queue →</a></section><?php endif;?>
<?php if($error):?><section class="panel"><div class="notice"><?=p3h($error)?></div></section><?php elseif(!$records):?><section class="panel empty">Δεν βρέθηκαν στοιχεία domain για την παραγγελία #<?=p3h($oid)?>.</section><?php else:foreach($records as $r):$checks=p3checks($r);?><section class="panel"><h2>Παραγγελία #<?=p3h($r['order_id'])?> · <?=p3h($r['reference'])?></h2><div class="grid"><div class="metric"><small>Παραγγελία</small><strong><?=p3h($r['order_status'])?></strong></div><div class="metric"><small>Πληρωμή</small><strong><?=p3h($r['payment_status'])?></strong></div><div class="metric"><small>Provisioning</small><strong><?=p3h($r['provisioning_status'])?></strong></div><div class="metric"><small>Σύνολο</small><strong><?=number_format((float)$r['total'],2,',','.')?> €</strong></div></div><div class="notice">SAFE TEST: Η ένδειξη «Paid» δεν αποτελεί εξουσιοδότηση πραγματικής κατοχύρωσης. Η διαθεσιμότητα και η τελική τιμή IPHOST πρέπει να επανελεγχθούν πριν από οποιαδήποτε μελλοντική LIVE ενέργεια.</div><table><tbody><?php foreach($checks as $label=>$result):?><tr><td><?=p3h($label)?></td><td><?=p3h($result)?></td></tr><?php endforeach;?></tbody></table><div class="actions"><?php if ((string)$r['item_type']==='domain_registration' && in_array((string)$r['payment_status'],['paid','test_paid'],true) && (int)$r['provisioning_jobs']===0):?><form method="post" action="?order_id=<?=(int)$r['order_id']?>" style="display:inline"><input type="hidden" name="csrf" value="<?=p3h(csrf())?>"><input type="hidden" name="action" value="create_mock"><input type="hidden" name="item_id" value="<?=(int)$r['item_id']?>"><button class="btn primary" type="submit">Δημιουργία MOCK εργασίας</button></form><?php endif;?><a class="btn primary" href="/admin/iphost-provisioning-simulator.php?item=<?=(int)$r['item_id']?>">Άνοιγμα προσομοίωσης →</a><a class="btn" href="/admin/iphost-mock-queue.php">Mock Queue →</a><a class="btn" href="/admin/order.php?id=<?=(int)$r['order_id']?>">Λεπτομέρειες παραγγελίας</a></div><p class="muted" style="font-size:12px">Mock jobs: <?=(int)$r['mock_jobs']?> · Provisioning jobs: <?=(int)$r['provisioning_jobs']?> · Item #<?=(int)$r['item_id']?></p></section><?php endforeach;endif;?></main></body></html>

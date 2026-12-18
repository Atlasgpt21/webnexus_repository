<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
$message=''; $error='';
$uid=(int)($_SESSION['uid']??0);
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!verify_csrf()) { http_response_code(403); exit('Invalid CSRF'); }
    $action=(string)($_POST['action']??'');
    $id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!$id || !in_array($action,['create','success','failure','retry'],true)) { $error='Μη έγκυρη ενέργεια.'; }
    else {
        try {
            $pdo->beginTransaction();
            if ($action==='create') {
                $s=$pdo->prepare("SELECT oi.id,oi.order_id,oi.item_type FROM order_items oi JOIN orders o ON o.id=oi.order_id WHERE oi.id=? AND oi.item_type='domain_registration' LIMIT 1");
                $s->execute([$id]); $item=$s->fetch(PDO::FETCH_ASSOC);
                if (!$item) throw new RuntimeException('Δεν βρέθηκε δοκιμαστική καταχώριση domain.');
                $s=$pdo->prepare("INSERT INTO iphost_mock_jobs(order_id,item_id,action,status,created_by) VALUES(?,?,'domain_registration','queued',?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)");
                $s->execute([(int)$item['order_id'],$id,$uid]);
                $jobId=(int)$pdo->lastInsertId();
                $s=$pdo->prepare('SELECT COUNT(*) FROM iphost_mock_events WHERE job_id=?');$s->execute([$jobId]);
                if ((int)$s->fetchColumn()===0) {
                    $s=$pdo->prepare("INSERT INTO iphost_mock_events(job_id,event_type,old_status,new_status,actor_id) VALUES(?,'created',NULL,'queued',?)");$s->execute([$jobId,$uid]);
                }
                $message='Η δοκιμαστική εργασία υπάρχει στην ουρά (χωρίς IPHOST αίτημα).';
            } else {
                $s=$pdo->prepare('SELECT * FROM iphost_mock_jobs WHERE id=? FOR UPDATE');$s->execute([$id]);$job=$s->fetch(PDO::FETCH_ASSOC);
                if (!$job) throw new RuntimeException('Η εργασία δεν βρέθηκε.');
                $old=(string)$job['status'];
                if ($action==='retry') {
                    if ($old!=='failed') throw new RuntimeException('Επανάληψη επιτρέπεται μόνο μετά από αποτυχία.');
                    $new='queued';$result='MOCK_RETRY';
                } else {
                    if ($old!=='queued') throw new RuntimeException('Η εργασία δεν είναι σε αναμονή.');
                    $new=$action==='success'?'succeeded':'failed';
                    $result=$action==='success'?'MOCK_SUCCESS':'MOCK_FAILURE';
                }
                $s=$pdo->prepare('UPDATE iphost_mock_jobs SET status=?,last_result=?,attempts=attempts+? WHERE id=?');
                $s->execute([$new,$result,$action==='retry'?0:1,$id]);
                $s=$pdo->prepare('INSERT INTO iphost_mock_events(job_id,event_type,old_status,new_status,actor_id) VALUES(?,?,?,?,?)');
                $s->execute([$id,$action,$old,$new,$uid]);
                $message='Η εικονική εργασία ενημερώθηκε: '.$result.'.';
            }
            $pdo->commit();
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error=$ex instanceof RuntimeException?$ex->getMessage():'Αδυναμία ενημέρωσης της δοκιμαστικής ουράς. Ελέγξτε την εγκατάσταση SQL.';
        }
    }
}
$items=[];$jobs=[];$events=[];
try {
    $items=$pdo->query("SELECT oi.id,oi.order_id,oi.reference FROM order_items oi WHERE oi.item_type='domain_registration' ORDER BY oi.id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
    $jobs=$pdo->query('SELECT j.*,oi.reference FROM iphost_mock_jobs j LEFT JOIN order_items oi ON oi.id=j.item_id ORDER BY j.id DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
    $events=$pdo->query('SELECT ev.job_id,ev.event_type,ev.old_status,ev.new_status,ev.created_at FROM iphost_mock_events ev ORDER BY ev.id DESC LIMIT 30')->fetchAll(PDO::FETCH_ASSOC);
} catch(Throwable $ex) { $error='Δεν βρέθηκαν οι πίνακες προσομοίωσης. Εκτελέστε πρώτα το SQL migration.'; }
function h($v):string {return e((string)$v);}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus | IPHOST Mock Queue</title><link rel="stylesheet" href="/assets/css/webnexus-v2.css?v=0.4.0-beta-r18.2"><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><style>body{background:#f2f6ff;color:#10274b;font:14px system-ui,Arial}.wrap{max-width:1100px;margin:25px auto;padding:0 16px}.hero{background:linear-gradient(110deg,#10284d,#215db0);color:white;padding:27px;border-radius:16px}.panel{background:white;border:1px solid #d9e3f4;border-radius:14px;padding:22px;margin:16px 0}table{width:100%;border-collapse:collapse}td,th{padding:10px;border-bottom:1px solid #e2e8f2;text-align:left}button{background:#1659d8;border:0;color:white;border-radius:6px;padding:8px 12px;cursor:pointer;margin:2px}button:disabled{opacity:.5;cursor:not-allowed}.warn{color:#a02b2b;font-weight:700}.ok{color:#14633d}.scroll{overflow-x:auto}a{color:#155ad7}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><small>WEBNEXUS / REGISTRAR / MOCK QUEUE</small><h1>IPHOST — Provisioning Queue v1</h1><p>TEST MODE · Εσωτερικές δοκιμαστικές εγγραφές · Χωρίς IPHOST API ή χρεώσεις</p></header><section class="panel"><strong class="warn">LIVE REGISTRAR EXECUTION DISABLED</strong><p>Οι παραγγελίες είναι δοκιμαστικές. Η κατάσταση Paid δεν αποτελεί επαλήθευση πληρωμής. Η ουρά αυτή είναι ανεξάρτητη από το παραγωγικό provisioning_jobs.</p><p><a href="/admin/iphost-provisioning-simulator.php">Simulator</a> · <a href="/admin/iphost-test-control.php">TEST Control</a></p><?php if($message):?><p class="ok"><?=h($message)?></p><?php endif;?><?php if($error):?><p class="warn"><?=h($error)?></p><?php endif;?></section><section class="panel"><h2>Δημιουργία δοκιμαστικής εργασίας</h2><div class="scroll"><table><thead><tr><th>Order</th><th>Item</th><th>Domain</th><th>Ενέργεια</th></tr></thead><tbody><?php foreach($items as $it):?><tr><td>#<?=(int)$it['order_id']?></td><td>#<?=(int)$it['id']?></td><td><?=h($it['reference'])?></td><td><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="create"><input type="hidden" name="id" value="<?=(int)$it['id']?>"><button type="submit">Προσθήκη / Εύρεση</button></form></td></tr><?php endforeach;?></tbody></table></div></section><section class="panel"><h2>Mock Jobs</h2><div class="scroll"><table><thead><tr><th>Job</th><th>Domain</th><th>Κατάσταση</th><th>Attempts</th><th>Ενέργειες</th></tr></thead><tbody><?php foreach($jobs as $j):?><tr><td>#<?=(int)$j['id']?></td><td><?=h($j['reference'])?></td><td><?=h($j['status'])?></td><td><?=(int)$j['attempts']?></td><td><?php foreach(['success'=>'Mock Success','failure'=>'Mock Failure','retry'=>'Retry'] as $act=>$label):$allowed=$act==='retry'?$j['status']==='failed':$j['status']==='queued';?><form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="<?=h($act)?>"><input type="hidden" name="id" value="<?=(int)$j['id']?>"><button type="submit" <?=$allowed?'':'disabled'?>><?=h($label)?></button></form><?php endforeach;?></td></tr><?php endforeach;?></tbody></table></div></section><section class="panel"><h2>Audit Trail — τελευταίες 30 ενέργειες</h2><div class="scroll"><table><thead><tr><th>Job</th><th>Ενέργεια</th><th>Από</th><th>Σε</th><th>Ημερομηνία</th></tr></thead><tbody><?php foreach($events as $ev):?><tr><td>#<?=(int)$ev['job_id']?></td><td><?=h($ev['event_type'])?></td><td><?=h($ev['old_status']??'—')?></td><td><?=h($ev['new_status'])?></td><td><?=h($ev['created_at'])?></td></tr><?php endforeach;?></tbody></table></div></section></main></body></html>

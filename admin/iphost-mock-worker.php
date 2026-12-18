<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');

// Strictly local mock worker: no registrar client, no HTTP requests, no production tables modified.
const WN_MOCK_MAX_ATTEMPTS = 3;
const WN_MOCK_BATCH_LIMIT = 10;
$notice=''; $error=''; $results=[];
$actor=(int)($_SESSION['uid']??0);

if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!verify_csrf()) { http_response_code(403); exit('Invalid CSRF'); }
    $action=(string)($_POST['action']??'');
    $mode=(string)($_POST['mode']??'success');
    if ($action!=='run_batch' || !in_array($mode,['success','failure','flaky'],true)) {
        $error='Μη έγκυρη ενέργεια.';
    } else {
        try {
            // Transactions and row locks prevent concurrent worker requests from processing the same job twice.
            // Lock each job separately, recheck status under lock, and commit its audit event atomically.
            $ids=$pdo->query("SELECT id FROM iphost_mock_jobs WHERE status='queued' ORDER BY id ASC LIMIT ".WN_MOCK_BATCH_LIMIT)->fetchAll(PDO::FETCH_COLUMN);
            foreach ($ids as $rawId) {
                $id=(int)$rawId;
                try {
                    $pdo->beginTransaction();
                    $stmt=$pdo->prepare('SELECT id,status,attempts FROM iphost_mock_jobs WHERE id=? FOR UPDATE');
                    $stmt->execute([$id]);
                    $job=$stmt->fetch(PDO::FETCH_ASSOC);
                    if (!$job || $job['status']!=='queued') { $pdo->rollBack(); continue; }
                    $attempts=(int)$job['attempts'];
                    if ($attempts>=WN_MOCK_MAX_ATTEMPTS) {
                        $new='failed'; $result='MOCK_MAX_ATTEMPTS'; $increment=0;
                    } else {
                        $increment=1;
                        $next=$attempts+1;
                        $success=($mode==='success') || ($mode==='flaky' && $next>=2);
                        $new=$success?'succeeded':'failed';
                        $result=$success?'MOCK_SUCCESS':'MOCK_FAILURE';
                    }
                    $stmt=$pdo->prepare('UPDATE iphost_mock_jobs SET status=?,last_result=?,attempts=attempts+? WHERE id=? AND status=\'queued\'');
                    $stmt->execute([$new,$result,$increment,$id]);
                    if ($stmt->rowCount()!==1) { throw new RuntimeException('Concurrent state change'); }
                    $stmt=$pdo->prepare("INSERT INTO iphost_mock_events(job_id,event_type,old_status,new_status,actor_id) VALUES(?,'worker', 'queued', ?, ?)");
                    $stmt->execute([$id,$new,$actor]);
                    $pdo->commit();
                    $results[]=['id'=>$id,'status'=>$new,'result'=>$result];
                } catch(Throwable $inner) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $error='Μία εργασία δεν ολοκληρώθηκε. Ελέγξτε τη βάση και το audit log.';
                }
            }
            $notice='Ολοκληρώθηκε η δοκιμαστική παρτίδα: '.count($results).' εργασία/ες. Καμία κλήση IPHOST.';
        } catch(Throwable $ex) { $error='Αδυναμία ανάγνωσης της mock ουράς. Εγκαταστήστε πρώτα το v1 SQL.'; }
    }
}
$jobs=[];$events=[];
try {
    $jobs=$pdo->query('SELECT j.id,j.order_id,j.item_id,j.status,j.attempts,j.last_result,oi.reference FROM iphost_mock_jobs j LEFT JOIN order_items oi ON oi.id=j.item_id ORDER BY j.id DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
    $events=$pdo->query('SELECT job_id,event_type,old_status,new_status,created_at FROM iphost_mock_events ORDER BY id DESC LIMIT 40')->fetchAll(PDO::FETCH_ASSOC);
} catch(Throwable $ex) { $error='Δεν βρέθηκαν οι πίνακες mock queue. Εγκαταστήστε πρώτα το v1 SQL.'; }
function mh($value):string { return htmlspecialchars((string)$value, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus | Mock Worker v2</title><link rel="stylesheet" href="/assets/css/webnexus-v2.css?v=0.4.0-beta-r18.2"><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><style>body{background:#f2f6ff;color:#10274b;font:14px system-ui,Arial}.wrap{max-width:1120px;margin:24px auto;padding:0 16px}.hero{background:linear-gradient(110deg,#10284d,#215db0);color:white;padding:28px;border-radius:16px}.panel{background:white;border:1px solid #d9e3f4;border-radius:14px;padding:22px;margin:16px 0}.scroll{overflow-x:auto}table{width:100%;border-collapse:collapse}th,td{padding:10px;text-align:left;border-bottom:1px solid #e2e8f2}button{background:#1659d8;color:white;border:0;border-radius:6px;padding:10px 16px;cursor:pointer}select{padding:10px;border:1px solid #b9cbe4;border-radius:6px}.warn{color:#a02b2b;font-weight:700}.ok{color:#14633d}a{color:#155ad7}.muted{color:#536b8f}form{display:flex;gap:12px;flex-wrap:wrap;align-items:center}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><small>WEBNEXUS / REGISTRAR / MOCK WORKER</small><h1>IPHOST — Provisioning Queue v2</h1><p>TEST MODE · Manual batch processing · No API calls · No charges</p></header><section class="panel"><strong class="warn">LIVE REGISTRAR EXECUTION DISABLED</strong><p>Επεξεργασία έως <?=WN_MOCK_BATCH_LIMIT?> δοκιμαστικών εργασιών ανά πάτημα. Δεν υπάρχει cron ή αυτόματη εκτέλεση στο παρασκήνιο. Όλες οι παραγγελίες θεωρούνται TEST DATA.</p><p><a href="/admin/iphost-mock-queue.php">Mock Queue v1</a> · <a href="/admin/iphost-test-control.php">TEST Control</a></p><?php if($notice):?><p class="ok"><?=mh($notice)?></p><?php endif;?><?php if($error):?><p class="warn"><?=mh($error)?></p><?php endif;?></section><section class="panel"><h2>Εκτέλεση δοκιμαστικής παρτίδας</h2><p class="muted">Success: όλες επιτυχείς · Failure: όλες αποτυγχάνουν · Flaky: αποτυχία στην πρώτη προσπάθεια, επιτυχία στη δεύτερη. Για επανάληψη αποτυχίας χρησιμοποίησε το Retry του v1 (έως 3 attempts).</p><form method="post"><input type="hidden" name="csrf" value="<?=mh(csrf())?>"><input type="hidden" name="action" value="run_batch"><label for="mode">Σενάριο</label><select id="mode" name="mode"><option value="success">Mock Success</option><option value="failure">Mock Failure</option><option value="flaky">Flaky (success on attempt 2)</option></select><button type="submit">Εκτέλεση παρτίδας (TEST ONLY)</button></form></section><section class="panel"><h2>Mock Jobs</h2><div class="scroll"><table><thead><tr><th>Job</th><th>Domain</th><th>Order / Item</th><th>Status</th><th>Attempts</th><th>Last Result</th></tr></thead><tbody><?php foreach($jobs as $j):?><tr><td>#<?=(int)$j['id']?></td><td><?=mh($j['reference']??'—')?></td><td>#<?=(int)$j['order_id']?> / #<?=(int)$j['item_id']?></td><td><?=mh($j['status'])?></td><td><?=(int)$j['attempts']?> / <?=WN_MOCK_MAX_ATTEMPTS?></td><td><?=mh($j['last_result']??'—')?></td></tr><?php endforeach;?></tbody></table></div></section><section class="panel"><h2>Audit Trail — τελευταίες 40 ενέργειες</h2><div class="scroll"><table><thead><tr><th>Job</th><th>Event</th><th>Από</th><th>Σε</th><th>Ημερομηνία</th></tr></thead><tbody><?php foreach($events as $ev):?><tr><td>#<?=(int)$ev['job_id']?></td><td><?=mh($ev['event_type'])?></td><td><?=mh($ev['old_status']??'—')?></td><td><?=mh($ev['new_status'])?></td><td><?=mh($ev['created_at'])?></td></tr><?php endforeach;?></tbody></table></div></section></main></body></html>

<?php
declare(strict_types=1);
/** WebNexus IPHOST Reconciliation v2 — GET only, never authorizes a retry. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'");
require_once __DIR__.'/../includes/iphost-reconciliation-read.php';
function wnrec_h($x): string { return htmlspecialchars((string)$x, ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
$orderId=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 1;
$error=''; $rows=[]; $result=null;
try {
    $q=$pdo->prepare('SELECT r.id registry_id,r.order_item_id,r.status registry_status,r.domain registry_domain,s.domain snapshot_domain,t.provider_order_id FROM wn_domain_execution_registry r JOIN domain_registration_snapshots s ON s.order_item_id=r.order_item_id LEFT JOIN iphost_order_tracking t ON t.order_item_id=r.order_item_id AND t.order_id=r.order_id WHERE r.order_id=? ORDER BY r.id');
    $q->execute([$orderId]); $rows=$q->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) $error='Δεν υπάρχουν εγγραφές εκτέλεσης για αυτή την παραγγελία.';
    if (!$error && ($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
        if (!verify_csrf()) { http_response_code(403); throw new RuntimeException('Μη έγκυρο CSRF token.'); }
        $id=filter_input(INPUT_POST,'registry_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $row=null; foreach($rows as $r) if((int)$r['registry_id']===$id){$row=$r;break;}
        if (!$row) throw new RuntimeException('Η εγγραφή δεν ανήκει στην παραγγελία.');
        $domain=strtolower(trim((string)$row['snapshot_domain']));
        if ($domain!==strtolower(trim((string)$row['registry_domain'])) || !preg_match('/^(?=.{3,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$domain)) throw new RuntimeException('Ασυμφωνία domain στο snapshot.');
        $result=wn_iphost_reconcile_read($pdo,$domain,($row['provider_order_id']??null));
        $result=['registry_id'=>$id]+$result;
    }
} catch(Throwable $e) { $error=$e instanceof RuntimeException?$e->getMessage():'Σφάλμα ανάγνωσης. Ελέγξτε τα server logs.'; }
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · IPHOST Reconciliation</title><style>*{box-sizing:border-box}body{font:15px system-ui,Arial;background:#f2f5fb;color:#182d49;margin:0}.wrap{max-width:920px;margin:30px auto;padding:0 16px}.hero{background:#153760;color:#fff;border-radius:14px;padding:24px}.card{background:#fff;border:1px solid #dfe6ef;border-radius:12px;padding:20px;margin-top:16px}button{background:#245eae;color:#fff;border:0;border-radius:7px;padding:10px 14px;cursor:pointer}.warn{color:#9c2e25;font-weight:700}dt{font-weight:700;margin-top:12px}dd{margin:3px 0 0;overflow-wrap:anywhere}a{color:#245eae}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><small>WEBNEXUS · IPHOST · GET ONLY</small><h1>Domain &amp; Order Reconciliation</h1><p>Παραγγελία #<?=wnrec_h($orderId)?></p><strong>ΚΑΜΙΑ ΚΑΤΟΧΥΡΩΣΗ · ΚΑΜΙΑ ΕΓΓΡΑΦΗ ΒΑΣΗΣ</strong></header><section class="card"><a href="iphost-order-sync.php?order_id=<?=wnrec_h($orderId)?>">IPHOST Order Sync / σύνδεση επιβεβαιωμένου IPHOST Order ID</a><p>Ο έλεγχος domain γίνεται στον λογαριασμό του API token. HTTP 403 δεν σημαίνει ότι το domain είναι διαθέσιμο. Ο έλεγχος order χρησιμοποιεί μόνο ήδη συνδεδεμένο πραγματικό IPHOST Order ID.</p><?php if($error):?><p class="warn"><?=wnrec_h($error)?></p><?php endif;?></section><?php foreach($rows as $r):?><section class="card"><h2><?=wnrec_h($r['snapshot_domain'])?></h2><p>Registry #<?=wnrec_h($r['registry_id'])?> · <?=wnrec_h($r['registry_status'])?> · Item #<?=wnrec_h($r['order_item_id'])?></p><p>IPHOST Order ID: <?=wnrec_h($r['provider_order_id']?:'Δεν έχει συνδεθεί')?></p><form method="post" action="?order_id=<?=wnrec_h($orderId)?>"><input type="hidden" name="csrf" value="<?=wnrec_h(csrf())?>"><input type="hidden" name="registry_id" value="<?=wnrec_h($r['registry_id'])?>"><button type="submit">Έλεγχος IPHOST Domain &amp; Order</button></form></section><?php endforeach;?><?php if($result):?><section class="card"><h2>Αποτέλεσμα</h2><p class="warn">NEEDS_REVIEW — Δεν επιτρέπεται αυτόματη επανάληψη</p><dl><?php foreach($result as $k=>$v):?><dt><?=wnrec_h($k)?></dt><dd><?=wnrec_h($v===null?'—':$v)?></dd><?php endforeach;?></dl><p>Δεν αποθηκεύεται ή εμφανίζεται το πλήρες JSON της IPHOST ή προσωπικά δεδομένα.</p></section><?php endif;?></main></body></html>

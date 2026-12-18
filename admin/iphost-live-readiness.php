<?php
declare(strict_types=1);
/** WebNexus admin-only, read-only LIVE payment/domain readiness check. */
require dirname(__DIR__) . '/includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, private, max-age=0');
header('Pragma: no-cache');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
header('X-Content-Type-Options: nosniff');
function wn_ready_e($value): string { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function wn_ready_check(PDO $pdo, int $orderId): array {
    $issues=[]; $results=[];
    $q=$pdo->prepare('SELECT id,total,currency,status,payment_status,provisioning_status FROM orders WHERE id=? LIMIT 1');
    $q->execute([$orderId]);
    $order=$q->fetch(PDO::FETCH_ASSOC);
    if (!$order) return ['ready'=>false,'order_issues'=>['order_not_found'],'items'=>[]];
    if ($order['currency']!=='EUR') $issues[]='order_currency_not_eur';
    if ($order['status']!=='processing') $issues[]='order_not_processing';
    if ($order['payment_status']!=='paid') $issues[]='order_not_paid';
    if ($order['provisioning_status']!=='not_started') $issues[]='provisioning_not_unstarted';
    $q=$pdo->prepare("SELECT COUNT(*) FROM payments p JOIN wn_revolut_production_transactions t
      ON t.provider='revolut' AND t.environment='live' AND t.provider_order_id=p.gateway_reference
      AND t.webnexus_order_id=p.order_id AND t.state='settled'
      WHERE p.order_id=? AND p.status='paid' AND p.mode='live' AND p.gateway='revolut'
        AND p.currency='EUR' AND t.currency='EUR' AND t.merchant_reference=CONCAT('WN-',p.order_id)
        AND t.amount_minor=CAST(ROUND(p.amount*100,0) AS UNSIGNED)
        AND t.amount_minor=CAST(ROUND((SELECT total FROM orders WHERE id=p.order_id)*100,0) AS UNSIGNED)
        AND EXISTS (SELECT 1 FROM wn_revolut_production_settlement_audit a
          WHERE a.transaction_id=t.id AND a.event_type='settled'
          AND a.reason_code='verified_provider_atomic_commit')");
    $q->execute([$orderId]);
    if ((int)$q->fetchColumn()!==1) $issues[]='settled_live_payment_not_uniquely_verified';
    $q=$pdo->prepare("SELECT oi.id,oi.reference,oi.quantity,s.domain,s.registration_years,
      s.nameserver1,s.nameserver2,s.registrant_confirmed,c.id AS create_attempt_id
      FROM order_items oi LEFT JOIN domain_registration_snapshots s ON s.order_item_id=oi.id
      LEFT JOIN wn_iphost_domain_create_outcomes c ON c.order_item_id=oi.id
      WHERE oi.order_id=? AND oi.item_type='domain_registration' ORDER BY oi.id");
    $q->execute([$orderId]);
    $items=$q->fetchAll(PDO::FETCH_ASSOC);
    if (!$items) $issues[]='no_domain_registration_items';
    foreach ($items as $item) {
        $itemIssues=[];
        $domain=strtolower(trim((string)$item['reference']));
        if (!preg_match('/^(?=.{3,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$domain)) $itemIssues[]='invalid_domain';
        if ($domain!==strtolower(trim((string)$item['domain']))) $itemIssues[]='snapshot_mismatch';
        if ((int)$item['quantity']!==1) $itemIssues[]='quantity_not_one';
        if ((int)$item['registration_years']<1) $itemIssues[]='invalid_period';
        if ((int)$item['registrant_confirmed']!==1) $itemIssues[]='registrant_not_confirmed';
        if (strcasecmp(trim((string)$item['nameserver1']),'ns1.webnexus.gr')!==0 ||
            strcasecmp(trim((string)$item['nameserver2']),'ns2.webnexus.gr')!==0) $itemIssues[]='nameserver_mismatch';
        if ($item['create_attempt_id']!==null) $itemIssues[]='create_attempt_already_exists_no_retry';
        $results[]=['item_id'=>(int)$item['id'],'ready'=>!$itemIssues,'issues'=>$itemIssues];
    }
    $ready=(!$issues && !array_filter($results,static fn(array $r):bool=>!$r['ready']));
    return ['ready'=>$ready,'order_issues'=>$issues,'items'=>$results];
}
$result=null; $error=''; $orderId='';
if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    if (!verify_csrf()) { http_response_code(403); $error='Η συνεδρία έληξε. Ανανέωσε τη σελίδα.'; }
    else {
        $orderId=trim((string)($_POST['order_id']??''));
        if (!preg_match('/^[1-9][0-9]{0,17}$/D',$orderId) || filter_var($orderId,FILTER_VALIDATE_INT)===false) {
            $error='Δώσε έγκυρο αριθμό παραγγελίας.';
        } else {
            try { $result=wn_ready_check($pdo,(int)$orderId); }
            catch (Throwable $e) { http_response_code(503); error_log('WebNexus IPHOST readiness DB check failed: '.get_class($e)); $error='Ο έλεγχος δεν ολοκληρώθηκε. Ελέγξτε τη συμβατότητα της βάσης ή τα server logs.'; }
        }
    }
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus | Έλεγχος IPHOST</title>
<style>*{box-sizing:border-box}body{margin:0;background:#f2f6fc;color:#152c4f;font:15px system-ui,Arial}.wrap{max-width:860px;margin:32px auto;padding:0 18px}.hero{background:linear-gradient(120deg,#081d3c,#1559b0);color:white;padding:28px;border-radius:18px}.hero h1{margin:0 0 10px}.hero p{line-height:1.5}.panel{background:white;border:1px solid #dae5f5;border-radius:16px;margin-top:18px;padding:24px;box-shadow:0 10px 25px #0c2b5010}input{padding:12px;border:1px solid #b8c8dd;border-radius:9px;max-width:220px;width:100%;font:inherit}button,.back{background:#205ed5;color:white;border:0;border-radius:9px;padding:12px 16px;font-weight:700;cursor:pointer;text-decoration:none;display:inline-block}label{display:block;margin-bottom:8px;font-weight:700}.good{color:#08734b}.bad{color:#a12727}.tag{display:inline-block;padding:7px 12px;background:#ffe7e5;color:#a12727;border-radius:8px;font-weight:700}ul{line-height:1.9}small,.note{color:#607592}table{width:100%;border-collapse:collapse}td,th{text-align:left;padding:12px;border-bottom:1px solid #e2e8f3}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap">
<header class="hero"><h1>Έλεγχος ετοιμότητας IPHOST</h1><span class="tag">LIVE ΚΑΤΟΧΥΡΩΣΗ ΚΛΕΙΔΩΜΕΝΗ</span><p>Μόνο ανάγνωση στοιχείων παραγγελίας και εκκαθάρισης Revolut. Δεν γίνεται πληρωμή, δημιουργία επαφής, κατοχύρωση domain ή ενημέρωση βάσης.</p></header>
<section class="panel"><a class="back" href="/admin/orders.php">← Παραγγελίες</a><h2>Έλεγχος παραγγελίας</h2><form method="post" action=""><input type="hidden" name="csrf" value="<?=wn_ready_e(csrf())?>"><label for="order_id">Αριθμός παραγγελίας</label><input id="order_id" name="order_id" inputmode="numeric" pattern="[0-9]+" required maxlength="18" value="<?=wn_ready_e($orderId)?>"> <button type="submit">Έλεγχος ετοιμότητας</button></form></section>
<?php if ($error!==''): ?><section class="panel bad" role="alert"><?=wn_ready_e($error)?></section><?php endif; ?>
<?php if ($result!==null): ?><section class="panel"><h2>Παραγγελία #<?=wn_ready_e($orderId)?>: <span class="<?= $result['ready']?'good':'bad' ?>"><?= $result['ready']?'Επιτυχής προκαταρκτικός έλεγχος':'Δεν πληροί τις προϋποθέσεις' ?></span></h2>
<?php if ($result['order_issues']): ?><h3>Έλεγχοι παραγγελίας</h3><ul><?php foreach($result['order_issues'] as $issue): ?><li class="bad"><?=wn_ready_e($issue)?></li><?php endforeach; ?></ul><?php else: ?><p class="good">Οι έλεγχοι παραγγελίας και επιβεβαιωμένης LIVE πληρωμής πέρασαν.</p><?php endif; ?>
<h3>Στοιχεία domain</h3><table><thead><tr><th>Order item</th><th>Κατάσταση</th><th>Αιτίες</th></tr></thead><tbody><?php foreach($result['items'] as $item): ?><tr><td>#<?=wn_ready_e($item['item_id'])?></td><td class="<?=$item['ready']?'good':'bad'?>"><?=$item['ready']?'PASS':'FAIL'?></td><td><?=wn_ready_e($item['issues']?implode(', ',$item['issues']):'—')?></td></tr><?php endforeach; ?></tbody></table>
<p class="note">Η επιτυχία δεν πιστοποιεί τα IPHOST contact IDs, τη διαθεσιμότητα, την τρέχουσα τιμή ή την εκτέλεση κατοχύρωσης. Δεν ενεργοποιεί καμία συναλλαγή.</p></section><?php endif; ?>
</main></body></html>

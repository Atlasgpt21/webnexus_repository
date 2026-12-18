<?php
declare(strict_types=1);
/**
 * WebNexus: CLI-only, read-only Revolut -> IPHOST readiness verification.
 * This command NEVER charges, creates contacts, or registers domains.
 * Usage: php cli/iphost-live-readiness.php <order-id>
 * Exit: 0 = all domain items pass payment/snapshot checks; 2 = not ready; 1 = error.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if ($argc !== 2 || !preg_match('/^[1-9][0-9]{0,17}$/D', $argv[1])) {
    fwrite(STDERR, "Usage: php cli/iphost-live-readiness.php <order-id>\n");
    exit(1);
}
$orderId = (int)$argv[1];
try {
    require __DIR__ . '/../includes/bootstrap.php';
    if (!isset($pdo) || !($pdo instanceof PDO)) throw new RuntimeException('Database unavailable');
    $q = $pdo->prepare('SELECT id,total,currency,status,payment_status,provisioning_status FROM orders WHERE id=?');
    $q->execute([$orderId]);
    $order = $q->fetch(PDO::FETCH_ASSOC);
    if (!$order) throw new RuntimeException('Order not found');
    $issues=[];
    if ($order['currency'] !== 'EUR') $issues[]='order_currency_not_eur';
    if ($order['status'] !== 'processing') $issues[]='order_not_processing';
    if ($order['payment_status'] !== 'paid') $issues[]='order_not_paid';
    if ($order['provisioning_status'] !== 'not_started') $issues[]='provisioning_not_unstarted';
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
    if ((int)$q->fetchColumn() !== 1) $issues[]='settled_live_payment_not_uniquely_verified';
    $q=$pdo->prepare("SELECT oi.id,oi.reference,oi.quantity,s.domain,s.registration_years,
        s.nameserver1,s.nameserver2,s.registrant_confirmed,
        c.id AS create_attempt_id
        FROM order_items oi LEFT JOIN domain_registration_snapshots s ON s.order_item_id=oi.id
        LEFT JOIN wn_iphost_domain_create_outcomes c ON c.order_item_id=oi.id
        WHERE oi.order_id=? AND oi.item_type='domain_registration' ORDER BY oi.id");
    $q->execute([$orderId]);$items=$q->fetchAll(PDO::FETCH_ASSOC);
    if (!$items) $issues[]='no_domain_registration_items';
    $results=[];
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
    echo json_encode(['order_id'=>$orderId,'ready_for_payload_preflight'=>$ready,
        'live_create_authorised'=>false,'provider_requests_sent'=>0,
        'order_issues'=>$issues,'items'=>$results,
        'note'=>'Read-only readiness; contact IDs, provider availability and pricing are NOT certified.'],
        JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
    exit($ready?0:2);
} catch (Throwable $e) {
    fwrite(STDERR, 'Readiness check failed: '.get_class($e).PHP_EOL);
    exit(1);
}

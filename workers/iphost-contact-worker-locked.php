<?php
declare(strict_types=1);
/**
 * IPHOST Contact Worker — LOCKED foundation.
 * Intentionally contains NO HTTP client, NO registrar credentials,
 * NO contact creation, NO domain registration and NO database writes.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require dirname(__DIR__).'/includes/bootstrap.php';
$limit = 25;
$stmt = $pdo->prepare(
    "SELECT l.id, l.order_item_id, l.queue_id, l.payload_sha256, l.status,
            q.state AS queue_state, q.payload_sha256 AS queue_fingerprint,
            o.payment_status
     FROM iphost_contact_attempt_ledger l
     INNER JOIN iphost_contact_queue_locked q ON q.id=l.queue_id AND q.order_item_id=l.order_item_id
     INNER JOIN order_items oi ON oi.id=l.order_item_id
     INNER JOIN orders o ON o.id=oi.order_id
     WHERE l.status='prepared_locked'
     ORDER BY l.id ASC LIMIT ".$limit
);
$stmt->execute();
$rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
foreach ($rows as $row) {
    $ready = $row['queue_state']==='approved_locked'
        && $row['payment_status']==='paid'
        && hash_equals((string)$row['payload_sha256'],(string)$row['queue_fingerprint']);
    echo 'ledger='.((int)$row['id']).' item='.((int)$row['order_item_id'])
       .' preflight='.($ready?'PASS':'BLOCKED')." execution=DISABLED\n";
}
echo 'Checked '.count($rows)." entries. LOCKED: no writes and no HTTP.\n";

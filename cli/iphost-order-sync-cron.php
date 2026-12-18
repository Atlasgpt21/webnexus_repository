<?php
declare(strict_types=1);
/** WebNexus IPHOST: CLI-only, GET-only order monitor. No registration, payment, or contact writes. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$started = microtime(true);
$stamp = static fn(): string => date('Y-m-d H:i:s');
$log = static function (string $message) use ($stamp): void {
    echo '[' . $stamp() . '] [IPHOST SYNC] ' . $message . PHP_EOL;
};
$log('Started');

$pdo = null;
$lockHeld = false;
$lockName = 'webnexus_iphost_order_sync_v1';
$checked = 0;
$failed = 0;
try {
    require __DIR__ . '/../includes/bootstrap.php';
    require_once __DIR__ . '/../includes/iphost-order-monitor.php';
    if (!isset($pdo) || !($pdo instanceof PDO)) {
        throw new RuntimeException('Database connection unavailable');
    }
    $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $lock->execute([$lockName]);
    $lockHeld = ((int) $lock->fetchColumn() === 1);
    if (!$lockHeld) {
        $log('Skipped: another sync process is running');
        exit(0);
    }

    // Count only verified, linked provider IDs; unverified and detached IDs are never polled.
    $total = (int) $pdo->query("SELECT COUNT(*) FROM iphost_order_tracking t INNER JOIN order_items oi ON oi.id=t.order_item_id AND oi.order_id=t.order_id AND oi.item_type='domain_registration' WHERE t.verified_at IS NOT NULL AND t.provider_order_id IS NOT NULL AND t.provider_order_id <> ''")->fetchColumn();
    $log('Verified linked orders: ' . $total);

    $q = $pdo->query("SELECT t.order_id,t.order_item_id,t.provider_order_id FROM iphost_order_tracking t INNER JOIN order_items oi ON oi.id=t.order_item_id AND oi.order_id=t.order_id AND oi.item_type='domain_registration' WHERE t.verified_at IS NOT NULL AND t.provider_order_id IS NOT NULL AND t.provider_order_id <> '' AND (t.last_checked_at IS NULL OR t.last_checked_at < DATE_SUB(NOW(), INTERVAL 60 MINUTE)) ORDER BY t.id LIMIT 25");
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    $log('Due for check: ' . count($rows) . ' (max 25 per run)');

    foreach ($rows as $row) {
        try {
            $r = wn_iphost_order_probe($pdo, (string) $row['provider_order_id']);
            $pdo->beginTransaction();
            $u = $pdo->prepare("UPDATE iphost_order_tracking SET last_checked_at=NOW(),last_http_status=?,last_state='verification_pending',last_reason=? WHERE order_id=? AND order_item_id=? AND provider_order_id=? AND verified_at IS NOT NULL");
            $u->execute([(int) $r['http_status'], (string) $r['reason'], $row['order_id'], $row['order_item_id'], $row['provider_order_id']]);
            if ($u->rowCount() > 0) {
                $h = $pdo->prepare('INSERT INTO iphost_order_check_history(order_id,order_item_id,provider_order_id,http_status,provider_success,reason,response_bytes,field_names_json) VALUES(?,?,?,?,?,?,?,?)');
                $h->execute([$row['order_id'], $row['order_item_id'], $row['provider_order_id'], (int) $r['http_status'], $r['provider_success'] === null ? null : ($r['provider_success'] ? 1 : 0), (string) $r['reason'], (int) $r['response_bytes'], json_encode($r['fields'], JSON_THROW_ON_ERROR)]);
                $checked++;
                $log('Checked item #' . (int) $row['order_item_id'] . ' — verification pending');
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            $failed++;
            $log('ERROR checking item #' . (int) $row['order_item_id'] . ' (details suppressed)');
        }
    }
    $log('Completed: checked=' . $checked . ', failed=' . $failed . ', duration=' . round(microtime(true) - $started, 2) . 's');
    if ($failed > 0) { exit(1); }
} catch (Throwable $e) {
    $log('ERROR: startup or database operation failed (details suppressed)');
    exit(1);
} finally {
    if ($lockHeld && $pdo instanceof PDO) {
        try {
            $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lockName]);
        } catch (Throwable $ignored) { /* Do not leak connection details */ }
    }
}

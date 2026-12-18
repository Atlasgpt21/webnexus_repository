<?php
declare(strict_types=1);

require dirname(__DIR__, 3) . '/includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

/*
 * WebNexus PayPal Webhook
 *
 * Goals:
 * - Verify every PayPal webhook before processing it.
 * - Accept both CHECKOUT.ORDER.* and PAYMENT.CAPTURE.* payload shapes.
 * - Keep failed/denied events attempt-scoped.
 * - Never downgrade an already-paid WebNexus order because of an older failed attempt.
 * - Keep webhook handling idempotent.
 * - Record safe audit information without storing secrets or the full webhook payload.
 */

function wn_paypal_webhook_reply(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function wn_paypal_webhook_headers(): array
{
    $headers = [];

    if (function_exists('getallheaders')) {
        $all = getallheaders();
        if (is_array($all)) {
            foreach ($all as $key => $value) {
                $headers[strtolower((string)$key)] = (string)$value;
            }
        }
    }

    // Fallback for environments where getallheaders() is incomplete/unavailable.
    foreach ($_SERVER as $key => $value) {
        if (!is_string($key) || !str_starts_with($key, 'HTTP_')) {
            continue;
        }

        $name = strtolower(str_replace('_', '-', substr($key, 5)));
        if (!isset($headers[$name])) {
            $headers[$name] = (string)$value;
        }
    }

    return $headers;
}

function wn_paypal_webhook_order_id(string $type, array $resource): string
{
    // Capture events contain the PayPal order id in related_ids.order_id.
    $relatedOrderId = trim((string)(
        $resource['supplementary_data']['related_ids']['order_id'] ?? ''
    ));

    if ($relatedOrderId !== '') {
        return $relatedOrderId;
    }

    // CHECKOUT.ORDER.* events use resource.id as the PayPal order id.
    if (str_starts_with($type, 'CHECKOUT.ORDER.')) {
        return trim((string)($resource['id'] ?? ''));
    }

    return '';
}

/** Temporary entry diagnostics; no raw payload, credentials or signatures. */
function wn_paypal_webhook_entry_trace(string $stage, array $details = []): void
{
    $allowed = ['content_length', 'json_valid', 'event_type', 'event_id_suffix', 'signature_headers_present'];
    $safe = ['stage' => $stage];
    foreach ($allowed as $key) {
        if (array_key_exists($key, $details)) {
            $safe[$key] = $details[$key];
        }
    }
    $path = dirname(__DIR__, 3) . '/includes/paypal-webhook-entry-trace.php';
    if (!is_file($path)) {
        @file_put_contents($path, '<?php http_response_code(404); exit; /*' . "\n", LOCK_EX);
        @chmod($path, 0600);
    }
    @file_put_contents(
        $path,
        gmdate('c') . ' ' . json_encode($safe, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
        FILE_APPEND | LOCK_EX
    );
}

/**
 * The ledger has UNIQUE(environment,event_id).
 * A short lease prevents concurrent processing; failed and expired claims can retry.
 */
function wn_paypal_event_claim(PDO $pdo, string $environment, string $eventId, string $type, string $paypalOrderId): array
{
    $token = bin2hex(random_bytes(32));
    $insert = $pdo->prepare(
        "INSERT IGNORE INTO wn_paypal_webhook_events
         (environment, event_id, event_type, provider_order_id, processing_status)
         VALUES (?, ?, ?, ?, 'received')"
    );
    $insert->execute([$environment, $eventId, $type, $paypalOrderId !== '' ? $paypalOrderId : null]);

    $claim = $pdo->prepare(
        "UPDATE wn_paypal_webhook_events
         SET processing_status = 'verified',
             lease_token = ?,
             lease_expires_at = DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 120 SECOND),
             lease_claimed_at = UTC_TIMESTAMP(6),
             lease_attempts = lease_attempts + 1
         WHERE environment = ? AND event_id = ?
           AND (
               processing_status IN ('received', 'failed')
               OR (processing_status = 'verified' AND
                   (lease_expires_at IS NULL OR lease_expires_at < UTC_TIMESTAMP(6)))
           )"
    );
    $claim->execute([$token, $environment, $eventId]);
    if ($claim->rowCount() === 1) {
        return ['claimed', $token];
    }

    $check = $pdo->prepare(
        'SELECT processing_status FROM wn_paypal_webhook_events WHERE environment = ? AND event_id = ? LIMIT 1'
    );
    $check->execute([$environment, $eventId]);
    $status = $check->fetchColumn();
    return [$status === 'processed' || $status === 'ignored' ? 'duplicate' : 'busy', ''];
}

function wn_paypal_event_finish(PDO $pdo, string $environment, string $eventId, string $token, string $status): void
{
    $s = $pdo->prepare(
        "UPDATE wn_paypal_webhook_events
         SET processing_status = ?, processed_at = UTC_TIMESTAMP(),
             lease_token = NULL, lease_expires_at = NULL
         WHERE environment = ? AND event_id = ? AND lease_token = ?
           AND processing_status = 'verified'"
    );
    $s->execute([$status, $environment, $eventId, $token]);
    if ($s->rowCount() !== 1) {
        throw new RuntimeException('webhook_lease_lost');
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    wn_paypal_webhook_reply(405, ['ok' => false, 'error' => 'method_not_allowed']);
}

$raw = file_get_contents('php://input') ?: '';
$event = json_decode($raw, true);
if (!is_array($event)) {
    wn_paypal_webhook_entry_trace('invalid_json', [
        'content_length' => strlen($raw), 'json_valid' => false,
    ]);
    wn_paypal_webhook_reply(400, ['ok' => false, 'error' => 'invalid_json']);
}

$eventId = trim((string)($event['id'] ?? ''));
$type = trim((string)($event['event_type'] ?? ''));
$resource = is_array($event['resource'] ?? null) ? $event['resource'] : [];
$headers = wn_paypal_webhook_headers();
$requiredSignatureHeaders = [
    'paypal-auth-algo', 'paypal-cert-url', 'paypal-transmission-id',
    'paypal-transmission-sig', 'paypal-transmission-time',
];
$presentSignatureHeaders = 0;
foreach ($requiredSignatureHeaders as $name) {
    if (trim((string)($headers[$name] ?? '')) !== '') {
        $presentSignatureHeaders++;
    }
}
wn_paypal_webhook_entry_trace('received_valid_json', [
    'content_length' => strlen($raw),
    'json_valid' => true,
    'event_type' => substr($type, 0, 80),
    'event_id_suffix' => substr($eventId, -8),
    'signature_headers_present' => $presentSignatureHeaders,
]);

if (!paypal_verify_webhook($pdo, $headers, $event)) {
    audit($pdo, 'payment.paypal.webhook.invalid', null, [
        'event_id' => $eventId !== '' ? $eventId : null,
        'event_type' => $type !== '' ? $type : null,
    ]);
    wn_paypal_webhook_reply(400, ['ok' => false, 'error' => 'invalid_signature']);
}

// Only verified, well-formed PayPal events are allowed into the ledger.
if ($eventId === '' || strlen($eventId) > 100 || $type === '' || strlen($type) > 100) {
    wn_paypal_webhook_reply(400, ['ok' => false, 'error' => 'invalid_event_metadata']);
}

$paypalOrderId = wn_paypal_webhook_order_id($type, $resource);
$environment = paypal_mode($pdo) === 'live' ? 'live' : 'sandbox';
$leaseToken = '';
$claimed = false;

try {
    [$claimResult, $leaseToken] = wn_paypal_event_claim($pdo, $environment, $eventId, $type, $paypalOrderId);
    if ($claimResult === 'duplicate') {
        wn_paypal_webhook_reply(200, ['ok' => true, 'handled' => false, 'duplicate' => true]);
    }
    if ($claimResult !== 'claimed') {
        // A parallel delivery owns the lease. Retry later if it fails.
        header('Retry-After: 5');
        wn_paypal_webhook_reply(503, ['ok' => false, 'error' => 'event_processing_in_progress']);
    }
    $claimed = true;

    $pdo->beginTransaction();
    $action = 'event_acknowledged';
    $handled = false;
    $userId = null;
    $orderId = null;
    $paymentId = null;
    $currentPaymentStatus = null;

    if ($paypalOrderId === '') {
        $action = 'paypal_order_id_not_found';
        audit($pdo, 'payment.paypal.webhook.ignored', null, [
            'event_id' => $eventId, 'event_type' => $type, 'reason' => $action,
        ]);
    } else {
        $s = $pdo->prepare(
            "SELECT id, order_id, user_id, status
             FROM payments WHERE gateway = 'paypal' AND gateway_reference = ?
             ORDER BY id DESC LIMIT 1 FOR UPDATE"
        );
        $s->execute([$paypalOrderId]);
        $payment = $s->fetch(PDO::FETCH_ASSOC);

        if (!$payment) {
            $action = 'payment_not_matched';
            audit($pdo, 'payment.paypal.webhook.unmatched', null, [
                'event_id' => $eventId, 'event_type' => $type,
                'paypal_order_id' => $paypalOrderId,
            ]);
        } else {
            $handled = true;
            $paymentId = (int)$payment['id'];
            $orderId = (int)$payment['order_id'];
            $userId = isset($payment['user_id']) ? (int)$payment['user_id'] : null;
            $currentPaymentStatus = (string)$payment['status'];

            if ($type === 'PAYMENT.CAPTURE.DENIED') {
                if ($currentPaymentStatus !== 'paid') {
                    $u = $pdo->prepare(
                        "UPDATE payments SET status = 'failed'
                         WHERE id = ? AND status NOT IN ('paid', 'failed')"
                    );
                    $u->execute([$paymentId]);
                    $action = $u->rowCount() > 0 ? 'payment_attempt_failed' : 'already_terminal';
                } else {
                    $action = 'ignored_paid_attempt';
                }
            } elseif ($type === 'PAYMENT.CAPTURE.PENDING') {
                $action = 'capture_pending_acknowledged';
            } elseif ($type === 'PAYMENT.CAPTURE.COMPLETED') {
                // Capture endpoint owns settlement and order/accounting changes.
                $action = 'capture_completed_acknowledged';
            } elseif ($type === 'CHECKOUT.ORDER.APPROVED') {
                $action = 'checkout_approved_acknowledged';
            }

            audit($pdo, 'payment.paypal.webhook', $userId, [
                'event_id' => $eventId,
                'event_type' => $type,
                'paypal_order_id' => $paypalOrderId,
                'order_id' => $orderId,
                'payment_id' => $paymentId,
                'payment_status_before' => $currentPaymentStatus,
                'action' => $action,
            ]);
        }
    }

    wn_paypal_event_finish($pdo, $environment, $eventId, $leaseToken, $handled ? 'processed' : 'ignored');
    $pdo->commit();

    wn_paypal_webhook_reply(200, [
        'ok' => true, 'handled' => $handled,
        'event_type' => $type, 'action' => $action,
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($claimed) {
        try {
            $fail = $pdo->prepare(
                "UPDATE wn_paypal_webhook_events
                 SET processing_status = 'failed', lease_token = NULL,
                     lease_expires_at = NULL
                 WHERE environment = ? AND event_id = ? AND lease_token = ?
                   AND processing_status = 'verified'"
            );
            $fail->execute([$environment, $eventId, $leaseToken]);
        } catch (Throwable $ignored) {
            // Lease expiry provides another retry path.
        }
    }
    try {
        audit($pdo, 'payment.paypal.webhook.error', null, [
            'event_id' => $eventId, 'event_type' => $type,
            'paypal_order_id' => $paypalOrderId !== '' ? $paypalOrderId : null,
            'exception_class' => get_class($e),
        ]);
    } catch (Throwable $ignored) {
        // Keep the endpoint response controlled if auditing also fails.
    }
    wn_paypal_webhook_reply(500, ['ok' => false, 'error' => 'processing_error']);
}

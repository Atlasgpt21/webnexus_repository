<?php
declare(strict_types=1);
/** WebNexus Revolut Sandbox: retrieve checkout URL for an EXISTING attempt only.
 * No provider order creation, no payment settlement, no Pointer calls.
 */
require dirname(__DIR__, 3) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 3) . '/includes/revolut-sandbox-client.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private, max-age=0');
header('X-Content-Type-Options: nosniff');
function wn_rce_out(int $status, array $data): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
$allowed = ['https://webnexus.gr', 'https://www.webnexus.gr', 'https://portal.webnexus.gr'];
if ($origin !== '' && !in_array($origin, $allowed, true)) {
    wn_rce_out(403, ['ok'=>false, 'error'=>'origin_denied']);
}
if ($origin !== '') {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Vary: Origin');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') wn_rce_out(405, ['ok'=>false, 'error'=>'method_not_allowed']);
if (stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== 0) wn_rce_out(415, ['ok'=>false, 'error'=>'json_required']);
$raw = file_get_contents('php://input');
if (!is_string($raw) || strlen($raw) > 2048) wn_rce_out(400, ['ok'=>false, 'error'=>'invalid_body']);
$input = json_decode($raw, true);
if (!is_array($input)) wn_rce_out(400, ['ok'=>false, 'error'=>'invalid_json']);
$orderId = filter_var($input['order_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
if (!$orderId) wn_rce_out(422, ['ok'=>false, 'error'=>'invalid_order']);
$grant = $_SESSION['wn_checkout_order_grants'][(string)$orderId] ?? null;
$grantOk = is_array($grant) && (int)($grant['expires'] ?? 0) >= time() && (int)($grant['user_id'] ?? 0) > 0;
$sessionUid = (int)($_SESSION['uid'] ?? 0);
$clientOk = $sessionUid > 0 && ($_SESSION['role'] ?? '') === 'client' && empty($_SESSION['preauth_uid']);
if ($clientOk) {
    $last = (int)($_SESSION['last_activity'] ?? 0);
    if (($last > 0 && time() - $last > 1800) || !touch_session($pdo, $sessionUid)) $clientOk = false;
    if ($clientOk) {
        $check = $pdo->prepare("SELECT id FROM users WHERE id=? AND role='client' AND status='active' LIMIT 1");
        $check->execute([$sessionUid]);
        $clientOk = (bool)$check->fetchColumn();
    }
}
if (!$grantOk && !$clientOk) wn_rce_out(403, ['ok'=>false, 'error'=>'order_access_denied']);
$ownerId = $clientOk ? $sessionUid : (int)$grant['user_id'];
try {
    $q = $pdo->prepare('SELECT id, user_id, total, currency, payment_status, status FROM orders WHERE id = ? LIMIT 1');
    $q->execute([$orderId]);
    $order = $q->fetch(PDO::FETCH_ASSOC);
    if (!$order || (int)$order['user_id'] !== $ownerId) wn_rce_out(403, ['ok'=>false, 'error'=>'order_access_denied']);
    if ($order['payment_status'] !== 'unpaid' || $order['status'] !== 'pending_payment') wn_rce_out(409, ['ok'=>false, 'error'=>'order_not_payable']);
    if ($order['currency'] !== 'EUR' || !is_numeric($order['total']) || (float)$order['total'] <= 0) wn_rce_out(409, ['ok'=>false, 'error'=>'invalid_order_amount']);
    $items = $pdo->prepare('SELECT item_type FROM order_items WHERE order_id = ?');
    $items->execute([$orderId]);
    $types = $items->fetchAll(PDO::FETCH_COLUMN);
    if (count($types) !== 1 || !in_array((string)$types[0], ['domain_registration','hosting'], true)) wn_rce_out(409, ['ok'=>false, 'error'=>'unsupported_order_items']);
    $q = $pdo->prepare("SELECT id, amount_minor, currency, state, provider_order_id, attempt_reference FROM wn_revolut_sandbox_payment_attempts WHERE webnexus_order_id = ? AND provider_order_id IS NOT NULL AND state = 'provider_pending' ORDER BY id DESC LIMIT 2");
    $q->execute([$orderId]);
    $attempts = $q->fetchAll(PDO::FETCH_ASSOC);
    if (count($attempts) !== 1) wn_rce_out(409, ['ok'=>false, 'error'=>'no_unique_pending_attempt']);
    $attempt = $attempts[0];
    $expectedMinor = (int)round((float)$order['total'] * 100);
    if ((int)$attempt['amount_minor'] !== $expectedMinor || $attempt['currency'] !== 'EUR') wn_rce_out(409, ['ok'=>false, 'error'=>'local_amount_mismatch']);
    $providerId = (string)$attempt['provider_order_id'];
    $details = WnRevolutSandboxClient::retrieveSandboxOrder($providerId);
    if (!($details['ok'] ?? false)
        || (int)($details['amount'] ?? -1) !== $expectedMinor
        || ($details['currency'] ?? null) !== 'EUR'
        || ($details['state'] ?? null) !== 'pending'
        || ($details['reference'] ?? null) !== $attempt['attempt_reference']) {
        wn_rce_out(409, ['ok'=>false, 'error'=>'provider_verification_failed']);
    }
    // Child-payment safety gate: never present a retry while any card payment is active,
    // completed, or its status cannot be verified. The Revolut order must stay pending.
    $children = WnRevolutSandboxClient::retrieveSandboxPaymentSummaries($providerId);
    if (!($children['ok'] ?? false) || !is_array($children['payments'] ?? null)) {
        wn_rce_out(409, ['ok'=>false, 'error'=>'payment_details_unavailable', 'requires_review'=>true]);
    }
    $childStates = [];
    foreach ($children['payments'] as $child) {
        $childState = strtolower((string)($child['state'] ?? ''));
        $childStates[] = $childState;
        // Explicit allowlist: unfamiliar or ambiguous states must remain blocked.
        if (!in_array($childState, ['failed', 'declined'], true)) {
            wn_rce_out(409, ['ok'=>false, 'error'=>'existing_payment_not_terminal', 'requires_review'=>true]);
        }
    }
    $retryAfterFailure = count($childStates) > 0;
    $checkout = WnRevolutSandboxClient::retrieveSandboxCheckout($providerId);
    if (!($checkout['ok'] ?? false)
        || (int)($checkout['amount'] ?? -1) !== $expectedMinor
        || ($checkout['currency'] ?? null) !== 'EUR'
        || ($checkout['state'] ?? null) !== 'pending'
        || !is_string($checkout['checkout_url'] ?? null)) {
        wn_rce_out(409, ['ok'=>false, 'error'=>'checkout_unavailable']);
    }
    wn_rce_out(200, ['ok'=>true, 'order_id'=>(int)$orderId, 'checkout_url'=>$checkout['checkout_url'], 'mode'=>'sandbox_existing_attempt_only', 'retry_after_failed_card'=>$retryAfterFailure, 'failed_card_count'=>count($childStates)]);
} catch (Throwable $e) {
    wn_rce_out(503, ['ok'=>false, 'error'=>'checkout_lookup_unavailable']);
}

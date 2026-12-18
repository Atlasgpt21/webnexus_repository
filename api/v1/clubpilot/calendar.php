<?php
declare(strict_types=1);
require dirname(__DIR__, 3) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 3) . '/includes/clubpilot-calendar.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private, max-age=0');
header('X-Robots-Tag: noindex, nofollow');

function cpcal_out(int $code, array $body): never
{
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    cpcal_out(405, ['ok' => false, 'error' => 'method_not_allowed']);
}

$config = clubpilot_calendar_config();
if ($config['client'] === '' || strlen($config['secret']) < 32) {
    error_log('ClubPilot financial calendar endpoint is not configured (clubpilot_calendar config section).');
    cpcal_out(503, ['ok' => false, 'error' => 'calendar_not_configured']);
}

try {
    clubpilot_calendar_ensure_schema($pdo);
} catch (PDOException $e) {
    error_log('ClubPilot calendar schema failed: ' . get_class($e) . ': ' . $e->getMessage());
    cpcal_out(503, ['ok' => false, 'error' => 'storage_unavailable']);
}

try {
    $event = clubpilot_calendar_verify_request($pdo, $config);
    $result = clubpilot_calendar_apply_event($pdo, $event, $config);
    cpcal_out(200, ['ok' => true] + $result);
} catch (RuntimeException $e) {
    $code = $e->getMessage();
    $status = in_array($code, ['request_expired', 'invalid_nonce', 'replayed_nonce', 'invalid_signature', 'unknown_client'], true) ? 401
        : (str_starts_with($code, 'invalid_') || $code === 'method_not_allowed' ? 422 : 500);
    if ($status === 500) {
        error_log('ClubPilot calendar event failed: ' . $code);
    }
    cpcal_out($status, ['ok' => false, 'error' => $code]);
} catch (PDOException $e) {
    error_log('ClubPilot calendar database error: ' . get_class($e) . ': ' . $e->getMessage());
    cpcal_out(503, ['ok' => false, 'error' => 'storage_unavailable']);
} catch (Throwable $e) {
    error_log('ClubPilot calendar unexpected failure: ' . get_class($e) . ': ' . $e->getMessage());
    cpcal_out(500, ['ok' => false, 'error' => 'internal_error']);
}

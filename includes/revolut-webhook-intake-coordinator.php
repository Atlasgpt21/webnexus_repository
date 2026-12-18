<?php
declare(strict_types=1);
/** Explicit-use Sandbox intake. No HTTP endpoint, settlement or provisioning. */
final class WnRevolutWebhookIntakeCoordinator
{
    /**
     * Only trusted server-side callers may provide signing secrets.
     * The returned token is an internal processing credential; never render it to a browser or log it.
     * @param array<string,string> $headers
     * @param list<string> $signingSecrets
     * @return array{ok:bool,status:string,reason:string,event_id:?int,lease_token:?string}
     */
    public static function storeAndReserveSandbox(PDO $pdo, string $rawBody, array $headers, array $signingSecrets): array
    {
        $out = static fn(bool $ok, string $status, string $reason, ?int $id = null, ?string $token = null): array =>
            ['ok'=>$ok,'status'=>$status,'reason'=>$reason,'event_id'=>$id,'lease_token'=>$token];
        if (!class_exists('WnRevolutWebhookEventStore', false) ||
            !class_exists('WnRevolutWebhookLease', false) ||
            !class_exists('WnRevolutWebhookReceiverCore', false) ||
            !class_exists('WnRevolutWebhookVerifier', false)) {
            return $out(false, 'rejected', 'required_libraries_unavailable');
        }
        if ($pdo->inTransaction()) return $out(false, 'rejected', 'active_transaction_not_supported');
        $stored = WnRevolutWebhookEventStore::recordSandbox($pdo, $rawBody, $headers, $signingSecrets);
        $id = isset($stored['event_id']) && is_int($stored['event_id']) ? $stored['event_id'] : null;
        if (($stored['ok'] ?? false) !== true) {
            return $out(false, 'intake_rejected', (string)($stored['reason'] ?? 'storage_failed'), $id);
        }
        // Exact retransmissions never acquire or renew a lease.
        if (($stored['status'] ?? '') === 'duplicate') {
            return $out(true, 'duplicate', 'previously_stored_no_action', $id);
        }
        if (($stored['status'] ?? '') !== 'stored' || $id === null || $id < 1) {
            return $out(false, 'hold', 'unexpected_storage_result', $id);
        }
        $lease = WnRevolutWebhookLease::acquire($pdo, $id);
        if (($lease['ok'] ?? false) === true && ($lease['status'] ?? '') === 'leased' &&
            isset($lease['token']) && is_string($lease['token'])) {
            return $out(true, 'reserved', 'stored_and_leased_for_manual_verification_only', $id, $lease['token']);
        }
        // Persisted record stays available for manual review; never trigger payment actions.
        return $out(false, 'hold', 'stored_but_lease_failed', $id);
    }

    /** Explicit, terminal failure handling. Never retries, settles or provisions. */
    public static function markSandboxFailure(PDO $pdo, int $eventId, string $leaseToken): array
    {
        if (!class_exists('WnRevolutWebhookLease', false)) {
            return ['ok'=>false, 'status'=>'rejected', 'reason'=>'lease_library_unavailable'];
        }
        if ($eventId < 1 || !preg_match('/^[a-f0-9]{64}$/D', $leaseToken) || $pdo->inTransaction()) {
            return ['ok'=>false, 'status'=>'rejected', 'reason'=>'invalid_claim_or_transaction'];
        }
        if (!WnRevolutWebhookLease::fail($pdo, $eventId, $leaseToken)) {
            return ['ok'=>false, 'status'=>'hold', 'reason'=>'failure_transition_not_applied_manual_review'];
        }
        return ['ok'=>true, 'status'=>'failed', 'reason'=>'terminal_manual_review_no_automatic_retry'];
    }

    /** Read-only decision support; does not reclaim expired events. */
    public static function inspectSandboxRecovery(PDO $pdo, int $eventId): array
    {
        if (!class_exists('WnRevolutWebhookLease', false)) {
            return ['ok'=>false, 'status'=>'rejected', 'reason'=>'lease_library_unavailable'];
        }
        if ($eventId < 1 || $pdo->inTransaction()) {
            return ['ok'=>false, 'status'=>'rejected', 'reason'=>'invalid_id_or_transaction'];
        }
        return WnRevolutWebhookLease::inspectRecovery($pdo, $eventId);
    }

}

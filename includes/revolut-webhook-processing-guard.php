<?php
declare(strict_types=1);
/**
 * Sandbox-only, durable one-time verification claim for a previously stored webhook.
 * This is NOT a processing lease, settlement decision, or provider event identity.
 * No webhook endpoint invokes this class automatically.
 */
final class WnRevolutWebhookProcessingGuard
{
    /**
     * Atomically reserve a received event for manual/offline verification.
     * The single conditional UPDATE is the concurrency-safe claim boundary.
     * A claimed event stays 'verified' until a separately reviewed workflow acts.
     *
     * @return array{ok:bool,status:string,reason:string,event_id:int}
     */
    public static function claimForVerification(PDO $pdo, int $eventId): array
    {
        $answer = static fn(bool $ok, string $status, string $reason): array =>
            ['ok'=>$ok,'status'=>$status,'reason'=>$reason,'event_id'=>$eventId];
        if ($eventId < 1) {
            return $answer(false, 'rejected', 'invalid_event_id');
        }
        // Do not claim inside an unknown caller-owned transaction: a later rollback
        // would invalidate the durability guarantee of the claim.
        if ($pdo->inTransaction()) {
            return $answer(false, 'rejected', 'active_transaction_not_supported');
        }
        try {
            $stmt = $pdo->prepare(
                "UPDATE wn_revolut_webhook_events SET processing_status = 'verified', "
                . "processed_at = NULL WHERE id = :id AND environment = 'sandbox' "
                . "AND processing_status = 'received'"
            );
            $stmt->bindValue(':id', $eventId, PDO::PARAM_INT);
            $stmt->execute();
            if ($stmt->rowCount() === 1) {
                return $answer(true, 'claimed', 'verification_claim_recorded');
            }
            // No update: distinguish missing from previously claimed without modifying it.
            $check = $pdo->prepare(
                'SELECT processing_status FROM wn_revolut_webhook_events '
                . "WHERE id = :id AND environment = 'sandbox' LIMIT 1"
            );
            $check->bindValue(':id', $eventId, PDO::PARAM_INT);
            $check->execute();
            $current = $check->fetchColumn();
            if ($current === false) return $answer(false, 'not_found', 'sandbox_event_not_found');
            return $answer(false, 'not_claimed', 'event_not_in_received_state');
        } catch (PDOException $e) {
            // Fail closed. Do not expose SQL or secrets to HTTP clients.
            return $answer(false, 'storage_error', 'verification_claim_failed');
        }
    }
}

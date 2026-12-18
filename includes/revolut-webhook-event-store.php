<?php
declare(strict_types=1);
/** Stage 3F.2E: verified Sandbox webhook audit storage only; no HTTP endpoint or settlement. */
final class WnRevolutWebhookEventStore
{
    /**
     * Caller supplies an authenticated server-side PDO and the server-side signing secrets.
     * NEVER take signing secrets or the environment from HTTP input.
     * @param array<string,string> $headers Lowercase header keys.
     * @param list<string> $signingSecrets
     * @return array{ok:bool,status:string,reason:string,event_id:?int}
     */
    public static function recordSandbox(PDO $pdo, string $rawBody, array $headers, array $signingSecrets): array
    {
        $result = static fn(bool $ok, string $status, string $reason, ?int $id = null): array =>
            ['ok'=>$ok,'status'=>$status,'reason'=>$reason,'event_id'=>$id];
        if (!class_exists('WnRevolutWebhookReceiverCore', false) ||
            !class_exists('WnRevolutWebhookVerifier', false)) {
            return $result(false, 'rejected', 'verification_libraries_unavailable');
        }
        // Signature and envelope validation MUST precede all database reads/writes.
        $inspection = WnRevolutWebhookReceiverCore::inspect($rawBody, $headers, $signingSecrets);
        if (($inspection['ok'] ?? false) !== true) {
            return $result(false, 'rejected', 'signature_or_payload_rejected');
        }
        $eventType = $inspection['event_type'] ?? null;
        $providerOrderId = $inspection['provider_order_id'] ?? null;
        if (!is_string($eventType) || strlen($eventType) > 80 ||
            !is_string($providerOrderId) || strlen($providerOrderId) > 100) {
            return $result(false, 'rejected', 'event_fields_out_of_range');
        }
        // A retransmission of the identical signed body gets the same fingerprint.
        // UNIQUE(environment,event_fingerprint) is the atomic duplicate barrier.
        $fingerprint = hash('sha256', $rawBody);
        try {
            $statement = $pdo->prepare(
                'INSERT INTO wn_revolut_webhook_events '
                . '(environment,event_fingerprint,event_type,provider_order_id,processing_status) '
                . 'VALUES (:environment,:fingerprint,:event_type,:order_id,:status)'
            );
            $statement->execute([
                ':environment'=>'sandbox',
                ':fingerprint'=>$fingerprint,
                ':event_type'=>$eventType,
                ':order_id'=>$providerOrderId,
                ':status'=>'received',
            ]);
            return $result(true, 'stored', 'verified_event_recorded', (int)$pdo->lastInsertId());
        } catch (PDOException $e) {
            // Do not assume every integrity failure is a duplicate: verify existing fingerprint.
            if ((string)$e->getCode() === '23000') {
                try {
                    $check = $pdo->prepare(
                        'SELECT id FROM wn_revolut_webhook_events '
                        . 'WHERE environment = :environment AND event_fingerprint = :fingerprint LIMIT 1'
                    );
                    $check->execute([':environment'=>'sandbox', ':fingerprint'=>$fingerprint]);
                    $id = $check->fetchColumn();
                    if ($id !== false) {
                        return $result(true, 'duplicate', 'already_recorded', (int)$id);
                    }
                } catch (PDOException $ignored) {
                    // Fail closed; do not reveal database internals.
                }
            }
            return $result(false, 'storage_error', 'database_write_failed');
        }
    }
}

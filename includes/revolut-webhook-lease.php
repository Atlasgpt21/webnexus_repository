<?php
declare(strict_types=1);
/** Explicit-use Sandbox-only verification lease; never settles or provisions. */
final class WnRevolutWebhookLease
{
    private const MAX_ATTEMPTS = 3;
    private const SECONDS = 300;

    /** Returns token only to caller that actually acquired the lease. */
    public static function acquire(PDO $pdo, int $eventId): array
    {
        if ($eventId < 1 || $pdo->inTransaction()) {
            return ['ok'=>false,'status'=>'rejected','reason'=>'invalid_id_or_transaction'];
        }
        $token = bin2hex(random_bytes(32));
        try {
            $sql = "UPDATE wn_revolut_webhook_events SET "
                 . "processing_status='verified', lease_token=:token, "
                 . "lease_claimed_at=UTC_TIMESTAMP(6), "
                 . "lease_expires_at=DATE_ADD(UTC_TIMESTAMP(6), INTERVAL " . self::SECONDS . " SECOND), "
                 . "lease_attempts=lease_attempts+1 "
                 . "WHERE id=:id AND environment='sandbox' "
                 . "AND lease_attempts < " . self::MAX_ATTEMPTS . " "
                 . "AND ((processing_status='received' AND lease_token IS NULL) "
                 . "OR (processing_status='verified' AND lease_token IS NOT NULL "
                 . "AND lease_expires_at IS NOT NULL AND lease_expires_at < UTC_TIMESTAMP(6)))";
            $s=$pdo->prepare($sql);
            $s->bindValue(':id',$eventId,PDO::PARAM_INT);
            $s->bindValue(':token',$token,PDO::PARAM_STR);
            $s->execute();
            if ($s->rowCount()===1) return ['ok'=>true,'status'=>'leased','token'=>$token,'ttl_seconds'=>self::SECONDS];
            return ['ok'=>false,'status'=>'hold','reason'=>'not_eligible_or_attempt_limit'];
        } catch (PDOException $e) {
            return ['ok'=>false,'status'=>'storage_error','reason'=>'lease_acquire_failed'];
        }
    }

    /** Extend only an unexpired lease owned by the same token. */
    public static function renew(PDO $pdo, int $eventId, string $token): bool
    {
        if ($eventId < 1 || !preg_match('/^[a-f0-9]{64}$/D',$token) || $pdo->inTransaction()) return false;
        try {
            $s=$pdo->prepare("UPDATE wn_revolut_webhook_events SET "
              . "lease_expires_at=DATE_ADD(UTC_TIMESTAMP(6), INTERVAL " . self::SECONDS . " SECOND) "
              . "WHERE id=:id AND environment='sandbox' AND processing_status='verified' "
              . "AND lease_token=:token AND lease_expires_at > UTC_TIMESTAMP(6)");
            $s->execute([':id'=>$eventId,':token'=>$token]);
            return $s->rowCount()===1;
        } catch (PDOException $e) { return false; }
    }

    /** Mark manual-review HOLD using existing 'ignored' status, only by current owner.
     * 'ignored' here is a technical stop, NOT a payment outcome. */
    public static function hold(PDO $pdo, int $eventId, string $token): bool
    {
        if ($eventId < 1 || !preg_match('/^[a-f0-9]{64}$/D',$token) || $pdo->inTransaction()) return false;
        try {
            $s=$pdo->prepare("UPDATE wn_revolut_webhook_events SET processing_status='ignored', "
              . "lease_token=NULL, lease_expires_at=NULL "
              . "WHERE id=:id AND environment='sandbox' AND processing_status='verified' "
              . "AND lease_token=:token AND lease_expires_at > UTC_TIMESTAMP(6)");
            $s->execute([':id'=>$eventId,':token'=>$token]);
            return $s->rowCount()===1;
        } catch (PDOException $e) { return false; }
    }

    /**
     * Fail closed after a processing error. This is a terminal manual-review state,
     * not an automatic retry request and never a payment outcome.
     * Only the holder of a still-active lease can perform this transition.
     */
    public static function fail(PDO $pdo, int $eventId, string $token): bool
    {
        if ($eventId < 1 || !preg_match('/^[a-f0-9]{64}$/D', $token) || $pdo->inTransaction()) return false;
        try {
            $s = $pdo->prepare("UPDATE wn_revolut_webhook_events SET processing_status='failed', "
                . "lease_token=NULL, lease_expires_at=NULL "
                . "WHERE id=:id AND environment='sandbox' AND processing_status='verified' "
                . "AND lease_token=:token AND lease_expires_at > UTC_TIMESTAMP(6)");
            $s->execute([':id'=>$eventId, ':token'=>$token]);
            return $s->rowCount() === 1;
        } catch (PDOException $e) { return false; }
    }

    /**
     * Read-only recovery classification; never steals a lease or mutates records.
     * A timed-out lease is only a *candidate* for reclaim; no crash is proven.
     * Returns no token or event payload to the caller.
     */
    public static function inspectRecovery(PDO $pdo, int $eventId): array
    {
        if ($eventId < 1) return ['ok'=>false, 'status'=>'rejected', 'reason'=>'invalid_id'];
        try {
            $s = $pdo->prepare("SELECT processing_status, lease_attempts, "
                . "CASE WHEN lease_expires_at IS NOT NULL "
                . "AND lease_expires_at <= UTC_TIMESTAMP(6) THEN 1 ELSE 0 END AS expired, "
                . "CASE WHEN lease_token IS NOT NULL THEN 1 ELSE 0 END AS has_token "
                . "FROM wn_revolut_webhook_events WHERE id=:id AND environment='sandbox' LIMIT 1");
            $s->bindValue(':id', $eventId, PDO::PARAM_INT);
            $s->execute();
            $row = $s->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) return ['ok'=>false, 'status'=>'not_found', 'reason'=>'missing_event'];
            $status = (string)$row['processing_status'];
            $attempts = (int)$row['lease_attempts'];
            $expired = (int)$row['expired'] === 1;
            $hasToken = (int)$row['has_token'] === 1;
            if (in_array($status, ['processed','ignored','failed'], true)) {
                $decision = 'terminal_manual_review_or_completed';
            } elseif ($attempts >= self::MAX_ATTEMPTS) {
                $decision = 'attempt_limit_manual_review';
            } elseif ($status === 'received' && !$hasToken) {
                $decision = 'eligible_for_first_claim';
            } elseif ($status === 'verified' && $hasToken && $expired) {
                $decision = 'expired_candidate_manual_review';
            } elseif ($status === 'verified' && $hasToken) {
                $decision = 'active_lease_no_action';
            } else {
                $decision = 'inconsistent_manual_review';
            }
            return ['ok'=>true, 'status'=>$decision, 'attempts'=>$attempts];
        } catch (PDOException $e) {
            return ['ok'=>false, 'status'=>'storage_error', 'reason'=>'inspection_failed'];
        }
    }

}

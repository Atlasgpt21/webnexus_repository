<?php
declare(strict_types=1);

final class WnRevolutOrderMutationGuard {
    public static function checkTestPayment(PDO $pdo,int $orderId): void {
        if ($pdo->inTransaction()) throw new InvalidArgumentException('Test payment check requires a fresh transaction.');
        $pdo->beginTransaction();
        try {
            $order=self::lock($pdo,$orderId);
            self::assertTestSimulationAllowed($pdo,$order);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    public static function lock(PDO $pdo, int $orderId): array {
        if (!$pdo->inTransaction() || $orderId < 1) {
            throw new InvalidArgumentException('Order changes require an active transaction.');
        }
        $q = $pdo->prepare('SELECT * FROM orders WHERE id=? FOR UPDATE');
        $q->execute([$orderId]);
        $order = $q->fetch(PDO::FETCH_ASSOC);
        if (!$order) throw new RuntimeException('Order not found.');

        $q = $pdo->prepare("SELECT id FROM wn_revolut_checkout_attempts
            WHERE order_id=? AND status NOT IN ('failed','cancelled') LIMIT 1 FOR UPDATE");
        $q->execute([$orderId]);
        if ($q->fetchColumn() !== false) {
            throw new RuntimeException('A Revolut checkout requires reconciliation before this order can change.');
        }
        return $order;
    }

    public static function assertTestSimulationAllowed(PDO $pdo, array $order): void {
        if (!$pdo->inTransaction()) throw new InvalidArgumentException('Test simulation requires an active transaction.');
        if (in_array(($order['order_source'] ?? ''),['pointer_manual','revolut_live_pilot'],true)) {
            throw new RuntimeException('Live Pointer and pilot orders cannot use test payment actions.');
        }
        $q = $pdo->prepare('SELECT order_id FROM wn_live_order_authorizations WHERE order_id=? FOR UPDATE');
        $q->execute([(int)$order['id']]);
        if ($q->fetchColumn() !== false) {
            throw new RuntimeException('An approved live order cannot use test payment actions.');
        }
    }
}

<?php
declare(strict_types=1);

final class WnRevolutLivePilotOrder {
    public static function create(PDO $pdo,int $adminId,int $customerId): int {
        if ($adminId<1 || $customerId<1 || $pdo->inTransaction()) {
            throw new InvalidArgumentException('Invalid pilot order request.');
        }
        $pdo->beginTransaction();
        try {
            $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND status='active' FOR UPDATE");
            $q->execute([$adminId]);
            if ($q->fetchColumn()===false) throw new RuntimeException('Active administrator required.');
            $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='client' AND status='active' FOR UPDATE");
            $q->execute([$customerId]);
            if ($q->fetchColumn()===false) throw new RuntimeException('Active customer required.');
            $q=$pdo->prepare("SELECT id FROM orders WHERE user_id=? AND order_source='revolut_live_pilot' AND payment_status='unpaid' AND status IN ('draft','pending_payment') LIMIT 1 FOR UPDATE");
            $q->execute([$customerId]);
            if ($q->fetchColumn()!==false) throw new RuntimeException('An unpaid pilot order already exists for this customer.');
            $q=$pdo->prepare("INSERT INTO orders(user_id,created_by,status,total,currency,payment_status,provisioning_status,order_source,created_at)
                VALUES(?,?,'pending_payment',1.00,'EUR','unpaid','not_started','revolut_live_pilot',NOW())");
            $q->execute([$customerId,$adminId]);
            $orderId=(int)$pdo->lastInsertId();
            if ($orderId<=5) throw new RuntimeException('Pilot order must be a new order and cannot use order 5.');
            $q=$pdo->prepare("INSERT INTO order_items(order_id,item_type,description,reference,quantity,unit_gross,unit_net,vat_pct,vat_amount,provider_cost,billing_type,pricing_mode,price_override_reason)
                VALUES(?,'custom_service','INTERNAL LIVE CARD TEST - DO NOT FULFIL',NULL,1,1.00,0.81,24.00,0.19,0.00,'one_off','custom','Internal live payment pilot')");
            $q->execute([$orderId]);
            $q=$pdo->prepare('INSERT INTO audit_log(user_id,event,ip,meta,created_at) VALUES(?,?,?,?,NOW())');
            $q->execute([$adminId,'payment.live_pilot_created',client_ip(),json_encode(['order_id'=>$orderId,'customer_id'=>$customerId,'amount_minor'=>100],JSON_THROW_ON_ERROR)]);
            $pdo->commit();
            return $orderId;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
}

<?php
declare(strict_types=1);
require_once __DIR__.'/bank-transfer-confirmation.php';

final class WnPointerManualPaid {
    public static function assertStorage(PDO $pdo): void {
        $required=[
            'orders'=>['id','user_id','order_source','status','payment_status','provisioning_status','total','currency'],
            'order_items'=>['id','order_id','item_type','reference','quantity'],
            'domain_registration_snapshots'=>['order_id','order_item_id','domain','registrar_provider','registrant_confirmed'],
            'payments'=>['id','order_id','user_id','gateway','gateway_reference','amount','currency','status','mode'],
            'wn_bank_transfer_credits'=>['order_id','payment_id','customer_id','amount_minor'],
            'wn_revolut_production_transactions'=>['id','provider','environment','provider_order_id','webnexus_order_id','state','amount_minor','currency','merchant_reference'],
            'wn_revolut_production_settlement_audit'=>['transaction_id','event_type','reason_code'],
            'portal_notifications'=>['notification_type','severity','title','message','link_url','dedupe_key'],
            'wn_pointer_manual_orders'=>['order_id','order_item_id','domain','state'],
            'wn_pointer_notice_outbox'=>['id','order_id','state','claimed_at','finished_at','error_code'],
        ];
        foreach ($required as $table=>$columns) {
            $q=$pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
            $q->execute([$table]);
            if (strcasecmp((string)$q->fetchColumn(),'InnoDB')!==0) throw new RuntimeException('Pointer payment notification storage is not ready.');
            $q=$pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
            $q->execute([$table]);
            if (array_diff($columns,$q->fetchAll(PDO::FETCH_COLUMN))!==[]) throw new RuntimeException('Pointer payment notification columns are not ready.');
        }
        foreach (['portal_notifications'=>['dedupe_key'],'wn_pointer_manual_orders'=>['order_item_id'],
            'wn_pointer_notice_outbox'=>['order_id']] as $table=>$columns) {
            $q=$pdo->prepare('SELECT INDEX_NAME,SEQ_IN_INDEX,COLUMN_NAME,NON_UNIQUE,SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
            $q->execute([$table]);
            if (!WnR22ProductionStorage::hasUniqueIndex($q->fetchAll(PDO::FETCH_ASSOC),$columns)) {
                throw new RuntimeException('Pointer payment notification uniqueness is not ready.');
            }
        }
    }

    public static function enqueue(PDO $pdo,int $orderId): void {
        if (!$pdo->inTransaction() || $orderId<1) throw new InvalidArgumentException('Paid notification requires an order transaction.');
        $q=$pdo->prepare('SELECT id,user_id,order_source,status,payment_status,provisioning_status,total,currency FROM orders WHERE id=? FOR UPDATE');
        $q->execute([$orderId]);
        $order=$q->fetch(PDO::FETCH_ASSOC);
        if (!$order) throw new RuntimeException('Paid order not found.');
        if ($order['order_source']!=='pointer_manual') return;
        if ($order['status']!=='processing' || $order['payment_status']!=='paid' ||
            $order['provisioning_status']!=='not_started' || $order['currency']!=='EUR') {
            throw new RuntimeException('Pointer order is not eligible for paid notification.');
        }
        self::assertStorage($pdo);
        self::assertPaymentEvidence($pdo,$order);
        $q=$pdo->prepare("SELECT oi.id,oi.item_type,oi.reference,oi.quantity,s.domain,s.registrar_provider,s.registrant_confirmed
            FROM order_items oi LEFT JOIN domain_registration_snapshots s
              ON s.order_item_id=oi.id AND s.order_id=oi.order_id
            WHERE oi.order_id=? ORDER BY oi.id FOR UPDATE");
        $q->execute([$orderId]);
        $items=$q->fetchAll(PDO::FETCH_ASSOC);
        if (!$items) throw new RuntimeException('Pointer order has no items.');
        $insert=$pdo->prepare("INSERT INTO wn_pointer_manual_orders(order_id,order_item_id,domain) VALUES(?,?,?)");
        foreach ($items as $item) {
            $domain=(string)$item['reference'];
            if ($item['item_type']!=='domain_registration' || (int)$item['quantity']!==1 ||
                $item['registrar_provider']!=='pointer' || (int)$item['registrant_confirmed']!==1 ||
                $domain!==(string)$item['domain'] ||
                !preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/D',$domain)) {
                throw new RuntimeException('Pointer order contains an invalid registration snapshot.');
            }
            $insert->execute([$orderId,$item['id'],$domain]);
        }
        $q=$pdo->prepare("INSERT INTO portal_notifications(notification_type,severity,title,message,link_url,dedupe_key)
            VALUES('pointer_manual','warning','Πληρωμένη παραγγελία domain',?,? ,?)");
        $q->execute(['Η παραγγελία #'.$orderId.' εξοφλήθηκε. Απαιτείται χειροκίνητος έλεγχος και αγορά στην Pointer.',
            '/admin/pointer-manual-orders.php','pointer-manual-paid-'.$orderId]);
        $q=$pdo->prepare('INSERT INTO wn_pointer_notice_outbox(order_id) VALUES(?)');
        $q->execute([$orderId]);
    }

    public static function assertPaymentEvidence(PDO $pdo,array $order): void {
        if (!$pdo->inTransaction()) throw new InvalidArgumentException('Payment evidence requires an order transaction.');
        $orderId=(int)$order['id'];
        if ($order['order_source']!=='pointer_manual' || $order['status']!=='processing' ||
            $order['payment_status']!=='paid' || $order['provisioning_status']!=='not_started' ||
            $order['currency']!=='EUR') {
            throw new RuntimeException('Pointer order is not eligible.');
        }
        $q=$pdo->prepare("SELECT id,gateway FROM payments WHERE order_id=? AND status='paid' FOR UPDATE");
        $q->execute([$orderId]);
        $payments=$q->fetchAll(PDO::FETCH_ASSOC);
        if (count($payments)!==1) throw new RuntimeException('Pointer payment is missing or ambiguous.');
        if ($payments[0]['gateway']==='bank') {
            $verified=WnBankTransferConfirmation::hasFullEvidence($pdo,$orderId);
        } elseif ($payments[0]['gateway']==='revolut') {
            $q=$pdo->prepare("SELECT COUNT(*) FROM payments p
                JOIN wn_revolut_production_transactions t ON t.provider='revolut' AND t.environment='live'
                  AND t.provider_order_id=p.gateway_reference AND t.webnexus_order_id=p.order_id AND t.state='settled'
                WHERE p.id=? AND p.order_id=? AND p.user_id=? AND p.status='paid' AND p.mode='live'
                  AND p.gateway='revolut' AND p.currency='EUR' AND t.currency='EUR'
                  AND t.merchant_reference=CONCAT('WN-',p.order_id)
                  AND t.amount_minor=CAST(ROUND(p.amount*100,0) AS UNSIGNED)
                  AND t.amount_minor=CAST(ROUND(?*100,0) AS UNSIGNED)
                  AND EXISTS (SELECT 1 FROM wn_revolut_production_settlement_audit a
                    WHERE a.transaction_id=t.id AND a.event_type='settled'
                      AND a.reason_code='verified_provider_atomic_commit')");
            $q->execute([$payments[0]['id'],$orderId,$order['user_id'],$order['total']]);
            $verified=(int)$q->fetchColumn()===1;
        } else {
            $verified=false;
        }
        if (!$verified) throw new RuntimeException('Full live payment evidence is required.');
    }
}

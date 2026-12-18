<?php
declare(strict_types=1);
require_once __DIR__.'/r22-production-checkout-policy.php';
require_once __DIR__.'/r22-production-storage.php';
require_once __DIR__.'/r22-pilot17-activation.php';

final class WnLiveOrderAuthorization {
    private static function assertStorage(PDO $pdo): void {
        foreach (['users','orders','order_items','wn_live_order_authorizations','wn_revolut_checkout_attempts','audit_log'] as $table) {
            $q=$pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
            $q->execute([$table]);
            if (strcasecmp((string)$q->fetchColumn(),'InnoDB')!==0) throw new RuntimeException('Live payment approval storage is not ready.');
        }
        $q=$pdo->prepare('SELECT INDEX_NAME,SEQ_IN_INDEX,COLUMN_NAME,NON_UNIQUE,SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
        $q->execute(['wn_live_order_authorizations']);
        if (!WnR22ProductionStorage::hasUniqueIndex($q->fetchAll(PDO::FETCH_ASSOC),['order_id'])) {
            throw new RuntimeException('Live payment approval uniqueness missing.');
        }
    }
    private static function fingerprint(PDO $pdo,array $order,bool $lock): string {
        if ($lock && !$pdo->inTransaction()) throw new InvalidArgumentException('Order lock requires a transaction.');
        foreach (['id','user_id','total','currency','order_source'] as $field) {
            if (!isset($order[$field])) throw new InvalidArgumentException('Incomplete order.');
        }
        $id=(int)$order['id']; $userId=(int)$order['user_id'];
        $amount=WnR22ProductionCheckoutPolicy::amountMinor((string)$order['total']);
        if ($id<1 || $userId<1 || $amount===null || $order['currency']!=='EUR') {
            throw new InvalidArgumentException('Invalid order amount or owner.');
        }
        $q=$pdo->prepare('SELECT id,item_type,description,reference,quantity,unit_gross,unit_net,vat_pct,vat_amount,
            hosting_package_id,billing_type,billing_interval_months FROM order_items WHERE order_id=? ORDER BY id'.($lock?' FOR UPDATE':''));
        $q->execute([$id]); $items=$q->fetchAll(PDO::FETCH_ASSOC);
        if (!$items) throw new RuntimeException('Order has no items.');
        $payload=['id'=>$id,'user_id'=>$userId,'amount_minor'=>$amount,'currency'=>'EUR',
            'order_source'=>(string)$order['order_source'],'items'=>$items];
        return hash('sha256',json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    }

    public static function matches(PDO $pdo,array $order,bool $lock=false): bool {
        if (in_array((string)($order['order_source']??''),['store_test','wordpress_store_test'],true)) return false;
        if ($lock && !$pdo->inTransaction()) throw new InvalidArgumentException('Authorization lock requires a transaction.');
        $q=$pdo->prepare('SELECT order_hash,authorization_type FROM wn_live_order_authorizations WHERE order_id=?'.($lock?' FOR UPDATE':''));
        $q->execute([(int)($order['id']??0)]); $authorization=$q->fetch(PDO::FETCH_ASSOC);
        if (!$authorization) return false;
        $source=(string)($order['order_source']??'');
        $type=(string)$authorization['authorization_type'];
        if ($source==='pointer_manual') {
            $q=$pdo->prepare('SELECT payment_method FROM wn_store_checkout_details WHERE order_id=? LIMIT 2'.($lock?' FOR UPDATE':''));
            $q->execute([(int)$order['id']]);
            $details=$q->fetchAll(PDO::FETCH_ASSOC);
            if (count($details)!==1 || ($details[0]['payment_method']??null)!=='card') return false;
        }
        if (WnR22Pilot17Activation::enabled() && $source!=='revolut_live_pilot') return false;
        if ($source==='revolut_live_pilot') {
            $amount=WnR22ProductionCheckoutPolicy::amountMinor((string)($order['total']??''));
            if ($type!=='pilot_confirmed' || $amount===null ||
                !WnR22Pilot17Activation::allows((int)($order['id']??0),$amount)) return false;
        } elseif ($type==='pilot_confirmed') {
            return false;
        }
        $stored=$authorization['order_hash'];
        return is_string($stored) && preg_match('/^[a-f0-9]{64}$/D',$stored)===1 &&
            hash_equals($stored,self::fingerprint($pdo,$order,$lock));
    }

    public static function authorizePointerCheckout(PDO $pdo,int $orderId): void {
        if (!$pdo->inTransaction() || $orderId<1) throw new InvalidArgumentException('Pointer authorization requires an order transaction.');
        $q=$pdo->prepare('SELECT id,user_id,total,currency,order_source,status,payment_status,provisioning_status FROM orders WHERE id=? FOR UPDATE');
        $q->execute([$orderId]); $order=$q->fetch(PDO::FETCH_ASSOC);
        if (!$order || $order['order_source']!=='pointer_manual' || $order['status']!=='pending_payment' ||
            $order['payment_status']!=='unpaid' || $order['provisioning_status']!=='not_started') {
            throw new RuntimeException('Pointer order cannot be authorized.');
        }
        $q=$pdo->prepare('SELECT payment_method FROM wn_store_checkout_details WHERE order_id=? LIMIT 2 FOR UPDATE');
        $q->execute([$orderId]); $details=$q->fetchAll(PDO::FETCH_ASSOC);
        if (count($details)!==1 || ($details[0]['payment_method']??null)!=='card') {
            throw new RuntimeException('Pointer card authorization requires a card checkout.');
        }
        $q=$pdo->prepare("INSERT INTO wn_live_order_authorizations(order_id,order_hash,authorization_type,authorized_by,reason) VALUES(?,?,'pointer_checkout',NULL,'Customer accepted verified Pointer quote and checkout terms')");
        $q->execute([$orderId,self::fingerprint($pdo,$order,true)]);
    }

    public static function authorizeIkeCheckout(PDO $pdo,int $orderId): void {
        if (!$pdo->inTransaction() || $orderId<1) throw new InvalidArgumentException('IKE authorization requires an order transaction.');
        if (WnR22Pilot17Activation::enabled()) throw new RuntimeException('IKE checkout is not eligible for the restricted live-payment pilot.');
        $q=$pdo->prepare('SELECT id,user_id,total,currency,order_source,status,payment_status,provisioning_status FROM orders WHERE id=? FOR UPDATE');
        $q->execute([$orderId]); $order=$q->fetch(PDO::FETCH_ASSOC);
        if (!$order || $order['order_source']!=='wordpress_ike_store' || $order['status']!=='pending_payment' ||
            $order['payment_status']!=='unpaid' || $order['provisioning_status']!=='not_started' ||
            $order['currency']!=='EUR' || WnR22ProductionCheckoutPolicy::amountMinor((string)$order['total'])!==6076) {
            throw new RuntimeException('IKE order is not eligible for card checkout.');
        }
        $q=$pdo->prepare('SELECT item_type,description,reference,quantity,unit_gross,unit_net,vat_pct,vat_amount,billing_type,billing_interval_months
            FROM order_items WHERE order_id=? ORDER BY id FOR UPDATE');
        $q->execute([$orderId]); $items=$q->fetchAll(PDO::FETCH_ASSOC);
        if (count($items)!==1) throw new RuntimeException('IKE order must contain exactly one product item.');
        $item=$items[0];
        if ($item['item_type']!=='hosting' || (int)$item['quantity']!==1 || $item['unit_gross']!=='60.76' ||
            $item['unit_net']!=='49.00' || (float)$item['vat_pct']!==24.0 || $item['vat_amount']!=='11.76' ||
            $item['billing_type']!=='recurring' || (int)$item['billing_interval_months']!==12 ||
            !preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.webnexus\.gr$/D', (string)$item['reference'])) {
            throw new RuntimeException('IKE product amount or term does not match the approved checkout.');
        }
        $q=$pdo->prepare('SELECT renewal_consent_accepted_at FROM wn_ike_order_details WHERE order_id=? AND user_id=? FOR UPDATE');
        $q->execute([$orderId,(int)$order['user_id']]); $consent=$q->fetchColumn();
        if (!is_string($consent) || $consent==='') throw new RuntimeException('IKE annual-renewal consent is missing.');
        $q=$pdo->prepare("SELECT id FROM wn_order_legal_acceptances WHERE order_id=? AND user_id=? AND checkout_channel='wordpress_ike_store' AND accepted_terms=1 AND privacy_notice_acknowledged=1 LIMIT 1 FOR UPDATE");
        $q->execute([$orderId,(int)$order['user_id']]);
        if (!$q->fetchColumn()) throw new RuntimeException('IKE legal acceptance is missing.');
        $q=$pdo->prepare("INSERT INTO wn_live_order_authorizations(order_id,order_hash,authorization_type,authorized_by,reason)
            VALUES(?,?,'ike_checkout',NULL,'Customer accepted the verified IKE product price and manual annual-renewal terms')");
        $q->execute([$orderId,self::fingerprint($pdo,$order,true)]);
    }

    public static function authorizeQuoteCard(PDO $pdo,int $orderId): void {
        if (!$pdo->inTransaction() || $orderId<1) throw new InvalidArgumentException('Quote card authorization requires an order transaction.');
        $q=$pdo->prepare('SELECT id,user_id,total,currency,order_source,status,payment_status,provisioning_status FROM orders WHERE id=? FOR UPDATE');
        $q->execute([$orderId]); $order=$q->fetch(PDO::FETCH_ASSOC);
        if (!$order || $order['order_source']!=='public_quote' || $order['status']!=='pending_payment' ||
            $order['payment_status']!=='unpaid' || $order['provisioning_status']!=='not_started') {
            throw new RuntimeException('Η προσφορά δεν είναι επιλέξιμη για πληρωμή με κάρτα.');
        }
        if (WnR22Pilot17Activation::enabled()) throw new RuntimeException('Οι ζωντανές πληρωμές είναι σε πιλοτική λειτουργία.');
        $hash=self::fingerprint($pdo,$order,true);
        $q=$pdo->prepare("INSERT INTO wn_live_order_authorizations(order_id,order_hash,authorization_type,authorized_by,reason) VALUES(?,?,'admin_confirmed',NULL,?) ON DUPLICATE KEY UPDATE order_hash=VALUES(order_hash),authorization_type=VALUES(authorization_type),reason=VALUES(reason)");
        $q->execute([$orderId,$hash,'Admin-issued quote accepted by customer; amount locked to the accepted offer total']);
    }

    public static function preview(PDO $pdo,int $orderId): array {
        if ($orderId<1 || $pdo->inTransaction()) throw new InvalidArgumentException('Invalid order preview.');
        self::assertStorage($pdo);
        $pdo->beginTransaction();
        try {
            $q=$pdo->prepare('SELECT id,user_id,total,currency,order_source,status,payment_status,provisioning_status FROM orders WHERE id=? FOR UPDATE');
            $q->execute([$orderId]); $order=$q->fetch(PDO::FETCH_ASSOC);
            if (!$order || in_array($order['order_source'],['store_test','wordpress_store_test'],true) ||
                $order['status']!=='pending_payment' || $order['payment_status']!=='unpaid' ||
                $order['provisioning_status']!=='not_started') throw new RuntimeException('Order is not eligible for live payment approval.');
            $hash=self::fingerprint($pdo,$order,true);
            $q=$pdo->prepare('SELECT item_type,description,reference,quantity,unit_gross FROM order_items WHERE order_id=? ORDER BY id FOR UPDATE');
            $q->execute([$orderId]); $items=$q->fetchAll(PDO::FETCH_ASSOC);
            $pdo->commit();
            return ['order'=>$order,'items'=>$items,'hash'=>$hash];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    public static function approve(PDO $pdo,int $adminId,int $orderId,string $reason,string $expectedHash): void {
        self::approveForType($pdo,$adminId,$orderId,$reason,$expectedHash,false);
    }

    public static function approvePilot(PDO $pdo,int $adminId,int $orderId,string $reason,string $expectedHash): void {
        self::approveForType($pdo,$adminId,$orderId,$reason,$expectedHash,true);
    }

    private static function approveForType(PDO $pdo,int $adminId,int $orderId,string $reason,string $expectedHash,bool $pilot): void {
        $reason=trim($reason);
        if ($adminId<1 || $orderId<1 || mb_strlen($reason,'UTF-8')<20 || mb_strlen($reason,'UTF-8')>1000 || $pdo->inTransaction()) {
            throw new InvalidArgumentException('Invalid live order approval.');
        }
        if (!preg_match('/^[a-f0-9]{64}$/D',$expectedHash)) throw new InvalidArgumentException('Invalid order preview hash.');
        self::assertStorage($pdo);
        $pdo->beginTransaction();
        try {
            $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND status='active' FOR UPDATE");
            $q->execute([$adminId]);
            if (!$q->fetchColumn()) throw new RuntimeException('Active administrator required.');
            $q=$pdo->prepare('SELECT id,user_id,total,currency,order_source,status,payment_status,provisioning_status FROM orders WHERE id=? FOR UPDATE');
            $q->execute([$orderId]); $order=$q->fetch(PDO::FETCH_ASSOC);
            if (!$order || in_array($order['order_source'],['store_test','wordpress_store_test'],true) ||
                $order['status']!=='pending_payment' || $order['payment_status']!=='unpaid' ||
                $order['provisioning_status']!=='not_started') throw new RuntimeException('Order is not eligible for live payment approval.');
            $pilotOrder=$order['order_source']==='revolut_live_pilot';
            $amount=WnR22ProductionCheckoutPolicy::amountMinor((string)$order['total']);
            if ($pilot!==$pilotOrder || ($pilot && ($amount===null || !WnR22Pilot17Activation::allows($orderId,$amount)))) {
                throw new RuntimeException('Order is not eligible for this approval type.');
            }
            $q=$pdo->prepare("SELECT id FROM wn_revolut_checkout_attempts WHERE order_id=? AND status IN ('creating','pending','paid') LIMIT 1 FOR UPDATE");
            $q->execute([$orderId]);
            if ($q->fetchColumn()) throw new RuntimeException('An existing checkout attempt requires reconciliation.');
            $hash=self::fingerprint($pdo,$order,true);
            if (!hash_equals($expectedHash,$hash)) throw new RuntimeException('Order changed after preview; review it again.');
            $q=$pdo->prepare("INSERT INTO wn_live_order_authorizations(order_id,order_hash,authorization_type,authorized_by,reason,authorized_at)
                VALUES(?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE order_hash=VALUES(order_hash),
                authorization_type=VALUES(authorization_type),authorized_by=VALUES(authorized_by),reason=VALUES(reason),authorized_at=NOW()");
            $q->execute([$orderId,$hash,$pilot?'pilot_confirmed':'admin_confirmed',$adminId,$reason]);
            $q=$pdo->prepare('INSERT INTO audit_log(user_id,event,ip,meta,created_at) VALUES(?,?,?,?,NOW())');
            $q->execute([$adminId,'payment.live_order_approved',client_ip(),json_encode(['order_id'=>$orderId,'order_hash'=>$hash,'authorization_type'=>$pilot?'pilot_confirmed':'admin_confirmed'],JSON_THROW_ON_ERROR)]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
}

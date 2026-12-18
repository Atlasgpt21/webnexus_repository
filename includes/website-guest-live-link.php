<?php
declare(strict_types=1);
require_once __DIR__ . '/website-guest-live-bank.php';

function wn_guest_live_portal_money(int $minor): string
{
    return intdiv($minor, 100) . '.' . str_pad((string)($minor % 100), 2, '0', STR_PAD_LEFT);
}

function wn_guest_live_link_client(PDO $pdo, int $adminId, int $orderId, int $clientId, ?WnGuestLiveCardProvider $provider = null): array
{
    wn_guest_live_require_enabled();
    if (getenv('WN_GUEST_LIVE_LINK_ENABLED') !== 'yes' || $pdo->inTransaction() || $orderId < 1 || $clientId < 1) {
        throw new RuntimeException('Η σύνδεση πελάτη δεν είναι διαθέσιμη.');
    }
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql' && !wn_guest_live_test_mode()) {
        throw new RuntimeException('Η αποθήκευση παραγγελίας δεν υποστηρίζεται.');
    }
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $tables = ['users', 'orders', 'order_items', 'payments', 'wn_guest_live_offers', 'wn_guest_live_orders',
            'wn_guest_live_mail_outbox', 'wn_guest_live_card_attempts', 'wn_guest_live_bank_credits',
            'wn_guest_live_client_links', 'wn_guest_live_audit', 'wn_revolut_production_transactions'];
        $query = $pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        foreach ($tables as $table) {
            $query->execute([$table]);
            if (strcasecmp((string)$query->fetchColumn(), 'InnoDB') !== 0) throw new RuntimeException('Η αποθήκευση παραγγελίας δεν είναι έτοιμη.');
        }
        $query = $pdo->prepare('SELECT INDEX_NAME,SEQ_IN_INDEX,COLUMN_NAME,NON_UNIQUE,SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
        foreach (['payments' => ['gateway', 'gateway_reference'], 'wn_revolut_production_transactions' => ['provider', 'environment', 'provider_order_id'],
            'wn_guest_live_client_links' => ['order_id']] as $table => $columns) {
            $query->execute([$table]);
            if (!WnR22ProductionStorage::hasUniqueIndex($query->fetchAll(PDO::FETCH_ASSOC), $columns)) {
                throw new RuntimeException('Οι περιορισμοί μοναδικότητας παραγγελίας δεν είναι έτοιμοι.');
            }
        }
    }
    $query = $pdo->prepare('SELECT offer_id, status FROM wn_guest_live_orders WHERE id = ?');
    $query->execute([$orderId]);
    $initial = $query->fetch(PDO::FETCH_ASSOC);
    if (!is_array($initial)) throw new RuntimeException('Η παραγγελία δεν βρέθηκε.');
    $remote = null;
    if ($initial['status'] === 'card_confirmed') {
        if ($provider === null) throw new RuntimeException('Απαιτείται επανέλεγχος της πληρωμής κάρτας.');
        wn_guest_live_card_require_enabled($provider);
        $query = $pdo->prepare("SELECT provider_order_id FROM wn_guest_live_card_attempts WHERE order_id = ? AND state = 'verified'");
        $query->execute([$orderId]);
        $providerId = $query->fetchColumn();
        if (!is_string($providerId)) throw new RuntimeException('Η πληρωμή κάρτας χρειάζεται έλεγχο.');
        $remote = $provider->retrieve($providerId);
    }
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') $pdo->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
    $pdo->beginTransaction();
    try {
        wn_guest_live_lock_admin($pdo, $adminId);
        $query = $pdo->prepare("SELECT id, email FROM users WHERE id = ? AND role = 'client' AND status = 'active'" . wn_guest_live_lock_suffix($pdo));
        $query->execute([$clientId]);
        $client = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($client) || (wn_guest_live_test_mode() && !str_ends_with(strtolower($client['email']), '@example.invalid'))) {
            throw new RuntimeException('Απαιτείται ενεργός λογαριασμός πελάτη.');
        }
        [$offer, $order] = wn_guest_live_admin_locked_order($pdo, $orderId, (int)$initial['offer_id']);
        $customerSnapshot = wn_guest_customer_snapshot($offer);
        if ($customerSnapshot !== null && $customerSnapshot['client_id'] !== null && (int)$customerSnapshot['client_id'] !== $clientId) {
            throw new RuntimeException('Η προσφορά ανήκει σε διαφορετικό επιλεγμένο πελάτη.');
        }
        $query = $pdo->prepare('SELECT * FROM wn_guest_live_card_attempts WHERE order_id = ?' . wn_guest_live_lock_suffix($pdo));
        $query->execute([$orderId]);
        $card = $query->fetch(PDO::FETCH_ASSOC);
        $query = $pdo->prepare('SELECT * FROM wn_guest_live_bank_credits WHERE order_id = ?' . wn_guest_live_lock_suffix($pdo));
        $query->execute([$orderId]);
        $bank = $query->fetch(PDO::FETCH_ASSOC);
        $due = (int)$order['due_minor'];
        $zero = $due === 0 && $order['status'] === 'no_initial_payment_due' && $card === false && $bank === false;
        $bankPaid = $due > 0 && $order['status'] === 'bank_confirmed' && $card === false && is_array($bank)
            && wn_guest_offer_stored_amount($bank['amount_minor'], false) === $due;
        $cardPaid = $due > 0 && $order['status'] === 'card_confirmed' && $bank === false && is_array($card)
            && $card['state'] === 'verified' && is_array($remote);
        if ($cardPaid) wn_guest_live_card_evidence($card, $remote, $order, 'completed');
        if (!$zero && !$bankPaid && !$cardPaid) throw new RuntimeException('Δεν υπάρχει έγκυρη επιβεβαίωση αρχικής πληρωμής.');
        $mode = wn_guest_live_test_mode() ? 'test' : 'live';
        $gateway = $bankPaid ? 'bank_guest' : ($mode === 'test' ? 'revolut_sandbox_guest' : 'revolut');
        $reference = $bankPaid ? 'WN-GUEST-BANK-' . (int)$bank['id'] : ($cardPaid ? $card['provider_order_id'] : null);
        $query = $pdo->prepare('SELECT * FROM wn_guest_live_client_links WHERE order_id = ?' . wn_guest_live_lock_suffix($pdo));
        $query->execute([$orderId]);
        $link = $query->fetch(PDO::FETCH_ASSOC);
        if (is_array($link)) {
            if ((int)$link['client_id'] !== $clientId) throw new RuntimeException('Η παραγγελία έχει ήδη συνδεθεί με άλλον πελάτη.');
            $query = $pdo->prepare('SELECT user_id,total,currency,payment_status FROM orders WHERE id = ?' . wn_guest_live_lock_suffix($pdo));
            $query->execute([(int)$link['portal_order_id']]);
            $portal = $query->fetch(PDO::FETCH_ASSOC);
            if (!is_array($portal) || (int)$portal['user_id'] !== $clientId || $portal['currency'] !== 'EUR'
                || wn_guest_offer_amount_minor((string)$portal['total']) !== $due
                || $portal['payment_status'] !== ($zero ? 'not_required' : 'paid')
                || ($zero && $link['portal_payment_id'] !== null) || (!$zero && $link['portal_payment_id'] === null)) {
                throw new RuntimeException('Η συνδεδεμένη παραγγελία χρειάζεται έλεγχο.');
            }
            if (!$zero) {
                $query = $pdo->prepare('SELECT user_id,order_id,amount,currency,status,gateway,gateway_reference,mode FROM payments WHERE id = ?' . wn_guest_live_lock_suffix($pdo));
                $query->execute([(int)$link['portal_payment_id']]);
                $payment = $query->fetch(PDO::FETCH_ASSOC);
                if (!is_array($payment) || (int)$payment['user_id'] !== $clientId
                    || (int)$payment['order_id'] !== (int)$link['portal_order_id'] || $payment['currency'] !== 'EUR'
                    || $payment['status'] !== 'paid' || $payment['gateway'] !== $gateway
                    || $payment['gateway_reference'] !== $reference || $payment['mode'] !== $mode
                    || wn_guest_offer_amount_minor((string)$payment['amount']) !== $due) {
                    throw new RuntimeException('Η συνδεδεμένη πληρωμή χρειάζεται έλεγχο.');
                }
            }
            $pdo->commit();
            return $link;
        }
        $source = wn_guest_live_test_mode() ? 'guest_offer_test' : 'guest_offer';
        $amount = wn_guest_live_portal_money($due);
        $query = $pdo->prepare("INSERT INTO orders (user_id, created_by, status, payment_status, provisioning_status, order_source, total, currency) VALUES (?, ?, 'processing', ?, 'not_started', ?, ?, 'EUR')");
        $query->execute([$clientId, $adminId, $zero ? 'not_required' : 'paid', $source, $amount]);
        $portalOrderId = (int)$pdo->lastInsertId();
        $vat = (int)$offer['vat_rate'];
        $net = $vat === 24 ? intdiv($due * 100 + 62, 124) : $due;
        $description = $offer['construction_minor'] === null ? 'Πρώτος μήνας ιστοσελίδας - προσφορά #' . $offer['id']
            : 'Αρχική πληρωμή κατασκευής ιστοσελίδας - προσφορά #' . $offer['id'];
        $query = $pdo->prepare("INSERT INTO order_items (order_id, item_type, description, quantity, unit_gross, unit_net, vat_pct, vat_amount, provider_cost, billing_type, pricing_mode) VALUES (?, 'custom_service', ?, 1, ?, ?, ?, ?, 0, 'one_off', 'custom')");
        $query->execute([$portalOrderId, $description, $amount, wn_guest_live_portal_money($net), $vat, wn_guest_live_portal_money($due - $net)]);
        $paymentId = null;
        if (!$zero) {
            $query = $pdo->prepare("INSERT INTO payments (order_id, user_id, gateway, gateway_reference, amount, fee_amount, currency, status, mode, paid_at) VALUES (?, ?, ?, ?, ?, 0, 'EUR', 'paid', ?, CURRENT_TIMESTAMP)");
            $query->execute([$portalOrderId, $clientId, $gateway, $reference, $amount, $mode]);
            $paymentId = (int)$pdo->lastInsertId();
            if ($cardPaid && $mode === 'live') {
                $query = $pdo->prepare("INSERT INTO wn_revolut_production_transactions (provider, environment, provider_order_id, webnexus_order_id, amount_minor, currency, merchant_reference, state) VALUES ('revolut', 'live', ?, ?, ?, 'EUR', ?, 'settled')");
                $query->execute([$card['provider_order_id'], $portalOrderId, $due, $card['reference']]);
            }
        }
        $query = $pdo->prepare('INSERT INTO wn_guest_live_client_links (order_id, client_id, portal_order_id, portal_payment_id, linked_by) VALUES (?, ?, ?, ?, ?)');
        $query->execute([$orderId, $clientId, $portalOrderId, $paymentId, $adminId]);
        $query = $pdo->prepare("INSERT INTO wn_guest_live_audit (order_id, actor_id, event) VALUES (?, ?, 'client_linked')");
        $query->execute([$orderId, $adminId]);
        $pdo->commit();
        return ['order_id' => $orderId, 'client_id' => $clientId, 'portal_order_id' => $portalOrderId, 'portal_payment_id' => $paymentId];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}

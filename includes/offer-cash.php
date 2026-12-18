<?php
declare(strict_types=1);
require_once __DIR__ . '/website-guest-customer.php';

function wn_offer_cash_lock(PDO $pdo): string
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
}

function wn_offer_cash_ready(PDO $pdo): bool
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        return in_array('payment_method', $pdo->query('PRAGMA table_info(quotes)')->fetchAll(PDO::FETCH_COLUMN, 1), true)
            && (int)$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='wn_offer_cash_receipts'")->fetchColumn() === 1;
    }
    return (int)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='quotes' AND COLUMN_NAME='payment_method'")->fetchColumn() === 1
        && (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='wn_offer_cash_receipts' AND ENGINE='InnoDB'")->fetchColumn() === 1;
}

function wn_offer_cash_install(PDO $pdo): void
{
    if ($pdo->inTransaction()) throw new RuntimeException('Η εγκατάσταση απαιτεί χωριστή ενέργεια.');
    $sql = file_get_contents(__DIR__ . '/../migrations/20261110-offer-cash.sql');
    if (!is_string($sql) || !hash_equals('59958a8920ac2d5bd95f233a46d91e279cbb19eba2db41cd11affd641d159bdc',
        hash('sha256', trim(str_replace(["\r\n", "\r"], "\n", $sql))))) {
        throw new RuntimeException('Η σταθερή επέκταση μετρητών λείπει ή έχει αλλάξει.');
    }
    $query = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='quotes' AND COLUMN_NAME='payment_method'");
    $statements = explode(';', trim($sql));
    if ((int)$query->fetchColumn() === 0) $pdo->exec(trim($statements[0]));
    $pdo->exec(trim($statements[1]));
    if (!wn_offer_cash_ready($pdo)) throw new RuntimeException('Η εγκατάσταση μετρητών δεν ολοκληρώθηκε.');
}

function wn_offer_cash_audit(PDO $pdo, int $actor, string $event, array $meta): void
{
    $query = $pdo->prepare('INSERT INTO audit_log(user_id,event,ip,meta,created_at) VALUES(?,?,?,?,CURRENT_TIMESTAMP)');
    $query->execute([$actor, $event, client_ip(), json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
}

function wn_offer_cash_require_storage(PDO $pdo, bool $guest): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite' || !wn_guest_live_test_mode()) throw new RuntimeException('Μη υποστηριζόμενη αποθήκευση μετρητών.');
        return;
    }
    $tables = ['users', 'orders', 'order_items', 'payments', 'audit_log', 'quotes', 'wn_offer_cash_receipts'];
    if ($guest) $tables = array_merge($tables, ['wn_guest_live_offers', 'wn_guest_live_orders', 'wn_guest_live_client_links']);
    $query = $pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    foreach ($tables as $table) {
        $query->execute([$table]);
        if (strcasecmp((string)$query->fetchColumn(), 'InnoDB') !== 0) throw new RuntimeException('Η συναλλακτική αποθήκευση μετρητών δεν είναι έτοιμη.');
    }
    require_once __DIR__ . '/r22-production-storage.php';
    $indexes = $pdo->query("SELECT INDEX_NAME,SEQ_IN_INDEX,COLUMN_NAME,NON_UNIQUE,SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='wn_offer_cash_receipts' ORDER BY INDEX_NAME,SEQ_IN_INDEX")->fetchAll(PDO::FETCH_ASSOC);
    foreach ([['offer_type', 'source_id'], ['receipt_reference'], ['portal_order_id']] as $columns) {
        if (!WnR22ProductionStorage::hasUniqueIndex($indexes, $columns)) throw new RuntimeException('Οι περιορισμοί μοναδικής είσπραξης δεν είναι έτοιμοι.');
    }
}

function wn_offer_cash_guest_check(PDO $pdo, array $offer, array $order, bool $requireLink = true): bool
{
    if (!wn_guest_offer_is_cash($offer) || !in_array($order['status'], ['cash_pending', 'cash_confirmed'], true)) return false;
    $query = $pdo->prepare('SELECT * FROM wn_guest_live_client_links WHERE order_id=?');
    $query->execute([(int)$order['id']]);
    $link = $query->fetch(PDO::FETCH_ASSOC);
    if (!is_array($link)) {
        if ($order['status'] === 'cash_confirmed') throw new RuntimeException('Λείπει η σύνδεση είσπραξης μετρητών.');
        return !$requireLink;
    }
    $query = $pdo->prepare('SELECT * FROM orders WHERE id=?');
    $query->execute([(int)$link['portal_order_id']]);
    $portal = $query->fetch(PDO::FETCH_ASSOC);
    $snapshot = wn_guest_customer_snapshot($offer);
    if (!is_array($portal) || (int)$portal['user_id'] !== (int)$link['client_id'] || $portal['currency'] !== 'EUR'
        || wn_guest_offer_amount_minor((string)$portal['total']) !== (int)$order['due_minor']
        || ($snapshot['client_id'] !== null && (int)$snapshot['client_id'] !== (int)$link['client_id'])) {
        throw new RuntimeException('Η σύνδεση μετρητών δεν συμφωνεί με την προσφορά.');
    }
    $query = $pdo->prepare("SELECT * FROM wn_offer_cash_receipts WHERE offer_type='guest' AND source_id=?");
    $query->execute([(int)$order['id']]);
    $receipt = $query->fetch(PDO::FETCH_ASSOC);
    if ($order['status'] === 'cash_pending') {
        if ($receipt !== false || $link['portal_payment_id'] !== null
            || $portal['payment_status'] !== ((int)$order['due_minor'] === 0 ? 'not_required' : 'unpaid')) {
            throw new RuntimeException('Η ανεξόφλητη χρέωση μετρητών χρειάζεται συμφωνία.');
        }
    } else {
        if (!is_array($receipt) || (int)$receipt['portal_order_id'] !== (int)$portal['id']
            || (int)$receipt['amount_minor'] !== (int)$order['due_minor'] || $portal['payment_status'] !== 'paid') {
            throw new RuntimeException('Η είσπραξη μετρητών δεν επαληθεύτηκε.');
        }
        $query = $pdo->prepare("SELECT id FROM payments WHERE id=? AND order_id=? AND user_id=? AND gateway='cash' AND gateway_reference=? AND status='paid' AND currency='EUR' AND amount=?");
        $query->execute([$link['portal_payment_id'], $portal['id'], $link['client_id'], 'WN-CASH-guest-' . (int)$order['id'],
            intdiv((int)$order['due_minor'], 100) . '.' . str_pad((string)((int)$order['due_minor'] % 100), 2, '0', STR_PAD_LEFT)]);
        if (!$query->fetchColumn()) throw new RuntimeException('Λείπει η επαληθευμένη πληρωμή μετρητών.');
    }
    return true;
}

function wn_offer_cash_guest_link_locked(PDO $pdo, array $offer, array $order, int $clientId, int $actor): int
{
    if (!$pdo->inTransaction() || !wn_guest_offer_is_cash($offer) || $order['status'] !== 'cash_pending') {
        throw new RuntimeException('Η παραγγελία δεν δέχεται σύνδεση ανεξόφλητων μετρητών.');
    }
    wn_offer_cash_require_storage($pdo, true);
    $snapshot = wn_guest_customer_snapshot($offer);
    if ($snapshot['client_id'] !== null && (int)$snapshot['client_id'] !== $clientId) throw new RuntimeException('Η προσφορά ανήκει σε άλλον πελάτη.');
    $lock = wn_offer_cash_lock($pdo);
    $query = $pdo->prepare("SELECT id,email FROM users WHERE id=? AND role='client' AND status='active'" . $lock);
    $query->execute([$clientId]);
    $client = $query->fetch(PDO::FETCH_ASSOC);
    if (!is_array($client) || (wn_guest_live_test_mode() && !str_ends_with(strtolower($client['email']), '@example.invalid'))) {
        throw new RuntimeException('Απαιτείται ενεργός πελάτης για την παραγγελία.');
    }
    $query = $pdo->prepare('SELECT * FROM wn_guest_live_client_links WHERE order_id=?' . $lock);
    $query->execute([(int)$order['id']]);
    $link = $query->fetch(PDO::FETCH_ASSOC);
    if (is_array($link)) {
        if ((int)$link['client_id'] !== $clientId) throw new RuntimeException('Η παραγγελία έχει συνδεθεί με άλλον πελάτη.');
        wn_offer_cash_guest_check($pdo, $offer, $order);
        return (int)$link['portal_order_id'];
    }
    $money = static fn(int $minor): string => intdiv($minor, 100) . '.' . str_pad((string)($minor % 100), 2, '0', STR_PAD_LEFT);
    $due = (int)$order['due_minor'];
    $query = $pdo->prepare("INSERT INTO orders(user_id,created_by,status,payment_status,provisioning_status,order_source,total,currency) VALUES(?,?,'processing',?,'not_started',?,?,'EUR')");
    $query->execute([$clientId, $actor, $due === 0 ? 'not_required' : 'unpaid', wn_guest_live_test_mode() ? 'guest_offer_test' : 'guest_offer', $money($due)]);
    $portalId = (int)$pdo->lastInsertId();
    $vat = (int)$offer['vat_rate'];
    $net = $vat === 24 ? intdiv($due * 100 + 62, 124) : $due;
    $query = $pdo->prepare("INSERT INTO order_items(order_id,item_type,description,quantity,unit_gross,unit_net,vat_pct,vat_amount,provider_cost,billing_type,pricing_mode) VALUES(?,'custom_service',?,1,?,?,?,?,0,'one_off','custom')");
    $query->execute([$portalId, 'Αρχική χρέωση ιστοσελίδας με μετρητά - προσφορά #' . $offer['id'], $money($due), $money($net), $vat, $money($due - $net)]);
    $query = $pdo->prepare('INSERT INTO wn_guest_live_client_links(order_id,client_id,portal_order_id,portal_payment_id,linked_by) VALUES(?,?,?,NULL,?)');
    $query->execute([(int)$order['id'], $clientId, $portalId, $actor]);
    wn_offer_cash_audit($pdo, $actor, 'guest.cash.accepted_unpaid', ['guest_order_id' => (int)$order['id'], 'portal_order_id' => $portalId, 'payment_recorded' => false]);
    return $portalId;
}

function wn_offer_cash_guest_link(PDO $pdo, int $actor, int $orderId, int $clientId): void
{
    wn_guest_live_require_enabled();
    if ($pdo->inTransaction()) throw new RuntimeException('Απαιτείται χωριστή συναλλαγή.');
    $pdo->beginTransaction();
    try {
        wn_guest_live_lock_admin($pdo, $actor);
        $query = $pdo->prepare('SELECT offer_id FROM wn_guest_live_orders WHERE id=?');
        $query->execute([$orderId]);
        $offerId = (int)$query->fetchColumn();
        [$offer, $order] = wn_guest_live_admin_locked_order($pdo, $orderId, $offerId);
        wn_offer_cash_guest_link_locked($pdo, $offer, $order, $clientId, $actor);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}

function wn_offer_cash_receipt(PDO $pdo, int $actor, string $type, int $id, array $input): void
{
    if (!in_array($type, ['guest', 'quote'], true) || $id < 1 || $pdo->inTransaction() || !wn_offer_cash_ready($pdo)) {
        throw new RuntimeException('Η καταγραφή μετρητών δεν είναι διαθέσιμη.');
    }
    require_once __DIR__ . '/website-guest-offer-validation.php';
    wn_offer_cash_require_storage($pdo, $type === 'guest');
    $amount = wn_guest_offer_amount_minor($input['amount'] ?? null);
    $reference = is_string($input['receipt_reference'] ?? null) ? trim($input['receipt_reference']) : '';
    $evidence = is_string($input['evidence'] ?? null) ? trim($input['evidence']) : '';
    $date = is_string($input['received_on'] ?? null) ? $input['received_on'] : '';
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if ($amount === null || $amount < 1 || strlen($reference) < 3 || strlen($reference) > 100
        || preg_match('/[\x00-\x1f\x7f]/', $reference . $evidence) || !mb_check_encoding($reference . $evidence, 'UTF-8')
        || mb_strlen($evidence) < 20 || mb_strlen($evidence) > 1000 || !$parsed || $parsed->format('Y-m-d') !== $date
        || $date > wn_guest_offer_today() || ($input['received_checked'] ?? '') !== '1') {
        throw new InvalidArgumentException('Συμπλήρωσε πραγματικό ποσό, ημερομηνία, μοναδικό αριθμό απόδειξης είσπραξης και τεκμηρίωση 20–1000 χαρακτήρων.');
    }
    $lock = wn_offer_cash_lock($pdo);
    if ($lock !== '') $pdo->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
    $pdo->beginTransaction();
    try {
        $query = $pdo->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND status='active'" . $lock);
        $query->execute([$actor]);
        if (!$query->fetchColumn()) throw new RuntimeException('Απαιτείται ενεργός διαχειριστής.');
        $guestOrder = null;
        if ($type === 'guest') {
            require_once __DIR__ . '/website-guest-live-order.php';
            wn_guest_live_require_enabled();
            $query = $pdo->prepare('SELECT offer_id FROM wn_guest_live_orders WHERE id=?');
            $query->execute([$id]);
            [$offer, $guestOrder] = wn_guest_live_admin_locked_order($pdo, $id, (int)$query->fetchColumn());
            if (!wn_guest_offer_is_cash($offer) || !in_array($guestOrder['status'], ['cash_pending', 'cash_confirmed'], true)) throw new RuntimeException('Η προσφορά δεν αφορά μετρητά.');
            $query = $pdo->prepare('SELECT portal_order_id FROM wn_guest_live_client_links WHERE order_id=?' . $lock);
            $query->execute([$id]);
            $portalId = (int)$query->fetchColumn();
        } else {
            $query = $pdo->prepare('SELECT * FROM quotes WHERE id=?' . $lock);
            $query->execute([$id]);
            $quote = $query->fetch(PDO::FETCH_ASSOC);
            if (!is_array($quote) || ($quote['payment_method'] ?? '') !== 'cash' || !in_array($quote['status'], ['accepted', 'deposit_confirmed'], true)) {
                throw new RuntimeException('Απαιτείται αποδεκτή προσφορά μετρητών.');
            }
            $portalId = (int)$quote['payment_order_id'];
        }
        $query = $pdo->prepare('SELECT * FROM orders WHERE id=?' . $lock);
        $query->execute([$portalId]);
        $portal = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($portal)) throw new RuntimeException('Σύνδεσε πρώτα την παραγγελία με πελάτη.');
        if ($type === 'quote' && ((int)$portal['user_id'] !== (int)$quote['user_id']
            || wn_guest_offer_amount_minor((string)$quote['total_gross']) !== $amount || $portal['currency'] !== 'EUR')) {
            throw new RuntimeException('Η παραγγελία δεν συμφωνεί με την προσφορά.');
        }
        $query = $pdo->prepare('SELECT * FROM wn_offer_cash_receipts WHERE offer_type=? AND source_id=?' . $lock);
        $query->execute([$type, $id]);
        $existing = $query->fetch(PDO::FETCH_ASSOC);
        if (is_array($existing)) {
            if ((int)$existing['amount_minor'] !== $amount || $existing['receipt_reference'] !== $reference || $existing['received_on'] !== $date || $existing['evidence'] !== $evidence
                || (int)$existing['portal_order_id'] !== $portalId || $portal['payment_status'] !== 'paid'
                || wn_guest_offer_amount_minor((string)$portal['total']) !== $amount) {
                throw new RuntimeException('Υπάρχει είσπραξη με διαφορετικά στοιχεία. Απαιτείται έλεγχος.');
            }
            if ($guestOrder !== null) wn_offer_cash_guest_check($pdo, $offer, $guestOrder);
            $query = $pdo->prepare("SELECT id FROM payments WHERE order_id=? AND user_id=? AND gateway='cash' AND gateway_reference=? AND status='paid' AND amount=? AND currency='EUR'");
            $query->execute([$portalId, $portal['user_id'], 'WN-CASH-' . $type . '-' . $id,
                intdiv($amount, 100) . '.' . str_pad((string)($amount % 100), 2, '0', STR_PAD_LEFT)]);
            if (!$query->fetchColumn()) throw new RuntimeException('Η καταγεγραμμένη είσπραξη δεν συμφωνεί με πληρωμή.');
            $pdo->commit();
            return;
        }
        if ($portal['payment_status'] !== 'unpaid' || wn_guest_offer_amount_minor((string)$portal['total']) !== $amount
            || ($guestOrder !== null && (int)$guestOrder['due_minor'] !== $amount)) {
            throw new RuntimeException('Η είσπραξη πρέπει να ισούται με ολόκληρη την αρχική ανεξόφλητη χρέωση.');
        }
        $query = $pdo->prepare('SELECT id FROM payments WHERE order_id=?' . $lock);
        $query->execute([$portalId]);
        if ($query->fetchColumn() !== false) throw new RuntimeException('Υπάρχει ήδη προσπάθεια πληρωμής. Απαιτείται συμφωνία.');
        $query = $pdo->prepare('INSERT INTO wn_offer_cash_receipts(offer_type,source_id,portal_order_id,amount_minor,receipt_reference,received_on,evidence,confirmed_by) VALUES(?,?,?,?,?,?,?,?)');
        $query->execute([$type, $id, $portalId, $amount, $reference, $date, $evidence, $actor]);
        $money = intdiv($amount, 100) . '.' . str_pad((string)($amount % 100), 2, '0', STR_PAD_LEFT);
        $gatewayRef = 'WN-CASH-' . $type . '-' . $id;
        $query = $pdo->prepare("INSERT INTO payments(order_id,user_id,gateway,gateway_reference,amount,fee_amount,currency,status,mode,paid_at) VALUES(?,?,'cash',?,?,0,'EUR','paid','manual',CURRENT_TIMESTAMP)");
        $query->execute([$portalId, (int)$portal['user_id'], $gatewayRef, $money]);
        $paymentId = (int)$pdo->lastInsertId();
        $query = $pdo->prepare("UPDATE orders SET payment_status='paid' WHERE id=? AND payment_status='unpaid'");
        $query->execute([$portalId]);
        if ($query->rowCount() !== 1) throw new RuntimeException('Η πληρωμή της παραγγελίας άλλαξε.');
        if ($type === 'guest') {
            $query = $pdo->prepare("UPDATE wn_guest_live_orders SET status='cash_confirmed' WHERE id=? AND status='cash_pending'");
            $query->execute([$id]);
            if ($query->rowCount() !== 1) throw new RuntimeException('Η αρχική χρέωση άλλαξε.');
            $query = $pdo->prepare('UPDATE wn_guest_live_client_links SET portal_payment_id=? WHERE order_id=? AND portal_payment_id IS NULL');
            $query->execute([$paymentId, $id]);
            if ($query->rowCount() !== 1) throw new RuntimeException('Η σύνδεση πληρωμής άλλαξε.');
        }
        wn_offer_cash_audit($pdo, $actor, 'offer.cash.received', ['offer_type' => $type, 'source_id' => $id,
            'portal_order_id' => $portalId, 'amount_minor' => $amount, 'receipt_reference' => $reference]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}

function wn_offer_cash_balance_storage_ready(PDO $pdo): bool
{
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'sqlite') {
        return (int)$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='wn_guest_live_balance_cash_receipts'")->fetchColumn() === 1;
    }
    if ($driver !== 'mysql') return false;

    $query = $pdo->prepare("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='wn_guest_live_balance_cash_receipts'");
    $query->execute();
    if (strcasecmp((string)$query->fetchColumn(), 'InnoDB') !== 0) return false;

    require_once __DIR__ . '/r22-production-storage.php';
    $indexes = $pdo->query("SELECT INDEX_NAME,SEQ_IN_INDEX,COLUMN_NAME,NON_UNIQUE,SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='wn_guest_live_balance_cash_receipts' ORDER BY INDEX_NAME,SEQ_IN_INDEX")->fetchAll(PDO::FETCH_ASSOC);
    foreach ([['guest_order_id'], ['balance_portal_order_id'], ['receipt_reference']] as $columns) {
        if (!WnR22ProductionStorage::hasUniqueIndex($indexes, $columns)) return false;
    }
    return true;
}

function wn_offer_cash_guest_balance_receipt(PDO $pdo, int $actor, int $guestOrderId, array $input): void
{
    if ($guestOrderId < 1 || $pdo->inTransaction() || !wn_offer_cash_ready($pdo)
        || !wn_offer_cash_balance_storage_ready($pdo)) {
        throw new RuntimeException('Η καταγραφή εξόφλησης υπολοίπου δεν είναι διαθέσιμη.');
    }
    require_once __DIR__ . '/website-guest-offer-validation.php';
    require_once __DIR__ . '/website-guest-live-order.php';
    wn_guest_live_require_enabled();
    wn_offer_cash_require_storage($pdo, true);
    $money = static fn(int $minor): string => intdiv($minor, 100) . '.' . str_pad((string)($minor % 100), 2, '0', STR_PAD_LEFT);

    $reference = is_string($input['receipt_reference'] ?? null) ? trim($input['receipt_reference']) : '';
    $evidence = is_string($input['evidence'] ?? null) ? trim($input['evidence']) : '';
    $date = is_string($input['received_on'] ?? null) ? $input['received_on'] : '';
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (strlen($reference) < 3 || strlen($reference) > 100
        || preg_match('/[\x00-\x1f\x7f]/', $reference . $evidence) || !mb_check_encoding($reference . $evidence, 'UTF-8')
        || mb_strlen($evidence, 'UTF-8') < 20 || mb_strlen($evidence, 'UTF-8') > 1000
        || !$parsed || $parsed->format('Y-m-d') !== $date || $date > wn_guest_offer_today()
        || ($input['received_checked'] ?? '') !== '1') {
        throw new InvalidArgumentException('Συμπλήρωσε μοναδικό αριθμό απόδειξης, ημερομηνία και τεκμηρίωση 20–1000 χαρακτήρων και επιβεβαίωσε την πραγματική είσπραξη.');
    }

    $lock = wn_offer_cash_lock($pdo);
    if ($lock !== '') $pdo->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
    $pdo->beginTransaction();
    try {
        wn_guest_live_lock_admin($pdo, $actor);
        $query = $pdo->prepare('SELECT offer_id FROM wn_guest_live_orders WHERE id=?' . $lock);
        $query->execute([$guestOrderId]);
        $offerId = (int)$query->fetchColumn();
        if ($offerId < 1) throw new RuntimeException('Η προσφορά δεν βρέθηκε.');
        [$offer, $guestOrder] = wn_guest_live_admin_locked_order($pdo, $guestOrderId, $offerId);
        if (!wn_guest_offer_is_cash($offer) || $guestOrder['status'] !== 'cash_confirmed') {
            throw new RuntimeException('Απαιτείται επιβεβαιωμένη αρχική είσπραξη μετρητών.');
        }
        $balanceMinor = (int)$guestOrder['total_minor'] - (int)$guestOrder['deposit_minor'];
        if ($balanceMinor < 1) throw new RuntimeException('Η προσφορά δεν έχει ανεξόφλητο υπόλοιπο κατασκευής.');
        if (!wn_offer_cash_guest_check($pdo, $offer, $guestOrder)) {
            throw new RuntimeException('Η αρχική είσπραξη χρειάζεται έλεγχο.');
        }

        $query = $pdo->prepare('SELECT * FROM wn_guest_live_client_links WHERE order_id=?' . $lock);
        $query->execute([$guestOrderId]);
        $link = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($link) || (int)$link['portal_order_id'] < 1 || (int)$link['client_id'] < 1) {
            throw new RuntimeException('Η προσφορά δεν είναι συνδεδεμένη με ενεργό πελάτη.');
        }
        $query = $pdo->prepare('SELECT * FROM orders WHERE id=?' . $lock);
        $query->execute([(int)$link['portal_order_id']]);
        $initialPortalOrder = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($initialPortalOrder) || (int)$initialPortalOrder['user_id'] !== (int)$link['client_id']
            || $initialPortalOrder['currency'] !== 'EUR' || $initialPortalOrder['payment_status'] !== 'paid'
            || wn_guest_offer_amount_minor((string)$initialPortalOrder['total']) !== (int)$guestOrder['due_minor']) {
            throw new RuntimeException('Η αρχική παραγγελία δεν συμφωνεί με την προσφορά.');
        }

        $query = $pdo->prepare("SELECT * FROM wn_guest_live_balance_cash_receipts WHERE guest_order_id=?" . $lock);
        $query->execute([$guestOrderId]);
        $existing = $query->fetch(PDO::FETCH_ASSOC);
        if (is_array($existing)) {
            if ((int)$existing['offer_id'] !== $offerId
                || (int)$existing['initial_portal_order_id'] !== (int)$initialPortalOrder['id']
                || (int)$existing['amount_minor'] !== $balanceMinor
                || $existing['receipt_reference'] !== $reference
                || $existing['received_on'] !== $date
                || $existing['evidence'] !== $evidence) {
                throw new RuntimeException('Υπάρχει ήδη καταχώριση υπολοίπου με διαφορετικά στοιχεία. Απαιτείται έλεγχος.');
            }
            $balancePortalOrderId = (int)$existing['balance_portal_order_id'];
            $query = $pdo->prepare('SELECT * FROM orders WHERE id=?' . $lock);
            $query->execute([$balancePortalOrderId]);
            $balancePortalOrder = $query->fetch(PDO::FETCH_ASSOC);
            $gatewayReference = 'WN-CASH-guest-balance-' . $guestOrderId;
            $query = $pdo->prepare("SELECT id FROM payments WHERE order_id=? AND user_id=? AND gateway='cash' AND gateway_reference=? AND status='paid' AND amount=? AND currency='EUR' AND mode='manual'");
            $query->execute([$balancePortalOrderId, (int)$link['client_id'], $gatewayReference, $money($balanceMinor)]);
            if (!is_array($balancePortalOrder) || (int)$balancePortalOrder['user_id'] !== (int)$link['client_id']
                || $balancePortalOrder['currency'] !== 'EUR' || $balancePortalOrder['payment_status'] !== 'paid'
                || $balancePortalOrder['status'] !== 'completed' || $balancePortalOrder['order_source'] !== (wn_guest_live_test_mode() ? 'guest_offer_test' : 'guest_offer_balance')
                || wn_guest_offer_amount_minor((string)$balancePortalOrder['total']) !== $balanceMinor
                || !$query->fetchColumn()) {
                throw new RuntimeException('Η καταχώριση υπολοίπου δεν συμφωνεί με την πληρωμή. Απαιτείται έλεγχος.');
            }
            $pdo->commit();
            return;
        }

        $query = $pdo->prepare('SELECT id FROM orders WHERE order_source=? AND id IN (SELECT order_id FROM order_items WHERE reference=?)' . $lock);
        $query->execute([wn_guest_live_test_mode() ? 'guest_offer_test' : 'guest_offer_balance', 'guest-balance-' . $guestOrderId]);
        if ($query->fetchColumn() !== false) throw new RuntimeException('Υπάρχει ασύνδετη παραγγελία υπολοίπου. Απαιτείται έλεγχος.');

        $query = $pdo->prepare('SELECT id FROM wn_offer_cash_receipts WHERE receipt_reference=?');
        $query->execute([$reference]);
        if ($query->fetchColumn() !== false) throw new InvalidArgumentException('Ο αριθμός απόδειξης έχει ήδη καταχωριστεί.');
        $query = $pdo->prepare('SELECT guest_order_id FROM wn_guest_live_balance_cash_receipts WHERE receipt_reference=?');
        $query->execute([$reference]);
        if ($query->fetchColumn() !== false) throw new InvalidArgumentException('Ο αριθμός απόδειξης έχει ήδη καταχωριστεί.');

        $vatRate = (int)$offer['vat_rate'];
        if (!in_array($vatRate, [0, 24], true)) throw new RuntimeException('Ο συντελεστής ΦΠΑ της προσφοράς χρειάζεται έλεγχο.');
        $netMinor = intdiv($balanceMinor * 100 + intdiv(100 + $vatRate, 2), 100 + $vatRate);
        $orderSource = wn_guest_live_test_mode() ? 'guest_offer_test' : 'guest_offer_balance';
        $query = $pdo->prepare("INSERT INTO orders(user_id,created_by,status,payment_status,provisioning_status,order_source,total,currency) VALUES(?,?,'completed','paid','not_started',?,?,'EUR')");
        $query->execute([(int)$link['client_id'], $actor, $orderSource, $money($balanceMinor)]);
        $balancePortalOrderId = (int)$pdo->lastInsertId();
        $query = $pdo->prepare("INSERT INTO order_items(order_id,item_type,description,reference,quantity,unit_gross,unit_net,vat_pct,vat_amount,provider_cost,billing_type,pricing_mode) VALUES(?,'custom_service',?,?,1,?,?,?,?,0,'one_off','custom')");
        $query->execute([$balancePortalOrderId, 'Υπόλοιπο κατασκευής ιστοσελίδας - προσφορά #' . $offerId,
            'guest-balance-' . $guestOrderId, $money($balanceMinor), $money($netMinor), $vatRate, $money($balanceMinor - $netMinor)]);
        $gatewayReference = 'WN-CASH-guest-balance-' . $guestOrderId;
        $query = $pdo->prepare("INSERT INTO payments(order_id,user_id,gateway,gateway_reference,amount,fee_amount,currency,status,mode,paid_at) VALUES(?,?,'cash',?,?,0,'EUR','paid','manual',CURRENT_TIMESTAMP)");
        $query->execute([$balancePortalOrderId, (int)$link['client_id'], $gatewayReference, $money($balanceMinor)]);
        $query = $pdo->prepare('INSERT INTO wn_guest_live_balance_cash_receipts(guest_order_id,offer_id,initial_portal_order_id,balance_portal_order_id,amount_minor,receipt_reference,received_on,evidence,confirmed_by) VALUES(?,?,?,?,?,?,?,?,?)');
        $query->execute([$guestOrderId, $offerId, (int)$initialPortalOrder['id'], $balancePortalOrderId,
            $balanceMinor, $reference, $date, $evidence, $actor]);
        wn_offer_cash_audit($pdo, $actor, 'guest.cash.balance_received', [
            'guest_order_id' => $guestOrderId,
            'offer_id' => $offerId,
            'initial_portal_order_id' => (int)$initialPortalOrder['id'],
            'balance_portal_order_id' => $balancePortalOrderId,
            'amount_minor' => $balanceMinor,
            'receipt_reference' => $reference,
            'received_on' => $date,
        ]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}

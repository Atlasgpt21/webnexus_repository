<?php
declare(strict_types=1);
require_once __DIR__ . '/website-guest-live-link.php';
require_once __DIR__ . '/website-monthly-schedule.php';
require_once __DIR__ . '/offer-cash.php';

function wn_website_monthly_require_enabled(PDO $pdo): void
{
    wn_guest_live_require_enabled();
    if (getenv('WN_WEBSITE_MONTHLY_ENABLED') !== 'yes' || $pdo->inTransaction()) {
        throw new RuntimeException('Η μηνιαία χρέωση δεν είναι διαθέσιμη.');
    }
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver !== 'mysql' && !($driver === 'sqlite' && wn_guest_live_test_mode())) {
        throw new RuntimeException('Η αποθήκευση συνδρομής δεν υποστηρίζεται.');
    }
    if ($driver === 'mysql') {
        $query = $pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        foreach (['users', 'orders', 'order_items', 'wn_guest_live_offers', 'wn_guest_live_orders', 'wn_guest_live_mail_outbox', 'wn_guest_live_client_links',
            'wn_website_monthly_subscriptions', 'wn_website_monthly_periods'] as $table) {
            $query->execute([$table]);
            if (strcasecmp((string)$query->fetchColumn(), 'InnoDB') !== 0) {
                throw new RuntimeException('Η αποθήκευση συνδρομής δεν είναι έτοιμη.');
            }
        }
        $query = $pdo->prepare('SELECT INDEX_NAME,SEQ_IN_INDEX,COLUMN_NAME,NON_UNIQUE,SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
        foreach (['wn_website_monthly_subscriptions' => ['guest_order_id'],
            'wn_website_monthly_periods' => ['subscription_id', 'cycle_no']] as $table => $columns) {
            $query->execute([$table]);
            if (!WnR22ProductionStorage::hasUniqueIndex($query->fetchAll(PDO::FETCH_ASSOC), $columns)) {
                throw new RuntimeException('Οι περιορισμοί συνδρομής δεν είναι έτοιμοι.');
            }
            $query->execute(['wn_website_monthly_periods']);
            if (!WnR22ProductionStorage::hasUniqueIndex($query->fetchAll(PDO::FETCH_ASSOC), ['portal_order_id'])) {
                throw new RuntimeException('Οι περιορισμοί παραγγελίας συνδρομής δεν είναι έτοιμοι.');
            }
        }
    }
}

function wn_website_monthly_activate(PDO $pdo, int $adminId, int $orderId, string $serviceStart, DateTimeImmutable $now): array
{
    wn_website_monthly_require_enabled($pdo);
    wn_website_monthly_due_date($serviceStart, 1);
    $today = $now->setTimezone(new DateTimeZone('Europe/Athens'))->format('Y-m-d');
    if ($orderId < 1 || $serviceStart > $today) {
        throw new InvalidArgumentException('Μη έγκυρη ημερομηνία έναρξης υπηρεσίας.');
    }
    $query = $pdo->prepare('SELECT offer_id FROM wn_guest_live_orders WHERE id = ?');
    $query->execute([$orderId]);
    $offerId = $query->fetchColumn();
    if ($offerId === false) throw new RuntimeException('Η αρχική παραγγελία δεν βρέθηκε.');

    $pdo->beginTransaction();
    try {
        wn_guest_live_lock_admin($pdo, $adminId);
        [$offer, $order] = wn_guest_live_admin_locked_order($pdo, $orderId, (int)$offerId);
        $query = $pdo->prepare('SELECT * FROM wn_guest_live_client_links WHERE order_id = ?' . wn_guest_live_lock_suffix($pdo));
        $query->execute([$orderId]);
        $link = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($link) || (!in_array($order['status'], ['card_confirmed', 'bank_confirmed', 'no_initial_payment_due'], true)
                && !wn_offer_cash_guest_check($pdo, $offer, $order))
            || $offer['monthly_minor'] === null) {
            throw new RuntimeException('Απαιτείται συνδεδεμένη παραγγελία με μηνιαία συνδρομή.');
        }
        $amount = wn_guest_offer_stored_amount($offer['monthly_minor'], false);
        $vat = wn_guest_offer_stored_amount($offer['vat_rate'], false);
        if ($amount < 1 || $amount > 100000000 || !in_array($vat, [0, 24], true)) {
            throw new RuntimeException('Το μηνιαίο ποσό ή ο ΦΠΑ δεν είναι έγκυρα.');
        }
        $query = $pdo->prepare('SELECT * FROM wn_website_monthly_subscriptions WHERE guest_order_id = ?' . wn_guest_live_lock_suffix($pdo));
        $query->execute([$orderId]);
        $saved = $query->fetch(PDO::FETCH_ASSOC);
        if (is_array($saved)) {
            if ($saved['service_start'] !== $serviceStart || (int)$saved['monthly_minor'] !== $amount || (int)$saved['vat_rate'] !== $vat
                || (int)$saved['client_id'] !== (int)$link['client_id']
                || (int)$saved['portal_order_id'] !== (int)$link['portal_order_id']
                || $saved['currency'] !== 'EUR' || $saved['status'] !== 'active') {
                throw new RuntimeException('Η συνδρομή υπάρχει με διαφορετικά στοιχεία και χρειάζεται έλεγχο.');
            }
            $pdo->commit();
            return $saved;
        }
        $query = $pdo->prepare("INSERT INTO wn_website_monthly_subscriptions (guest_order_id, client_id, portal_order_id, service_start, monthly_minor, vat_rate, currency, status, activated_by) VALUES (?, ?, ?, ?, ?, ?, 'EUR', 'active', ?)");
        $query->execute([$orderId, (int)$link['client_id'], (int)$link['portal_order_id'], $serviceStart, $amount, $vat, $adminId]);
        $query = $pdo->prepare('SELECT * FROM wn_website_monthly_subscriptions WHERE guest_order_id = ?' . wn_guest_live_lock_suffix($pdo));
        $query->execute([$orderId]);
        $saved = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($saved)) throw new RuntimeException('Η συνδρομή δεν αποθηκεύτηκε.');
        $pdo->commit();
        return $saved;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}

function wn_website_monthly_open_period(PDO $pdo, int $subscriptionId, int $cycle, DateTimeImmutable $now): array
{
    wn_website_monthly_require_enabled($pdo);
    if ($subscriptionId < 1 || $cycle < 1 || $cycle > 1200) throw new InvalidArgumentException('Μη έγκυρη περίοδος.');
    $pdo->beginTransaction();
    try {
        $query = $pdo->prepare('SELECT * FROM wn_website_monthly_subscriptions WHERE id = ?' . wn_guest_live_lock_suffix($pdo));
        $query->execute([$subscriptionId]);
        $subscription = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($subscription) || $subscription['status'] !== 'active' || $subscription['currency'] !== 'EUR') {
            throw new RuntimeException('Η συνδρομή δεν είναι ενεργή.');
        }
        $amount = wn_guest_offer_stored_amount($subscription['monthly_minor'], false);
        $vat = wn_guest_offer_stored_amount($subscription['vat_rate'], false);
        if ($amount < 1 || $amount > 100000000 || !in_array($vat, [0, 24], true)) {
            throw new RuntimeException('Το μηνιαίο ποσό ή ο ΦΠΑ δεν είναι έγκυρα.');
        }
        $due = wn_website_monthly_due_date($subscription['service_start'], $cycle);
        $today = $now->setTimezone(new DateTimeZone('Europe/Athens'))->setTime(0, 0);
        if ($today < $due->modify('-5 days')) throw new RuntimeException('Η περίοδος δεν είναι ακόμη διαθέσιμη.');
        $query = $pdo->prepare('SELECT * FROM wn_website_monthly_periods WHERE subscription_id = ? AND cycle_no = ?' . wn_guest_live_lock_suffix($pdo));
        $query->execute([$subscriptionId, $cycle]);
        $period = $query->fetch(PDO::FETCH_ASSOC);
        if (is_array($period)) {
            if ($period['due_date'] !== $due->format('Y-m-d') || (int)$period['amount_minor'] !== $amount
                || $period['currency'] !== 'EUR'
                || !in_array($period['payment_state'], ['unpaid', 'confirmed', 'review'], true)
                || !in_array($period['notice_state'], ['unsent', 'smtp_accepted', 'uncertain'], true)) {
                throw new RuntimeException('Η περίοδος χρειάζεται έλεγχο.');
            }
            $query = $pdo->prepare('SELECT user_id,total,currency,order_source FROM orders WHERE id = ?' . wn_guest_live_lock_suffix($pdo));
            $query->execute([(int)$period['portal_order_id']]);
            $portal = $query->fetch(PDO::FETCH_ASSOC);
            $source = wn_guest_live_test_mode() ? 'website_monthly_test' : 'website_monthly';
            if (!is_array($portal) || (int)$portal['user_id'] !== (int)$subscription['client_id']
                || $portal['currency'] !== 'EUR' || $portal['order_source'] !== $source
                || wn_guest_offer_amount_minor((string)$portal['total']) !== $amount) {
                throw new RuntimeException('Η μηνιαία παραγγελία χρειάζεται έλεγχο.');
            }
            $pdo->commit();
            return $period;
        }
        $query = $pdo->prepare("SELECT email FROM users WHERE id = ? AND role = 'client' AND status = 'active'" . wn_guest_live_lock_suffix($pdo));
        $query->execute([(int)$subscription['client_id']]);
        $email = $query->fetchColumn();
        if (!is_string($email) || (wn_guest_live_test_mode() && !str_ends_with(strtolower($email), '@example.invalid'))) {
            throw new RuntimeException('Ο λογαριασμός πελάτη δεν είναι ενεργός.');
        }
        $source = wn_guest_live_test_mode() ? 'website_monthly_test' : 'website_monthly';
        $money = wn_guest_live_portal_money($amount);
        $query = $pdo->prepare("INSERT INTO orders (user_id, created_by, status, payment_status, provisioning_status, order_source, total, currency) VALUES (?, ?, 'pending_payment', 'unpaid', 'not_started', ?, ?, 'EUR')");
        $query->execute([(int)$subscription['client_id'], (int)$subscription['activated_by'], $source, $money]);
        $portalOrderId = (int)$pdo->lastInsertId();
        $net = $vat === 24 ? intdiv($amount * 100 + 62, 124) : $amount;
        $description = 'Μηνιαία συνδρομή ιστοσελίδας - περίοδος ' . $cycle . ' - λήξη ' . $due->format('Y-m-d');
        $query = $pdo->prepare("INSERT INTO order_items (order_id, item_type, description, quantity, unit_gross, unit_net, vat_pct, vat_amount, provider_cost, billing_type, pricing_mode) VALUES (?, 'custom_service', ?, 1, ?, ?, ?, ?, 0, 'one_off', 'custom')");
        $query->execute([$portalOrderId, $description, $money, wn_guest_live_portal_money($net), $vat, wn_guest_live_portal_money($amount - $net)]);
        $query = $pdo->prepare("INSERT INTO wn_website_monthly_periods (subscription_id, cycle_no, due_date, amount_minor, portal_order_id, currency, payment_state, notice_state) VALUES (?, ?, ?, ?, ?, 'EUR', 'unpaid', 'unsent')");
        $query->execute([$subscriptionId, $cycle, $due->format('Y-m-d'), $amount, $portalOrderId]);
        $query = $pdo->prepare('SELECT * FROM wn_website_monthly_periods WHERE subscription_id = ? AND cycle_no = ?' . wn_guest_live_lock_suffix($pdo));
        $query->execute([$subscriptionId, $cycle]);
        $period = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($period)) throw new RuntimeException('Η περίοδος δεν αποθηκεύτηκε.');
        $pdo->commit();
        return $period;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}

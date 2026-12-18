<?php
declare(strict_types=1);
require_once __DIR__ . '/website-guest-live-order.php';
require_once __DIR__ . '/offer-cash.php';

function wn_website_delivery_ready(PDO $pdo): bool
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        return (int)$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='wn_website_deliveries'")->fetchColumn() === 1;
    }
    return (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='wn_website_deliveries' AND ENGINE='InnoDB'")->fetchColumn() === 1;
}

function wn_website_delivery_install(PDO $pdo, int $actor): void
{
    if ($pdo->inTransaction()) throw new RuntimeException('Η εγκατάσταση απαιτεί χωριστή ενέργεια.');
    wn_guest_live_lock_admin($pdo, $actor);
    $pdo->exec("CREATE TABLE IF NOT EXISTS wn_website_deliveries (
        guest_order_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
        portal_order_id BIGINT UNSIGNED NOT NULL UNIQUE,
        delivered_on DATE NOT NULL,
        evidence TEXT NOT NULL,
        completed_by BIGINT UNSIGNED NOT NULL,
        completed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!wn_website_delivery_ready($pdo)) throw new RuntimeException('Η εγκατάσταση παράδοσης δεν ολοκληρώθηκε.');
}

function wn_website_delivery_complete(PDO $pdo, int $actor, int $guestId, array $input): void
{
    wn_guest_live_require_enabled();
    $date = $input['delivered_on'] ?? '';
    $evidence = $input['delivery_evidence'] ?? '';
    $parsed = is_string($date) ? DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
    if ($pdo->inTransaction() || $guestId < 1 || !wn_website_delivery_ready($pdo)) throw new RuntimeException('Η καταγραφή παράδοσης δεν είναι διαθέσιμη.');
    if (!$parsed || $parsed->format('Y-m-d') !== $date || $date > wn_guest_offer_today()
        || !is_string($evidence) || !mb_check_encoding($evidence, 'UTF-8')
        || mb_strlen(trim($evidence), 'UTF-8') < 20 || mb_strlen($evidence, 'UTF-8') > 1000
        || preg_match('/[\x00-\x1f\x7f]/', $evidence) || ($input['delivery_checked'] ?? '') !== '1') {
        throw new InvalidArgumentException('Επιβεβαίωσε την πραγματική παράδοση/αποδοχή, ημερομηνία και τεκμηρίωση 20–1000 χαρακτήρων.');
    }
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    if (!$mysql && !wn_guest_live_test_mode()) throw new RuntimeException('Μη υποστηριζόμενη αποθήκευση παράδοσης.');
    if ($mysql) {
        $check = $pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        foreach (['users', 'orders', 'audit_log', 'wn_guest_live_orders', 'wn_guest_live_offers', 'wn_guest_live_client_links', 'wn_website_deliveries'] as $table) {
            $check->execute([$table]);
            if (strcasecmp((string)$check->fetchColumn(), 'InnoDB') !== 0) throw new RuntimeException('Η συναλλακτική αποθήκευση παράδοσης δεν είναι έτοιμη.');
        }
    }
    $pdo->beginTransaction();
    try {
        wn_guest_live_lock_admin($pdo, $actor);
        $query = $pdo->prepare('SELECT offer_id FROM wn_guest_live_orders WHERE id=?');
        $query->execute([$guestId]);
        [$offer, $order] = wn_guest_live_admin_locked_order($pdo, $guestId, (int)$query->fetchColumn());
        wn_guest_live_public_order($pdo, $offer);
        $query = $pdo->prepare('SELECT * FROM wn_guest_live_client_links WHERE order_id=?' . wn_offer_cash_lock($pdo));
        $query->execute([$guestId]);
        $link = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($link)) throw new RuntimeException('Σύνδεσε πρώτα την παραγγελία με πελάτη.');
        $query = $pdo->prepare('SELECT * FROM orders WHERE id=?' . wn_offer_cash_lock($pdo));
        $query->execute([(int)$link['portal_order_id']]);
        $portal = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($portal) || (int)$portal['user_id'] !== (int)$link['client_id']
            || !in_array($portal['order_source'], ['guest_offer', 'guest_offer_test'], true)
            || $portal['currency'] !== 'EUR' || wn_guest_offer_amount_minor((string)$portal['total']) !== (int)$order['due_minor']) {
            throw new RuntimeException('Η σύνδεση παραγγελίας χρειάζεται έλεγχο.');
        }
        if (wn_guest_offer_is_cash($offer)) {
            if (!wn_offer_cash_guest_check($pdo, $offer, $order)) throw new RuntimeException('Απαιτείται αποδεκτή συμφωνία μετρητών.');
        } elseif (!in_array($order['status'], ['card_confirmed', 'bank_confirmed', 'no_initial_payment_due'], true)
            || !in_array($portal['payment_status'], ['paid', 'not_required'], true)) {
            throw new RuntimeException('Η αρχική πληρωμή χρειάζεται επιβεβαίωση.');
        }
        $query = $pdo->prepare('SELECT * FROM wn_website_deliveries WHERE guest_order_id=?' . wn_offer_cash_lock($pdo));
        $query->execute([$guestId]);
        $saved = $query->fetch(PDO::FETCH_ASSOC);
        if (is_array($saved)) {
            if ((int)$saved['portal_order_id'] !== (int)$portal['id'] || $saved['delivered_on'] !== $date
                || $saved['evidence'] !== trim($evidence) || $portal['status'] !== 'completed') {
                throw new RuntimeException('Υπάρχει παράδοση με διαφορετικά στοιχεία. Απαιτείται έλεγχος.');
            }
            $pdo->commit();
            return;
        }
        if ($portal['status'] !== 'processing') throw new RuntimeException('Η παραγγελία δεν βρίσκεται σε υλοποίηση.');
        $query = $pdo->prepare('INSERT INTO wn_website_deliveries(guest_order_id,portal_order_id,delivered_on,evidence,completed_by) VALUES(?,?,?,?,?)');
        $query->execute([$guestId, $portal['id'], $date, trim($evidence), $actor]);
        $query = $pdo->prepare("UPDATE orders SET status='completed' WHERE id=? AND status='processing'");
        $query->execute([$portal['id']]);
        if ($query->rowCount() !== 1) throw new RuntimeException('Η κατάσταση παραγγελίας άλλαξε.');
        wn_offer_cash_audit($pdo, $actor, 'website.delivery.completed', ['guest_order_id' => $guestId,
            'portal_order_id' => (int)$portal['id'], 'delivered_on' => $date, 'payment_status_unchanged' => $portal['payment_status'],
            'remaining_construction_minor' => (int)$order['total_minor'] - (int)$order['deposit_minor']]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}

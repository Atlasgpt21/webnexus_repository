<?php
declare(strict_types=1);
require_once __DIR__ . '/website-guest-live-card.php';
require_once __DIR__ . '/bank-transfer-confirmation.php';

function wn_guest_live_bank_record(PDO $pdo, int $adminId, int $orderId, array $input): array
{
    wn_guest_live_require_enabled();
    if (getenv('WN_GUEST_LIVE_BANK_ENABLED') !== 'yes' || $pdo->inTransaction() || $orderId < 1) {
        throw new RuntimeException('Η επιβεβαίωση κατάθεσης δεν είναι διαθέσιμη.');
    }
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql' && !wn_guest_live_test_mode()) {
        throw new RuntimeException('Η αποθήκευση κατάθεσης δεν υποστηρίζεται.');
    }
    $data = WnBankTransferConfirmation::validate($input);
    if (str_starts_with(strtoupper($data['bank_reference']), 'WN-ALLOC-')
        || str_starts_with(strtoupper($data['bank_reference']), 'WN-DOC-')) {
        throw new InvalidArgumentException('Απαιτείται το πραγματικό μοναδικό τραπεζικό αναγνωριστικό.');
    }
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        foreach (WnBankTransferConfirmation::storageChecks($pdo) as $check) {
            if (!$check['ok']) throw new RuntimeException('Η αποθήκευση καταθέσεων δεν είναι έτοιμη.');
        }
    }
    $query = $pdo->prepare('SELECT offer_id FROM wn_guest_live_orders WHERE id = ?');
    $query->execute([$orderId]);
    $offerId = $query->fetchColumn();
    if ($offerId === false) throw new RuntimeException('Η παραγγελία δεν βρέθηκε.');
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') $pdo->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
    $pdo->beginTransaction();
    try {
        wn_guest_live_lock_admin($pdo, $adminId);
        [$offer, $order] = wn_guest_live_admin_locked_order($pdo, $orderId, (int)$offerId);
        $query = $pdo->prepare('SELECT id FROM wn_guest_live_card_attempts WHERE order_id = ?' . wn_guest_live_lock_suffix($pdo));
        $query->execute([$orderId]);
        if ($query->fetchColumn() !== false) throw new RuntimeException('Υπάρχει προσπάθεια κάρτας και απαιτείται συμφωνία.');
        $query = $pdo->prepare('SELECT * FROM wn_guest_live_bank_credits WHERE order_id = ?' . wn_guest_live_lock_suffix($pdo));
        $query->execute([$orderId]);
        $existing = $query->fetch(PDO::FETCH_ASSOC);
        if (is_array($existing)) {
            if ($order['status'] !== 'bank_confirmed' || (int)$existing['amount_minor'] !== (int)$order['due_minor']) {
                throw new RuntimeException('Η αποθηκευμένη κατάθεση δεν συμφωνεί με την παραγγελία.');
            }
            foreach ($data as $field => $value) {
                if ((string)$existing[$field] !== (string)$value) throw new RuntimeException('Η κατάθεση υπάρχει με διαφορετικά στοιχεία.');
            }
            $pdo->commit();
            return $existing;
        }
        if ($order['status'] !== 'awaiting_payment' || $data['amount_minor'] !== (int)$order['due_minor']) {
            throw new RuntimeException('Η κατάθεση πρέπει να ισούται με το απαιτούμενο ποσό.');
        }
        foreach (['wn_bank_receipts', 'wn_bank_transfer_credits'] as $table) {
            $query = $pdo->prepare('SELECT id FROM ' . $table . ' WHERE bank_reference = ?' . wn_guest_live_lock_suffix($pdo));
            $query->execute([$data['bank_reference']]);
            if ($query->fetchColumn() !== false) throw new RuntimeException('Η συναλλαγή έχει ήδη καταγραφεί. Απαιτείται συμφωνία.');
        }
        $query = $pdo->prepare("SELECT id FROM wn_bank_receipts WHERE credited_on = ? AND amount_minor = ? AND bank_reference LIKE 'WN-DOC-%' LIMIT 1" . wn_guest_live_lock_suffix($pdo));
        $query->execute([$data['credited_on'], $data['amount_minor']]);
        if ($query->fetchColumn() !== false) throw new RuntimeException('Υπάρχει πιθανή ίδια κατάθεση με τεκμηρίωση PDF. Απαιτείται συμφωνία.');
        $query = $pdo->prepare('INSERT INTO wn_guest_live_bank_credits (order_id, bank_reference, amount_minor, credited_on, evidence, confirmed_by) VALUES (?, ?, ?, ?, ?, ?)');
        $query->execute([$orderId, $data['bank_reference'], $data['amount_minor'], $data['credited_on'], $data['evidence'], $adminId]);
        $query = $pdo->prepare("UPDATE wn_guest_live_orders SET status = 'bank_confirmed' WHERE id = ? AND status = 'awaiting_payment'");
        $query->execute([$orderId]);
        if ($query->rowCount() !== 1) throw new RuntimeException('Η παραγγελία άλλαξε κατά την επιβεβαίωση.');
        $query = $pdo->prepare("INSERT INTO wn_guest_live_audit (order_id, actor_id, event) VALUES (?, ?, 'bank_confirmed')");
        $query->execute([$orderId, $adminId]);
        $query = $pdo->prepare('SELECT * FROM wn_guest_live_bank_credits WHERE order_id = ?' . wn_guest_live_lock_suffix($pdo));
        $query->execute([$orderId]);
        $record = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($record)) throw new RuntimeException('Η κατάθεση δεν αποθηκεύτηκε.');
        $pdo->commit();
        return $record;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($exception instanceof PDOException && $exception->getCode() === '23000') {
            throw new RuntimeException('Το τραπεζικό αναγνωριστικό έχει ήδη χρησιμοποιηθεί.', 0, $exception);
        }
        throw $exception;
    }
}

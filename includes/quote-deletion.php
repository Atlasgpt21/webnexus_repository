<?php
declare(strict_types=1);

function wn_quote_can_delete(array $quote): bool
{
    if (!in_array($quote['status'] ?? '', ['draft', 'sent'], true)) return false;
    foreach (['accepted_at', 'deposit_confirmed_at', 'converted_at', 'payment_order_id', 'converted_order_id', 'deposit_reference'] as $field) {
        if (!array_key_exists($field, $quote) || ($quote[$field] !== null && $quote[$field] !== '' && $quote[$field] !== 0 && $quote[$field] !== '0')) return false;
    }
    return array_key_exists('deposit_amount', $quote)
        && ($quote['deposit_amount'] === null || preg_match('/\A0(?:\.0+)?\z/D', (string)$quote['deposit_amount']) === 1);
}

function wn_quote_delete(PDO $pdo, int $adminId, int $quoteId, string $confirmation, string $reason): void
{
    if ($pdo->inTransaction() || $adminId < 1 || $quoteId < 1 || trim($confirmation) !== (string)$quoteId
        || !mb_check_encoding($reason, 'UTF-8') || mb_strlen(trim($reason), 'UTF-8') < 5
        || mb_strlen($reason, 'UTF-8') > 500 || preg_match('/[\x00-\x1f\x7f]/', $reason)) {
        throw new InvalidArgumentException('Συμπλήρωσε τον αριθμό προσφοράς και αιτιολογία 5–500 χαρακτήρων.');
    }
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    if ($mysql) {
        $check = $pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        foreach (['quotes', 'quote_items', 'quote_events', 'audit_log', 'users'] as $table) {
            $check->execute([$table]);
            if (strcasecmp((string)$check->fetchColumn(), 'InnoDB') !== 0) throw new RuntimeException('Η συναλλακτική αποθήκευση δεν είναι έτοιμη για διαγραφή.');
        }
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
    }
    $lock = $mysql ? ' FOR UPDATE' : '';
    $pdo->beginTransaction();
    try {
        $query = $pdo->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND status='active'" . $lock);
        $query->execute([$adminId]);
        if (!$query->fetchColumn()) throw new RuntimeException('Απαιτείται ενεργός διαχειριστής.');
        $query = $pdo->prepare('SELECT * FROM quotes WHERE id=?' . $lock);
        $query->execute([$quoteId]);
        $quote = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($quote)) throw new RuntimeException('Η προσφορά δεν υπάρχει ή έχει ήδη διαγραφεί.');
        if (!wn_quote_can_delete($quote)) throw new RuntimeException('Δεν διαγράφεται αποδεκτή προσφορά ή προσφορά με προκαταβολή ή συνδεδεμένη παραγγελία.');
        $query = $pdo->prepare('SELECT event FROM quote_events WHERE quote_id=?' . $lock);
        $query->execute([$quoteId]);
        foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $event) {
            if (!in_array($event, ['created', 'item_added', 'item_updated', 'item_removed', 'email_sent'], true)) {
                throw new RuntimeException('Το ιστορικό της προσφοράς απαιτεί διατήρηση. Δεν έγινε διαγραφή.');
            }
        }
        $query = $pdo->prepare('INSERT INTO audit_log(user_id,event,ip,meta,created_at) VALUES(?,?,?,?,CURRENT_TIMESTAMP)');
        $query->execute([$adminId, 'quote.deleted', client_ip(), json_encode([
            'quote_id' => $quoteId, 'quote_number' => $quote['quote_number'], 'customer_id' => (int)$quote['user_id'],
            'status' => $quote['status'], 'total_gross' => $quote['total_gross'], 'reason' => trim($reason),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        foreach (['quote_items', 'quote_events'] as $table) {
            $query = $pdo->prepare('DELETE FROM ' . $table . ' WHERE quote_id=?');
            $query->execute([$quoteId]);
        }
        $query = $pdo->prepare('DELETE FROM quotes WHERE id=?');
        $query->execute([$quoteId]);
        if ($query->rowCount() !== 1) throw new RuntimeException('Η διαγραφή δεν ολοκληρώθηκε.');
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}

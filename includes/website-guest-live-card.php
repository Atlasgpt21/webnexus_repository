<?php
declare(strict_types=1);
require_once __DIR__ . '/website-guest-live-order.php';

interface WnGuestLiveCardProvider
{
    public function configured(): bool;
    public function create(int $amount, string $reference, string $idempotencyKey): array;
    public function retrieve(string $providerId): array;
}

function wn_guest_live_card_require_enabled(WnGuestLiveCardProvider $provider): void
{
    wn_guest_live_require_enabled();
    if (getenv('WN_GUEST_LIVE_CARD_ENABLED') !== 'yes' || !$provider->configured()) {
        throw new RuntimeException('Η πληρωμή κάρτας δεν είναι διαθέσιμη.');
    }
}

function wn_guest_live_card_evidence(array $attempt, array $remote, array $order, string $state): void
{
    $providerId = $attempt['provider_order_id'] ?? null;
    if (!is_string($providerId) || !preg_match('/\A[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}\z/D', $providerId)
        || ($remote['ok'] ?? false) !== true || ($remote['id'] ?? null) !== $providerId
        || ($remote['reference'] ?? null) !== $attempt['reference']
        || ($remote['currency'] ?? null) !== 'EUR' || $attempt['currency'] !== 'EUR'
        || !is_int($remote['amount'] ?? null) || $remote['amount'] !== (int)$order['due_minor']
        || wn_guest_offer_stored_amount($attempt['amount_minor'], false) !== (int)$order['due_minor']
        || (int)$order['due_minor'] < 1 || ($remote['state'] ?? null) !== $state) {
        throw new RuntimeException('Η πληρωμή κάρτας δεν επαληθεύτηκε.');
    }
}

function wn_guest_live_card_require_no_bank(PDO $pdo, int $orderId): void
{
    $query = $pdo->prepare('SELECT id FROM wn_guest_live_bank_credits WHERE order_id = ?' . wn_guest_live_lock_suffix($pdo));
    $query->execute([$orderId]);
    if ($query->fetchColumn() !== false) throw new RuntimeException('Υπάρχει τραπεζική πίστωση και απαιτείται έλεγχος.');
}

function wn_guest_live_card_start(PDO $pdo, string $token, WnGuestLiveCardProvider $provider): string
{
    wn_guest_live_card_require_enabled($provider);
    if ($pdo->inTransaction()) throw new RuntimeException('Μη έγκυρο πλαίσιο πληρωμής.');
    $pdo->beginTransaction();
    try {
        $order = wn_guest_live_locked_order($pdo, $token);
        $orderId = (int)$order['id'];
        if ($order['status'] !== 'awaiting_payment' || (int)$order['due_minor'] < 1 || (int)$order['due_minor'] > 100000000) {
            throw new RuntimeException('Η παραγγελία δεν δέχεται πληρωμή κάρτας.');
        }
        wn_guest_live_card_require_no_bank($pdo, $orderId);
        $query = $pdo->prepare('SELECT * FROM wn_guest_live_card_attempts WHERE order_id = ?' . wn_guest_live_lock_suffix($pdo));
        $query->execute([$orderId]);
        $attempt = $query->fetch(PDO::FETCH_ASSOC);
        $create = $attempt === false;
        if ($create) {
            $reference = 'WN-GUEST-' . (int)$order['offer_id'] . '-' . bin2hex(random_bytes(12));
            $idempotencyKey = bin2hex(random_bytes(32));
            $query = $pdo->prepare("INSERT INTO wn_guest_live_card_attempts (order_id, reference, idempotency_key, amount_minor, currency, state) VALUES (?, ?, ?, ?, 'EUR', 'requesting')");
            $query->execute([$orderId, $reference, $idempotencyKey, (int)$order['due_minor']]);
            $attempt = ['reference' => $reference, 'idempotency_key' => $idempotencyKey, 'amount_minor' => (int)$order['due_minor'],
                'currency' => 'EUR', 'provider_order_id' => null, 'state' => 'requesting'];
        } elseif ($attempt['state'] !== 'provider_created'
            || wn_guest_offer_stored_amount($attempt['amount_minor'], false) !== (int)$order['due_minor']
            || $attempt['currency'] !== 'EUR') {
            throw new RuntimeException('Η προηγούμενη προσπάθεια κάρτας χρειάζεται έλεγχο.');
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
    if ($create) {
        try {
            $result = $provider->create((int)$attempt['amount_minor'], $attempt['reference'], $attempt['idempotency_key']);
            $providerId = $result['id'] ?? null;
            if (($result['ok'] ?? false) !== true || !is_string($providerId)
                || !preg_match('/\A[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}\z/D', $providerId)) {
                throw new RuntimeException('Η δημιουργία πληρωμής δεν επιβεβαιώθηκε.');
            }
        } catch (Throwable $exception) {
            $query = $pdo->prepare("UPDATE wn_guest_live_card_attempts SET state = 'review' WHERE order_id = ? AND state = 'requesting'");
            $query->execute([$orderId]);
            if ($query->rowCount() !== 1) throw new RuntimeException('Η κατάσταση της προσπάθειας κάρτας δεν καταγράφηκε.', 0, $exception);
            throw new RuntimeException('Η προσπάθεια κάρτας χρειάζεται έλεγχο. Μην δημιουργήσεις δεύτερη.', 0, $exception);
        }
        $query = $pdo->prepare("UPDATE wn_guest_live_card_attempts SET provider_order_id = ?, state = 'provider_created' WHERE order_id = ? AND state = 'requesting'");
        $query->execute([$providerId, $orderId]);
        if ($query->rowCount() !== 1) throw new RuntimeException('Η κατάσταση της προσπάθειας κάρτας χρειάζεται έλεγχο.');
        $attempt['provider_order_id'] = $providerId;
        $attempt['state'] = 'provider_created';
    }
    $remote = $provider->retrieve((string)$attempt['provider_order_id']);
    wn_guest_live_card_evidence($attempt, $remote, $order, 'pending');
    $url = $remote['checkout_url'] ?? null;
    $parts = is_string($url) && strlen($url) <= 2048 ? parse_url($url) : false;
    $hosts = wn_guest_live_test_mode() ? ['sandbox-checkout.revolut.com'] : ['checkout.revolut.com', 'merchant.revolut.com'];
    if (!is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false
        || !is_array($parts) || ($parts['scheme'] ?? null) !== 'https'
        || !in_array(strtolower((string)($parts['host'] ?? '')), $hosts, true)
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || empty($parts['path'])) {
        throw new RuntimeException('Ο σύνδεσμος πληρωμής δεν επαληθεύτηκε.');
    }
    $pdo->beginTransaction();
    try {
        $current = wn_guest_live_locked_order($pdo, $token);
        $query = $pdo->prepare('SELECT * FROM wn_guest_live_card_attempts WHERE order_id = ?' . wn_guest_live_lock_suffix($pdo));
        $query->execute([$orderId]);
        $saved = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($saved) || $saved['state'] !== 'provider_created' || $current['status'] !== 'awaiting_payment'
            || $saved['provider_order_id'] !== $attempt['provider_order_id']) {
            throw new RuntimeException('Η παραγγελία άλλαξε κατά τον έλεγχο.');
        }
        wn_guest_live_card_require_no_bank($pdo, $orderId);
        wn_guest_live_card_evidence($saved, $remote, $current, 'pending');
        $pdo->commit();
        return $url;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}

function wn_guest_live_card_verify(PDO $pdo, string $token, WnGuestLiveCardProvider $provider): array
{
    wn_guest_live_card_require_enabled($provider);
    if ($pdo->inTransaction() || !preg_match('/\A[a-f0-9]{64}\z/D', $token)) {
        throw new RuntimeException('Η επαλήθευση κάρτας δεν είναι διαθέσιμη.');
    }

    $query = $pdo->prepare("SELECT a.provider_order_id FROM wn_guest_live_card_attempts a JOIN wn_guest_live_orders o ON o.id = a.order_id JOIN wn_guest_live_offers f ON f.id = o.offer_id WHERE f.token_hash = ? AND a.state IN ('provider_created', 'verified')");
    $query->execute([hash('sha256', $token)]);
    $providerId = $query->fetchColumn();
    if (!is_string($providerId)) throw new RuntimeException('Δεν υπάρχει διαθέσιμη προσπάθεια κάρτας.');
    $remote = $provider->retrieve($providerId);
    $pdo->beginTransaction();
    try {
        $order = wn_guest_live_locked_order($pdo, $token);
        $orderId = (int)$order['id'];
        $query = $pdo->prepare('SELECT * FROM wn_guest_live_card_attempts WHERE order_id = ?' . wn_guest_live_lock_suffix($pdo));
        $query->execute([$orderId]);
        $attempt = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($attempt) || $attempt['provider_order_id'] !== $providerId
            || !in_array($attempt['state'], ['provider_created', 'verified'], true)) {
            throw new RuntimeException('Η προσπάθεια κάρτας άλλαξε κατά τον έλεγχο.');
        }
        wn_guest_live_card_evidence($attempt, $remote, $order, 'completed');
        wn_guest_live_card_require_no_bank($pdo, $orderId);
        if ($attempt['state'] === 'verified' && $order['status'] === 'card_confirmed') {
            $pdo->commit();
            return $order;
        }
        if ($attempt['state'] !== 'provider_created' || $order['status'] !== 'awaiting_payment') {
            throw new RuntimeException('Η κατάσταση της παραγγελίας χρειάζεται έλεγχο.');
        }
        $query = $pdo->prepare("UPDATE wn_guest_live_card_attempts SET state = 'verified' WHERE order_id = ? AND state = 'provider_created'");
        $query->execute([$orderId]);
        if ($query->rowCount() !== 1) throw new RuntimeException('Η προσπάθεια κάρτας άλλαξε.');
        $query = $pdo->prepare("UPDATE wn_guest_live_orders SET status = 'card_confirmed' WHERE id = ? AND status = 'awaiting_payment'");
        $query->execute([$orderId]);
        if ($query->rowCount() !== 1) throw new RuntimeException('Η παραγγελία άλλαξε.');
        $query = $pdo->prepare("INSERT INTO wn_guest_live_audit (order_id, actor_id, event) VALUES (?, NULL, 'card_verified')");
        $query->execute([$orderId]);
        $order['status'] = 'card_confirmed';
        $pdo->commit();
        return $order;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}

function wn_guest_live_card_verify_return(PDO $pdo, string $token, WnGuestLiveCardProvider $provider): bool
{
    try {
        wn_guest_live_card_verify($pdo, $token, $provider);
        return true;
    } catch (PDOException $exception) {
        throw $exception;
    } catch (InvalidArgumentException | RuntimeException | JsonException $exception) {
        error_log('Guest card return verification failed: ' . get_class($exception));
        return false;
    }
}

function wn_guest_live_card_reconcile(PDO $pdo, int $adminId, int $orderId, string $providerId, WnGuestLiveCardProvider $provider): array
{
    wn_guest_live_card_require_enabled($provider);
    if ($pdo->inTransaction() || $orderId < 1
        || !preg_match('/\A[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}\z/D', $providerId)) {
        throw new InvalidArgumentException('Μη έγκυρα στοιχεία συμφωνίας πληρωμής.');
    }
    wn_guest_live_lock_admin($pdo, $adminId);
    $query = $pdo->prepare('SELECT offer_id FROM wn_guest_live_orders WHERE id = ?');
    $query->execute([$orderId]);
    $offerId = $query->fetchColumn();
    if ($offerId === false) throw new RuntimeException('Η παραγγελία δεν βρέθηκε.');
    $remote = $provider->retrieve($providerId);
    if (!in_array($remote['state'] ?? null, ['pending', 'completed'], true)) {
        throw new RuntimeException('Η πληρωμή χρειάζεται περαιτέρω έλεγχο στον πάροχο.');
    }
    $pdo->beginTransaction();
    try {
        wn_guest_live_lock_admin($pdo, $adminId);
        [, $order] = wn_guest_live_admin_locked_order($pdo, $orderId, (int)$offerId);
        $query = $pdo->prepare('SELECT * FROM wn_guest_live_card_attempts WHERE order_id = ?' . wn_guest_live_lock_suffix($pdo));
        $query->execute([$orderId]);
        $attempt = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($attempt)) throw new RuntimeException('Η προσπάθεια κάρτας δεν βρέθηκε.');
        wn_guest_live_card_require_no_bank($pdo, $orderId);
        if ($attempt['provider_order_id'] !== null && $attempt['provider_order_id'] !== $providerId) {
            throw new RuntimeException('Ο κωδικός πληρωμής δεν συμφωνεί με την υπάρχουσα προσπάθεια.');
        }
        if (in_array($attempt['state'], ['provider_created', 'verified'], true) && $attempt['provider_order_id'] === null) {
            throw new RuntimeException('Λείπει ο αποθηκευμένος κωδικός πληρωμής.');
        }
        $attempt['provider_order_id'] = $providerId;
        wn_guest_live_card_evidence($attempt, $remote, $order, $remote['state']);
        if ($attempt['state'] === 'verified' && $order['status'] === 'card_confirmed' && $remote['state'] === 'completed') {
            $pdo->commit();
            return $order;
        }
        if ($attempt['state'] === 'provider_created' && $order['status'] === 'awaiting_payment' && $remote['state'] === 'pending') {
            $pdo->commit();
            return $order;
        }
        if (!in_array($attempt['state'], ['requesting', 'review', 'provider_created'], true)
            || $order['status'] !== 'awaiting_payment') {
            throw new RuntimeException('Η κατάσταση της προσπάθειας χρειάζεται έλεγχο.');
        }
        $completed = $remote['state'] === 'completed';
        $query = $pdo->prepare("UPDATE wn_guest_live_card_attempts SET provider_order_id = ?, state = ? WHERE order_id = ? AND state = ?");
        $query->execute([$providerId, $completed ? 'verified' : 'provider_created', $orderId, $attempt['state']]);
        if ($query->rowCount() !== 1) throw new RuntimeException('Η προσπάθεια κάρτας άλλαξε.');
        if ($completed) {
            $query = $pdo->prepare("UPDATE wn_guest_live_orders SET status = 'card_confirmed' WHERE id = ? AND status = 'awaiting_payment'");
            $query->execute([$orderId]);
            if ($query->rowCount() !== 1) throw new RuntimeException('Η παραγγελία άλλαξε.');
            $order['status'] = 'card_confirmed';
        }
        $query = $pdo->prepare('INSERT INTO wn_guest_live_audit (order_id, actor_id, event) VALUES (?, ?, ?)');
        $query->execute([$orderId, $adminId, $completed ? 'card_verified_admin' : 'card_recovered']);
        $pdo->commit();
        return $order;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}

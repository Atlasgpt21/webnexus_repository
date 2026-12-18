<?php
declare(strict_types=1);
require_once __DIR__ . '/website-guest-live-outbox.php';

function wn_guest_live_load_offer(PDO $pdo, string $token): ?array
{
    wn_guest_live_require_enabled();
    if (!preg_match('/\A[a-f0-9]{64}\z/D', $token)) return null;
    $query = $pdo->prepare('SELECT * FROM wn_guest_live_offers WHERE token_hash = ?');
    $query->execute([hash('sha256', $token)]);
    $offer = $query->fetch(PDO::FETCH_ASSOC);
    if (!is_array($offer) || !in_array($offer['status'], ['offered', 'accepted'], true)
        || ($offer['status'] === 'offered' && $offer['valid_until'] < wn_guest_offer_today())
        || (wn_guest_live_test_mode() && !str_ends_with(strtolower($offer['customer_email']), '@example.invalid'))) {
        return null;
    }
    $offer['offer_category'] = 'SaaS';
    wn_guest_live_mail_verified_snapshot($pdo, $offer);
    return $offer;
}

function wn_guest_live_assert_order_terms(array $order, array $terms): void
{
    if ($order['currency'] !== 'EUR') throw new RuntimeException('Μη έγκυρο νόμισμα παραγγελίας.');
    foreach (['total_minor', 'deposit_minor', 'initial_month_minor', 'due_minor'] as $field) {
        if (!array_key_exists($field, $order)
            || wn_guest_offer_stored_amount($order[$field], $field === 'initial_month_minor') !== $terms[$field]) {
            throw new RuntimeException('Τα ποσά της παραγγελίας δεν συμφωνούν με την προσφορά.');
        }
    }
}

function wn_guest_live_locked_order(PDO $pdo, string $token): array
{
    if (!$pdo->inTransaction() || !preg_match('/\A[a-f0-9]{64}\z/D', $token)) {
        throw new InvalidArgumentException('Μη έγκυρος σύνδεσμος παραγγελίας.');
    }
    $query = $pdo->prepare('SELECT * FROM wn_guest_live_offers WHERE token_hash = ?' . wn_guest_live_lock_suffix($pdo));
    $query->execute([hash('sha256', $token)]);
    $offer = $query->fetch(PDO::FETCH_ASSOC);
    if (!is_array($offer) || $offer['status'] !== 'accepted'
        || (wn_guest_live_test_mode() && !str_ends_with(strtolower($offer['customer_email']), '@example.invalid'))) {
        throw new RuntimeException('Η αποδεκτή προσφορά δεν βρέθηκε.');
    }
    $offer['offer_category'] = 'SaaS';
    wn_guest_live_mail_verified_snapshot($pdo, $offer);
    $query = $pdo->prepare('SELECT * FROM wn_guest_live_orders WHERE offer_id = ?' . wn_guest_live_lock_suffix($pdo));
    $query->execute([(int)$offer['id']]);
    $order = $query->fetch(PDO::FETCH_ASSOC);
    if (!is_array($order)) throw new RuntimeException('Η παραγγελία δεν βρέθηκε.');
    wn_guest_live_assert_order_terms($order, wn_guest_offer_snapshot_terms($offer));
    return $order;
}

function wn_guest_live_admin_locked_order(PDO $pdo, int $orderId, int $offerId): array
{
    if (!$pdo->inTransaction() || $orderId < 1 || $offerId < 1) throw new InvalidArgumentException('Μη έγκυρη παραγγελία.');
    $query = $pdo->prepare('SELECT * FROM wn_guest_live_offers WHERE id = ?' . wn_guest_live_lock_suffix($pdo));
    $query->execute([$offerId]);
    $offer = $query->fetch(PDO::FETCH_ASSOC);
    if (!is_array($offer) || $offer['status'] !== 'accepted'
        || (wn_guest_live_test_mode() && !str_ends_with(strtolower($offer['customer_email']), '@example.invalid'))) {
        throw new RuntimeException('Η αποδεκτή προσφορά δεν βρέθηκε.');
    }
    $offer['offer_category'] = 'SaaS';
    wn_guest_live_mail_verified_snapshot($pdo, $offer);
    $query = $pdo->prepare('SELECT * FROM wn_guest_live_orders WHERE id = ? AND offer_id = ?' . wn_guest_live_lock_suffix($pdo));
    $query->execute([$orderId, $offerId]);
    $order = $query->fetch(PDO::FETCH_ASSOC);
    if (!is_array($order)) throw new RuntimeException('Η παραγγελία δεν βρέθηκε.');
    wn_guest_live_assert_order_terms($order, wn_guest_offer_snapshot_terms($offer));
    return [$offer, $order];
}

function wn_guest_live_accept(PDO $pdo, string $token): array
{
    wn_guest_live_require_enabled();
    if ($pdo->inTransaction() || !preg_match('/\A[a-f0-9]{64}\z/D', $token)) {
        throw new InvalidArgumentException('Μη έγκυρος σύνδεσμος προσφοράς.');
    }
    $pdo->beginTransaction();
    try {
        $query = $pdo->prepare('SELECT * FROM wn_guest_live_offers WHERE token_hash = ?' . wn_guest_live_lock_suffix($pdo));
        $query->execute([hash('sha256', $token)]);
        $offer = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($offer) || !in_array($offer['status'], ['offered', 'accepted'], true)
            || (wn_guest_live_test_mode() && !str_ends_with(strtolower($offer['customer_email']), '@example.invalid'))) {
            throw new InvalidArgumentException('Η προσφορά δεν βρέθηκε.');
        }
        if ($offer['status'] === 'offered' && $offer['valid_until'] < wn_guest_offer_today()) {
            throw new RuntimeException('Η προσφορά έχει λήξει.');
        }
        $offer['offer_category'] = 'SaaS';
        wn_guest_live_mail_verified_snapshot($pdo, $offer);
        $terms = wn_guest_offer_snapshot_terms($offer);
        $query = $pdo->prepare('SELECT * FROM wn_guest_live_orders WHERE offer_id = ?' . wn_guest_live_lock_suffix($pdo));
        $query->execute([(int)$offer['id']]);
        $order = $query->fetch(PDO::FETCH_ASSOC);
        if ($order === false && $offer['status'] === 'offered') {
            $query = $pdo->prepare("UPDATE wn_guest_live_offers SET status = 'accepted', accepted_at = CURRENT_TIMESTAMP WHERE id = ? AND status = 'offered'");
            $query->execute([(int)$offer['id']]);
            if ($query->rowCount() !== 1) throw new RuntimeException('Η προσφορά άλλαξε κατά την αποδοχή.');
            $status = wn_guest_offer_is_cash($offer) ? 'cash_pending' : ($terms['due_minor'] === 0 ? 'no_initial_payment_due' : 'awaiting_payment');
            $query = $pdo->prepare("INSERT INTO wn_guest_live_orders (offer_id, total_minor, deposit_minor, initial_month_minor, due_minor, currency, status) VALUES (?, ?, ?, ?, ?, 'EUR', ?)");
            $query->execute([(int)$offer['id'], $terms['total_minor'], $terms['deposit_minor'], $terms['initial_month_minor'], $terms['due_minor'], $status]);
            $query = $pdo->prepare('SELECT * FROM wn_guest_live_orders WHERE offer_id = ?' . wn_guest_live_lock_suffix($pdo));
            $query->execute([(int)$offer['id']]);
            $order = $query->fetch(PDO::FETCH_ASSOC);
        } elseif ($offer['status'] !== 'accepted') {
            throw new RuntimeException('Η κατάσταση της παραγγελίας χρειάζεται έλεγχο.');
        }
        if (!is_array($order)) throw new RuntimeException('Η παραγγελία δεν είναι διαθέσιμη.');
        wn_guest_live_assert_order_terms($order, $terms);
        if (wn_guest_offer_is_cash($offer) && $order['status'] === 'cash_pending') {
            $snapshot = wn_guest_customer_snapshot($offer);
            if ($snapshot['client_id'] !== null) {
                require_once __DIR__ . '/offer-cash.php';
                wn_offer_cash_guest_link_locked($pdo, $offer, $order, (int)$snapshot['client_id'], (int)$offer['created_by']);
            }
        }
        $pdo->commit();
        return $order;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}

function wn_guest_live_access_issue(string $token, int $now): string
{
    wn_guest_live_require_enabled();
    if (!preg_match('/\A[a-f0-9]{64}\z/D', $token)) throw new InvalidArgumentException('Μη έγκυρος σύνδεσμος.');
    $entries = $_SESSION['wn_guest_live_access'] ?? [];
    if (!is_array($entries)) $entries = [];
    foreach ($entries as $handle => $entry) {
        if (!is_array($entry) || !is_int($entry['expires'] ?? null) || $entry['expires'] <= $now) unset($entries[$handle]);
    }
    while (count($entries) >= 10) array_shift($entries);
    $handle = bin2hex(random_bytes(32));
    $entries[$handle] = ['token' => $token, 'expires' => $now + 1800];
    $_SESSION['wn_guest_live_access'] = $entries;
    return $handle;
}

function wn_guest_live_access_resolve(mixed $handle, int $now): ?string
{
    wn_guest_live_require_enabled();
    if (!is_string($handle) || !preg_match('/\A[a-f0-9]{64}\z/D', $handle)) return null;
    $entries = $_SESSION['wn_guest_live_access'] ?? null;
    $entry = is_array($entries) ? ($entries[$handle] ?? null) : null;
    if (!is_array($entry) || !is_int($entry['expires'] ?? null) || $entry['expires'] <= $now
        || !is_string($entry['token'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $entry['token'])) {
        return null;
    }
    return $entry['token'];
}

function wn_guest_live_public_order(PDO $pdo, array $offer): ?array
{
    if ($offer['status'] !== 'accepted') return null;
    $query = $pdo->prepare('SELECT * FROM wn_guest_live_orders WHERE offer_id = ?');
    $query->execute([(int)$offer['id']]);
    $order = $query->fetch(PDO::FETCH_ASSOC);
    if (!is_array($order)) throw new RuntimeException('Η αποδεκτή παραγγελία δεν βρέθηκε.');
    $terms = wn_guest_offer_snapshot_terms($offer);
    wn_guest_live_assert_order_terms($order, $terms);
    $query = $pdo->prepare('SELECT * FROM wn_guest_live_card_attempts WHERE order_id = ?');
    $query->execute([(int)$order['id']]);
    $card = $query->fetch(PDO::FETCH_ASSOC);
    $query = $pdo->prepare('SELECT * FROM wn_guest_live_bank_credits WHERE order_id = ?');
    $query->execute([(int)$order['id']]);
    $bank = $query->fetch(PDO::FETCH_ASSOC);
    $status = $order['status'];
    if (wn_guest_offer_is_cash($offer) && in_array($status, ['cash_pending', 'cash_confirmed'], true) && $card === false && $bank === false) {
        require_once __DIR__ . '/offer-cash.php';
        wn_offer_cash_guest_check($pdo, $offer, $order, false);
        return $order;
    }
    if ($status === 'awaiting_payment' && $terms['due_minor'] > 0 && $bank === false) {
        if (is_array($card) && !in_array($card['state'], ['requesting', 'review', 'provider_created'], true)) {
            throw new RuntimeException('Η προσπάθεια κάρτας χρειάζεται έλεγχο.');
        }
        $order['card_attempt_state'] = is_array($card) ? $card['state'] : null;
        return $order;
    }
    if ($status === 'no_initial_payment_due' && $terms['due_minor'] === 0 && $card === false && $bank === false) return $order;
    if ($status === 'bank_confirmed' && $terms['due_minor'] > 0 && $card === false && is_array($bank)
        && wn_guest_offer_stored_amount($bank['amount_minor'], false) === $terms['due_minor']) return $order;
    if ($status === 'card_confirmed' && $terms['due_minor'] > 0 && $bank === false && is_array($card)
        && $card['state'] === 'verified' && $card['currency'] === 'EUR'
        && wn_guest_offer_stored_amount($card['amount_minor'], false) === $terms['due_minor']
        && is_string($card['provider_order_id'])
        && preg_match('/\A[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}\z/D', $card['provider_order_id'])
        && preg_match('/\AWN-GUEST-' . (int)$order['offer_id'] . '-[a-f0-9]{24}\z/D', (string)$card['reference'])) return $order;
    throw new RuntimeException('Η κατάσταση της παραγγελίας χρειάζεται έλεγχο.');
}

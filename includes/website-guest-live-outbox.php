<?php
declare(strict_types=1);
require_once __DIR__ . '/website-guest-live-mail.php';
require_once __DIR__ . '/website-guest-customer.php';

function wn_guest_live_test_mode(): bool
{
    return getenv('WN_GUEST_LIVE_TEST') === 'yes'
        && strtolower((string)($_SERVER['HTTP_HOST'] ?? '')) === 'staging-portal.webnexus.gr';
}

function wn_guest_live_require_enabled(): void
{
    $https = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off';
    $live = getenv('WN_GUEST_LIVE_OFFERS_ENABLED') === 'yes'
        && strtolower((string)($_SERVER['HTTP_HOST'] ?? '')) === 'portal.webnexus.gr';
    if (!$https || (!$live && !wn_guest_live_test_mode())) {
        throw new RuntimeException('Η λειτουργία προσφορών δεν είναι διαθέσιμη.');
    }
}

function wn_guest_live_mail_key(): string
{
    $hex = getenv('WN_GUEST_LIVE_MAIL_KEY_HEX');
    if (!is_string($hex) || !preg_match('/\A[a-f0-9]{64}\z/D', $hex)) {
        throw new RuntimeException('Το κλειδί κρυπτογράφησης email δεν έχει ρυθμιστεί.');
    }
    return hex2bin($hex);
}

function wn_guest_live_lock_suffix(PDO $pdo): string
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
}

function wn_guest_live_lock_admin(PDO $pdo, int $adminId): void
{
    $query = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'admin' AND status = 'active'" . wn_guest_live_lock_suffix($pdo));
    $query->execute([$adminId]);
    if ($adminId < 1 || $query->fetchColumn() === false) {
        throw new RuntimeException('Απαιτείται ενεργός διαχειριστής.');
    }
}

function wn_guest_live_mail_verified_snapshot(PDO $pdo, array $offer): string
{
    $offer['offer_category'] = 'SaaS';
    $query = $pdo->prepare('SELECT message_cipher, message_sha256 FROM wn_guest_live_mail_outbox WHERE offer_id = ?' . ($pdo->inTransaction() ? wn_guest_live_lock_suffix($pdo) : ''));
    $query->execute([(int)$offer['id']]);
    $snapshot = $query->fetch(PDO::FETCH_ASSOC);
    if (!is_array($snapshot)) throw new RuntimeException('Λείπει το email της προσφοράς.');
    $message = wn_guest_live_mail_decrypt($snapshot['message_cipher'], (int)$offer['id'], wn_guest_live_mail_key(), wn_guest_live_mail_binding($offer));
    if (!hash_equals($snapshot['message_sha256'], hash('sha256', $message))) {
        throw new RuntimeException('Ο έλεγχος του email απέτυχε.');
    }
    wn_guest_offer_smtp_validate_message($message, 'info@webnexus.gr', $offer['customer_email']);
    return $message;
}

function wn_guest_live_offer_create(PDO $pdo, int $adminId, array $input, string $requestKey, string $token): int
{
    wn_guest_live_require_enabled();
    if ($pdo->inTransaction() || !preg_match('/\A[a-f0-9]{64}\z/D', $requestKey)
        || !preg_match('/\A[a-f0-9]{64}\z/D', $token)) {
        throw new InvalidArgumentException('Μη έγκυρα στοιχεία προσφοράς.');
    }
    $key = wn_guest_live_mail_key();
    $hash = hash('sha256', $token);
    $fields = ['customer_name', 'customer_email', 'requested_subdomain', 'construction_minor', 'monthly_minor',
        'total_minor', 'deposit_minor', 'initial_month_minor', 'document_type', 'vat_rate', 'valid_until'];
    $pdo->beginTransaction();
    try {
        wn_guest_live_lock_admin($pdo, $adminId);
        [$input, $customerSnapshot] = wn_guest_customer_resolve($pdo, $input);
        $data = wn_guest_offer_validate_input($input, true, true);
        if (wn_guest_live_test_mode() && !str_ends_with(strtolower($data['customer_email']), '@example.invalid')) {
            throw new InvalidArgumentException('Οι δοκιμές επιτρέπονται μόνο με διεύθυνση @example.invalid.');
        }
        $query = $pdo->prepare('SELECT * FROM wn_guest_live_offers WHERE request_key = ?' . wn_guest_live_lock_suffix($pdo));
        $query->execute([$requestKey]);
        $offer = $query->fetch(PDO::FETCH_ASSOC);
        if (is_array($offer)) {
            if ((int)$offer['created_by'] !== $adminId || !hash_equals((string)$offer['token_hash'], $hash)) {
                throw new RuntimeException('Η προσφορά συγκρούεται με υπάρχουσα καταχώριση.');
            }
            if (($offer['customer_snapshot_json'] ?? null) !== $customerSnapshot) {
                throw new RuntimeException('Τα στοιχεία πελάτη της επαναλαμβανόμενης προσφοράς έχουν αλλάξει.');
            }
            foreach ($fields as $field) {
                if (($offer[$field] === null) !== ($data[$field] === null)
                    || ($offer[$field] !== null && (string)$offer[$field] !== (string)$data[$field])) {
                    throw new RuntimeException('Οι όροι της επαναλαμβανόμενης προσφοράς έχουν αλλάξει.');
                }
            }
            wn_guest_live_mail_verified_snapshot($pdo, $offer);
            $id = (int)$offer['id'];
        } else {
            $values = [$requestKey, $hash];
            foreach ($fields as $field) $values[] = $data[$field];
            $values[] = $adminId;
            $query = $pdo->prepare('INSERT INTO wn_guest_live_offers (request_key, token_hash, customer_name, customer_email, requested_subdomain, construction_minor, monthly_minor, total_minor, deposit_minor, initial_month_minor, document_type, vat_rate, valid_until, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $query->execute($values);
            $id = (int)$pdo->lastInsertId();
            if ($customerSnapshot !== null) {
                $query = $pdo->prepare('UPDATE wn_guest_live_offers SET customer_snapshot_json=? WHERE id=?');
                $query->execute([$customerSnapshot, $id]);
                $data['customer_snapshot_json'] = $customerSnapshot;
            }
            $data['id'] = $id;
            $data['token_hash'] = $hash;
            $data['created_by'] = $adminId;
            $pdf = wn_guest_offer_pdf_render($data, 'live');
            $host = wn_guest_live_test_mode() ? 'staging-portal.webnexus.gr' : 'portal.webnexus.gr';
            $message = wn_guest_live_mail_message($data, $token, $pdf, bin2hex(random_bytes(32)), $host);
            $query = $pdo->prepare("INSERT INTO wn_guest_live_mail_outbox (offer_id, message_cipher, message_sha256, state) VALUES (?, ?, ?, 'ready')");
            $query->execute([$id, wn_guest_live_mail_encrypt($message, $id, $key, wn_guest_live_mail_binding($data)), hash('sha256', $message)]);
        }
        $pdo->commit();
        return $id;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}

function wn_guest_live_mail_send(PDO $pdo, int $adminId, int $offerId, array $config, callable $transport): void
{
    wn_guest_live_require_enabled();
    if (getenv('WN_GUEST_LIVE_MAIL_SEND') !== 'yes' || $pdo->inTransaction() || $offerId < 1) {
        throw new RuntimeException('Η αποστολή προσφοράς δεν είναι διαθέσιμη.');
    }
    if (getenv('WN_GUEST_REAL_SMTP_TRANSPORT_ENABLED') !== 'yes') {
        throw new RuntimeException('Η μεταφορά SMTP είναι ανενεργή. Η αποστολή δεν επιχειρήθηκε.');
    }
    wn_guest_live_mail_key();
    $attempt = bin2hex(random_bytes(32));
    $pdo->beginTransaction();
    try {
        wn_guest_live_lock_admin($pdo, $adminId);
        $query = $pdo->prepare('SELECT * FROM wn_guest_live_offers WHERE id = ?' . wn_guest_live_lock_suffix($pdo));
        $query->execute([$offerId]);
        $offer = $query->fetch(PDO::FETCH_ASSOC);
        $query = $pdo->prepare('SELECT * FROM wn_guest_live_mail_outbox WHERE offer_id = ?' . wn_guest_live_lock_suffix($pdo));
        $query->execute([$offerId]);
        $mail = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($offer) || !is_array($mail) || $mail['state'] !== 'ready'
            || $offer['status'] !== 'offered' || $offer['valid_until'] < wn_guest_offer_today()
            || (wn_guest_live_test_mode() && !str_ends_with(strtolower($offer['customer_email']), '@example.invalid'))) {
            throw new RuntimeException('Το email δεν είναι διαθέσιμο για αποστολή ή έχει ήδη επιχειρηθεί.');
        }
        $message = wn_guest_live_mail_verified_snapshot($pdo, $offer);
        $query = $pdo->prepare("UPDATE wn_guest_live_mail_outbox SET state = 'processing', attempt_id = ?, attempted_by = ?, claimed_at = CURRENT_TIMESTAMP WHERE offer_id = ? AND state = 'ready'");
        $query->execute([$attempt, $adminId, $offerId]);
        if ($query->rowCount() !== 1) throw new RuntimeException('Η αποστολή έχει ήδη επιχειρηθεί.');
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
    try {
        if ($transport($config, 'info@webnexus.gr', $offer['customer_email'], $message) !== null) {
            throw new RuntimeException('Η μεταφορά email δεν επιβεβαιώθηκε.');
        }
    } catch (Throwable $exception) {
        $query = $pdo->prepare("UPDATE wn_guest_live_mail_outbox SET state = 'uncertain', completed_at = CURRENT_TIMESTAMP WHERE offer_id = ? AND state = 'processing' AND attempt_id = ?");
        $query->execute([$offerId, $attempt]);
        if ($query->rowCount() !== 1) throw new RuntimeException('Η αβέβαιη κατάσταση email δεν καταγράφηκε.', 0, $exception);
        throw new RuntimeException('Η αποστολή email είναι αβέβαιη. Απαιτείται έλεγχος πριν από νέα προσπάθεια.', 0, $exception);
    }
    $query = $pdo->prepare("UPDATE wn_guest_live_mail_outbox SET state = 'smtp_accepted', completed_at = CURRENT_TIMESTAMP WHERE offer_id = ? AND state = 'processing' AND attempt_id = ?");
    $query->execute([$offerId, $attempt]);
    if ($query->rowCount() !== 1) throw new RuntimeException('Η κατάσταση email δεν καταγράφηκε. Απαιτείται έλεγχος.');
}

<?php
declare(strict_types=1);
require_once __DIR__ . '/website-guest-live-outbox.php';

function wn_guest_live_mail_test_token(string $message, array $offer): string
{
    if (!preg_match('/Content-Type: text\/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n([A-Za-z0-9+\/=\r\n]+)/', $message, $parts)) {
        throw new RuntimeException('Το στιγμιότυπο email δεν περιέχει έγκυρο κείμενο.');
    }
    $body = base64_decode(str_replace("\r\n", '', $parts[1]), true);
    if (!is_string($body)
        || preg_match_all('~https://staging-portal\.webnexus\.gr/website-guest-live\.php#t=([a-f0-9]{64})~', $body, $matches) !== 1
        || !hash_equals((string)$offer['token_hash'], hash('sha256', $matches[1][0]))) {
        throw new RuntimeException('Ο δοκιμαστικός σύνδεσμος δεν συμφωνεί με την προσφορά.');
    }
    return $matches[1][0];
}

function wn_guest_live_mail_test_send(PDO $pdo, int $adminId, int $offerId, array $config, callable $transport): void
{
    wn_guest_live_require_enabled();
    $recipient = getenv('WN_GUEST_ONE_MAIL_TEST_TO');
    if (!wn_guest_live_test_mode() || getenv('WN_GUEST_LIVE_TEST_MAIL_ENABLED') !== 'yes'
        || getenv('WN_GUEST_LIVE_PUBLIC_ENABLED') !== 'yes'
        || getenv('WN_GUEST_REAL_SMTP_TRANSPORT_ENABLED') !== 'yes' || $pdo->inTransaction() || $offerId < 1
        || !is_string($recipient) || strlen($recipient) > 254 || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Η μοναδική νέα δοκιμή email δεν είναι διαθέσιμη.');
    }
    $key = wn_guest_live_mail_key();
    $attempt = bin2hex(random_bytes(32));
    $pdo->beginTransaction();
    try {
        wn_guest_live_lock_admin($pdo, $adminId);
        $query = $pdo->prepare('SELECT * FROM wn_guest_live_offers WHERE id = ?' . wn_guest_live_lock_suffix($pdo));
        $query->execute([$offerId]);
        $offer = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($offer) || $offer['status'] !== 'offered' || $offer['valid_until'] < wn_guest_offer_today()
            || !str_ends_with(strtolower($offer['customer_email']), '@example.invalid')) {
            throw new RuntimeException('Η συνθετική προσφορά δεν είναι διαθέσιμη για δοκιμή.');
        }
        $offer['offer_category'] = 'SaaS';
        $token = wn_guest_live_mail_test_token(wn_guest_live_mail_verified_snapshot($pdo, $offer), $offer);
        $pdf = wn_guest_offer_pdf_render($offer, 'preview');
        $recipientOffer = $offer;
        $recipientOffer['customer_email'] = $recipient;
        $message = wn_guest_live_mail_message($recipientOffer, $token, $pdf, bin2hex(random_bytes(32)), 'staging-portal.webnexus.gr', true);
        $query = $pdo->prepare("INSERT INTO wn_guest_live_mail_test_once (singleton_id, offer_id, recipient_hash, message_cipher, message_sha256, state, attempt_id, attempted_by) VALUES (1, ?, ?, ?, ?, 'processing', ?, ?)");
        $query->execute([$offerId, hash_hmac('sha256', strtolower($recipient), $key),
            wn_guest_live_mail_encrypt($message, $offerId, $key, wn_guest_live_mail_binding($offer)),
            hash('sha256', $message), $attempt, $adminId]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($exception instanceof PDOException && $exception->getCode() === '23000') {
            throw new RuntimeException('Η μοναδική νέα δοκιμή email έχει ήδη επιχειρηθεί.', 0, $exception);
        }
        throw $exception;
    }
    try {
        if ($transport($config, 'info@webnexus.gr', $recipient, $message) !== null) {
            throw new RuntimeException('Η δοκιμαστική μεταφορά δεν επιβεβαιώθηκε.');
        }
    } catch (Throwable $exception) {
        $query = $pdo->prepare("UPDATE wn_guest_live_mail_test_once SET state = 'uncertain', completed_at = CURRENT_TIMESTAMP WHERE singleton_id = 1 AND state = 'processing' AND attempt_id = ?");
        $query->execute([$attempt]);
        if ($query->rowCount() !== 1) throw new RuntimeException('Η κατάσταση της δοκιμής δεν καταγράφηκε.', 0, $exception);
        throw new RuntimeException('Η δοκιμή email είναι αβέβαιη. Μην την επαναλάβεις χωρίς έλεγχο.', 0, $exception);
    }
    $query = $pdo->prepare("UPDATE wn_guest_live_mail_test_once SET state = 'smtp_accepted', completed_at = CURRENT_TIMESTAMP WHERE singleton_id = 1 AND state = 'processing' AND attempt_id = ?");
    $query->execute([$attempt]);
    if ($query->rowCount() !== 1) throw new RuntimeException('Η κατάσταση της δοκιμής email δεν καταγράφηκε.');
}

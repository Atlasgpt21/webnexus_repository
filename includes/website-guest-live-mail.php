<?php
declare(strict_types=1);
require_once __DIR__ . '/website-guest-offer-preview-pdf.php';
require_once __DIR__ . '/website-guest-offer-smtp-transport.php';

function wn_guest_live_mail_message(array $offer, string $token, string $pdf, string $messageId, string $host = 'portal.webnexus.gr', bool $test = false): string
{
    wn_guest_offer_pdf_validate_live($offer);
    if (!preg_match('/\A[a-f0-9]{64}\z/D', $token)
        || !preg_match('/\A[a-f0-9]{64}\z/D', $messageId)
        || !in_array($host, ['portal.webnexus.gr', 'staging-portal.webnexus.gr'], true)
        || ($test && $host !== 'staging-portal.webnexus.gr')
        || !str_starts_with($pdf, '%PDF-') || !str_contains($pdf, '%%EOF')) {
        throw new InvalidArgumentException('Μη έγκυρα στοιχεία email προσφοράς.');
    }

    $link = 'https://' . $host . '/website-guest-live.php#t=' . $token;
    $body = ($test ? "ΕΣΩΤΕΡΙΚΗ ΔΟΚΙΜΗ — Δεν αποτελεί πραγματική προσφορά ή πληρωμή.\n\n" : '')
        . 'Αγαπητέ/ή ' . $offer['customer_name'] . ",\n\n"
        . "Σας ευχαριστούμε για το ενδιαφέρον σας για τις υπηρεσίες της WebNexus. "
        . "Στο συνημμένο PDF θα βρείτε την προσφορά για την ιστοσελίδα σας.\n\n"
        . (isset($offer['customer_snapshot_json']) && (json_decode($offer['customer_snapshot_json'], true, 16, JSON_THROW_ON_ERROR)['payment_method'] ?? 'online') === 'cash'
            ? "Τρόπος πληρωμής: μετρητά. Με την αποδοχή εγκρίνετε τη χρέωση και την έναρξη υλοποίησης. Δεν απαιτείται ηλεκτρονική πληρωμή. Η είσπραξη καταγράφεται χωριστά από τη WebNexus.\n\n" : '')
        . 'Προτεινόμενη διεύθυνση: ' . $offer['requested_subdomain'] . ".webnexus.gr\n"
        . "Η διαθεσιμότητα της διεύθυνσης δεν έχει ελεγχθεί και δεν έχει δεσμευτεί ή δημιουργηθεί.\n\n"
        . "Μπορείτε να δείτε και να αποδεχτείτε την προσφορά στον προσωπικό σας σύνδεσμο:\n"
        . $link . "\n\n"
        . "Με εκτίμηση,\nΜπολοβίνης Αθανάσιος\nWebNexus\ninfo@webnexus.gr\nhttps://webnexus.gr\n";
    $boundary = 'wn-offer-' . bin2hex(random_bytes(16));
    $headers = [
        'From: WebNexus <info@webnexus.gr>',
        'To: ' . $offer['customer_email'],
        'Subject: =?UTF-8?B?' . base64_encode($test ? 'Δοκιμή προσφοράς ιστοσελίδας WebNexus' : 'Προσφορά ιστοσελίδας WebNexus') . '?=',
        'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
        'Message-ID: <' . $messageId . '@webnexus.gr>',
        'MIME-Version: 1.0',
        'Content-Type: multipart/mixed; boundary="' . $boundary . '"',
    ];
    $body = str_replace("\n", "\r\n", $body);
    $message = implode("\r\n", $headers) . "\r\n\r\n"
        . '--' . $boundary . "\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($body), 76, "\r\n")
        . '--' . $boundary . "\r\n"
        . "Content-Type: application/pdf\r\n"
        . 'Content-Disposition: attachment; filename="webnexus-offer-' . (int)$offer['id'] . ".pdf\"\r\n"
        . "Content-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($pdf), 76, "\r\n")
        . '--' . $boundary . "--\r\n";
    wn_guest_offer_smtp_validate_message($message, 'info@webnexus.gr', $offer['customer_email']);
    return $message;
}

function wn_guest_live_mail_binding(array $offer): string
{
    wn_guest_offer_pdf_validate_live($offer);
    if (!is_string($offer['token_hash'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $offer['token_hash'])
        || (int)($offer['created_by'] ?? 0) < 1) {
        throw new InvalidArgumentException('Λείπουν στοιχεία ταυτοποίησης προσφοράς.');
    }
    $snapshot = [
        'id' => (int)$offer['id'], 'token_hash' => $offer['token_hash'], 'created_by' => (int)$offer['created_by'],
        'customer_name' => $offer['customer_name'], 'customer_email' => $offer['customer_email'],
        'requested_subdomain' => $offer['requested_subdomain'], 'document_type' => $offer['document_type'],
        'vat_rate' => (int)$offer['vat_rate'], 'valid_until' => $offer['valid_until'],
    ];
    foreach (['construction_minor', 'monthly_minor', 'total_minor', 'deposit_minor', 'initial_month_minor'] as $field) {
        $snapshot[$field] = wn_guest_offer_stored_amount($offer[$field], in_array($field, ['construction_minor', 'monthly_minor', 'initial_month_minor'], true));
    }
    if (($offer['customer_snapshot_json'] ?? null) !== null) {
        $snapshot['customer_snapshot_json'] = $offer['customer_snapshot_json'];
    }
    return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
}

function wn_guest_live_mail_encrypt(string $message, int $offerId, string $key, string $binding): string
{
    if ($offerId < 1 || strlen($key) !== 32 || $message === '' || !preg_match('/\A[a-f0-9]{64}\z/D', $binding)) {
        throw new InvalidArgumentException('Μη έγκυρα στοιχεία κρυπτογράφησης email.');
    }
    $nonce = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($message, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, 'wn-live-offer-mail-v1:' . $offerId . ':' . $binding, 16);
    if ($cipher === false || strlen($tag) !== 16) {
        throw new RuntimeException('Η κρυπτογράφηση email απέτυχε.');
    }
    return base64_encode($nonce . $tag . $cipher);
}

function wn_guest_live_mail_decrypt(string $blob, int $offerId, string $key, string $binding): string
{
    $raw = base64_decode($blob, true);
    if ($offerId < 1 || strlen($key) !== 32 || $raw === false || strlen($raw) < 29
        || !preg_match('/\A[a-f0-9]{64}\z/D', $binding)) {
        throw new InvalidArgumentException('Μη έγκυρα στοιχεία κρυπτογραφημένου email.');
    }
    $message = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), 'wn-live-offer-mail-v1:' . $offerId . ':' . $binding);
    if (!is_string($message) || $message === '') {
        throw new RuntimeException('Η αποκρυπτογράφηση email απέτυχε.');
    }
    return $message;
}

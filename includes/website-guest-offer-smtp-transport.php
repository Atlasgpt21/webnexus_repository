<?php
declare(strict_types=1);
require_once __DIR__ . '/guest-offer-mail-deps/vendor/autoload.php';

class WnGuestOfferSmtpConnection extends PHPMailer\PHPMailer\SMTP
{
    protected function getSMTPConnection($host, $port = null, $timeout = 30, $options = [])
    {
        $connection = parent::getSMTPConnection($host, $port, $timeout, $options);
        if (is_resource($connection) && !stream_set_timeout($connection, $timeout)) {
            fclose($connection);
            throw new RuntimeException('Δεν ήταν δυνατή η ρύθμιση του χρονικού ορίου SMTP.');
        }
        return $connection;
    }

    public function startTLS()
    {
        if (!$this->sendCommand('STARTTLS', 'STARTTLS', 220)) return false;
        $methods = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
        if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) $methods |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
        return @stream_socket_enable_crypto($this->smtp_conn, true, $methods) === true;
    }

    public function client_send($data, $command = '')
    {
        $length = strlen($data);
        $offset = 0;
        while ($offset < $length) {
            $written = @fwrite($this->smtp_conn, substr($data, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Η εγγραφή στην κρυπτογραφημένη σύνδεση SMTP απέτυχε.');
            }
            $offset += $written;
        }
        return $offset;
    }
}

function wn_guest_offer_smtp_validate_message(string $message, string $sender, string $recipient): void
{
    if (strlen($message) > 15 * 1024 * 1024 || !str_ends_with($message, "\r\n")
        || preg_match('/[^\x09\x0a\x0d\x20-\x7e]/', $message)
        || preg_match('/(?<!\r)\n|\r(?!\n)/', $message)) {
        throw new InvalidArgumentException('Μη έγκυρο περιεχόμενο SMTP.');
    }
    foreach (explode("\r\n", $message) as $line) {
        if (strlen($line) > 998) throw new InvalidArgumentException('Μη έγκυρο μήκος γραμμής SMTP.');
    }
    $separator = strpos($message, "\r\n\r\n");
    if ($separator === false) throw new InvalidArgumentException('Λείπουν οι επικεφαλίδες SMTP.');
    $headers = substr($message, 0, $separator);
    $to = [];
    $from = [];
    $messageIds = [];
    foreach (explode("\r\n", $headers) as $line) {
        if (strlen($line) > 998 || !preg_match('/\A[A-Za-z0-9-]+: [\x20-\x7e]*\z/D', $line)) {
            throw new InvalidArgumentException('Μη έγκυρη επικεφαλίδα SMTP.');
        }
        if (preg_match('/\A(?:Cc|Bcc|Resent-[A-Za-z-]+|X-Unsent):/i', $line)) {
            throw new InvalidArgumentException('Μη επιτρεπτή επικεφαλίδα SMTP.');
        }
        if (strncasecmp($line, 'To:', 3) === 0) $to[] = substr($line, 4);
        if (strncasecmp($line, 'From:', 5) === 0) {
            $value = substr($line, 6);
            $from[] = filter_var($value, FILTER_VALIDATE_EMAIL) ? $value
                : (preg_match('/\A[^<>]+ <([^\s<>]+)>\z/D', $value, $match) ? $match[1] : '');
        }
        if (strncasecmp($line, 'Message-ID:', 11) === 0) $messageIds[] = substr($line, 12);
    }
    if (count($to) !== 1 || strcasecmp($to[0], $recipient) !== 0
        || count($from) !== 1 || strcasecmp($from[0], $sender) !== 0 || count($messageIds) !== 1
        || !preg_match('/\A<[a-f0-9]{64}@webnexus\.gr>\z/D', $messageIds[0])) {
        throw new InvalidArgumentException('Το μήνυμα δεν έχει έγκυρο παραλήπτη ή σταθερό αναγνωριστικό.');
    }
}

function wn_guest_offer_smtp_send(array $config, string $sender, string $recipient, string $message): void
{
    if (getenv('WN_GUEST_REAL_SMTP_TRANSPORT_ENABLED') !== 'yes') {
        throw new RuntimeException('Η πραγματική μεταφορά SMTP είναι ανενεργή.');
    }
    $host = $config['host'] ?? null;
    $port = $config['port'] ?? null;
    $security = $config['security'] ?? null;
    $username = $config['username'] ?? null;
    $password = $config['password'] ?? null;
    if (!is_string($host) || strlen($host) > 253
        || !preg_match('/\A[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?\z/D', $host)
        || str_contains($host, '..') || !is_int($port) || $port < 1 || $port > 65535
        || !in_array($security, ['ssl', 'starttls'], true)
        || !is_string($username) || $username === '' || preg_match('/[\x00-\x1f\x7f]/', $username)
        || !is_string($password) || $password === '' || preg_match('/[\x00-\x1f\x7f]/', $password)
        || strlen($sender) > 254 || !filter_var($sender, FILTER_VALIDATE_EMAIL)
        || strlen($recipient) > 254 || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Μη έγκυρη ρύθμιση ή διεύθυνση SMTP.');
    }
    wn_guest_offer_smtp_validate_message($message, $sender, $recipient);
    if (!function_exists('stream_socket_client')) {
        throw new RuntimeException('Η κρυπτογραφημένη μεταφορά SMTP δεν υποστηρίζεται.');
    }
    $methods = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
    if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) $methods |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
    $options = ['ssl' => [
        'verify_peer' => true,
        'verify_peer_name' => true,
        'allow_self_signed' => false,
        'peer_name' => $host,
        'crypto_method' => $methods,
    ]];
    $smtp = new WnGuestOfferSmtpConnection();
    $smtp->do_debug = PHPMailer\PHPMailer\SMTP::DEBUG_OFF;
    $smtp->Timeout = 12;
    $smtp->Timelimit = 12;
    try {
        $address = $security === 'ssl' ? 'ssl://' . $host : $host;
        if (!$smtp->connect($address, $port, 12, $options) || !$smtp->hello('webnexus.gr')) {
            throw new RuntimeException('Η σύνδεση SMTP δεν ολοκληρώθηκε.');
        }
        if ($security === 'starttls' && (!$smtp->startTLS() || !$smtp->hello('webnexus.gr'))) {
            throw new RuntimeException('Η κρυπτογράφηση SMTP δεν ολοκληρώθηκε.');
        }
        if (!$smtp->authenticate($username, $password, 'LOGIN') || !$smtp->mail($sender) || !$smtp->recipient($recipient)
            || !$smtp->data(substr($message, 0, -2))) {
            throw new RuntimeException('Η προσπάθεια SMTP δεν επιβεβαιώθηκε.');
        }
    } finally {
        $smtp->close();
    }
}

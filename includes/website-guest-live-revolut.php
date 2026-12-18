<?php
declare(strict_types=1);
require_once __DIR__ . '/website-guest-live-card.php';
require_once __DIR__ . '/r22-production-secret.php';
require_once __DIR__ . '/r22-pilot17-activation.php';
require_once __DIR__ . '/revolut-r2h5-settlement-coordinator.php';

final class WnGuestLiveRevolut implements WnGuestLiveCardProvider
{
    public function configured(): bool
    {
        return !wn_guest_live_test_mode()
            && strtolower((string)($_SERVER['HTTP_HOST'] ?? '')) === 'portal.webnexus.gr'
            && !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off'
            && getenv('WN_GUEST_LIVE_OFFERS_ENABLED') === 'yes'
            && getenv('WN_GUEST_LIVE_CARD_ENABLED') === 'yes'
            && getenv('WN_R22_PRODUCTION_ENABLED') === 'yes'
            && getenv('WN_R22_GENERAL_CHECKOUT_ENABLED') === 'yes'
            && !WnR22Pilot17Activation::requested()
            && WnR2H54SettlementCoordinator::checkoutSettlementEnabled()
            && WnR22ProductionSecret::read() !== null
            && function_exists('curl_init');
    }

    private function request(string $method, string $path, ?array $body, ?string $idempotencyKey): array
    {
        if (!$this->configured() || !preg_match('~\A/api/orders(?:/[a-f0-9-]{36})?\z~D', $path)
            || !in_array($method, ['GET', 'POST'], true)) {
            throw new RuntimeException('Η σύνδεση Revolut δεν είναι διαθέσιμη.');
        }
        $key = WnR22ProductionSecret::read();
        if ($key === null) throw new RuntimeException('Το κλειδί Revolut δεν είναι διαθέσιμο.');
        $headers = ['Authorization: Bearer ' . $key, 'Revolut-Api-Version: 2026-03-12', 'Accept: application/json'];
        if ($body !== null) $headers[] = 'Content-Type: application/json';
        if ($idempotencyKey !== null) $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
        $curl = curl_init('https://merchant.revolut.com' . $path);
        if ($curl === false) throw new RuntimeException('Η σύνδεση Revolut δεν δημιουργήθηκε.');
        try {
            $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 20,
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HTTPHEADER => $headers, CURLOPT_USERAGENT => 'WebNexus-Guest/1.0'];
            if ($method === 'POST') {
                $options[CURLOPT_POST] = true;
                $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_THROW_ON_ERROR);
            }
            if (!curl_setopt_array($curl, $options)) throw new RuntimeException('Οι ρυθμίσεις σύνδεσης Revolut απέτυχαν.');
            $raw = curl_exec($curl);
            $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        } finally {
            curl_close($curl);
        }
        if (!is_string($raw) || $status < 200 || $status >= 300) {
            throw new RuntimeException('Η απάντηση Revolut δεν επιβεβαιώθηκε.');
        }
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) throw new RuntimeException('Η απάντηση Revolut δεν είναι έγκυρη.');
        return $data;
    }

    public function create(int $amount, string $reference, string $idempotencyKey): array
    {
        if ($amount < 1 || $amount > 100000000
            || !preg_match('/\AWN-GUEST-[0-9]{1,15}-[a-f0-9]{24}\z/D', $reference)
            || !preg_match('/\A[a-f0-9]{64}\z/D', $idempotencyKey)) {
            throw new InvalidArgumentException('Μη έγκυρα στοιχεία πληρωμής Revolut.');
        }
        $data = $this->request('POST', '/api/orders', [
            'amount' => $amount, 'currency' => 'EUR', 'merchant_order_ext_ref' => $reference,
            'redirect_url' => 'https://portal.webnexus.gr/website-guest-live.php?revolut_return=1',
            'metadata' => ['webnexus_reference' => $reference],
        ], $idempotencyKey);
        $id = $data['id'] ?? null;
        if (!is_string($id) || !preg_match('/\A[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}\z/iD', $id)) {
            throw new RuntimeException('Η πληρωμή Revolut χρειάζεται συμφωνία.');
        }
        return ['ok' => true, 'id' => strtolower($id)];
    }

    public function retrieve(string $providerId): array
    {
        if (!preg_match('/\A[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}\z/D', $providerId)) {
            throw new InvalidArgumentException('Μη έγκυρος κωδικός πληρωμής.');
        }
        $data = $this->request('GET', '/api/orders/' . $providerId, null, null);
        if (!is_string($data['id'] ?? null) || strtolower($data['id']) !== $providerId) {
            throw new RuntimeException('Η ταυτότητα πληρωμής Revolut δεν συμφωνεί.');
        }
        return [
            'ok' => true, 'id' => $providerId, 'amount' => $data['amount'] ?? null,
            'currency' => $data['currency'] ?? null, 'state' => $data['state'] ?? null,
            'reference' => is_array($data['metadata'] ?? null) ? ($data['metadata']['webnexus_reference'] ?? null) : null,
            'checkout_url' => $data['checkout_url'] ?? null,
        ];
    }
}

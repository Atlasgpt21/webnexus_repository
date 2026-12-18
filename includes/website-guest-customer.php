<?php
declare(strict_types=1);

function wn_guest_customer_list(PDO $pdo): array
{
    $sql = "SELECT u.id,u.name,u.email,p.company_name,p.tax_id,p.tax_office,p.billing_address,p.billing_number,p.billing_city,p.billing_postcode
        FROM users u LEFT JOIN customer_profiles p ON p.user_id=u.id WHERE u.role='client' AND u.status='active'";
    if (wn_guest_live_test_mode()) $sql .= " AND u.email LIKE '%@example.invalid'";
    return $pdo->query($sql . ' ORDER BY u.name,u.id')->fetchAll(PDO::FETCH_ASSOC);
}

function wn_guest_customer_storage_ready(PDO $pdo): bool
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        return in_array('customer_snapshot_json', $pdo->query('PRAGMA table_info(wn_guest_live_offers)')->fetchAll(PDO::FETCH_COLUMN, 1), true);
    }
    $query = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='wn_guest_live_offers' AND COLUMN_NAME='customer_snapshot_json'");
    return (int)$query->fetchColumn() === 1;
}

function wn_guest_customer_snapshot(array $offer): ?array
{
    $json = $offer['customer_snapshot_json'] ?? null;
    if ($json === null) return null;
    $snapshot = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($snapshot) || !array_key_exists('client_id', $snapshot) || !is_array($snapshot['billing'] ?? null)
        || ($snapshot['client_id'] !== null && (!is_int($snapshot['client_id']) || $snapshot['client_id'] < 1))
        || !in_array($snapshot['source'] ?? null, ['manual', 'aade'], true)
        || !in_array($snapshot['payment_method'] ?? null, ['online', 'cash'], true)) {
        throw new RuntimeException('Μη έγκυρο στιγμιότυπο πελάτη προσφοράς.');
    }
    $snapshot['billing'] = wn_guest_customer_billing($snapshot['billing']);
    return $snapshot;
}

function wn_guest_customer_billing(array $input): array
{
    $billing = [];
    foreach (['tax_id' => 9, 'company_name' => 160, 'tax_office' => 160, 'billing_address' => 250,
        'billing_city' => 120, 'billing_postcode' => 20] as $field => $limit) {
        $value = $input[$field] ?? '';
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $limit
            || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new InvalidArgumentException('Μη έγκυρα στοιχεία τιμολόγησης.');
        }
        $billing[$field] = trim($value);
    }
    if ($billing['tax_id'] !== '' && !preg_match('/\A[0-9]{9}\z/D', $billing['tax_id'])) {
        throw new InvalidArgumentException('Το ελληνικό ΑΦΜ πρέπει να έχει 9 ψηφία.');
    }
    return $billing;
}

function wn_guest_customer_resolve(PDO $pdo, array $input): array
{
    $method = $input['payment_method'] ?? 'online';
    if (!in_array($method, ['online', 'cash'], true)) throw new InvalidArgumentException('Μη έγκυρος τρόπος πληρωμής.');
    $rawId = $input['existing_client_id'] ?? '';
    $clientId = $rawId === '' ? null : filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($clientId === false) throw new InvalidArgumentException('Επίλεξε έγκυρο πελάτη.');
    $billing = wn_guest_customer_billing($input);
    $verification = $input['wn_aade_token'] ?? '';
    if (!is_string($verification)) throw new InvalidArgumentException('Μη έγκυρη επαλήθευση ΑΑΔΕ.');
    $source = 'manual';
    if ($verification !== '') {
        [$ok, $registry] = wn_aade_verify_token($verification, $billing['tax_id']);
        if (!$ok) throw new RuntimeException('Η επαλήθευση ΑΑΔΕ έληξε ή δεν συμφωνεί με το ΑΦΜ. Επανάλαβε την αναζήτηση.');
        $billing['company_name'] = trim((string)(($registry['name'] ?? '') ?: ($registry['trade_name'] ?? '')));
        $billing['tax_office'] = trim((string)(($registry['doy'] ?? '') ?: ($registry['doy_code'] ?? '')));
        $billing['billing_address'] = trim(($registry['street'] ?? '') . ' ' . ($registry['street_no'] ?? ''));
        $billing['billing_city'] = trim((string)($registry['city'] ?? ''));
        $billing['billing_postcode'] = trim((string)($registry['postal_code'] ?? ''));
        $billing = wn_guest_customer_billing($billing);
        $source = 'aade';
    }
    if ($clientId !== null) {
        $query = $pdo->prepare("SELECT id,name,email FROM users WHERE id=? AND role='client' AND status='active'" . wn_guest_live_lock_suffix($pdo));
        $query->execute([$clientId]);
        $client = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($client) || (wn_guest_live_test_mode() && !str_ends_with(strtolower($client['email']), '@example.invalid'))) {
            throw new RuntimeException('Ο επιλεγμένος πελάτης δεν είναι ενεργός ή δεν είναι διαθέσιμος.');
        }
        $input['customer_name'] = $client['name'];
        $input['customer_email'] = $client['email'];
    }
    if ($billing['company_name'] !== '') $input['customer_name'] = $billing['company_name'];
    $hasBilling = count(array_filter($billing, static fn(string $value): bool => $value !== '')) > 0;
    $snapshot = $clientId === null && !$hasBilling && $method === 'online' ? null
        : json_encode(['client_id' => $clientId, 'billing' => $billing, 'source' => $source, 'payment_method' => $method], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($snapshot !== null && !wn_guest_customer_storage_ready($pdo)) {
        throw new RuntimeException('Εγκατάστησε πρώτα την επέκταση στοιχείων πελάτη, αφού πάρεις backup.');
    }
    if ($method === 'cash') {
        require_once __DIR__ . '/offer-cash.php';
        if (!wn_offer_cash_ready($pdo)) throw new RuntimeException('Εγκατάστησε πρώτα την επέκταση μετρητών.');
    }

    return [$input, $snapshot];
}

function wn_guest_offer_is_cash(array $offer): bool
{
    return (wn_guest_customer_snapshot($offer)['payment_method'] ?? 'online') === 'cash';
}

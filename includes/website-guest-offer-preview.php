<?php
declare(strict_types=1);
require_once __DIR__ . '/website-guest-offer-validation.php';

function wn_guest_offer_preview_amount_minor(mixed $value): ?int
{
    return wn_guest_offer_amount_minor($value);
}

function wn_guest_offer_preview_today(): string
{
    return wn_guest_offer_today();
}

function wn_guest_offer_preview_fixed_deposit_enabled(): bool
{
    return getenv('WN_GUEST_WEBSITE_OFFER_PREVIEW') === 'yes'
        && getenv('WN_GUEST_FLOW_V2') === 'yes'
        && strtolower((string)($_SERVER['HTTP_HOST'] ?? '')) === 'staging-portal.webnexus.gr';
}

function wn_guest_offer_preview_half_deposit(int $totalMinor): int
{
    if ($totalMinor < 0 || $totalMinor > 999999999) {
        throw new InvalidArgumentException('Μη έγκυρο ποσό κατασκευής.');
    }
    return intdiv($totalMinor + 1, 2);
}

function wn_guest_offer_preview_monthly_payment_enabled(): bool
{
    return wn_guest_offer_preview_fixed_deposit_enabled()
        && getenv('WN_GUEST_MONTHLY_FIRST_PAYMENT') === 'yes';
}

function wn_guest_offer_preview_due_minor(array $offer): int
{
    if ($offer['initial_month_minor'] === null) return (int)$offer['deposit_minor'];
    if ($offer['offer_category'] !== 'SaaS' || $offer['construction_minor'] !== null
        || $offer['monthly_minor'] === null || (int)$offer['monthly_minor'] < 1
        || (int)$offer['initial_month_minor'] !== (int)$offer['monthly_minor']
        || (int)$offer['total_minor'] !== 0 || (int)$offer['deposit_minor'] !== 0) {
        throw new RuntimeException('Οι όροι της δοκιμαστικής μηνιαίας συνδρομής δεν είναι έγκυροι.');
    }
    return (int)$offer['initial_month_minor'];
}

function wn_guest_offer_preview_require_monthly_processing(array $offer): void
{
    if ($offer['initial_month_minor'] !== null && (!wn_guest_offer_preview_fixed_deposit_enabled()
        || getenv('WN_GUEST_ORDER_SIMULATION') !== 'yes'
        || empty($_SERVER['HTTPS']) || strtolower((string)$_SERVER['HTTPS']) === 'off')) {
        throw new RuntimeException('Η δοκιμαστική πληρωμή μηνιαίας συνδρομής δεν είναι διαθέσιμη.');
    }
}

function wn_guest_offer_preview_validate(array $input): array
{
    return wn_guest_offer_validate_input(
        $input,
        wn_guest_offer_preview_fixed_deposit_enabled(),
        wn_guest_offer_preview_monthly_payment_enabled()
    );
}

function wn_guest_offer_preview_money(int $minor): string
{
    return number_format(intdiv($minor, 100), 0, ',', '.') . ',' . str_pad((string)($minor % 100), 2, '0', STR_PAD_LEFT);
}

function wn_guest_offer_preview_vat(int $grossMinor, int $rate): int
{
    return $rate === 24 ? intdiv($grossMinor * 24 + 62, 124) : 0;
}

function wn_guest_offer_preview_create(PDO $pdo, int $adminId, array $data, string $requestKey, string $token): int
{
    if ($adminId < 1 || !preg_match('/\A[a-f0-9]{64}\z/D', $requestKey) || !preg_match('/\A[a-f0-9]{64}\z/D', $token)) {
        throw new InvalidArgumentException('Μη έγκυρη δοκιμαστική προσφορά.');
    }
    $tokenHash = hash('sha256', $token);
    $query = $pdo->prepare('INSERT INTO wn_guest_website_offer_preview (request_key, token_hash, customer_name, customer_email, requested_subdomain, description, total_minor, deposit_minor, valid_until, created_by, construction_minor, monthly_minor, document_type, vat_rate, offer_category, initial_month_minor) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    try {
        $query->execute([$requestKey, $tokenHash, $data['customer_name'], $data['customer_email'], $data['requested_subdomain'], $data['description'], $data['total_minor'], $data['deposit_minor'], $data['valid_until'], $adminId, $data['construction_minor'], $data['monthly_minor'], $data['document_type'], $data['vat_rate'], $data['offer_category'], $data['initial_month_minor']]);
        return (int)$pdo->lastInsertId();
    } catch (PDOException $exception) {
        if ($exception->getCode() !== '23000') {
            throw $exception;
        }
        $query = $pdo->prepare('SELECT * FROM wn_guest_website_offer_preview WHERE request_key = ?');
        $query->execute([$requestKey]);
        $existing = $query->fetch(PDO::FETCH_ASSOC);
        if (!$existing || !hash_equals((string)$existing['token_hash'], $tokenHash) || (int)$existing['created_by'] !== $adminId) {
            throw $exception;
        }
        foreach (['customer_name', 'customer_email', 'requested_subdomain', 'description', 'total_minor', 'deposit_minor', 'valid_until', 'construction_minor', 'monthly_minor', 'document_type', 'vat_rate', 'offer_category', 'initial_month_minor'] as $key) {
            if (($existing[$key] === null) !== ($data[$key] === null) || (string)$existing[$key] !== (string)$data[$key]) {
                throw new RuntimeException('Η δοκιμαστική προσφορά έχει ήδη δημιουργηθεί με διαφορετικά στοιχεία.');
            }
        }
        return (int)$existing['id'];
    }
}

function wn_guest_offer_preview_load(PDO $pdo, string $token): ?array
{
    if (!preg_match('/\A[a-f0-9]{64}\z/D', $token)) {
        return null;
    }
    $query = $pdo->prepare('SELECT id, customer_name, customer_email, requested_subdomain, description, total_minor, deposit_minor, valid_until, status, accepted_at, construction_minor, monthly_minor, document_type, vat_rate, offer_category, initial_month_minor FROM wn_guest_website_offer_preview WHERE token_hash = ?');
    $query->execute([hash('sha256', $token)]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function wn_guest_offer_preview_accept(PDO $pdo, string $token): array
{
    if (!preg_match('/\A[a-f0-9]{64}\z/D', $token)) {
        throw new InvalidArgumentException('Η δοκιμαστική προσφορά δεν βρέθηκε.');
    }
    $query = $pdo->prepare("UPDATE wn_guest_website_offer_preview SET status = 'accepted', accepted_at = CURRENT_TIMESTAMP WHERE token_hash = ? AND status = 'offered' AND valid_until >= ?");
    $query->execute([hash('sha256', $token), wn_guest_offer_preview_today()]);
    $offer = wn_guest_offer_preview_load($pdo, $token);
    if ($offer === null || $offer['status'] !== 'accepted') {
        throw new RuntimeException('Η δοκιμαστική προσφορά δεν είναι διαθέσιμη για αποδοχή.');
    }
    return $offer;
}

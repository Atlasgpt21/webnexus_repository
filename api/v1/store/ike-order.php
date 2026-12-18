<?php
declare(strict_types=1);
require dirname(__DIR__, 3) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 3) . '/includes/wn-legal-acceptance.php';
require_once dirname(__DIR__, 3) . '/includes/live-order-authorization.php';
require_once dirname(__DIR__, 3) . '/includes/website-saas-draft.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');

$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
$allowedOrigins = ['https://webnexus.gr', 'https://www.webnexus.gr'];

function wn_ike_out(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Vary: Origin');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    if (!in_array($origin, $allowedOrigins, true)) wn_ike_out(403, ['ok' => false, 'error' => 'origin_not_allowed']);
    http_response_code(204);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST, OPTIONS');
    wn_ike_out(405, ['ok' => false, 'error' => 'method_not_allowed']);
}
if (!in_array($origin, $allowedOrigins, true)) {
    wn_ike_out(403, ['ok' => false, 'error' => 'origin_not_allowed']);
}
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 16384) {
    wn_ike_out(413, ['ok' => false, 'error' => 'request_too_large']);
}

function wn_ike_text(array $data, string $key, int $max = 190): string
{
    $value = $data[$key] ?? '';
    return is_string($value) ? mb_substr(trim($value), 0, $max, 'UTF-8') : '';
}

function wn_ike_rate_limited(PDO $pdo): bool
{
    $hash = hash('sha256', client_ip() . '|webnexus-ike-order');
    try {
        $pdo->beginTransaction();
        $query = $pdo->prepare('SELECT window_start, request_count FROM public_api_rate_limits WHERE ip_hash = ? FOR UPDATE');
        $query->execute([$hash]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $pdo->prepare('INSERT INTO public_api_rate_limits(ip_hash, window_start, request_count) VALUES(?, NOW(), 1)')
                ->execute([$hash]);
            $pdo->commit();
            return false;
        }
        $age = time() - (strtotime((string)$row['window_start']) ?: 0);
        if ($age >= 60) {
            $pdo->prepare('UPDATE public_api_rate_limits SET window_start = NOW(), request_count = 1 WHERE ip_hash = ?')
                ->execute([$hash]);
            $pdo->commit();
            return false;
        }
        if ((int)$row['request_count'] >= 6) {
            $pdo->rollBack();
            return true;
        }
        $pdo->prepare('UPDATE public_api_rate_limits SET request_count = request_count + 1 WHERE ip_hash = ?')
            ->execute([$hash]);
        $pdo->commit();
        return false;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('IKE order rate limiter unavailable: ' . get_class($exception));
        return true;
    }
}

if (wn_ike_rate_limited($pdo)) {
    header('Retry-After: 60');
    wn_ike_out(429, ['ok' => false, 'error' => 'rate_limited', 'message' => 'Παρακαλώ περιμένετε πριν δοκιμάσετε ξανά.']);
}

$raw = file_get_contents('php://input', false, null, 0, 16385);
if (!is_string($raw) || strlen($raw) > 16384) {
    wn_ike_out(413, ['ok' => false, 'error' => 'request_too_large']);
}
$data = json_decode($raw, true);
if (!is_array($data)) wn_ike_out(400, ['ok' => false, 'error' => 'invalid_json']);
if (($data['plan_slug'] ?? null) !== 'ike' || ($data['billing_months'] ?? null) !== 12) {
    wn_ike_out(422, ['ok' => false, 'error' => 'invalid_product']);
}
if (($data['customer_type'] ?? null) !== 'business' || ($data['document_type'] ?? null) !== 'invoice'
    || ($data['payment_method'] ?? null) !== 'card') {
    wn_ike_out(422, ['ok' => false, 'error' => 'invalid_checkout_options']);
}
if (($data['accept_terms'] ?? null) !== true || ($data['accept_privacy'] ?? null) !== true
    || ($data['accept_renewal'] ?? null) !== true) {
    wn_ike_out(422, ['ok' => false, 'error' => 'consent_required', 'message' => 'Απαιτείται αποδοχή των όρων, της πολιτικής απορρήτου και της χειροκίνητης ετήσιας ανανέωσης.']);
}

$uid = (int)($_SESSION['uid'] ?? 0);
$lastActivity = (int)($_SESSION['last_activity'] ?? 0);
$csrf = (string)($_SESSION['csrf'] ?? '');
$submittedCsrf = wn_ike_text($data, 'csrf_token', 128);
if ($uid < 1 || ($_SESSION['role'] ?? '') !== 'client' || !empty($_SESSION['preauth_uid'])
    || $lastActivity < 1 || time() - $lastActivity > 1800 || !touch_session($pdo, $uid)) {
    wn_ike_out(401, ['ok' => false, 'error' => 'verified_account_required', 'message' => 'Συνδεθείτε με επιβεβαιωμένο λογαριασμό WebNexus για να συνεχίσετε.']);
}
if ($csrf === '' || !hash_equals($csrf, $submittedCsrf)) {
    wn_ike_out(403, ['ok' => false, 'error' => 'csrf_failed', 'message' => 'Η συνεδρία έληξε. Ανανεώστε τη σελίδα και δοκιμάστε ξανά.']);
}
$accountQuery = $pdo->prepare("SELECT id, name, email FROM users WHERE id = ? AND role = 'client' AND status = 'active' LIMIT 1");
$accountQuery->execute([$uid]);
$account = $accountQuery->fetch(PDO::FETCH_ASSOC);
if (!$account) wn_ike_out(401, ['ok' => false, 'error' => 'verified_account_required']);

$subdomainInput = wn_ike_text($data, 'subdomain', 63);
try {
    $subdomain = wn_website_validate_requested_subdomain($subdomainInput);
} catch (InvalidArgumentException $exception) {
    wn_ike_out(422, ['ok' => false, 'error' => 'invalid_subdomain', 'message' => 'Επιλέξτε έγκυρο subdomain 3–40 χαρακτήρων που δεν είναι δεσμευμένο.']);
}
if ($subdomain === '') wn_ike_out(422, ['ok' => false, 'error' => 'invalid_subdomain', 'message' => 'Επιλέξτε έγκυρο subdomain 3–40 χαρακτήρων που δεν είναι δεσμευμένο.']);
$domain = $subdomain . '.webnexus.gr';
$email = strtolower(wn_ike_text($data, 'email', 190));
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !hash_equals(strtolower((string)$account['email']), $email)) {
    wn_ike_out(422, ['ok' => false, 'error' => 'account_email_mismatch', 'message' => 'Χρησιμοποιήστε το επιβεβαιωμένο email του λογαριασμού σας.']);
}

$taxId = preg_replace('/\D+/', '', wn_ike_text($data, 'tax_id', 20));
$company = wn_ike_text($data, 'company_name');
$taxOffice = wn_ike_text($data, 'tax_office', 120);
$legalForm = wn_ike_text($data, 'legal_form', 100);
$address = wn_ike_text($data, 'address');
$number = wn_ike_text($data, 'number', 40);
$city = wn_ike_text($data, 'city', 120);
$region = wn_ike_text($data, 'region', 120);
$postcode = wn_ike_text($data, 'postcode', 10);
$phone = wn_ike_text($data, 'phone', 50);
$aadeToken = wn_ike_text($data, 'aade_verification', 4096);
if (!preg_match('/^\d{9}$/D', $taxId) || $company === '' || $address === '' || $number === ''
    || $city === '' || !preg_match('/^\d{5}$/D', $postcode) || $phone === '') {
    wn_ike_out(422, ['ok' => false, 'error' => 'billing_fields_invalid', 'message' => 'Συμπληρώστε τα απαιτούμενα εταιρικά και στοιχεία επικοινωνίας.']);
}
if (!wn_aade_configured($pdo)) {
    wn_ike_out(503, ['ok' => false, 'error' => 'aade_unavailable', 'message' => 'Η επαλήθευση ΑΑΔΕ δεν είναι διαθέσιμη. Δεν δημιουργήθηκε παραγγελία.']);
}
[$aadeVerified, $aadeData] = wn_aade_verify_token($aadeToken, $taxId);
if (!$aadeVerified) {
    wn_ike_out(422, ['ok' => false, 'error' => 'aade_verification_required', 'message' => 'Επαληθεύστε ξανά το ΑΦΜ μέσω ΑΑΔΕ.']);
}
$company = wn_ike_text(['value' => (string)($aadeData['name'] ?? $company)], 'value') ?: $company;
$taxOffice = wn_ike_text(['value' => (string)($aadeData['doy'] ?? $taxOffice)], 'value', 120);
$address = wn_ike_text(['value' => (string)($aadeData['street'] ?? $address)], 'value') ?: $address;
$number = wn_ike_text(['value' => (string)($aadeData['street_no'] ?? $number)], 'value', 40);
$city = wn_ike_text(['value' => (string)($aadeData['city'] ?? $city)], 'value', 120) ?: $city;
$postcode = wn_ike_text(['value' => (string)($aadeData['postal_code'] ?? $postcode)], 'value', 10);
$legalForm = wn_ike_text(['value' => (string)($aadeData['legal_form'] ?? $legalForm)], 'value', 100);
if ($address === '' || $number === '' || $city === '' || !preg_match('/^\d{5}$/D', $postcode)) {
    wn_ike_out(422, ['ok' => false, 'error' => 'aade_address_incomplete', 'message' => 'Τα επαληθευμένα στοιχεία διεύθυνσης είναι ελλιπή. Επικοινωνήστε με την υποστήριξη.']);
}

$renewalConsentVersion = 'ike-manual-renewal-1';
$firstYearNetCents = 4900;
$firstYearVatCents = 1176;
$firstYearGrossCents = 6076;
$gross = number_format($firstYearGrossCents / 100, 2, '.', '');
$net = number_format($firstYearNetCents / 100, 2, '.', '');
$vat = number_format($firstYearVatCents / 100, 2, '.', '');
$region = mb_substr($region, 0, 120, 'UTF-8');

try {
    $existing = $pdo->prepare(
        "SELECT o.id, o.user_id, o.status, o.payment_status, d.tax_id
         FROM orders o
         JOIN order_items i ON i.order_id = o.id
         JOIN wn_ike_order_details d ON d.order_id = o.id
         WHERE o.order_source = 'wordpress_ike_store' AND i.reference = ?
           AND o.status NOT IN ('cancelled', 'failed')
         LIMIT 2"
    );
    $existing->execute([$domain]);
    $matches = $existing->fetchAll(PDO::FETCH_ASSOC);
    if (count($matches) > 1) throw new RuntimeException('duplicate_subdomain_records');
    if ($matches) {
        $match = $matches[0];
        if ((int)$match['user_id'] === $uid && $match['status'] === 'pending_payment'
            && $match['payment_status'] === 'unpaid' && hash_equals((string)$match['tax_id'], $taxId)) {
            $_SESSION['last_activity'] = time();
            wn_ike_out(200, [
                'ok' => true, 'order_id' => (int)$match['id'], 'order_type' => 'ike',
                'domain' => $domain, 'total' => (float)$gross, 'currency' => 'EUR',
                'payment_status' => 'unpaid', 'payment_url' => 'https://portal.webnexus.gr/customer-pay-order.php?order_id=' . (int)$match['id'],
                'message' => 'Η εκκρεμής παραγγελία σας ανακτήθηκε.'
            ]);
        }
        wn_ike_out(409, ['ok' => false, 'error' => 'subdomain_taken', 'message' => 'Το subdomain χρησιμοποιείται ήδη. Επιλέξτε άλλο.']);
    }

    $pdo->beginTransaction();
    $profileQuery = $pdo->prepare('SELECT user_id FROM customer_profiles WHERE user_id = ? FOR UPDATE');
    $profileQuery->execute([$uid]);
    $hasProfile = (bool)$profileQuery->fetchColumn();
    $profileFields = [
        'customer_type' => 'business', 'company_name' => $company, 'tax_id' => $taxId,
        'phone' => $phone, 'country_code' => 'GR', 'tax_country' => 'GR',
    ];
    foreach ([
        'tax_office' => $taxOffice, 'billing_address' => $address, 'billing_number' => $number,
        'billing_city' => $city, 'billing_postcode' => $postcode, 'address_line1' => trim($address . ' ' . $number),
        'city' => $city, 'state_province' => $region, 'region' => $region, 'postal_code' => $postcode,
    ] as $key => $value) {
        $column = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $column->execute(['customer_profiles', $key]);
        if ((int)$column->fetchColumn() === 1) $profileFields[$key] = $value;
    }
    if ($hasProfile) {
        $sets = [];
        $values = [];
        foreach ($profileFields as $key => $value) {
            $column = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
            $column->execute(['customer_profiles', $key]);
            if ((int)$column->fetchColumn() === 1) {
                $sets[] = '`' . $key . '` = ?';
                $values[] = $value;
            }
        }
        $values[] = $uid;
        $pdo->prepare('UPDATE customer_profiles SET ' . implode(', ', $sets) . ' WHERE user_id = ?')->execute($values);
    } else {
        $columns = ['user_id'];
        $values = [$uid];
        foreach ($profileFields as $key => $value) {
            $column = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
            $column->execute(['customer_profiles', $key]);
            if ((int)$column->fetchColumn() === 1) {
                $columns[] = '`' . $key . '`';
                $values[] = $value;
            }
        }
        $pdo->prepare('INSERT INTO customer_profiles(' . implode(', ', $columns) . ') VALUES(' . implode(', ', array_fill(0, count($columns), '?')) . ')')
            ->execute($values);
    }

    $pdo->prepare(
        "INSERT INTO orders(user_id, created_by, status, total, currency, payment_status, provisioning_status, order_source, created_at)
         VALUES(?, NULL, 'pending_payment', ?, 'EUR', 'unpaid', 'not_started', 'wordpress_ike_store', NOW())"
    )->execute([$uid, $gross]);
    $orderId = (int)$pdo->lastInsertId();
    $pdo->prepare(
        "INSERT INTO order_items(order_id, item_type, description, reference, quantity, unit_gross, unit_net, vat_pct, vat_amount,
         provider_cost, billing_type, billing_interval_months, pricing_mode, catalog_unit_gross)
         VALUES(?, 'hosting', ?, ?, 1, ?, ?, 24.00, ?, 0, 'recurring', 12, 'catalog', ?)"
    )->execute([
        $orderId, 'WebNexus IKE – Εταιρική Ιστοσελίδα (1ο έτος)', $domain, $gross, $net, $vat, $gross
    ]);

    $pdo->prepare(
        'INSERT INTO wn_ike_order_details(order_id, user_id, subdomain, company_name, tax_id, tax_office, legal_form,
         billing_address, billing_number, billing_city, billing_region, billing_postcode, country, aade_verified_at,
         renewal_consent_version, renewal_consent_accepted_at)
         VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'GR\', NOW(), ?, NOW())'
    )->execute([
        $orderId, $uid, $subdomain, $company, $taxId, $taxOffice, $legalForm,
        $address, $number, $city, $region, $postcode, $renewalConsentVersion
    ]);
    $pdo->prepare(
        "INSERT INTO wn_website_subdomain_attempts(order_id, subdomain, directory, expected_root, state, requested_by)
         VALUES(?, ?, ?, ?, 'pending_payment', ?)"
    )->execute([
        $orderId, $subdomain, 'websites/webnexus.gr/' . $subdomain,
        '/var/www/vhosts/webnexus.gr/subdomains/' . $subdomain, $uid
    ]);
    wn_legal_record($pdo, $orderId, $uid, 'wordpress_ike_store');
    WnLiveOrderAuthorization::authorizeIkeCheckout($pdo, $orderId);

    $meta = json_encode([
        'order_id' => $orderId, 'subdomain' => $domain, 'aade_verified' => true,
        'renewal_consent_version' => $renewalConsentVersion, 'gross_cents' => $firstYearGrossCents,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $pdo->prepare('INSERT INTO audit_log(user_id, event, ip, meta, created_at) VALUES(?, ?, ?, ?, NOW())')
        ->execute([$uid, 'store.wordpress.ike.order.created', client_ip(), $meta]);
    $pdo->commit();

    $_SESSION['last_activity'] = time();
    if (!isset($_SESSION['wn_checkout_order_grants']) || !is_array($_SESSION['wn_checkout_order_grants'])) {
        $_SESSION['wn_checkout_order_grants'] = [];
    }
    $_SESSION['wn_checkout_order_grants'][(string)$orderId] = ['user_id' => $uid, 'expires' => time() + 1800];
    foreach ($_SESSION['wn_checkout_order_grants'] as $grantId => $grant) {
        if (!is_array($grant) || (int)($grant['expires'] ?? 0) < time()) unset($_SESSION['wn_checkout_order_grants'][$grantId]);
    }

    wn_ike_out(201, [
        'ok' => true, 'order_id' => $orderId, 'order_type' => 'ike',
        'domain' => $domain, 'total' => (float)$gross, 'currency' => 'EUR',
        'payment_status' => 'unpaid',
        'payment_url' => 'https://portal.webnexus.gr/customer-pay-order.php?order_id=' . $orderId,
        'message' => 'Η παραγγελία δημιουργήθηκε. Συνεχίστε στην ασφαλή σελίδα πληρωμής.'
    ]);
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('IKE order creation failed: ' . get_class($exception));
    if ($exception instanceof PDOException && (string)$exception->getCode() === '23000') {
        wn_ike_out(409, ['ok' => false, 'error' => 'subdomain_taken', 'message' => 'Το subdomain μόλις δεσμεύτηκε. Επιλέξτε άλλο.']);
    }
    wn_ike_out(503, ['ok' => false, 'error' => 'order_creation_failed', 'message' => 'Η παραγγελία δεν δημιουργήθηκε. Δοκιμάστε ξανά ή επικοινωνήστε με την υποστήριξη.']);
}

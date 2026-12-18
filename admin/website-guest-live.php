<?php
declare(strict_types=1);
if (getenv('WN_GUEST_LIVE_ADMIN_ENABLED') !== 'yes') {
    http_response_code(404);
    exit('Not found.');
}
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/website-guest-live-outbox.php';
require_once __DIR__ . '/../includes/offer-cash.php';
require_once __DIR__ . '/../includes/website-delivery.php';
if (getenv('WN_GUEST_LIVE_BANK_ENABLED') === 'yes' || getenv('WN_GUEST_LIVE_LINK_ENABLED') === 'yes') {
    require_once __DIR__ . '/../includes/website-guest-live-link.php';
}
require_once __DIR__ . '/../includes/website-guest-live-smtp-config.php';
require_once __DIR__ . '/../includes/website-guest-live-mail-test.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: private, no-store, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

$fields = ['customer_name' => '', 'customer_email' => '', 'requested_subdomain' => '', 'construction_enabled' => '',
    'construction_amount' => '', 'monthly_enabled' => '', 'monthly_amount' => '', 'document_type' => 'receipt',
    'vat_enabled' => '', 'valid_until' => (new DateTimeImmutable(wn_guest_offer_today()))->modify('+30 days')->format('Y-m-d'),
    'existing_client_id' => '', 'tax_id' => '', 'company_name' => '', 'tax_office' => '', 'billing_address' => '',
    'billing_city' => '', 'billing_postcode' => '', 'wn_aade_token' => '', 'payment_method' => 'online'];
$requestKey = bin2hex(random_bytes(32));
$token = bin2hex(random_bytes(32));
$error = '';
try {
    wn_guest_live_require_enabled();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!verify_csrf()) {
            http_response_code(403);
            exit('Η συνεδρία έληξε. Ανανέωσε τη σελίδα.');
        }
        $action = $_POST['action'] ?? null;
        if ($action === 'install_customer_fields') {
            if (($_POST['backup_checked'] ?? '') !== '1') throw new RuntimeException('Πάρε backup βάσης πριν την εγκατάσταση.');
            wn_guest_live_lock_admin($pdo, (int)$_SESSION['uid']);
            if (!wn_guest_customer_storage_ready($pdo)) {
                $pdo->exec('ALTER TABLE wn_guest_live_offers ADD COLUMN customer_snapshot_json TEXT NULL');
            }
        } elseif ($action === 'install_cash') {
            if (($_POST['backup_checked'] ?? '') !== '1') throw new RuntimeException('Πάρε backup βάσης πριν την εγκατάσταση.');
            wn_guest_live_lock_admin($pdo, (int)$_SESSION['uid']);
            wn_offer_cash_install($pdo);
        } elseif ($action === 'install_delivery') {
            if (($_POST['backup_checked'] ?? '') !== '1') throw new RuntimeException('Πάρε backup βάσης πριν την εγκατάσταση.');
            wn_website_delivery_install($pdo, (int)$_SESSION['uid']);
        } elseif ($action === 'complete_delivery') {
            $orderId = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$orderId) throw new InvalidArgumentException('Μη έγκυρη παραγγελία.');
            wn_website_delivery_complete($pdo, (int)$_SESSION['uid'], $orderId, $_POST);
        } elseif ($action === 'cash_link') {
            $orderId = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $clientId = filter_var($_POST['client_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$orderId || !$clientId) throw new InvalidArgumentException('Επίλεξε παραγγελία και ενεργό πελάτη.');
            wn_offer_cash_guest_link($pdo, (int)$_SESSION['uid'], $orderId, $clientId);
        } elseif ($action === 'cash_balance_received') {
            $orderId = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$orderId) throw new InvalidArgumentException('Μη έγκυρη παραγγελία.');
            wn_offer_cash_guest_balance_receipt($pdo, (int)$_SESSION['uid'], $orderId, $_POST);
        } elseif ($action === 'create') {
            foreach ($fields as $field => $unused) $fields[$field] = is_string($_POST[$field] ?? null) ? $_POST[$field] : '';
            $requestKey = is_string($_POST['request_key'] ?? null) ? $_POST['request_key'] : '';
            $token = is_string($_POST['offer_token'] ?? null) ? $_POST['offer_token'] : '';
            wn_guest_live_offer_create($pdo, (int)$_SESSION['uid'], $fields, $requestKey, $token);
        } elseif ($action === 'test_mail') {
            $offerId = filter_var($_POST['offer_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$offerId) throw new InvalidArgumentException('Μη έγκυρη προσφορά.');
            wn_guest_live_mail_test_send($pdo, (int)$_SESSION['uid'], $offerId, wn_guest_live_smtp_config($pdo), 'wn_guest_offer_smtp_send');
        } elseif ($action === 'send') {
            if (wn_guest_live_test_mode() || getenv('WN_GUEST_LIVE_PUBLIC_ENABLED') !== 'yes') {
                throw new RuntimeException('Η πραγματική αποστολή δεν είναι διαθέσιμη σε αυτό το περιβάλλον.');
            }
            $offerId = filter_var($_POST['offer_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$offerId) throw new InvalidArgumentException('Μη έγκυρη προσφορά.');
            wn_guest_live_mail_send($pdo, (int)$_SESSION['uid'], $offerId, wn_guest_live_smtp_config($pdo), 'wn_guest_offer_smtp_send');
        } elseif ($action === 'reconcile_card') {
            if (getenv('WN_GUEST_LIVE_CARD_ENABLED') !== 'yes') throw new RuntimeException('Η συμφωνία κάρτας δεν είναι διαθέσιμη.');
            $orderId = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $providerId = is_string($_POST['provider_order_id'] ?? null) ? strtolower(trim($_POST['provider_order_id'])) : '';
            if (!$orderId) throw new InvalidArgumentException('Μη έγκυρη παραγγελία.');
            require_once __DIR__ . '/../includes/website-guest-live-card.php';
            if (wn_guest_live_test_mode()) require_once __DIR__ . '/../includes/website-guest-live-sandbox.php';
            else require_once __DIR__ . '/../includes/website-guest-live-revolut.php';
            $provider = wn_guest_live_test_mode() ? new WnGuestLiveSandbox() : new WnGuestLiveRevolut();
            wn_guest_live_card_reconcile($pdo, (int)$_SESSION['uid'], $orderId, $providerId, $provider);
        } elseif ($action === 'bank') {
            if (getenv('WN_GUEST_LIVE_BANK_ENABLED') !== 'yes') throw new RuntimeException('Η επιβεβαίωση κατάθεσης δεν είναι διαθέσιμη.');
            $orderId = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$orderId) throw new InvalidArgumentException('Μη έγκυρη παραγγελία.');
            wn_guest_live_bank_record($pdo, (int)$_SESSION['uid'], $orderId, $_POST);
        } elseif ($action === 'link') {
            if (getenv('WN_GUEST_LIVE_LINK_ENABLED') !== 'yes') throw new RuntimeException('Η σύνδεση πελάτη δεν είναι διαθέσιμη.');
            $orderId = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $clientId = filter_var($_POST['client_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$orderId || !$clientId) throw new InvalidArgumentException('Επίλεξε παραγγελία και ενεργό πελάτη.');
            if (wn_guest_live_test_mode()) require_once __DIR__ . '/../includes/website-guest-live-sandbox.php';
            else require_once __DIR__ . '/../includes/website-guest-live-revolut.php';
            $provider = wn_guest_live_test_mode() ? new WnGuestLiveSandbox() : new WnGuestLiveRevolut();
            wn_guest_live_link_client($pdo, (int)$_SESSION['uid'], $orderId, $clientId, $provider);
        } elseif ($action === 'activate_monthly') {
            if (getenv('WN_WEBSITE_MONTHLY_ENABLED') !== 'yes') throw new RuntimeException('Η ενεργοποίηση συνδρομής δεν είναι διαθέσιμη.');
            $orderId = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $start = is_string($_POST['service_start'] ?? null) ? $_POST['service_start'] : '';
            if (!$orderId || ($_POST['service_delivered'] ?? null) !== '1') {
                throw new InvalidArgumentException('Επιβεβαίωσε την παράδοση της ιστοσελίδας και την ημερομηνία έναρξης.');
            }
            require_once __DIR__ . '/../includes/website-monthly-periods.php';
            wn_website_monthly_activate($pdo, (int)$_SESSION['uid'], $orderId, $start, new DateTimeImmutable('now'));
        } else {
            throw new InvalidArgumentException('Μη έγκυρη ενέργεια.');
        }
        header('Location: /admin/website-guest-live.php?done=1', true, 303);
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        header('Allow: GET, POST');
        http_response_code(405);
        exit('Μη διαθέσιμη μέθοδος.');
    }
    $portalOrderId = null;
    if (isset($_GET['portal_order_id'])) {
        $portalOrderId = filter_var($_GET['portal_order_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$portalOrderId) throw new InvalidArgumentException('Μη έγκυρη παραγγελία portal.');
    }
    $monthlyEnabled = getenv('WN_WEBSITE_MONTHLY_ENABLED') === 'yes';
    $monthlyFields = $monthlyEnabled ? 's.service_start AS monthly_start, s.status AS monthly_status' : 'NULL AS monthly_start, NULL AS monthly_status';
    $monthlyJoin = $monthlyEnabled ? ' LEFT JOIN wn_website_monthly_subscriptions s ON s.guest_order_id = o.id' : '';
    $deliveryReady = wn_website_delivery_ready($pdo);
    $deliveries = [];
    $customerStorageReady = wn_guest_customer_storage_ready($pdo);
    $cashStorageReady = wn_offer_cash_ready($pdo);
    $cashBalanceStorageReady = wn_offer_cash_balance_storage_ready($pdo);
    $customerField = $customerStorageReady ? 'f.customer_snapshot_json' : 'NULL AS customer_snapshot_json';
    $balanceReceiptFields = $cashBalanceStorageReady
        ? 'br.guest_order_id AS balance_cash_guest_order_id, br.initial_portal_order_id AS balance_cash_initial_portal_order_id, br.balance_portal_order_id AS balance_cash_portal_order_id, br.amount_minor AS balance_cash_amount_minor, br.receipt_reference AS balance_cash_reference, br.received_on AS balance_cash_received_on, bo.user_id AS balance_cash_user_id, bo.total AS balance_cash_order_total, bo.currency AS balance_cash_order_currency, bo.status AS balance_cash_order_status, bo.payment_status AS balance_cash_order_payment_status, bo.order_source AS balance_cash_order_source, bp.gateway_reference AS balance_cash_gateway_reference, bp.amount AS balance_cash_payment_amount, bp.currency AS balance_cash_payment_currency, bp.status AS balance_cash_payment_status, bp.mode AS balance_cash_payment_mode'
        : 'NULL AS balance_cash_guest_order_id, NULL AS balance_cash_initial_portal_order_id, NULL AS balance_cash_portal_order_id, NULL AS balance_cash_amount_minor, NULL AS balance_cash_reference, NULL AS balance_cash_received_on, NULL AS balance_cash_user_id, NULL AS balance_cash_order_total, NULL AS balance_cash_order_currency, NULL AS balance_cash_order_status, NULL AS balance_cash_order_payment_status, NULL AS balance_cash_order_source, NULL AS balance_cash_gateway_reference, NULL AS balance_cash_payment_amount, NULL AS balance_cash_payment_currency, NULL AS balance_cash_payment_status, NULL AS balance_cash_payment_mode';
    $balanceReceiptJoin = $cashBalanceStorageReady
        ? ' LEFT JOIN wn_guest_live_balance_cash_receipts br ON br.guest_order_id = o.id LEFT JOIN orders bo ON bo.id = br.balance_portal_order_id LEFT JOIN payments bp ON bp.order_id = bo.id AND bp.gateway = \'cash\' AND bp.gateway_reference = ' . ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? "CONCAT('WN-CASH-guest-balance-', br.guest_order_id)" : "'WN-CASH-guest-balance-' || CAST(br.guest_order_id AS TEXT)")
        : '';
    $offerSql = 'SELECT f.id, ' . $customerField . ', f.customer_name, f.customer_email, f.requested_subdomain, f.valid_until, f.status, f.total_minor, f.deposit_minor, f.initial_month_minor, f.monthly_minor, q.state AS mail_state, o.id AS order_id, o.due_minor, o.status AS order_status, l.client_id, l.portal_order_id, a.state AS card_state, a.reference AS card_reference, a.provider_order_id AS card_provider_id, b.bank_reference, b.credited_on, b.evidence AS bank_evidence, ' . $balanceReceiptFields . ', ' . $monthlyFields . ' FROM wn_guest_live_offers f JOIN wn_guest_live_mail_outbox q ON q.offer_id = f.id LEFT JOIN wn_guest_live_orders o ON o.offer_id = f.id LEFT JOIN wn_guest_live_client_links l ON l.order_id = o.id LEFT JOIN wn_guest_live_card_attempts a ON a.order_id = o.id LEFT JOIN wn_guest_live_bank_credits b ON b.order_id = o.id' . $balanceReceiptJoin . $monthlyJoin;
    $query = $pdo->prepare($offerSql . ($portalOrderId === null ? '' : ' WHERE l.portal_order_id = ?') . ' ORDER BY f.id DESC LIMIT 100');
    $query->execute($portalOrderId === null ? [] : [$portalOrderId]);
    $offers = $query->fetchAll(PDO::FETCH_ASSOC);
    $deliveryIds = array_values(array_filter(array_column($offers, 'order_id'), static fn($id): bool => $id !== null));
    if ($deliveryReady && $deliveryIds !== []) {
        $query = $pdo->prepare('SELECT guest_order_id,delivered_on,evidence FROM wn_website_deliveries WHERE guest_order_id IN (' . implode(',', array_fill(0, count($deliveryIds), '?')) . ')');
        $query->execute($deliveryIds);
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $delivery) $deliveries[(int)$delivery['guest_order_id']] = $delivery;
    }
    if ($portalOrderId !== null && $offers === []) throw new RuntimeException('Η συνδεδεμένη προσφορά δεν βρέθηκε.');
    $testMail = wn_guest_live_test_mode() && getenv('WN_GUEST_LIVE_TEST_MAIL_ENABLED') === 'yes'
        ? $pdo->query('SELECT offer_id, state FROM wn_guest_live_mail_test_once WHERE singleton_id = 1')->fetch(PDO::FETCH_ASSOC)
        : false;
    $clients = wn_guest_customer_list($pdo);
} catch (PDOException $exception) {
    error_log('Guest live admin storage failure: ' . get_class($exception));
    http_response_code(503);
    exit('Η διαχείριση προσφορών δεν είναι προσωρινά διαθέσιμη.');
} catch (InvalidArgumentException | RuntimeException $exception) {
    http_response_code(422);
    $error = $exception->getMessage();
    $offers = [];
    $deliveryReady = wn_website_delivery_ready($pdo);
    $deliveries = [];
    $clients = wn_guest_customer_list($pdo);
    $customerStorageReady = wn_guest_customer_storage_ready($pdo);
    $cashStorageReady = wn_offer_cash_ready($pdo);
    $cashBalanceStorageReady = wn_offer_cash_balance_storage_ready($pdo);
}
?><!doctype html>
<html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title>Προσφορές ιστοσελίδας | WebNexus</title>
<link rel="stylesheet" href="/assets/css/customer-billing.css">
<link rel="stylesheet" href="/assets/css/website-guest-admin.css">
<link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body class="guest-admin">
<?php require __DIR__ . '/../includes/admin-sidebar-r22.php'; ?><main>
<div class="top"><div class="brand">Web<span>Nexus</span><small>BUSINESS PLATFORM</small></div><a class="guest-back" href="/admin/">← Διαχείριση</a></div>
<header class="guest-hero">
<div><span class="guest-eyebrow">WEBNEXUS · SAAS</span><h1>Προσφορές ιστοσελίδας</h1>
<p>Δημιούργησε μια εξατομικευμένη προσφορά για την ιστοσελίδα και τη συνδρομή του πελάτη σου.</p></div>
<div class="guest-hero-note"><span>ΡΟΗ ΠΡΟΣΦΟΡΑΣ</span><strong>Από την προσφορά<br>στην αποδοχή</strong><p>Όλα τα στοιχεία συγκεντρωμένα σε ένα σημείο.</p></div>
</header>
<?php if (getenv('WN_WEBSITE_MONTHLY_ENABLED') === 'yes'): ?><p><a href="/admin/website-monthly-review.php">Έλεγχος μηνιαίων περιόδων</a></p><?php endif; ?>
<?php if (wn_guest_live_test_mode()): ?><p>Δοκιμαστικό περιβάλλον: μόνο συνθετικές προσφορές, χωρίς πραγματική χρέωση. Η ξεχωριστή δοκιμή email, όταν ενεργοποιηθεί, αποστέλλει ένα πραγματικό μήνυμα στον ρυθμισμένο παραλήπτη.</p><?php endif; ?>
<?php if ($error !== ''): ?><div class="status err" role="alert"><?=e($error)?></div><?php endif; ?>
<?php if (isset($_GET['done']) && $error === ''): ?><div class="status ok">Η ενέργεια ολοκληρώθηκε.</div><?php endif; ?>
<?php if (!empty($testMail)): ?>
<?php if ($testMail['state'] === 'smtp_accepted'): ?><p>Το δοκιμαστικό email έγινε δεκτό από τον SMTP server. Έλεγξε το mailbox για την παράδοση.</p>
<?php else: ?><p role="alert">Η δοκιμή email χρειάζεται χειροκίνητο έλεγχο. Μην επιχειρήσεις επανάληψη.</p><?php endif; ?>
<?php endif; ?>
<details class="guest-create-disclosure"><summary class="guest-create-toggle"><span>＋ Νέα προσφορά</span><small>Άνοιγμα φόρμας καταχώρισης</small></summary>
<section class="card guest-create"><div class="guest-section-head"><div><span class="guest-kicker">ΝΕΑ ΚΑΤΑΧΩΡΙΣΗ</span><h2>Νέα προσφορά</h2><p>Συμπλήρωσε τα στοιχεία και τις υπηρεσίες της προσφοράς.</p></div><span class="guest-step">01 / ΠΡΟΣΦΟΡΑ</span></div>
<?php if (!$cashStorageReady): ?><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="install_cash">
<p>Επέκταση πληρωμών μετρητών για προσφορές ιστοσελίδας και Quotes. Δεν εισπράττει ούτε καταχωρίζει πληρωμή.</p>
<label><input type="checkbox" name="backup_checked" value="1" required> Έχω backup βάσης.</label><button>Εγκατάσταση επέκτασης μετρητών</button></form><?php endif; ?>
<?php if (!$customerStorageReady): ?><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="install_customer_fields">
<p>Η επιλογή υπάρχοντος πελάτη και η αποθήκευση στοιχείων ΑΑΔΕ χρειάζονται την επέκταση αποθήκευσης. Οι παλιές προσφορές δεν αλλάζουν.</p>
<label><input type="checkbox" name="backup_checked" value="1" required> Έχω backup βάσης και εγκρίνω την προσθήκη του πεδίου στοιχείων προσφοράς.</label><button>Εγκατάσταση επέκτασης πελάτη</button></form><?php endif; ?>
<form method="post" class="guest-form"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="create">
<input type="hidden" name="request_key" value="<?=e($requestKey)?>"><input type="hidden" name="offer_token" value="<?=e($token)?>">
<div class="guest-group-title"><span>01</span><div><h3>Στοιχεία πελάτη</h3><p>Τα στοιχεία που θα εμφανίζονται στην προσφορά.</p></div></div>
<div class="guest-grid">
<label class="guest-full">Τρόπος πληρωμής <select name="payment_method"><option value="online" <?=$fields['payment_method'] === 'online' ? 'selected' : ''?>>Κάρτα / τραπεζική κατάθεση</option>
<option value="cash" <?=$fields['payment_method'] === 'cash' ? 'selected' : ''?> <?=$customerStorageReady && $cashStorageReady ? '' : 'disabled'?>>Μετρητά — αποδοχή χρέωσης και έναρξη υλοποίησης χωρίς online πληρωμή</option></select></label>
<label class="guest-full">Υπάρχων πελάτης <select name="existing_client_id" <?=$customerStorageReady ? '' : 'disabled'?>>
<option value="">Νέος / μη καταχωρισμένος πελάτης</option>
<?php foreach ($clients as $client): ?><option value="<?=(int)$client['id']?>" <?=$fields['existing_client_id'] === (string)$client['id'] ? 'selected' : ''?>
data-name="<?=e($client['name'])?>" data-email="<?=e($client['email'])?>" data-company="<?=e((string)$client['company_name'])?>"
data-tax="<?=e((string)$client['tax_id'])?>" data-office="<?=e((string)$client['tax_office'])?>" data-address="<?=e(trim(($client['billing_address'] ?? '') . ' ' . ($client['billing_number'] ?? '')))?>"
data-city="<?=e((string)$client['billing_city'])?>" data-postcode="<?=e((string)$client['billing_postcode'])?>"><?=e($client['name'] . ' · ' . $client['email'] . ' · #' . $client['id'])?></option><?php endforeach; ?>
</select><small>Για υπάρχοντα πελάτη χρησιμοποιείται το email του λογαριασμού. Η καρτέλα του δεν τροποποιείται.</small></label>
<label>Όνομα πελάτη <input name="customer_name" maxlength="160" required autocomplete="name" value="<?=e($fields['customer_name'])?>"></label>
<label>Email <input type="email" name="customer_email" maxlength="254" required autocomplete="email" value="<?=e($fields['customer_email'])?>"></label>
<label class="guest-full">Επιθυμητό subdomain <span class="guest-domain"><input name="requested_subdomain" required maxlength="40" autocapitalize="none" spellcheck="false" value="<?=e($fields['requested_subdomain'])?>"><span>.webnexus.gr</span></span><small>Η διαθεσιμότητα δεν ελέγχεται ούτε δεσμεύεται αυτόματα.</small></label>
</div>
<fieldset <?=$customerStorageReady ? '' : 'disabled'?>><legend>Στοιχεία τιμολόγησης προσφοράς / ΑΑΔΕ</legend>
<p>Αποθηκεύονται μόνο στην προσφορά και στο PDF, όχι στην καρτέλα πελάτη. Η άντληση ΑΑΔΕ δεν παρέχει email.</p>
<div class="guest-grid">
<label>ΑΦΜ <input name="tax_id" inputmode="numeric" pattern="[0-9]{9}" maxlength="9" value="<?=e($fields['tax_id'])?>"></label>
<div><button type="button" data-guest-aade>Άντληση από ΑΑΔΕ</button><p role="status" aria-live="polite" data-guest-aade-status></p></div>
<?php foreach (['company_name' => 'Επωνυμία', 'tax_office' => 'ΔΟΥ', 'billing_address' => 'Διεύθυνση', 'billing_city' => 'Πόλη', 'billing_postcode' => 'ΤΚ'] as $field => $label): ?>
<label><?=e($label)?> <input name="<?=e($field)?>" value="<?=e($fields[$field])?>" maxlength="<?=$field === 'billing_address' ? 250 : ($field === 'billing_city' ? 120 : ($field === 'billing_postcode' ? 20 : 160))?>"></label>
<?php endforeach; ?></div><input type="hidden" name="wn_aade_token" value="<?=e($fields['wn_aade_token'])?>"></fieldset>
<div class="guest-group-title"><span>02</span><div><h3>Υπηρεσίες &amp; χρέωση</h3><p>Επίλεξε τις υπηρεσίες και όρισε το αντίστοιχο ποσό.</p></div></div>
<div class="guest-services">
<div class="guest-service"><label class="guest-switch"><input type="checkbox" name="construction_enabled" value="yes" <?=$fields['construction_enabled'] === 'yes' ? 'checked' : ''?>><span><strong>Κατασκευή</strong><small>Εφάπαξ κόστος δημιουργίας</small></span></label>
<label class="guest-amount">Ποσό κατασκευής (€) <input name="construction_amount" inputmode="decimal" value="<?=e($fields['construction_amount'])?>"></label></div>
<div class="guest-service"><label class="guest-switch"><input type="checkbox" name="monthly_enabled" value="yes" <?=$fields['monthly_enabled'] === 'yes' ? 'checked' : ''?>><span><strong>Μηνιαία συνδρομή</strong><small>Συμφωνημένη μηνιαία χρέωση</small></span></label>
<label class="guest-amount">Μηνιαίο ποσό (€) <input name="monthly_amount" inputmode="decimal" value="<?=e($fields['monthly_amount'])?>"></label></div>
</div>
<p class="guest-info">Η προκαταβολή κατασκευής είναι 50%. Μόνο μηνιαία συνδρομή: μηδενική προκαταβολή και ολόκληρος ο πρώτος μήνας.</p>
<div class="guest-group-title"><span>03</span><div><h3>Παραστατικό &amp; ισχύς</h3><p>Ολοκλήρωσε τους όρους της προσφοράς.</p></div></div>
<div class="guest-grid">
<label>Παραστατικό <select name="document_type"><option value="receipt" <?=$fields['document_type'] === 'receipt' ? 'selected' : ''?>>Απόδειξη</option><option value="invoice" <?=$fields['document_type'] === 'invoice' ? 'selected' : ''?>>Τιμολόγιο</option></select></label>
<label>Ισχύει έως <input type="date" name="valid_until" required value="<?=e($fields['valid_until'])?>"></label>
<label class="guest-switch guest-vat guest-full"><input type="checkbox" name="vat_enabled" value="yes" <?=$fields['vat_enabled'] === 'yes' ? 'checked' : ''?>><span><strong>Περιλαμβάνεται ΦΠΑ 24%</strong><small>Επίλεξέ το όταν τα ποσά περιλαμβάνουν ΦΠΑ.</small></span></label>
</div>
<div class="guest-form-footer"><p>Η δημιουργία δεν αποστέλλει αυτόματα email.</p><button type="submit">Δημιουργία προσφοράς και PDF <span aria-hidden="true">→</span></button></div></form></section>
</details>
<?php foreach ($offers as $offer):
    $balanceMinor = max(0, (int)$offer['total_minor'] - (int)$offer['deposit_minor']);
    $balanceReceiptPresent = $offer['balance_cash_guest_order_id'] !== null;
    $balanceReceiptValid = false;
    if ($balanceReceiptPresent) {
        $balancePaymentAmount = is_string($offer['balance_cash_payment_amount'] ?? null)
            ? wn_guest_offer_amount_minor($offer['balance_cash_payment_amount']) : null;
        $balanceOrderAmount = is_string($offer['balance_cash_order_total'] ?? null)
            ? wn_guest_offer_amount_minor($offer['balance_cash_order_total']) : null;
        $balanceReceiptValid = (int)$offer['balance_cash_guest_order_id'] === (int)$offer['order_id']
            && (int)$offer['balance_cash_initial_portal_order_id'] === (int)$offer['portal_order_id']
            && (int)$offer['balance_cash_amount_minor'] === $balanceMinor
            && (int)$offer['balance_cash_user_id'] === (int)$offer['client_id']
            && (int)$offer['balance_cash_portal_order_id'] > 0
            && $balanceOrderAmount === $balanceMinor && $offer['balance_cash_order_currency'] === 'EUR'
            && $offer['balance_cash_order_status'] === 'completed' && $offer['balance_cash_order_payment_status'] === 'paid'
            && $offer['balance_cash_order_source'] === (wn_guest_live_test_mode() ? 'guest_offer_test' : 'guest_offer_balance')
            && $offer['balance_cash_gateway_reference'] === 'WN-CASH-guest-balance-' . (int)$offer['order_id']
            && $balancePaymentAmount === $balanceMinor && $offer['balance_cash_payment_currency'] === 'EUR'
            && $offer['balance_cash_payment_status'] === 'paid' && $offer['balance_cash_payment_mode'] === 'manual';
    }
?>
<section class="guest-offer-card">
<header class="guest-offer-overview">
<div class="guest-offer-heading"><span class="guest-offer-number">ΠΡΟΣΦΟΡΑ #<?=(int)$offer['id']?></span>
<h2><?=e((string)$offer['customer_name'])?></h2>
<p><?=e((string)$offer['requested_subdomain'])?>.webnexus.gr · <?=e((string)$offer['customer_email'])?></p></div>
<div class="guest-offer-status"><span><?=e((string)$offer['status'])?></span>
<span><?=e($offer['order_status'] === null ? 'Χωρίς παραγγελία' : (string)$offer['order_status'])?></span>
<?php if ($balanceMinor > 0): ?><span class="<?=$balanceReceiptValid ? 'guest-balance-state is-paid' : 'guest-balance-state'?>"><?=$balanceReceiptValid ? 'Υπόλοιπο εξοφλημένο' : 'Υπόλοιπο προς εξόφληση'?></span><?php endif; ?>
<?php if (isset($deliveries[(int)$offer['order_id']])): ?><span>Παραδόθηκε <?=e((string)$deliveries[(int)$offer['order_id']]['delivered_on'])?></span><?php endif; ?>
</div>
<div class="guest-offer-value"><strong><?=e(wn_guest_offer_preview_money((int)$offer['total_minor']))?> €</strong>
<span>Αρχική χρέωση <?=e(wn_guest_offer_preview_money((int)$offer['due_minor']))?> €</span>
<span>Υπόλοιπο <?=e(wn_guest_offer_preview_money($balanceMinor))?> €</span></div>
</header>
<details class="guest-offer-details"><summary>Προβολή στοιχείων και ενεργειών</summary><div class="guest-offer-body">
<?php $customerSnapshot = wn_guest_customer_snapshot($offer); if ($customerSnapshot !== null): ?>
<details><summary>Στοιχεία πελάτη προσφοράς<?=$customerSnapshot['client_id'] !== null ? ' · #' . (int)$customerSnapshot['client_id'] : ''?></summary><dl>
<?php foreach (['company_name' => 'Επωνυμία', 'tax_id' => 'ΑΦΜ', 'tax_office' => 'ΔΟΥ', 'billing_address' => 'Διεύθυνση', 'billing_city' => 'Πόλη', 'billing_postcode' => 'ΤΚ'] as $field => $label): ?>
<dt><?=e($label)?></dt><dd><?=e($customerSnapshot['billing'][$field] ?? '')?></dd><?php endforeach; ?></dl></details><?php endif; ?>
<p><?=e((string)$offer['customer_email'])?> · <?=e((string)$offer['requested_subdomain'])?>.webnexus.gr · Ισχύει έως <?=e((string)$offer['valid_until'])?><br>
Κατάσταση προσφοράς: <?=e((string)$offer['status'])?> · Email: <?=e((string)$offer['mail_state'])?></p>
<?php if ($offer['mail_state'] === 'ready' && !wn_guest_live_test_mode() && getenv('WN_GUEST_LIVE_MAIL_SEND') === 'yes'): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="send">
<input type="hidden" name="offer_id" value="<?=(int)$offer['id']?>"><button type="submit">Αποστολή προσφοράς</button></form>
<?php elseif ($offer['mail_state'] === 'ready' && wn_guest_live_test_mode() && getenv('WN_GUEST_LIVE_TEST_MAIL_ENABLED') === 'yes' && empty($testMail)): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="test_mail">
<input type="hidden" name="offer_id" value="<?=(int)$offer['id']?>"><button type="submit">Μοναδική νέα δοκιμή email</button></form>
<?php elseif (in_array($offer['mail_state'], ['processing', 'uncertain'], true)): ?><p>Η αποστολή χρειάζεται έλεγχο. Μην επιχειρήσεις επανάληψη.</p><?php endif; ?>
<?php if ($offer['order_id'] !== null): ?>
<p>Παραγγελία #<?=(int)$offer['order_id']?> · Αρχικό ποσό <?=e(wn_guest_offer_preview_money((int)$offer['due_minor']))?> € · <?=e((string)$offer['order_status'])?><br>
Υπόλοιπο κατασκευής εκτός αρχικής πληρωμής: <?=e(wn_guest_offer_preview_money((int)$offer['total_minor'] - (int)$offer['deposit_minor']))?> €</p>
<?php if ($offer['bank_reference'] !== null): ?>
<p>Τραπεζική πίστωση: <?=e((string)$offer['bank_reference'])?> · <?=e((string)$offer['credited_on'])?><br>
Τεκμηρίωση: <?=e((string)$offer['bank_evidence'])?></p>
<?php endif; ?>
<?php if ($offer['card_state'] !== null): ?>
<p>Προσπάθεια κάρτας: <?=e((string)$offer['card_state'])?> · Αναφορά παρόχου: <?=e((string)$offer['card_reference'])?>
<?php if ($offer['card_provider_id'] !== null): ?><br>Κωδικός πληρωμής: <?=e((string)$offer['card_provider_id'])?><?php endif; ?></p>
<?php if ($offer['order_status'] === 'awaiting_payment' && in_array($offer['card_state'], ['requesting', 'review', 'provider_created'], true) && getenv('WN_GUEST_LIVE_CARD_ENABLED') === 'yes'): ?>
<p>Αν η προσπάθεια χρειάζεται έλεγχο, βρες στον πάροχο τον κωδικό πληρωμής με την παραπάνω αναφορά. Μην δημιουργήσεις δεύτερη πληρωμή.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="reconcile_card">
<input type="hidden" name="order_id" value="<?=(int)$offer['order_id']?>">
<label>Κωδικός πληρωμής παρόχου <input name="provider_order_id" required maxlength="36" value="<?=e((string)($offer['card_provider_id'] ?? ''))?>"></label>
<button type="submit">Έλεγχος στον πάροχο</button></form>
<?php endif; endif; ?>
<?php if ($offer['order_status'] === 'awaiting_payment' && !wn_guest_offer_is_cash($offer) && $offer['card_state'] === null && getenv('WN_GUEST_LIVE_BANK_ENABLED') === 'yes'): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="bank">
<input type="hidden" name="order_id" value="<?=(int)$offer['order_id']?>">
<p><label>Πραγματικό τραπεζικό αναγνωριστικό <input name="bank_reference" required maxlength="190"></label></p>
<p><label>Ποσό € <input name="amount" required inputmode="decimal" value="<?=e(wn_guest_live_portal_money((int)$offer['due_minor']))?>"></label>
<label>Ημερομηνία πίστωσης <input type="date" name="credited_on" required value="<?=e(date('Y-m-d'))?>"></label></p>
<p><label>Τεκμηρίωση <textarea name="evidence" required minlength="20" maxlength="2000"></textarea></label></p>
<p><label><input type="checkbox" name="credited_checked" value="1" required> Επιβεβαιώνω ότι είδα την πίστωση στην τράπεζα.</label></p>
<button type="submit">Χειροκίνητη επιβεβαίωση κατάθεσης</button></form>
<?php endif; ?>
<?php if (wn_guest_offer_is_cash($offer)): ?>
<?php if ($offer['order_status'] === 'cash_confirmed'): ?>
<p>Η αρχική είσπραξη μετρητών έχει επιβεβαιωθεί. Δεν σημαίνει αυτόματη εξόφληση του υπόλοιπου κατασκευής.</p>
<?php else: ?><p>Μετρητά: η αποδοχή δεν αποτελεί είσπραξη. Η αρχική χρέωση παραμένει ανεξόφλητη μέχρι επιβεβαίωση.</p><?php endif; ?>
<?php if ($offer['client_id'] === null && $offer['order_status'] === 'cash_pending'): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="cash_link"><input type="hidden" name="order_id" value="<?=(int)$offer['order_id']?>">
<label>Σύνδεση για ανεξόφλητη υλοποίηση <select name="client_id" required><option value="">Επίλεξε ενεργό πελάτη</option>
<?php foreach ($clients as $client): ?><option value="<?=(int)$client['id']?>"><?=e($client['name'] . ' · ' . $client['email'])?></option><?php endforeach; ?>
</select></label><button>Δημιουργία ανεξόφλητης παραγγελίας για υλοποίηση</button></form>
<?php elseif ($offer['portal_order_id'] !== null): ?><p><a href="/admin/offer-cash.php?type=guest&amp;id=<?=(int)$offer['order_id']?>">Καταγραφή πραγματικής είσπραξης μετρητών</a></p>
<?php endif; endif; ?>
<?php if ($offer['order_status'] === 'cash_confirmed' && $balanceMinor > 0): ?>
<section class="guest-balance-payment"><h3>Υπόλοιπο κατασκευής</h3>
<p><?= $balanceReceiptPresent && $balanceReceiptValid ? 'Συμφωνημένο υπόλοιπο:' : 'Εκκρεμές ποσό:' ?> <strong><?=e(wn_guest_offer_preview_money($balanceMinor))?> €</strong>. Η αρχική πληρωμή και το υπόλοιπο καταγράφονται χωριστά.</p>
<?php if (!$cashBalanceStorageReady): ?>
<p role="status">Απαιτείται πρώτα η migration καταγραφής πληρωμών υπολοίπου.</p>
<?php elseif ($balanceReceiptPresent && $balanceReceiptValid): ?>
<p class="guest-balance-paid">Εξοφλημένο <?=e(wn_guest_offer_preview_money((int)$offer['balance_cash_amount_minor']))?> € · παραγγελία #<?=(int)$offer['balance_cash_portal_order_id']?> · απόδειξη <?=e((string)$offer['balance_cash_reference'])?> · <?=e((string)$offer['balance_cash_received_on'])?></p>
<?php elseif ($balanceReceiptPresent): ?>
<p role="alert">Η καταχώριση υπολοίπου δεν συμφωνεί με την πληρωμή Portal. Μην επαναλάβεις την καταχώριση· χρειάζεται συμφωνία.</p>
<?php elseif (!$cashStorageReady): ?>
<p role="status">Η επέκταση καταγραφής μετρητών δεν είναι διαθέσιμη.</p>
<?php else: ?>
<form method="post" class="guest-balance-form"><input type="hidden" name="csrf" value="<?=e(csrf())?>">
<input type="hidden" name="action" value="cash_balance_received"><input type="hidden" name="order_id" value="<?=(int)$offer['order_id']?>">
<p>Κατέγραψε την πραγματική είσπραξη των <?=e(wn_guest_offer_preview_money($balanceMinor))?> €. Η ενέργεια δημιουργεί ξεχωριστή πληρωμένη παραγγελία στο Portal και δεν εκδίδει φορολογικό παραστατικό.</p>
<label>Αριθμός απόδειξης είσπραξης <input name="receipt_reference" required minlength="3" maxlength="100"></label>
<label>Ημερομηνία είσπραξης <input name="received_on" type="date" required max="<?=e(wn_guest_offer_today())?>" value="<?=e(wn_guest_offer_today())?>"></label>
<label>Τεκμηρίωση είσπραξης <textarea name="evidence" required minlength="20" maxlength="1000"></textarea></label>
<label class="guest-confirm"><input name="received_checked" type="checkbox" required value="1"> Επιβεβαιώνω ότι παρέλαβα πραγματικά το ποσό μετρητοίς.</label>
<button type="submit">Καταγραφή εξόφλησης υπολοίπου</button></form>
<?php endif; ?></section>
<?php endif; ?>
<?php if ($offer['client_id'] !== null): ?><p>Συνδεδεμένος πελάτης #<?=(int)$offer['client_id']?> · Αρχική παραγγελία portal #<?=(int)$offer['portal_order_id']?>.</p>
<?php if (isset($deliveries[(int)$offer['order_id']])): ?>
<p><strong>Η παράδοση ολοκληρώθηκε στις <?=e($deliveries[(int)$offer['order_id']]['delivered_on'])?>.</strong>
<?= $balanceMinor === 0 || ($balanceReceiptPresent && $balanceReceiptValid) ? 'Το υπόλοιπο έχει εξοφληθεί και καταγραφεί.' : 'Η καταγραφή του οικονομικού υπολοίπου γίνεται χωριστά.' ?></p>
<p><?=e($deliveries[(int)$offer['order_id']]['evidence'])?></p>
<?php elseif (!$deliveryReady): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="install_delivery">
<label><input type="checkbox" name="backup_checked" value="1" required> Έχω πάρει backup βάσης.</label>
<button type="submit">Εγκατάσταση καταγραφής ολοκλήρωσης παράδοσης</button></form>
<?php else: ?>
<details><summary>Ολοκλήρωση παράδοσης</summary>
<p>Κλείνει μόνο η εργασία της αρχικής παραγγελίας Portal. Δεν καταγράφεται είσπραξη, δεν διαγράφεται υπόλοιπο κατασκευής και δεν διακόπτεται συνδρομή. Η δημιουργία subdomain από μόνη της δεν σημαίνει παράδοση.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="complete_delivery"><input type="hidden" name="order_id" value="<?=(int)$offer['order_id']?>">
<label>Ημερομηνία παράδοσης <input type="date" name="delivered_on" required max="<?=e(wn_guest_offer_today())?>" value="<?=e(wn_guest_offer_today())?>"></label>
<label>Τεκμηρίωση παράδοσης/αποδοχής <input name="delivery_evidence" required minlength="20" maxlength="1000"></label>
<label><input type="checkbox" name="delivery_checked" value="1" required> Επιβεβαιώνω ότι παρέδωσα την ιστοσελίδα και ο πελάτης αποδέχθηκε την παράδοση.</label>
<button type="submit">Ολοκλήρωση παράδοσης — χωρίς μεταβολή πληρωμών</button></form></details>
<?php endif; ?>
<?php if (getenv('WN_WEBSITE_SUBDOMAIN_ENABLED') === 'yes'): ?>
<p><a href="/admin/website-subdomain.php?order_id=<?=(int)$offer['order_id']?>">Διαχείριση subdomain</a></p>
<?php endif; ?>
<?php if ($monthlyEnabled && $offer['monthly_minor'] !== null && (int)$offer['monthly_minor'] > 0): ?>
<?php if ($offer['monthly_start'] !== null): ?>
<p>Μηνιαία συνδρομή: <?=e((string)$offer['monthly_status'])?> · Έναρξη υπηρεσίας: <?=e((string)$offer['monthly_start'])?>.</p>
<?php else: ?>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="activate_monthly">
<input type="hidden" name="order_id" value="<?=(int)$offer['order_id']?>">
<p><label>Ημερομηνία παράδοσης ιστοσελίδας <input type="date" name="service_start" required></label></p>
<p><label><input type="checkbox" name="service_delivered" value="1" required> Επιβεβαιώνω ότι η ιστοσελίδα παραδόθηκε και η ημερομηνία είναι σωστή.</label></p>
<button type="submit">Ενεργοποίηση μηνιαίας συνδρομής</button></form>
<?php endif; endif; ?>
<?php elseif (in_array($offer['order_status'], ['bank_confirmed', 'card_confirmed', 'no_initial_payment_due'], true) && getenv('WN_GUEST_LIVE_LINK_ENABLED') === 'yes'): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="link"><input type="hidden" name="order_id" value="<?=(int)$offer['order_id']?>">
<label>Ενεργός πελάτης <select name="client_id" required><option value="">Επίλεξε πελάτη</option>
<?php foreach ($clients as $client):
    if ($customerSnapshot !== null && $customerSnapshot['client_id'] !== null && (int)$customerSnapshot['client_id'] !== (int)$client['id']) continue;
?><option value="<?=(int)$client['id']?>" <?=$customerSnapshot !== null && (int)($customerSnapshot['client_id'] ?? 0) === (int)$client['id'] ? 'selected' : ''?>><?=e((string)$client['name'])?> · <?=e((string)$client['email'])?></option><?php endforeach; ?>
</select></label> <button type="submit">Σύνδεση παραγγελίας</button></form>
<p>Στο portal καταχωρίζεται μόνο το αρχικό ποσό. Η δημιουργία πελάτη, ιστοσελίδας και subdomain γίνεται χειροκίνητα.</p>
<?php endif; endif; ?>
</div></details></section>
<?php endforeach; ?>
</main><script defer src="/assets/js/website-guest-customer.js?v=20261110-1"></script></body></html>

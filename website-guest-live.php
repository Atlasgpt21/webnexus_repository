<?php
declare(strict_types=1);
if (getenv('WN_GUEST_LIVE_PUBLIC_ENABLED') !== 'yes') {
    http_response_code(404);
    exit('Not found.');
}
require __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/website-guest-live-card.php';
$revolutFormHosts = wn_guest_live_test_mode()
    ? 'https://sandbox-checkout.revolut.com'
    : 'https://checkout.revolut.com https://merchant.revolut.com';
header("Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self' " . $revolutFormHosts);
header('Cache-Control: private, no-store, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

$handle = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['s'] ?? null) : ($_GET['s'] ?? null);
$cardReturn = $_SERVER['REQUEST_METHOD'] === 'GET' && $handle === null && ($_GET['revolut_return'] ?? null) === '1';
$cardReturnWarning = false;
if ($cardReturn) {
    $handle = $_SESSION['wn_guest_live_card_return'] ?? null;
}
try {
    wn_guest_live_require_enabled();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!verify_csrf()) {
            http_response_code(403);
            exit('Η συνεδρία έληξε. Άνοιξε ξανά τον σύνδεσμο.');
        }
        $action = $_POST['action'] ?? null;
        if ($action === 'exchange') {
            $token = is_string($_POST['token'] ?? null) ? $_POST['token'] : '';
            if (wn_guest_live_load_offer($pdo, $token) === null) {
                http_response_code(404);
                exit('Η προσφορά δεν βρέθηκε.');
            }
            $handle = wn_guest_live_access_issue($token, time());
        } else {
            $token = wn_guest_live_access_resolve($handle, time());
            if ($token === null) {
                http_response_code(404);
                exit('Η πρόσβαση έληξε. Άνοιξε ξανά τον σύνδεσμο.');
            }
            if ($action === 'accept') {
                wn_guest_live_accept($pdo, $token);
            } elseif ($action === 'card' || $action === 'verify') {
                if (getenv('WN_GUEST_LIVE_CARD_ENABLED') !== 'yes') throw new RuntimeException('Η πληρωμή κάρτας δεν είναι διαθέσιμη.');
                if (wn_guest_live_test_mode()) require_once __DIR__ . '/includes/website-guest-live-sandbox.php';
                else require_once __DIR__ . '/includes/website-guest-live-revolut.php';
                $provider = wn_guest_live_test_mode() ? new WnGuestLiveSandbox() : new WnGuestLiveRevolut();
                if ($action === 'card') {
                    $url = wn_guest_live_card_start($pdo, $token, $provider);
                    $_SESSION['wn_guest_live_card_return'] = $handle;
                    header('Location: ' . $url, true, 303);
                    exit;
                }
                wn_guest_live_card_verify($pdo, $token, $provider);
            } else {
                http_response_code(400);
                exit('Μη έγκυρη ενέργεια.');
            }
        }
        header('Location: /website-guest-live.php?s=' . $handle, true, 303);
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        header('Allow: GET, POST');
        http_response_code(405);
        exit('Μη διαθέσιμη μέθοδος.');
    }
    $offer = null;
    $order = null;
    if ($handle !== null) {
        $token = wn_guest_live_access_resolve($handle, time());
        $offer = $token === null ? null : wn_guest_live_load_offer($pdo, $token);
        if ($offer === null) {
            http_response_code(404);
            exit('Η πρόσβαση δεν είναι διαθέσιμη. Άνοιξε ξανά τον σύνδεσμο.');
        }
        $order = wn_guest_live_public_order($pdo, $offer);
        if ($cardReturn && $order !== null && $order['status'] === 'awaiting_payment'
            && $order['card_attempt_state'] === 'provider_created' && getenv('WN_GUEST_LIVE_CARD_ENABLED') === 'yes') {
            if (wn_guest_live_test_mode()) require_once __DIR__ . '/includes/website-guest-live-sandbox.php';
            else require_once __DIR__ . '/includes/website-guest-live-revolut.php';
            $provider = wn_guest_live_test_mode() ? new WnGuestLiveSandbox() : new WnGuestLiveRevolut();
            if (wn_guest_live_card_verify_return($pdo, $token, $provider)) {
                $order = wn_guest_live_public_order($pdo, $offer);
            } else {
                $cardReturnWarning = true;
            }
        }
    }
} catch (PDOException $exception) {
    error_log('Guest live offer storage failure: ' . get_class($exception));
    http_response_code(503);
    exit('Η προσφορά δεν είναι προσωρινά διαθέσιμη.');
} catch (InvalidArgumentException | RuntimeException $exception) {
    error_log('Guest live offer request rejected: ' . get_class($exception));
    http_response_code(422);
    exit('Η ενέργεια δεν ολοκληρώθηκε. Αν υπάρχει αβέβαιη πληρωμή, μην επιχειρήσεις δεύτερη· επικοινώνησε με τη WebNexus.');
}
?><!doctype html>
<html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title>Προσφορά | WebNexus</title>
<link rel="stylesheet" href="/assets/css/customer-billing.css">
<?php if ($offer === null): ?><script defer src="/assets/js/guest-live-link.js"></script><?php endif; ?>
</head><body><main>
<div class="top"><div class="brand">Web<span>Nexus</span></div></div>
<h1>Προσφορά ιστοσελίδας</h1>
<?php if ($offer === null): ?>
<p id="secure-status" class="lead" role="status">Προετοιμασία πρόσβασης...</p>
<noscript>Απαιτείται JavaScript. Άνοιξε ξανά τον σύνδεσμο με ενεργοποιημένη JavaScript.</noscript>
<form id="secure-exchange" method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>">
<input type="hidden" name="action" value="exchange"><input type="hidden" name="token" id="secure-token"></form>
<?php else:
$terms = wn_guest_offer_snapshot_terms($offer);
?>
<?php if (wn_guest_live_test_mode()): ?><p>Δοκιμαστικό περιβάλλον. Δεν εκτελείται πραγματική πληρωμή.</p><?php endif; ?>
<p>Πελάτης: <?=e((string)$offer['customer_name'])?><br>
Διεύθυνση: <?=e((string)$offer['requested_subdomain'])?>.webnexus.gr<br>
Η διαθεσιμότητα δεν έχει ελεγχθεί και η διεύθυνση δεν έχει δεσμευτεί ή δημιουργηθεί.<br>
Ισχύει έως: <?=e((string)$offer['valid_until'])?></p>
<?php $customerSnapshot = wn_guest_customer_snapshot($offer); if ($customerSnapshot !== null): ?>
<?php foreach (['company_name' => 'Επωνυμία', 'tax_id' => 'ΑΦΜ', 'tax_office' => 'ΔΟΥ', 'billing_address' => 'Διεύθυνση', 'billing_city' => 'Πόλη', 'billing_postcode' => 'ΤΚ'] as $field => $label): if (($customerSnapshot['billing'][$field] ?? '') !== ''): ?>
<p><?=e($label)?>: <?=e($customerSnapshot['billing'][$field])?></p><?php endif; endforeach; endif; ?>
<?php if (wn_guest_offer_is_cash($offer)): ?><p>Πληρωμή με μετρητά. Η αποδοχή εγκρίνει τη χρέωση και την έναρξη υλοποίησης. Δεν αποτελεί επιβεβαίωση είσπραξης και δεν ανοίγει ηλεκτρονική πληρωμή.</p><?php endif; ?>
<?php if ($offer['construction_minor'] !== null): ?><p>Κατασκευή: <?=e(wn_guest_offer_preview_money((int)$offer['construction_minor']))?> €</p><?php endif; ?>
<?php if ($offer['monthly_minor'] !== null): ?><p>Μηνιαία συνδρομή: <?=e(wn_guest_offer_preview_money((int)$offer['monthly_minor']))?> € / μήνα.
<?= $offer['initial_month_minor'] === null ? 'Ο πρώτος μήνας είναι δωρεάν.' : '' ?></p><?php endif; ?>
<p>Προκαταβολή κατασκευής: <?=e(wn_guest_offer_preview_money($terms['deposit_minor']))?> €<br>
Υπόλοιπο κατασκευής: <?=e(wn_guest_offer_preview_money($terms['total_minor'] - $terms['deposit_minor']))?> €<br>
Αρχικό πληρωτέο ποσό: <?=e(wn_guest_offer_preview_money($terms['due_minor']))?> €</p>
<?php if ($order === null): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>">
<input type="hidden" name="action" value="accept"><input type="hidden" name="s" value="<?=e((string)$handle)?>">
<button type="submit">Αποδοχή προσφοράς</button></form>
<?php elseif (in_array($order['status'], ['cash_pending', 'cash_confirmed'], true)): ?>
<p>Η προσφορά και η χρέωση έγιναν αποδεκτές. Η παραγγελία έχει προωθηθεί για υλοποίηση.</p>
<p><?=$order['status'] === 'cash_pending' ? 'Η είσπραξη μετρητών εκκρεμεί και θα επιβεβαιωθεί χωριστά από τη WebNexus.' : 'Η WebNexus επιβεβαίωσε την αρχική είσπραξη μετρητών.'?></p>
<?php elseif ($order['status'] === 'awaiting_payment'): ?>
<p>Η προσφορά έγινε αποδεκτή. Κωδικός παραγγελίας: <?=e('WN-GUEST-' . (int)$order['id'])?>.</p>
<?php if (in_array($order['card_attempt_state'], ['requesting', 'review'], true)): ?>
<p>Η προσπάθεια κάρτας χρειάζεται έλεγχο από τη WebNexus. Μην επιχειρήσεις δεύτερη πληρωμή ή κατάθεση.</p>
<?php elseif ($order['card_attempt_state'] === 'provider_created'): ?>
<?php if ($cardReturnWarning): ?><p role="alert">Η πληρωμή δεν επιβεβαιώθηκε ακόμη. Μην πληρώσεις ξανά· έλεγξε την υπάρχουσα προσπάθεια ή επικοινώνησε με τη WebNexus.</p><?php endif; ?>
<p>Υπάρχει προσπάθεια κάρτας σε εξέλιξη. Μην πραγματοποιήσεις τραπεζική κατάθεση· έλεγξε ή συνέχισε την υπάρχουσα πληρωμή.</p>
<?php if (getenv('WN_GUEST_LIVE_CARD_ENABLED') === 'yes'): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="s" value="<?=e((string)$handle)?>">
<button name="action" value="card" type="submit">Συνέχεια πληρωμής με κάρτα</button>
<button name="action" value="verify" type="submit">Έλεγχος πληρωμής κάρτας</button></form>
<?php endif; ?>
<?php elseif (($_GET['method'] ?? null) === 'bank' && !wn_guest_live_test_mode() && getenv('WN_GUEST_LIVE_BANK_ENABLED') === 'yes'):
$bankIban = trim(provider_get($pdo, 'bank', 'iban', ''));
$bankBeneficiary = trim(provider_get($pdo, 'bank', 'beneficiary', ''));
$bankName = trim(provider_get($pdo, 'bank', 'bank_name', ''));
?>
<?php if ($bankIban !== '' && $bankBeneficiary !== ''): ?>
<p>Τραπεζική κατάθεση: η πληρωμή επιβεβαιώνεται χειροκίνητα από τη WebNexus αφού εμφανιστούν τα χρήματα.</p>
<p>Δικαιούχος: <?=e($bankBeneficiary)?><br>
<?php if ($bankName !== ''): ?>Τράπεζα: <?=e($bankName)?><br><?php endif; ?>
IBAN: <?=e($bankIban)?><br>
Αιτιολογία κατάθεσης (κωδικός παραγγελίας): <?=e('WN-GUEST-' . (int)$order['id'])?><br>
Ποσό: <?=e(wn_guest_offer_preview_money($terms['due_minor']))?> €</p>
<?php else: ?><p>Τα στοιχεία κατάθεσης δεν είναι διαθέσιμα. Επικοινώνησε με τη WebNexus.</p><?php endif; ?>
<p><a href="/website-guest-live.php?s=<?=e((string)$handle)?>">Επιστροφή στους τρόπους πληρωμής</a></p>
<?php else: ?>
<p>Επίλεξε τρόπο πληρωμής:</p>
<p>Χρησιμοποίησε μόνο έναν τρόπο πληρωμής. Αν έχεις ήδη καταθέσει, μην πληρώσεις και με κάρτα.</p>
<?php if (wn_guest_live_test_mode()): ?><p>Δοκιμή μόνο: μην πραγματοποιήσεις τραπεζική κατάθεση.</p><?php endif; ?>
<?php if (getenv('WN_GUEST_LIVE_CARD_ENABLED') === 'yes'): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="s" value="<?=e((string)$handle)?>">
<button name="action" value="card" type="submit">Πληρωμή με κάρτα</button></form>
<?php endif; ?>
<?php if (!wn_guest_live_test_mode() && getenv('WN_GUEST_LIVE_BANK_ENABLED') === 'yes'): ?>
<p><a href="/website-guest-live.php?s=<?=e((string)$handle)?>&amp;method=bank">Τραπεζική κατάθεση</a></p>
<?php endif; ?>
<?php if (getenv('WN_GUEST_LIVE_CARD_ENABLED') !== 'yes' && (wn_guest_live_test_mode() || getenv('WN_GUEST_LIVE_BANK_ENABLED') !== 'yes')): ?>
<p>Οι τρόποι πληρωμής δεν είναι διαθέσιμοι αυτή τη στιγμή. Επικοινώνησε με τη WebNexus.</p>
<?php endif; ?>
<?php endif; ?>
<?php elseif ($order['status'] === 'no_initial_payment_due'): ?><p>Η προσφορά έγινε αποδεκτή. Δεν απαιτείται αρχική πληρωμή.</p>
<?php else: ?><p>Η αρχική πληρωμή έχει επιβεβαιωθεί. Η WebNexus θα επικοινωνήσει μαζί σου για τα επόμενα βήματα.</p><?php endif; ?>
<?php endif; ?>
</main></body></html>

<?php
declare(strict_types=1);
if (getenv('WN_WEBSITE_SUBDOMAIN_ENABLED') !== 'yes') {
    http_response_code(404);
    exit('Not found.');
}
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/website-subdomain-provisioning.php';
require_auth();
if (!admin()) {
    http_response_code(403);
    exit('Forbidden.');
}
header('Cache-Control: private, no-store, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
wn_guest_live_require_enabled();
$rawId = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['order_id'] ?? null) : ($_GET['order_id'] ?? null);
$orderId = filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$orderId) {
    http_response_code(400);
    exit('Μη έγκυρη παραγγελία.');
}
$error = '';
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!verify_csrf()) {
            http_response_code(403);
            exit('Η συνεδρία έληξε.');
        }
        $provider = new WnWebsiteHostingerProvider();
        $action = $_POST['action'] ?? null;
        if ($action === 'create') {
            if (($_POST['directory_checked'] ?? null) !== '1') {
                throw new InvalidArgumentException('Επιβεβαίωσε ότι ο φάκελος δεν υπάρχει και η διεύθυνση δεν χρησιμοποιείται.');
            }
            wn_website_subdomain_create($pdo, (int)$_SESSION['uid'], $orderId, $provider);
        } elseif ($action === 'verify') {
            wn_website_subdomain_verify($pdo, (int)$_SESSION['uid'], $orderId, $provider);
        } elseif ($action === 'reconcile_root') {
            if (($_POST['root_checked'] ?? null) !== '1' || !is_string($_POST['previous_root'] ?? null)
                || !is_string($_POST['corrected_root'] ?? null)) {
                throw new InvalidArgumentException('Επιβεβαίωσε τον έλεγχο της νέας διαδρομής.');
            }
            wn_website_subdomain_reconcile_root($pdo, (int)$_SESSION['uid'], $orderId,
                $_POST['previous_root'], $_POST['corrected_root'], $provider);
        } else {
            throw new InvalidArgumentException('Μη έγκυρη ενέργεια.');
        }
        header('Location: /admin/website-subdomain.php?order_id=' . $orderId, true, 303);
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        header('Allow: GET, POST');
        http_response_code(405);
        exit('Μη διαθέσιμη μέθοδος.');
    }
} catch (PDOException | JsonException $exception) {
    error_log('Website subdomain storage or provider response failure: ' . get_class($exception));
    http_response_code(503);
    $error = 'Η ενέργεια δεν ολοκληρώθηκε. Έλεγξε την κατάσταση πριν από νέα προσπάθεια.';
} catch (InvalidArgumentException | RuntimeException $exception) {
    error_log('Website subdomain request rejected: ' . get_class($exception));
    $error = $exception->getMessage();
}
$query = $pdo->prepare('SELECT f.requested_subdomain, o.status, l.client_id, a.directory, a.expected_root, a.state
    FROM wn_guest_live_orders o JOIN wn_guest_live_offers f ON f.id = o.offer_id
    LEFT JOIN wn_guest_live_client_links l ON l.order_id = o.id
    LEFT JOIN wn_website_subdomain_attempts a ON a.order_id = o.id WHERE o.id = ?');
$query->execute([$orderId]);
$order = $query->fetch(PDO::FETCH_ASSOC);
if (!is_array($order)) {
    http_response_code(404);
    exit('Η παραγγελία δεν βρέθηκε.');
}
$paths = null;
$cashImplementationReady = false;
if (in_array($order['status'], ['cash_pending', 'cash_confirmed'], true)) {
    try {
        $query = $pdo->prepare('SELECT * FROM wn_guest_live_orders WHERE id=?');
        $query->execute([$orderId]);
        $cashOrder = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($cashOrder)) throw new RuntimeException('Η παραγγελία δεν βρέθηκε.');
        $query = $pdo->prepare('SELECT * FROM wn_guest_live_offers WHERE id=?');
        $query->execute([(int)$cashOrder['offer_id']]);
        $cashOffer = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($cashOffer)) throw new RuntimeException('Η προσφορά δεν βρέθηκε.');
        $cashImplementationReady = wn_offer_cash_guest_check($pdo, $cashOffer, $cashOrder);
    } catch (PDOException | JsonException | InvalidArgumentException | RuntimeException $exception) {
        error_log('Website subdomain cash eligibility rejected: ' . get_class($exception));
        if ($error === '') $error = 'Η σύνδεση της συμφωνίας μετρητών χρειάζεται έλεγχο από τη διαχείριση προσφορών.';
    }
}
if ($order['state'] === null || $order['state'] === 'submitted') {
    try {
        $paths = wn_website_subdomain_config((string)$order['requested_subdomain']);
    } catch (InvalidArgumentException | RuntimeException $exception) {
        error_log('Website subdomain configuration rejected: ' . get_class($exception));
        if ($error === '') $error = $exception->getMessage();
    }
}
?><!doctype html>
<html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title>Subdomain | WebNexus</title>
<link rel="stylesheet" href="/assets/css/customer-billing.css">
<link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__ . '/../includes/admin-sidebar-r22.php'; ?><main>
<h1>Δημιουργία subdomain</h1>
<?php if ($error !== ''): ?><p role="alert"><?=e($error)?></p><?php endif; ?>
<p>Παραγγελία #<?=(int)$orderId?> · <?=e((string)$order['requested_subdomain'])?>.webnexus.gr</p>
<?php if ($order['state'] !== null): ?>
<p>Κατάσταση: <?=e((string)$order['state'])?> · Φάκελος: <?=e((string)$order['expected_root'])?></p>
<?php if ($order['state'] === 'submitted'): ?>
<p>Η Hostinger δέχτηκε το αίτημα. Η δημιουργία δεν έχει ακόμη επιβεβαιωθεί.</p>
<p>Ο έλεγχος επιβεβαιώνει και την ύπαρξη του αναμενόμενου κανόνα στον φάκελο, όχι την εφαρμογή του από τον server.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>">
<input type="hidden" name="order_id" value="<?=(int)$orderId?>"><input type="hidden" name="action" value="verify">
<button type="submit">Έλεγχος στη Hostinger</button></form>
<?php if ($paths !== null && $paths['directory'] === $order['directory']
    && $paths['expected_root'] !== $order['expected_root']): ?>
<p>Η τρέχουσα ρύθμιση φακέλου διαφέρει από την αρχική: <?=e($paths['expected_root'])?>.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>">
<input type="hidden" name="order_id" value="<?=(int)$orderId?>"><input type="hidden" name="action" value="reconcile_root">
<input type="hidden" name="previous_root" value="<?=e((string)$order['expected_root'])?>">
<input type="hidden" name="corrected_root" value="<?=e($paths['expected_root'])?>">
<label><input type="checkbox" name="root_checked" value="1" required>
Έλεγξα ότι ο νέος φάκελος είναι ο σωστός και αποκλειστικός και κατανοώ τους περιορισμούς πρόσβασης.</label>
<button type="submit">Συμφωνία φακέλου με τη Hostinger</button></form>
<p>Ελέγχεται η Hostinger και ο αναμενόμενος κανόνας του φακέλου, χωρίς νέα δημιουργία. Η συμφωνία δεν πιστοποιεί απομόνωση ή πρόσβαση από το κύριο domain.</p>
<?php endif; ?>
<?php elseif ($order['state'] === 'confirmed'): ?>
<p>Η Hostinger εμφανίζει το subdomain στον αναμενόμενο φάκελο. Η ιστοσελίδα και το DNS δεν έχουν ελεγχθεί.</p>
<p>Μετά από κάθε αλλαγή αρχείων ή ρυθμίσεων, έλεγξε ξανά την προστασία και την πρόσβαση πριν από δημοσίευση.</p>
<?php else: ?><p>Απαιτείται χειροκίνητος έλεγχος. Μην επιχειρήσεις ξανά τη δημιουργία.</p><?php endif; ?>
<?php elseif ($paths !== null && $order['client_id'] !== null
    && (in_array($order['status'], ['card_confirmed', 'bank_confirmed', 'no_initial_payment_due'], true) || $cashImplementationReady)): ?>
<?php if ($cashImplementationReady && $order['status'] === 'cash_pending'): ?>
<p>Η χρέωση μετρητών έχει γίνει αποδεκτή. Η υλοποίηση μπορεί να ξεκινήσει, αλλά η είσπραξη παραμένει ανεπιβεβαίωτη.</p>
<?php endif; ?>
<p>Προορισμός: <?=e($paths['expected_root'])?>. Η δημιουργία δεν ανεβάζει ιστοσελίδα.</p>
<p>Ο φάκελος δεν πρέπει να υπάρχει. Θα δημιουργηθεί με κανόνα περιορισμού του κύριου domain.
Ο κανόνας δεν αποδεικνύει απομόνωση πελατών και απαιτεί έλεγχο πρόσβασης πριν από δημοσίευση.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>">
<input type="hidden" name="order_id" value="<?=(int)$orderId?>"><input type="hidden" name="action" value="create">
<label><input type="checkbox" name="directory_checked" value="1" required>
Έλεγξα ότι ο φάκελος δεν υπάρχει και η διεύθυνση δεν χρησιμοποιείται από άλλο site.</label>
<button type="submit">Αίτημα δημιουργίας στη Hostinger</button></form>
<?php else: ?><p>Απαιτείται συνδεδεμένη παραγγελία και ρυθμισμένος αποκλειστικός φάκελος.</p><?php endif; ?>
<p><a href="/admin/website-guest-live.php">Επιστροφή στις προσφορές</a></p>
</main></body></html>

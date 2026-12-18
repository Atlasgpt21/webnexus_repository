<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__ . '/../includes/offer-cash.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
$type = $_GET['type'] ?? '';
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$error = '';
$receipt = null;
$portal = null;
try {
    if (!in_array($type, ['quote', 'guest'], true) || !$id || !wn_offer_cash_ready($pdo)) {
        throw new RuntimeException('Μη έγκυρη προσφορά ή η επέκταση μετρητών δεν έχει εγκατασταθεί.');
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!verify_csrf()) throw new RuntimeException('Η συνεδρία έληξε. Ανανέωσε τη σελίδα.');
        wn_offer_cash_receipt($pdo, (int)$_SESSION['uid'], $type, $id, $_POST);
        header('Location: /admin/offer-cash.php?' . http_build_query(['type' => $type, 'id' => $id]), true, 303);
        exit;
    }
    if ($type === 'quote') {
        $query = $pdo->prepare("SELECT payment_order_id FROM quotes WHERE id=? AND payment_method='cash'");
    } else {
        $query = $pdo->prepare("SELECT l.portal_order_id FROM wn_guest_live_client_links l JOIN wn_guest_live_orders o ON o.id=l.order_id WHERE o.id=? AND o.status IN ('cash_pending','cash_confirmed')");
    }
    $query->execute([$id]);
    $portalId = (int)$query->fetchColumn();
    $query = $pdo->prepare('SELECT id,total,payment_status FROM orders WHERE id=?');
    $query->execute([$portalId]);
    $portal = $query->fetch(PDO::FETCH_ASSOC);
    if (!is_array($portal)) throw new RuntimeException('Απαιτείται πρώτα αποδοχή και σύνδεση της προσφοράς με πελάτη.');
    $query = $pdo->prepare('SELECT amount_minor,receipt_reference,received_on,evidence FROM wn_offer_cash_receipts WHERE offer_type=? AND source_id=?');
    $query->execute([$type, $id]);
    $receipt = $query->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $exception) {
    error_log('Offer cash admin failed: ' . get_class($exception));
    http_response_code($exception instanceof PDOException ? 503 : 422);
    $error = $exception instanceof PDOException ? 'Η αποθήκευση δεν είναι διαθέσιμη. Δεν επιβεβαιώθηκε είσπραξη.' : $exception->getMessage();
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Είσπραξη μετρητών | WebNexus</title><link rel="stylesheet" href="/assets/css/customer-billing.css">
<link rel="stylesheet" href="/assets/css/website-guest-admin.css"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body class="guest-admin">
<?php require __DIR__ . '/../includes/admin-sidebar-r22.php'; ?><main><h1>Καταγραφή πραγματικής είσπραξης μετρητών</h1>
<p><a href="<?=$type === 'guest' ? '/admin/website-guest-live.php' : '/admin/quotes.php'?>">Επιστροφή στις προσφορές</a></p>
<?php if ($error !== ''): ?><p role="alert"><?=e($error)?></p><?php endif; ?>
<?php if ($portal && $error === ''): ?><section class="card"><h2>Παραγγελία #<?=(int)$portal['id']?></h2>
<p>Αρχική χρέωση: <?=e((string)$portal['total'])?> € · <?=e($portal['payment_status'])?>.</p>
<?php if ($receipt): ?><p>Καταγεγραμμένη είσπραξη: <?=e($receipt['receipt_reference'])?> · <?=e($receipt['received_on'])?></p><p><?=e($receipt['evidence'])?></p>
<?php elseif ($portal['payment_status'] === 'unpaid'): ?>
<p>Καταγράφεται ολόκληρη η αρχική χρέωση, όχι οι μελλοντικές δόσεις ή συνδρομές. Δεν εκδίδεται φορολογικό παραστατικό από αυτή τη φόρμα. Τήρησε τους νόμιμους περιορισμούς συναλλαγών με μετρητά και την προβλεπόμενη έκδοση παραστατικού.</p>
<form method="post" class="guest-form"><input type="hidden" name="csrf" value="<?=e(csrf())?>">
<label>Πραγματικό ποσό € <input name="amount" inputmode="decimal" required value="<?=e((string)$portal['total'])?>"></label>
<label>Αριθμός απόδειξης είσπραξης <input name="receipt_reference" required minlength="3" maxlength="100"></label>
<label>Ημερομηνία είσπραξης <input name="received_on" type="date" required max="<?=e(date('Y-m-d'))?>" value="<?=e(date('Y-m-d'))?>"></label>
<label>Τεκμηρίωση <textarea name="evidence" required minlength="20" maxlength="1000"></textarea></label>
<label><input name="received_checked" type="checkbox" required value="1"> Επιβεβαιώνω ότι παρέλαβα πραγματικά τα μετρητά. Η αποδοχή προσφοράς δεν αρκεί.</label>
<button type="submit">Επιβεβαίωση πραγματικής είσπραξης</button></form>
<?php else: ?><p>Δεν εκκρεμεί είσπραξη αρχικής χρέωσης.</p><?php endif; ?></section><?php endif; ?></main></body></html>

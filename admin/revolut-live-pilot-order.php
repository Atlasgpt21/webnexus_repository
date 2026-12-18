<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/revolut-live-pilot-order.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$error=''; $created=0;
if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    try {
        if (!verify_csrf()) throw new RuntimeException('Η συνεδρία έληξε. Ανανέωσε τη σελίδα.');
        if (($_POST['own_account']??null)!=='1' || ($_POST['live_charge']??null)!=='1' ||
            ($_POST['confirm']??null)!=='CREATE LIVE PILOT') {
            throw new InvalidArgumentException('Επιβεβαίωσε τον δικό σου λογαριασμό και την πραγματική δοκιμή.');
        }
        $customer=filter_var($_POST['customer_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (!$customer) throw new InvalidArgumentException('Επίλεξε έγκυρο πελάτη.');
        $created=WnRevolutLivePilotOrder::create($pdo,(int)$_SESSION['uid'],(int)$customer);
    } catch (Throwable $e) {
        error_log('Live pilot order: '.get_class($e));
        $error=($e instanceof InvalidArgumentException || ($e instanceof RuntimeException && !($e instanceof PDOException)))
            ? $e->getMessage() : 'Η παραγγελία δεν δημιουργήθηκε. Έλεγξε τα server logs.';
    }
}
$customers=$pdo->query("SELECT id,name,email FROM users WHERE role='client' AND status='active' ORDER BY id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Εσωτερική δοκιμή Revolut</title>
<link rel="stylesheet" href="/assets/css/r22-control.css?v=2"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main style="max-width:900px;margin:2rem auto;padding:1rem"><h1>Εσωτερική δοκιμή Revolut — 1 €</h1>
<p>Δημιουργείται νέα παραγγελία μόνο για τον δικό σου λογαριασμό. Δεν αφορά υπηρεσία προς παράδοση. Η δημιουργία δεν χρεώνει κάρτα και δεν ανοίγει τις γενικές πληρωμές.</p>
<p>Μετά από ξεχωριστή έγκριση, η πληρωμή με δική σου κάρτα είναι πραγματική. Η επιστροφή δεν είναι αυτόματη και μπορεί να καθυστερήσει.</p>
<?php if ($error!==''): ?><p role="alert"><?=e($error)?></p><?php endif; ?>
<?php if ($created): ?><p role="status">Δημιουργήθηκε η ανεξόφλητη εσωτερική παραγγελία #<?=(int)$created?>. Δεν πραγματοποιήθηκε χρέωση.</p><p><a href="/admin/live-order-authorization.php">Έλεγχος και ξεχωριστή έγκριση</a></p>
<?php else: ?><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>">
<p><label>Δικός μου λογαριασμός πελάτη <select name="customer_id" required><option value="">Επίλεξε</option>
<?php foreach ($customers as $customer): ?><option value="<?=(int)$customer['id']?>">#<?=(int)$customer['id']?> · <?=e((string)$customer['name'])?> · <?=e((string)$customer['email'])?></option><?php endforeach; ?>
</select></label></p>
<p><label><input type="checkbox" name="own_account" value="1" required> Επέλεξα τον δικό μου λογαριασμό, όχι άλλου πελάτη.</label></p>
<p><label><input type="checkbox" name="live_charge" value="1" required> Κατανοώ ότι η επόμενη πληρωμή είναι πραγματική δοκιμαστική χρέωση 1 €.</label></p>
<p><label>Πληκτρολόγησε CREATE LIVE PILOT <input name="confirm" autocomplete="off" required></label></p>
<button type="submit">Δημιουργία εσωτερικής παραγγελίας</button></form><?php endif; ?>
</main></body></html>

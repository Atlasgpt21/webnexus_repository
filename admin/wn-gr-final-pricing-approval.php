<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
function wnpr_e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
$notice=''; $error=''; $target='gr'; $expectedReg=24.90; $expectedRenew=29.90; $newRenew=34.90;
try {
    $stmt=$pdo->prepare('SELECT tld, billing_period_months, registration_price, renewal_price, active FROM domain_pricing WHERE tld = ? LIMIT 1');
    $stmt->execute([$target]); $row=$stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) { $error='Δεν βρέθηκε εγγραφή για .gr. Δεν έγινε καμία αλλαγή.'; }
    elseif ((int)$row['billing_period_months']!==24) { $error='Η διάρκεια δεν είναι 24 μήνες. Δεν έγινε καμία αλλαγή.'; }
    elseif ((int)$row['active']!==1) { $error='Η εγγραφή .gr δεν είναι ενεργή. Δεν έγινε καμία αλλαγή.'; }
} catch (Throwable $e) { $error='Δεν ήταν δυνατή η ανάγνωση του τιμοκαταλόγου.'; $row=null; }
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if ($error!=='' || !$row) { /* fail closed */ }
    elseif (!verify_csrf()) { $error='Μη έγκυρο CSRF token. Ανανεώστε τη σελίδα.'; }
    elseif (($_POST['action']??'')!=='apply' || ($_POST['confirm']??'')!=='YES') { $error='Απαιτείται ρητή επιβεβαίωση.'; }
    else {
        try {
            $pdo->beginTransaction();
            $lock=$pdo->prepare('SELECT tld,billing_period_months,registration_price,renewal_price,active FROM domain_pricing WHERE tld=? FOR UPDATE');
            $lock->execute([$target]); $cur=$lock->fetch(PDO::FETCH_ASSOC);
            if (!$cur || (int)$cur['billing_period_months']!==24 || (int)$cur['active']!==1) {
                throw new RuntimeException('Η εγγραφή άλλαξε. Δεν έγινε ενημέρωση.');
            }
            $reg=(float)$cur['registration_price']; $renew=(float)$cur['renewal_price'];
            if (abs($reg-$expectedReg)>0.005) throw new RuntimeException('Η τιμή κατοχύρωσης έχει αλλάξει. Απαιτείται επανέλεγχος.');
            if (abs($renew-$newRenew)<0.005) { $notice='Η τιμή ανανέωσης είναι ήδη 34,90 €. Δεν έγινε νέα αλλαγή.'; }
            elseif (abs($renew-$expectedRenew)>0.005) throw new RuntimeException('Η τιμή ανανέωσης έχει αλλάξει. Δεν έγινε ενημέρωση.');
            else {
                $up=$pdo->prepare('UPDATE domain_pricing SET renewal_price=? WHERE tld=? AND billing_period_months=24 AND active=1 AND ABS(registration_price-?)<0.005 AND ABS(renewal_price-?)<0.005');
                $up->execute([$newRenew,$target,$expectedReg,$expectedRenew]);
                if ($up->rowCount()!==1) throw new RuntimeException('Η ενημέρωση δεν επηρέασε ακριβώς μία εγγραφή.');
                $notice='Η τιμή ανανέωσης .gr ενημερώθηκε από 29,90 € σε 34,90 €. Η κατοχύρωση παραμένει 24,90 €.';
            }
            $pdo->commit();
            $stmt->execute([$target]); $row=$stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error='Η αλλαγή δεν εφαρμόστηκε: '.$e->getMessage();
        }
    }
}
$ready=$row && $error==='' && (int)$row['billing_period_months']===24 && (int)$row['active']===1 && abs((float)$row['registration_price']-$expectedReg)<0.005 && abs((float)$row['renewal_price']-$expectedRenew)<0.005;
$already=$row && abs((float)$row['registration_price']-$expectedReg)<0.005 && abs((float)$row['renewal_price']-$newRenew)<0.005;
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>WebNexus · Έγκριση τιμών .gr</title><style>body{font-family:system-ui,-apple-system,Segoe UI,sans-serif;background:#f1f5fb;color:#152a4c;margin:0;padding:28px}main{max-width:760px;margin:auto}.hero{background:linear-gradient(110deg,#10294c,#285da1);color:white;border-radius:16px;padding:26px}section{background:white;border:1px solid #dce5f1;border-radius:14px;padding:24px;margin-top:16px}h1{margin:6px 0}table{border-collapse:collapse;width:100%;margin:16px 0}td,th{padding:12px;border-bottom:1px solid #dce5f1;text-align:left}.notice{color:#087650}.error{color:#b42318}button{background:#255ba5;color:white;border:0;padding:13px 18px;border-radius:8px;cursor:pointer}button:disabled{background:#a4adba;cursor:not-allowed}.muted{color:#526580}label{display:block;margin:14px 0}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main><div class="hero"><small>WEBNEXUS · ΕΛΕΓΧΟΜΕΝΗ ΕΝΗΜΕΡΩΣΗ ΤΙΜΟΚΑΤΑΛΟΓΟΥ</small><h1>Τελικές τιμές .gr</h1><p>24 μήνες · ΦΠΑ 24% · χωρίς IPHOST/Revolut API calls</p></div><section><h2>Έλεγχος πριν την εφαρμογή</h2><?php if($notice): ?><p class="notice"><?=wnpr_e($notice)?></p><?php endif; ?><?php if($error): ?><p class="error"><?=wnpr_e($error)?></p><?php endif; ?><table><tr><th>Τιμή</th><th>Τρέχουσα</th><th>Εγκεκριμένη</th></tr><tr><td>Κατοχύρωση</td><td><?=wnpr_e($row['registration_price']??'—')?> €</td><td>24,90 €</td></tr><tr><td>Ανανέωση</td><td><?=wnpr_e($row['renewal_price']??'—')?> €</td><td>34,90 €</td></tr></table><p class="muted">Η αλλαγή αφορά αποκλειστικά την εγγραφή .gr στο domain_pricing. Δεν επηρεάζει παλιές παραγγελίες, .ελ, άλλα TLD, τιμές κόστους IPHOST ή ρυθμίσεις markup.</p><?php if($ready): ?><form method="post"><input type="hidden" name="csrf" value="<?=wnpr_e(csrf())?>"><input type="hidden" name="action" value="apply"><label><input type="checkbox" name="confirm" value="YES" required> Επιβεβαιώνω την ενημέρωση της τιμής ανανέωσης σε 34,90 € με ΦΠΑ.</label><button type="submit">Εφαρμογή εγκεκριμένης τιμής</button></form><?php elseif($already): ?><p class="notice">Οι εγκεκριμένες τιμές υπάρχουν ήδη. Δεν απαιτείται άλλη ενέργεια.</p><?php else: ?><p class="error">Η ενημέρωση είναι κλειδωμένη επειδή τα τρέχοντα στοιχεία δεν συμφωνούν με τα αναμενόμενα.</p><?php endif; ?></section><section><p class="muted">Πριν από το LIVE απαιτείται ξεχωριστός έλεγχος ότι η αναζήτηση και το checkout χρησιμοποιούν την εγγραφή domain_pricing για .gr και δεν υπάρχει άλλη ενεργή πηγή τιμών.</p><a href="/admin/domain-pricing.php">Επιστροφή στη διαχείριση τιμών</a></section></main></body></html>
<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__ . '/../includes/financial-receipts.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
$error = '';
$report = null;
try {
    [$range, $from, $to] = wn_finance_period($_GET);
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $pdo->beginTransaction();
    $report = wn_finance_receipts($pdo, $from, $to);
    $pdo->commit();
} catch (InvalidArgumentException $exception) {
    http_response_code(422);
    $error = $exception->getMessage();
} catch (PDOException | RuntimeException $exception) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Financial receipts overview failed: ' . get_class($exception) . ': ' . $exception->getMessage());
    http_response_code(503);
    $error = 'Η οικονομική αναφορά δεν μπορεί να υπολογιστεί με ασφάλεια. Απαιτείται έλεγχος αποθήκευσης/συμφωνίας. Δεν εμφανίζονται πλασματικά μηδενικά.';
}
$labels = ['cash' => 'Μετρητά', 'bank_receipt' => 'Συνολικές τραπεζικές καταθέσεις', 'bank_credit' => 'Απευθείας τραπεζικές πιστώσεις',
    'guest_bank' => 'Καταθέσεις προσφορών ιστοσελίδας', 'guest_card' => 'Κάρτες προσφορών ιστοσελίδας', 'payment' => 'Λοιπές πραγματικές πληρωμές'];
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title>Οικονομική επισκόπηση | WebNexus</title>
<link rel="stylesheet" href="/assets/css/webnexus-v2.css?v=0.4.0-beta-r18.2">
<link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242">
<link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920">
<link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930">
<link rel="stylesheet" href="/assets/css/wn-premium-r21.css?v=2101">
<link rel="stylesheet" href="/assets/css/wn-premium-redesign-r21.css?v=2104">
<link rel="stylesheet" href="/assets/css/wn-r21-final-contrast.css?v=2120">
<link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body class="wn-r21 security-page">
<?php require __DIR__ . '/../includes/admin-sidebar-r22.php'; ?>
<main class="security-content finance-content"><h1>Οικονομική επισκόπηση</h1>
<p>Πραγματικές καταγεγραμμένες εισπράξεις σε EUR — όχι αξία προσφορών, δοκιμαστικές πληρωμές ή λογιστικά αναγνωρισμένα έσοδα.</p>
<?php if ($error !== ''): ?><p class="alert" role="alert"><?=e($error)?></p><?php endif; ?>
<?php if ($report !== null): ?>
<form class="finance-filter panel" method="get"><div class="finance-range">
<?php foreach (['today' => 'Σήμερα', 'month' => 'Τρέχων μήνας', 'prev_month' => 'Προηγούμενος μήνας', 'year' => 'Τρέχον έτος'] as $key => $label): ?>
<a class="<?=$range === $key ? 'active' : ''?>" href="?range=<?=e($key)?>"><?=e($label)?></a>
<?php endforeach; ?></div><div class="finance-custom">
<label>Από <input type="date" name="from" required value="<?=e($from->format('Y-m-d'))?>"></label>
<label>Έως <input type="date" name="to" required value="<?=e($to->format('Y-m-d'))?>"></label>
<input type="hidden" name="range" value="custom"><button type="submit">Εφαρμογή</button></div></form>
<p><?=e($from->format('d/m/Y'))?> – <?=e($to->format('d/m/Y'))?> · <?=(int)$report['totals']['count']?> εγγραφές εισπράξεων.</p>
<?php foreach ($report['warnings'] as $warning): ?><p role="alert"><?=e($warning)?></p><?php endforeach; ?>
<section class="finance-kpis">
<article><small>ΠΡΑΓΜΑΤΙΚΕΣ ΕΙΣΠΡΑΞΕΙΣ</small><strong><?=wn_finance_money((int)$report['totals']['amount_minor'])?></strong><span>Περιλαμβάνονται προκαταβολές, όχι μελλοντικά υπόλοιπα.</span></article>
<article><small>ΜΗ ΚΑΤΑΝΕΜΗΜΕΝΑ</small><strong><?=wn_finance_money((int)$report['totals']['unallocated_minor'])?></strong><span>Σημερινό διαθέσιμο υπόλοιπο των συνολικών καταθέσεων της επιλεγμένης περιόδου. Περιλαμβάνεται ήδη στις εισπράξεις.</span></article>
<article><small>ΦΠΑ / ΚΟΣΤΟΣ / ΚΕΡΔΟΣ</small><strong>Δεν υπολογίζονται</strong><span>Οι εισπράξεις δεν αποδεικνύουν φορολογητέο έσοδο ή κέρδος. Απαιτούνται παραστατικά και τεκμηριωμένα κόστη.</span></article>
</section>
<section class="panel finance-section"><h2>Ανά πηγή είσπραξης</h2>
<?php if (!$report['sources']): ?><p>Δεν υπάρχουν καταγεγραμμένες εισπράξεις στην επιλεγμένη περίοδο.</p>
<?php else: ?><div class="finance-table-wrap"><table class="finance-table"><thead><tr><th>Πηγή</th><th>Εγγραφές</th><th>Ποσό</th></tr></thead><tbody>
<?php foreach ($report['sources'] as $source): ?><tr><td><?=e($labels[$source['source']])?></td><td><?=(int)$source['count']?></td><td><?=wn_finance_money((int)$source['amount_minor'])?></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?></section>
<section class="panel finance-section"><h2>Πρόσφατες εισπράξεις</h2><p>Έως 50 εγγραφές. Οι τραπεζικές κατανομές και οι αντίστοιχες εγγραφές πληρωμών δεν προστίθενται ξανά.</p>
<div class="finance-table-wrap"><table class="finance-table"><thead><tr><th>Ημερομηνία</th><th>Πηγή / αναφορά</th><th>Πελάτης</th><th>Παραγγελία Portal</th><th>Ποσό</th></tr></thead><tbody>
<?php foreach ($report['rows'] as $row): ?><tr>
<td><?=e(substr((string)$row['occurred_on'], 0, 10))?></td><td><?=e($labels[$row['source']])?><small><?=e((string)$row['reference'])?></small></td>
<td><?=e((string)($row['customer_name'] ?? 'Δεν έχει συνδεθεί ακόμη'))?></td><td><?php if ($row['order_id'] !== null): ?><a href="/admin/order.php?id=<?=(int)$row['order_id']?>">#<?=(int)$row['order_id']?></a><?php else: ?>—<?php endif; ?></td>
<td><?=wn_finance_money((int)$row['amount_minor'])?></td></tr><?php endforeach; ?>
</tbody></table></div></section>
<p>Για μετρητά και τραπεζικές καταθέσεις χρησιμοποιείται η δηλωμένη ημερομηνία είσπραξης/πίστωσης. Για κάρτες χρησιμοποιείται η καταγεγραμμένη ημερομηνία επιβεβαίωσης πληρωμής. Δεν επαληθεύεται εκ νέου ο πάροχος κατά την προβολή.</p>
<p>Ο παλιός πίνακας financial_transactions δεν αθροίζεται στις εισπράξεις: δεν ενημερωνόταν από αυτές τις ροές και ενδεχόμενες λογιστικές εγγραφές δεν αποτελούν δεύτερη είσπραξη. Η αναφορά είναι μόνο ανάγνωσης και δεν αλλάζει πληρωμές ή υπόλοιπα.</p>
<p>Δεν αποτελεί φορολογική αναφορά ή υπολογισμό καθαρών ταμειακών ροών μετά από επιστροφές, έξοδα και προμήθειες.</p>
<?php endif; ?></main></body></html>

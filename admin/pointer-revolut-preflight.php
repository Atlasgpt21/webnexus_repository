<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/pointer-revolut-preflight.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$checks=WnPointerRevolutPreflight::inspect($pdo);
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Έλεγχος Pointer και Revolut</title>
<link rel="stylesheet" href="/assets/css/r22-control.css?v=2"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main style="max-width:900px;margin:2rem auto;padding:1rem"><h1>Έλεγχος Pointer και Revolut</h1>
<p>Έλεγχος ρυθμίσεων και δομής βάσης μόνο για ανάγνωση. Δεν χρεώνει κάρτα, δεν καλεί παρόχους και δεν ελέγχει την εκτέλεση των cron.</p>
<ul><?php foreach ($checks as $check): ?><li><?=e($check['label'])?>: <strong><?= $check['ok']?'PASS':'HOLD' ?></strong></li><?php endforeach; ?></ul>
<p>Τα PASS δεν αποδεικνύουν επιτυχημένη ζωντανή πληρωμή ή παράδοση email. Οι έλεγχοι web δεν αποδεικνύουν ότι οι ίδιες ρυθμίσεις είναι διαθέσιμες στα cron.</p>
<p><a href="/admin/pointer-checkout-settings.php">Στοιχεία checkout Pointer</a></p></main></body></html>

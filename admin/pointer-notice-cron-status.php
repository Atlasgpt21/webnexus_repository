<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/r22-pilot17-activation.php';
$runtimeV2=defined('WnR22SharedRuntime::VERSION') && WnR22SharedRuntime::VERSION==='database-v2'
    && method_exists(WnR22SharedRuntime::class,'storageHealthy') && WnR22SharedRuntime::storageHealthy();
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; frame-ancestors 'none'");
try {
    $q=$pdo->prepare("SELECT COUNT(*) FROM provider_settings
        WHERE provider='pointer_monitor' AND setting_key='notice_worker' AND setting_value='completed' AND is_secret=0
        AND updated_at BETWEEN DATE_SUB(NOW(),INTERVAL 15 MINUTE) AND DATE_ADD(NOW(),INTERVAL 1 MINUTE)");
    $q->execute();
    $recent=(int)$q->fetchColumn()===1;
    $q=$pdo->prepare("SELECT COUNT(*) FROM provider_settings
        WHERE provider='pointer_monitor' AND setting_key=? AND setting_value=? AND is_secret=0
        AND updated_at BETWEEN DATE_SUB(NOW(),INTERVAL 15 MINUTE) AND DATE_ADD(NOW(),INTERVAL 1 MINUTE)");
    $fingerprint=WnR22SharedRuntime::fingerprint();
    $q->execute(['notice_runtime',$fingerprint]);
    $runtimeMatches=(int)$q->fetchColumn()===1;
    $state=getenv('WN_R22_GENERAL_CHECKOUT_ENABLED')==='yes'?'completed':'locked_ready';
    $q->execute(['revolut_reconcile',$state.':'.$fingerprint]);
    $reconcileSeen=(int)$q->fetchColumn()===1;
} catch (Throwable $e) {
    error_log('Pointer notice cron status: '.get_class($e));
    http_response_code(503);
    exit('Ο έλεγχος δεν είναι διαθέσιμος. Έλεγξε τα server logs.');
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Έλεγχος cron ειδοποιήσεων Pointer</title></head><body>
<main><h1>Cron ειδοποιήσεων Pointer</h1>
<p>Νέος μηχανισμός ρυθμίσεων Revolut: <strong><?=$runtimeV2?'PASS':'HOLD'?></strong></p>
<?php if ($recent): ?><p><strong>PASS</strong> — Ο worker ολοκλήρωσε μία εκτέλεση τα τελευταία 15 λεπτά.</p>
<?php else: ?><p><strong>HOLD</strong> — Δεν έχει καταγραφεί ολοκλήρωση μέσα στα τελευταία 15 λεπτά. Περίμενε την προγραμματισμένη εκτέλεση ή έλεγξε την εντολή και τα logs του cron.</p><?php endif; ?>
<p>Κοινές ρυθμίσεις web και cron ειδοποιήσεων: <strong><?=$runtimeMatches?'PASS':'HOLD'?></strong></p>
<p>Cron συμφωνίας Revolut με --execute και τοπικό έλεγχο κλειδιού/cURL: <strong><?=$reconcileSeen?'PASS':'HOLD'?></strong></p>
<p>Η ένδειξη επιβεβαιώνει μόνο εκτέλεση του worker, όχι ότι εστάλη ή παραδόθηκε email. Τυχόν ειδοποιήσεις που χρειάζονται έλεγχο εμφανίζονται στο portal.</p>
<p>Δεν δημιουργείται δοκιμαστική πληρωμή ή email.</p></main></body></html>

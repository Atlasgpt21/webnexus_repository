<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/r22-pilot17-activation.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$runtimeReady=defined('WnR22SharedRuntime::VERSION') && WnR22SharedRuntime::VERSION==='database-v2'
    && method_exists(WnR22SharedRuntime::class,'storageHealthy') && WnR22SharedRuntime::storageHealthy();
if (!$runtimeReady) {
    http_response_code(503);
    exit('Ο νέος μηχανισμός ρυθμίσεων δεν είναι διαθέσιμος. Οι πληρωμές δεν ενεργοποιήθηκαν. Έλεγξε τα server logs και την έκδοση των αρχείων.');
}
require_once __DIR__.'/../includes/pointer-revolut-preflight.php';
$error='';
if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    try {
        if (!verify_csrf()) throw new RuntimeException('Η συνεδρία έληξε. Ανανέωσε τη σελίδα.');
        $action=$_POST['action']??'';
        if (!in_array($action,['enable','disable'],true)) throw new InvalidArgumentException('Μη έγκυρη ενέργεια.');
        if (($_POST['confirm']??'')!=='1') throw new InvalidArgumentException('Επιβεβαίωσε την ενέργεια.');
        if ($action==='enable') {
            if (WnR22SharedRuntime::enabled()) throw new RuntimeException('Η πληρωμή είναι ήδη ενεργή.');
            $q=$pdo->prepare('SELECT INDEX_NAME,SEQ_IN_INDEX,COLUMN_NAME,NON_UNIQUE,SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
            $q->execute(['provider_settings']);
            if (!WnR22ProductionStorage::hasUniqueIndex($q->fetchAll(PDO::FETCH_ASSOC),['provider','setting_key'])) {
                throw new RuntimeException('Η μοναδικότητα ρυθμίσεων δεν επιβεβαιώθηκε.');
            }
            foreach (WnPointerRevolutPreflight::inspect($pdo) as $check) {
                if (!in_array($check['label'],['Revolut checkout gate','Revolut reconciliation flags'],true) && !$check['ok']) {
                    throw new RuntimeException('Ο έλεγχος παραγωγής έχει HOLD: '.$check['label']);
                }
            }
            $q=$pdo->prepare("SELECT COUNT(*) FROM provider_settings
                WHERE provider='pointer_monitor' AND setting_key=? AND setting_value=? AND is_secret=0
                AND updated_at BETWEEN DATE_SUB(NOW(),INTERVAL 15 MINUTE) AND DATE_ADD(NOW(),INTERVAL 1 MINUTE)");
            $fingerprint=WnR22SharedRuntime::fingerprint();
            foreach ([['notice_worker','completed'],['notice_runtime',$fingerprint],['revolut_reconcile','locked_ready:'.$fingerprint]] as [$key,$value]) {
                $q->execute([$key,$value]);
                if ((int)$q->fetchColumn()!==1) throw new RuntimeException('Τα cron ή οι κοινές ρυθμίσεις δεν έχουν επιβεβαιωθεί πρόσφατα.');
            }
        }
        $pdo->beginTransaction();
        if ($action==='enable') {
            provider_set($pdo,'revolut_runtime','checkout_activation','enabled',false,(int)$_SESSION['uid']);
        } else {
            $q=$pdo->prepare("UPDATE provider_settings SET setting_value='disabled',updated_by=?,updated_at=NOW()
                WHERE provider='revolut_runtime' AND setting_key='checkout_activation' AND setting_value='enabled' AND is_secret=0");
            $q->execute([(int)$_SESSION['uid']]);
            if ($q->rowCount()!==1) throw new RuntimeException('Η ενεργή ρύθμιση άλλαξε. Ανανέωσε τη σελίδα.');
        }
        $audit=$pdo->prepare('INSERT INTO audit_log(user_id,event,ip,meta,created_at) VALUES(?,?,?,?,NOW())');
        $audit->execute([(int)$_SESSION['uid'],'revolut.checkout.'.$action,client_ip(),null]);
        $pdo->commit();
        header('Location: /admin/revolut-runtime-activation.php?saved=1',true,303);
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Revolut activation: '.get_class($e));
        $error=($e instanceof InvalidArgumentException || ($e instanceof RuntimeException && !($e instanceof PDOException)))
            ? $e->getMessage() : 'Η ρύθμιση δεν αποθηκεύτηκε. Έλεγξε τα server logs.';
    }
}
$enabled=WnR22SharedRuntime::enabled();
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Ενεργοποίηση Revolut</title>
<link rel="stylesheet" href="/assets/css/r22-control.css?v=2"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main style="max-width:900px;margin:2rem auto;padding:1rem"><h1>Πληρωμές Revolut</h1>
<p>Κατάσταση: <strong><?=$enabled?'ΕΝΕΡΓΕΣ':'ΚΛΕΙΣΤΕΣ'?></strong></p>
<?php if (isset($_GET['saved'])): ?><p role="status">Η ρύθμιση αποθηκεύτηκε.</p><?php endif; ?>
<?php if ($error!==''): ?><p role="alert"><?=e($error)?></p><?php endif; ?>
<p>Η ενεργοποίηση επιτρέπει πραγματικές πληρωμές από πελάτες για εγκεκριμένες παραγγελίες. Δεν χρεώνει από μόνη της και δεν εγκρίνει την παραγγελία #5.</p>
<p>Η νέα ροή δεν έχει επιβεβαιωθεί end-to-end με νέα πραγματική πληρωμή μετά την εγκατάσταση. Οι επιστροφές και το εσωτερικό pilot παραμένουν κλειστά.</p>
<p>Το κλείσιμο δεν αναιρεί τυχόν χρέωση και μπορεί να αναστείλει τη συμφωνία εκκρεμών πληρωμών. Έλεγξε τυχόν εκκρεμείς συναλλαγές πριν ζητήσεις νέα πληρωμή.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>">
<input type="hidden" name="action" value="<?=$enabled?'disable':'enable'?>">
<p><label><input type="checkbox" name="confirm" value="1" required> Κατανοώ τα παραπάνω και επιβεβαιώνω την ενέργεια.</label></p>
<button type="submit"><?=$enabled?'Κλείσιμο πληρωμών':'Ενεργοποίηση πληρωμών'?></button></form>
<p><a href="/admin/pointer-notice-cron-status.php">Έλεγχος cron και κοινών ρυθμίσεων</a> · <a href="/admin/pointer-revolut-preflight.php">Έλεγχος παραγωγής</a></p></main></body></html>

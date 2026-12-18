<?php
declare(strict_types=1);
/** One-time, administrator-only schema repair. Remove immediately after success. */
require __DIR__ . '/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, private');
header('X-Robots-Tag: noindex, nofollow');
header('Content-Security-Policy: default-src \'none\'; style-src \'unsafe-inline\'; form-action \'self\'; base-uri \'none\'; frame-ancestors \'none\'');
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
if (empty($_SESSION['wn_payments_index_csrf'])) { $_SESSION['wn_payments_index_csrf'] = bin2hex(random_bytes(32)); }
function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function indexes(PDO $pdo): array {
    $s=$pdo->query("SELECT INDEX_NAME,SEQ_IN_INDEX,COLUMN_NAME,NON_UNIQUE,SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payments' ORDER BY INDEX_NAME,SEQ_IN_INDEX");
    $groups=[];
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) { if ((int)$r['NON_UNIQUE']===0) $groups[$r['INDEX_NAME']][]=$r; }
    return $groups;
}
function exactIndex(array $groups): bool {
    foreach ($groups as $rows) {
        if (array_column($rows,'COLUMN_NAME')===['gateway','gateway_reference'] && count(array_filter(array_column($rows,'SUB_PART'),static fn($v)=>$v!==null))===0) return true;
    }
    return false;
}
$messages=[]; $error=''; $ready=false; $installed=false;
try {
    $columns=$pdo->query("SELECT COLUMN_NAME,DATA_TYPE,CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payments' AND COLUMN_NAME IN ('gateway','gateway_reference')")->fetchAll(PDO::FETCH_ASSOC);
    $byName=[];foreach($columns as $c)$byName[$c['COLUMN_NAME']]=$c;
    if (count($byName)!==2 || ($byName['gateway']['DATA_TYPE']??'')!=='varchar' || ($byName['gateway_reference']['DATA_TYPE']??'')!=='varchar') throw new RuntimeException('Unexpected payments schema; no changes made.');
    $groups=indexes($pdo);
    $installed=exactIndex($groups);
    $duplicates=(int)$pdo->query("SELECT COUNT(*) FROM (SELECT gateway,gateway_reference FROM payments WHERE gateway_reference IS NOT NULL GROUP BY gateway,gateway_reference HAVING COUNT(*)>1) d")->fetchColumn();
    $messages[]='Duplicate non-NULL payment references: '.$duplicates;
    $messages[]='Required exact UNIQUE index: '.($installed?'PRESENT':'MISSING');
    $ready=($duplicates===0 && !$installed);
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (!hash_equals((string)$_SESSION['wn_payments_index_csrf'],(string)($_POST['csrf']??''))) { http_response_code(403); throw new RuntimeException('Invalid CSRF token; no changes made.'); }
        if ((string)($_POST['action']??'')!=='install') throw new RuntimeException('Unknown action; no changes made.');
        if ($installed) { $messages[]='Already installed; no change needed.'; }
        elseif (!$ready) throw new RuntimeException('Preflight failed; no changes made.');
        else {
            // Fail closed if the selected index name is already used for another index.
            $s=$pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payments' AND INDEX_NAME='uq_wn_payments_gateway_reference'");
            if ((int)$s->fetchColumn()>0) throw new RuntimeException('Index name already exists with another definition; no changes made.');
            // DDL is auto-committing in MySQL/MariaDB. The server itself enforces uniqueness during creation.
            $pdo->exec('ALTER TABLE `payments` ADD UNIQUE INDEX `uq_wn_payments_gateway_reference` (`gateway`, `gateway_reference`)');
            $installed=exactIndex(indexes($pdo));
            if (!$installed) throw new RuntimeException('ALTER executed but verification failed; inspect schema.');
            $messages[]='SUCCESS: Exact UNIQUE index created and verified.';
            $ready=false;
            unset($_SESSION['wn_payments_index_csrf']);
        }
    }
} catch (Throwable $e) {
    error_log('WN payments unique fix: '.get_class($e).' '.$e->getMessage());
    $error='The operation was blocked or failed. Check the PHP error log; no payment or order rows were intentionally modified.';
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus — Payments UNIQUE Index Fix</title><style>body{font:16px system-ui,Arial;background:#f3f6fb;color:#17365a;margin:0;padding:32px}.wrap{max-width:720px;margin:auto;background:white;border-radius:14px;padding:28px;box-shadow:0 6px 24px #152b4812}h1{font-size:24px}.ok{color:#08774b}.warn{color:#9a5d00}.err{color:#b42318}li{margin:10px 0}button{background:#1455a5;color:white;border:0;border-radius:8px;padding:12px 20px;font-size:15px;cursor:pointer}small{color:#556b86}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><h1>WebNexus — Payments UNIQUE Index</h1><p>Στοχευμένη διόρθωση του πίνακα <code>payments</code>. Δεν ενημερώνει πληρωμές, παραγγελίες ή IPHOST.</p><?php if($error): ?><p class="err"><?=h($error)?></p><?php endif; ?><ul><?php foreach($messages as $m): ?><li><?=h($m)?></li><?php endforeach; ?></ul><?php if($installed): ?><p class="ok"><strong>PASS — ο απαιτούμενος UNIQUE index υπάρχει.</strong></p><p>Επανέλεγξε το υπάρχον DB Safety Check και μετά διέγραψε αυτό το προσωρινό αρχείο από τον server.</p><?php elseif($ready && !$error): ?><p class="warn">Ο προέλεγχος πέρασε. Πριν εκτελέσεις την αλλαγή, κράτησε backup της βάσης. Η εντολή ALTER TABLE μπορεί να κλειδώσει προσωρινά τον πίνακα.</p><form method="post"><input type="hidden" name="csrf" value="<?=h($_SESSION['wn_payments_index_csrf'])?>"><input type="hidden" name="action" value="install"><button type="submit">Εγκατάσταση UNIQUE index</button></form><?php else: ?><p class="err">Η αλλαγή δεν είναι διαθέσιμη μέχρι να λυθεί το πρόβλημα προελέγχου.</p><?php endif; ?><p><small>Εγκαθιστά μόνο UNIQUE(gateway, gateway_reference). Οι NULL αναφορές επιτρέπονται από MySQL/MariaDB. Δεν ενεργοποιεί LIVE settlement.</small></p></main></body></html>

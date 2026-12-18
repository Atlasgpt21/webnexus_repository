<?php
declare(strict_types=1);
/** One-time manual release of a confirmed HTTP 422 rejected contact attempt. No IPHOST requests. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'");
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
if (empty($_SESSION['wn_retry_422_csrf'])) $_SESSION['wn_retry_422_csrf'] = bin2hex(random_bytes(32));
function wn422h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
$customerId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;
if ($customerId !== 7) { http_response_code(403); exit('Μόνο για τον πελάτη #7.'); }
$error = ''; $success = ''; $attempt = null; $archived = 0;
try {
    $q = $pdo->prepare('SELECT id, state, contact_id, http_status, created_at FROM wn_iphost_contact_live_attempts WHERE customer_id=? LIMIT 1');
    $q->execute([$customerId]);
    $attempt = $q->fetch(PDO::FETCH_ASSOC) ?: null;
    $q = $pdo->prepare('SELECT COUNT(*) FROM wn_iphost_contact_live_attempts_archive WHERE customer_id=?');
    $q->execute([$customerId]);
    $archived = (int)$q->fetchColumn();
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (!hash_equals((string)$_SESSION['wn_retry_422_csrf'], (string)($_POST['csrf'] ?? ''))) throw new RuntimeException('Μη έγκυρο CSRF token.');
        if (($_POST['approve'] ?? '') !== 'yes' || ($_POST['confirmation'] ?? '') !== 'REJECTED 422 ATTEMPT 3') throw new RuntimeException('Απαιτείται η ακριβής χειροκίνητη επιβεβαίωση.');
        $pdo->beginTransaction();
        try {
            $q = $pdo->prepare('SELECT id, state, contact_id, http_status FROM wn_iphost_contact_live_attempts WHERE customer_id=? FOR UPDATE');
            $q->execute([$customerId]);
            $locked = $q->fetch(PDO::FETCH_ASSOC);
            if (!$locked || (int)$locked['id'] !== 3 || (string)$locked['state'] !== 'needs_review' || (int)$locked['http_status'] !== 422 || $locked['contact_id'] !== null) {
                throw new RuntimeException('Η ενεργή προσπάθεια δεν είναι ακριβώς η απορριφθείσα #3 (HTTP 422, χωρίς contact_id). Καμία αλλαγή.');
            }
            $q = $pdo->prepare("INSERT INTO wn_iphost_contact_live_attempts_archive (original_attempt_id, customer_id, state, payload_sha256, http_status, contact_id, original_created_at, original_updated_at, archive_reason) SELECT id, customer_id, state, payload_sha256, http_status, contact_id, created_at, updated_at, 'Manual review: IPHOST HTTP 422 rejected; provider contact list checked empty' FROM wn_iphost_contact_live_attempts WHERE id=? AND customer_id=?");
            $q->execute([(int)$locked['id'], $customerId]);
            if ($q->rowCount() !== 1) throw new RuntimeException('Η αρχειοθέτηση δεν ολοκληρώθηκε.');
            $q = $pdo->prepare("DELETE FROM wn_iphost_contact_live_attempts WHERE id=? AND customer_id=? AND state='needs_review' AND http_status=422 AND contact_id IS NULL");
            $q->execute([(int)$locked['id'], $customerId]);
            if ($q->rowCount() !== 1) throw new RuntimeException('Δεν ολοκληρώθηκε η αποδέσμευση.');
            $pdo->commit();
            $success = 'Η απορριφθείσα προσπάθεια #3 αρχειοθετήθηκε. Η LIVE δημιουργία ξεκλειδώθηκε, αλλά δεν έγινε κανένα αίτημα στην IPHOST.';
            $attempt = null; $archived++;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
} catch (Throwable $e) {
    $error = $e instanceof RuntimeException ? $e->getMessage() : 'Σφάλμα βάσης. Δεν πραγματοποιήθηκε ξεκλείδωμα.';
}
$eligible = $attempt && (int)$attempt['id'] === 3 && (string)$attempt['state'] === 'needs_review' && (int)$attempt['http_status'] === 422 && $attempt['contact_id'] === null;
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · IPHOST HTTP 422 Retry</title><style>body{font:15px system-ui,sans-serif;background:#eef3fa;color:#142943;margin:0}.wrap{max-width:850px;margin:30px auto;padding:0 18px}.hero{background:#0b2750;color:white;border-radius:15px;padding:25px}.card{background:white;border:1px solid #d9e2ef;border-radius:14px;padding:24px;margin-top:16px}pre{background:#122641;color:#eaf3ff;padding:16px;border-radius:8px;overflow:auto}.warn{color:#a34700}.err{color:#b02020}.ok{color:#126440}input[type=text]{padding:10px;border:1px solid #abc;border-radius:7px}button{background:#205dc4;color:white;border:0;border-radius:8px;padding:12px 18px;cursor:pointer}label{display:block;margin:14px 0}a{color:#175ab5}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><h1>IPHOST · Αρχειοθέτηση αποτυχίας HTTP 422</h1><p>WebNexus πελάτης #7 · LIVE προσπάθεια #3</p><strong>ΟΧΙ IPHOST API · ΟΧΙ ΝΕΑ ΕΠΑΦΗ · ΟΧΙ DOMAIN ORDER</strong></header><section class="card"><p><a href="iphost-customer-contact-live-create.php?id=7">← LIVE προεπισκόπηση</a></p><?php if($error):?><p class="err"><strong><?=wn422h($error)?></strong></p><?php endif;?><?php if($success):?><p class="ok"><strong><?=wn422h($success)?></strong></p><?php endif;?><p>Αρχειοθετημένες προσπάθειες: <strong><?=$archived?></strong></p><?php if($attempt):?><h2>Ενεργή προσπάθεια</h2><pre><?=wn422h(json_encode($attempt, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE))?></pre><?php else:?><p class="ok">Δεν υπάρχει ενεργή προσπάθεια.</p><?php endif;?><?php if($eligible):?><p class="warn"><strong>Προϋπόθεση:</strong> Έχεις επιβεβαιώσει ότι η λίστα Contacts της IPHOST είναι κενή. Το HTTP 422 δεν αρκεί από μόνο του για αυτόματο ξεκλείδωμα.</p><form method="post"><input type="hidden" name="csrf" value="<?=wn422h($_SESSION['wn_retry_422_csrf'])?>"><label><input type="checkbox" name="approve" value="yes" required> Έλεγξα την IPHOST και επιβεβαιώνω ότι δεν δημιουργήθηκε επαφή από την προσπάθεια #3.</label><label>Πληκτρολόγησε <code>REJECTED 422 ATTEMPT 3</code>: <input type="text" name="confirmation" autocomplete="off" required></label><button type="submit">Αρχειοθέτηση #3 και ασφαλές ξεκλείδωμα</button></form><?php elseif($attempt):?><p class="warn">Η ενεργή προσπάθεια δεν πληροί τις αυστηρές προϋποθέσεις. Δεν επιτρέπεται ξεκλείδωμα.</p><?php endif;?><p class="warn">Μετά το ξεκλείδωμα μην κάνεις νέο LIVE POST πριν εξετάσουμε το πιθανό αίτιο του HTTP 422. Η απάντηση του API ήταν HTTP 422 με περιορισμό 60 χαρακτήρων στο fullname.</p></section></main></body></html>

<?php
declare(strict_types=1);
/** Manual unlock only after confirmed deletion at IPHOST. No provider API writes. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'");
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
if (empty($_SESSION['wn_iphost_retry_csrf'])) $_SESSION['wn_iphost_retry_csrf']=bin2hex(random_bytes(32));
function wnru_h($s):string {return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
$id=filter_input(INPUT_GET,'id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
if ($id!==7) {http_response_code(403);exit('Η διαδικασία επιτρέπεται μόνο για τον πελάτη #7.');}
$error='';$notice='';$record=null;$archiveCount=0;
try {
 $q=$pdo->prepare('SELECT id,state,contact_id,http_status,created_at FROM wn_iphost_contact_live_attempts WHERE customer_id=? LIMIT 1');
 $q->execute([$id]);$record=$q->fetch(PDO::FETCH_ASSOC)?:null;
 $archiveCount=(int)$pdo->query('SELECT COUNT(*) FROM wn_iphost_contact_live_attempts_archive WHERE customer_id=7')->fetchColumn();
 if ($_SERVER['REQUEST_METHOD']==='POST') {
  if (!hash_equals((string)$_SESSION['wn_iphost_retry_csrf'],(string)($_POST['csrf']??''))) throw new RuntimeException('Μη έγκυρο CSRF token.');
  if (($_POST['confirmation']??'')!=='DELETED 141132' || ($_POST['approve']??'')!=='yes') throw new RuntimeException('Δεν δόθηκε η απαιτούμενη επιβεβαίωση.');
  $pdo->beginTransaction();
  try {
   $q=$pdo->prepare('SELECT id,state,contact_id FROM wn_iphost_contact_live_attempts WHERE customer_id=? FOR UPDATE');$q->execute([$id]);$locked=$q->fetch(PDO::FETCH_ASSOC);
   if (!$locked || (string)$locked['state']!=='created' || (string)$locked['contact_id']!=='141132') throw new RuntimeException('Η τρέχουσα προσπάθεια δεν είναι η αναμενόμενη επιτυχημένη επαφή #141132. Δεν έγινε αλλαγή.');
   $q=$pdo->prepare("INSERT INTO wn_iphost_contact_live_attempts_archive (original_attempt_id,customer_id,state,payload_sha256,http_status,contact_id,original_created_at,original_updated_at,archive_reason) SELECT id,customer_id,state,payload_sha256,http_status,contact_id,created_at,updated_at,'Manual verified deletion of IPHOST contact 141132; prepare corrected contact' FROM wn_iphost_contact_live_attempts WHERE id=?");
   $q->execute([(int)$locked['id']]);if ($q->rowCount()!==1) throw new RuntimeException('Αποτυχία αρχειοθέτησης.');
   $q=$pdo->prepare('DELETE FROM wn_iphost_contact_live_attempts WHERE id=? AND customer_id=? AND state=? AND contact_id=?');$q->execute([(int)$locked['id'],$id,'created','141132']);
   if ($q->rowCount()!==1) throw new RuntimeException('Η αρχική προσπάθεια άλλαξε. Δεν έγινε ξεκλείδωμα.');
   $pdo->commit();$notice='Η προηγούμενη προσπάθεια αρχειοθετήθηκε και επιτράπηκε νέα προσπάθεια. Δεν στάλθηκε κανένα αίτημα στην IPHOST.';$record=null;$archiveCount++;
  } catch (Throwable $e) {$pdo->rollBack();throw $e;}
 }
} catch(Throwable $e) {$error=$e instanceof RuntimeException?$e->getMessage():'Αποτυχία βάσης δεδομένων. Δεν έγινε ξεκλείδωμα.';}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · IPHOST Contact Retry Unlock</title><style>body{font:15px system-ui;background:#eef3fa;color:#142943;margin:0}.wrap{max-width:850px;margin:30px auto;padding:0 18px}.hero{background:#0b2750;color:white;border-radius:14px;padding:24px}.card{background:white;border:1px solid #d9e2ef;border-radius:14px;padding:24px;margin-top:16px}pre{background:#122641;color:#eaf3ff;padding:16px;border-radius:8px;overflow:auto}.warn{color:#a34700}.error{color:#b02020}.ok{color:#126440}input[type=text]{padding:10px;border:1px solid #abc;border-radius:7px}button{background:#205dc4;color:white;border:0;border-radius:8px;padding:12px 18px}label{display:block;margin:14px 0}a{color:#175ab5}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><h1>IPHOST · Ασφαλές ξεκλείδωμα νέας επαφής</h1><p>WebNexus πελάτης #7 · Παλιά επαφή IPHOST #141132</p><strong>ΟΧΙ IPHOST API · ΟΧΙ ΝΕΟ CONTACT · ΟΧΙ DOMAIN ORDER</strong></header><section class="card"><p><a href="iphost-customer-contact-live-create.php?id=7">← LIVE προεπισκόπηση</a> · <a href="iphost-customer-contact-preflight.php?id=7">Preflight</a></p><?php if($error):?><p class="error"><strong><?=wnru_h($error)?></strong></p><?php endif;?><?php if($notice):?><p class="ok"><strong><?=wnru_h($notice)?></strong></p><?php endif;?><p>Αρχειοθετημένες προσπάθειες πελάτη: <strong><?= (int)$archiveCount ?></strong></p><?php if($record):?><h2>Υπάρχουσα καταγραφή</h2><pre><?=wnru_h(json_encode($record,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE))?></pre><?php else:?><p class="ok">Δεν υπάρχει ενεργή καταγραφή που να εμποδίζει τη νέα προσπάθεια.</p><?php endif;?><?php if($record && (string)$record['state']==='created' && (string)$record['contact_id']==='141132'):?><h2>Επιβεβαίωση διαγραφής</h2><p class="warn"><strong>ΜΗΝ χρησιμοποιήσεις τη φόρμα αν η επαφή #141132 υπάρχει ακόμη στην IPHOST.</strong> Πρώτα διέγραψέ την από την IPHOST και επιβεβαίωσε ότι δεν εμφανίζεται στη λίστα επαφών.</p><form method="post"><input type="hidden" name="csrf" value="<?=wnru_h($_SESSION['wn_iphost_retry_csrf'])?>"><label><input type="checkbox" name="approve" value="yes" required> Επιβεβαιώνω ότι διέγραψα την IPHOST επαφή #141132 και έλεγξα ότι δεν υπάρχει πλέον.</label><label>Πληκτρολόγησε <code>DELETED 141132</code>: <input type="text" name="confirmation" autocomplete="off" required></label><button type="submit">Αρχειοθέτηση και ξεκλείδωμα μίας νέας προσπάθειας</button></form><?php elseif($record):?><p class="warn">Η καταγραφή δεν αντιστοιχεί στην επαφή #141132. Δεν επιτρέπεται αυτόματο ξεκλείδωμα.</p><?php endif;?></section></main></body></html>

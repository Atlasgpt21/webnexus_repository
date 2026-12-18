<?php
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');

// Only test deployments; do not silently allow production use.
$isBeta = stripos(app_version(), 'beta') !== false;
$tables = [
 'wn_revolut_webhook_events','wn_revolut_sandbox_payment_attempts','wn_revolut_payment_intents',
 'domain_registration_snapshots','hpf_provisioning_events','pointer_contact_executions','wn_provisioning_authorizations','provisioning_jobs',
 'invoice_items','invoices','financial_transactions','payments','order_items','orders',
 'quote_events','quote_items','quotes','services','domains','domain_watchlist',
 'tickets','notifications','portal_notifications','customer_profiles',
 'recovery_codes','user_sessions','user_security'
];
// Explicitly preserved: payment_gateways, pricing/catalog, provider settings, audit logs, admins.
function wn_meta(PDO $db): array {
 $s=$db->query("SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'");
 $out=[]; foreach($s as $r){$out[$r['TABLE_NAME']]=strtoupper((string)$r['ENGINE']);} return $out;
}
function wn_columns(PDO $db): array {
 $s=$db->query("SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()");
 $out=[];foreach($s as $r){$out[$r['TABLE_NAME']][$r['COLUMN_NAME']]=true;}return $out;
}
function wn_count(PDO $db,string $table, string $where='1=1'): int {
 return (int)$db->query('SELECT COUNT(*) FROM `'.$table.'` WHERE '.$where)->fetchColumn();
}
$err='';$success='';$counts=[];$blocked=[];
$externalReviewNeeded=false;
try {
 $meta=wn_meta($pdo);$cols=wn_columns($pdo);
 if (!isset($meta['users']) || !isset($cols['users']['role'])) $blocked[]='Missing users.role';
 foreach($tables as $t) if(isset($meta[$t])) {
   if($meta[$t]!=='INNODB')$blocked[]="Non-transactional table: $t";
   $where=in_array($t,['recovery_codes','user_sessions','user_security','customer_profiles'],true)
     ? 'EXISTS (SELECT 1 FROM `users` u WHERE u.id=`'.$t.'`.user_id AND u.role=\'client\')' : '1=1';
   if(str_contains($where,'user_id') && !isset($cols[$t]['user_id'])){$blocked[]="Missing $t.user_id";continue;}
   $counts[$t]=wn_count($pdo,$t,$where);
 }
 if(isset($meta['users'])) $counts['users (clients only)']=wn_count($pdo,'users',"role='client'");
 // Unknown tables containing customer/transaction references must be reviewed before deleting.
 $known=array_fill_keys(array_merge($tables,['users']),true);
 $safe=['audit_logs','audit_log','security_audit','payment_gateways','domain_pricing','domain_pricing_rules','domain_pricing_core_overrides'];
 foreach($cols as $t=>$names) {
   if(isset($known[$t]) || in_array($t,$safe,true))continue;
   if(preg_match('/^(wp_|information_schema)/i',$t))continue;
   if(isset($names['order_id'])||isset($names['order_item_id'])||isset($names['customer_id'])||isset($names['payment_id'])||isset($names['invoice_id']))
      $blocked[]="Review unlisted dependent table: $t";
 }
 // Avoid deleting records of real financial operations even if user confirmed test-only.
 foreach(['invoices','invoice_items','financial_transactions'] as $t) if(($counts[$t]??0)>0) $blocked[]="Financial records exist in $t; manual review required";
 // Domain registration might have actually been provisioned outside this database.
 if(isset($meta['domains']) && isset($cols['domains']['provider_ref'])) {
   if(wn_count($pdo,'domains',"provider_ref IS NOT NULL AND TRIM(provider_ref)<>''")>0)
      $externalReviewNeeded=true;
 }
 // Block any provider job that is not explicitly test mode. Queued TEST jobs are only local records;
 // external execution must still be checked in the provider console before reset.
 if(isset($meta['provisioning_jobs'])) {
   if(!isset($cols['provisioning_jobs']['mode'])) $blocked[]='Missing provisioning_jobs.mode';
   elseif(wn_count($pdo,'provisioning_jobs',"LOWER(COALESCE(mode,'')) <> 'test'")>0)
     $blocked[]='Non-test provisioning jobs exist';
 }
 if(isset($meta['pointer_contact_executions'])) {
   if(!isset($cols['pointer_contact_executions']['status'])) $blocked[]='Missing pointer_contact_executions.status';
   elseif(wn_count($pdo,'pointer_contact_executions',"LOWER(COALESCE(status,'')) NOT IN ('provider_rejected','test_simulated','rejected','failed')")>0)
     $blocked[]='Pointer contact execution with unverified status exists';
 }
 // Never disable foreign key checks; block if foreign keys reference deletion targets.
 $q=$pdo->query("SELECT TABLE_NAME,REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL");
 foreach($q as $r) if(isset($known[$r['TABLE_NAME']])||isset($known[$r['REFERENCED_TABLE_NAME']]))
    $blocked[]='Foreign key dependency requires review: '.$r['TABLE_NAME'].' -> '.$r['REFERENCED_TABLE_NAME'];
 if($_SERVER['REQUEST_METHOD']==='POST') {
   if(!verify_csrf())throw new RuntimeException('Invalid CSRF token');
   if(!$isBeta)throw new RuntimeException('Reset locked outside beta');
   if($blocked)throw new RuntimeException('Preflight blocked reset. No data changed.');
   if($externalReviewNeeded && ($_POST['provider_verified']??'')!=='1')
      throw new RuntimeException('External provider verification is required. No data changed.');
   if(($_POST['confirmation']??'')!=='RESET TEST DATA' || ($_POST['understand']??'')!=='1')throw new RuntimeException('Confirmation missing');
   if(($_POST['backup']??'')!=='1' || ($_POST['test_only']??'')!=='1')throw new RuntimeException('Backup and test-only confirmation required');
   // Re-evaluate provider references at submission; fail closed if the database changed.
   if($externalReviewNeeded && ($_POST['provider_verified']??'')!=='1') throw new RuntimeException('Provider verification missing');
   $pdo->beginTransaction();
   try {
     foreach($tables as $t) {
       if(!isset($meta[$t]))continue;
       if(in_array($t,['recovery_codes','user_sessions','user_security','customer_profiles'],true)) {
         $sql='DELETE x FROM `'.$t.'` x INNER JOIN `users` u ON u.id=x.user_id WHERE u.role=\'client\'';
       } else $sql='DELETE FROM `'.$t.'`';
       $pdo->exec($sql);
     }
     $pdo->exec("DELETE FROM `users` WHERE role='client'");
     $pdo->commit();
     $success='Reset completed. Administrator accounts and configuration were preserved.';
     foreach($counts as $t=>$_) $counts[$t]=0;
     // Audit is best-effort and never stores credentials.
     try{audit($pdo,'test_data.reset',(int)$_SESSION['uid'],['build'=>app_version()]);}catch(Throwable $ignored){}
   } catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
 }
} catch(Throwable $e){$err=$e->getMessage();}
function h($s){return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
?>
<!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>WebNexus | Safe Test Reset</title><style>
:root{color-scheme:dark}body{margin:0;background:#081421;color:#eaf3ff;font:15px system-ui,Arial}.wrap{max-width:1000px;margin:45px auto;padding:0 20px}h1{font-size:29px}p{color:#b1c4d8;line-height:1.6}.panel{border:1px solid #294158;border-radius:15px;background:#102238;padding:22px;margin:18px 0}.warn{border-color:#ad7038;background:#332719}.err{border-color:#c95066;background:#351923}.ok{border-color:#39896c;background:#12352d}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:9px}.item{padding:11px;border:1px solid #294158;border-radius:9px}.item strong{float:right}label{display:block;margin:13px 0}input[type=text]{padding:12px;width:100%;box-sizing:border-box;background:#081421;color:white;border:1px solid #54718c;border-radius:8px}button{padding:13px 20px;border:0;border-radius:9px;background:#d85770;color:#fff;font-weight:800;cursor:pointer}button:disabled{opacity:.4}a{color:#8ad8fc}small{color:#a6bed2}
</style><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><a href="/">← Dashboard</a><h1>WebNexus — Safe Test Reset R2</h1><p>Προεπισκόπηση των εγγραφών προς διαγραφή. Η διαδικασία χρησιμοποιεί transaction και rollback σε σφάλμα. Δεν αλλάζει τιμοκαταλόγους, gateways, διαχειριστές ή ρυθμίσεις.</p>
<?php if($success):?><div class="panel ok"><?=h($success)?></div><?php endif;?>
<?php if($err):?><div class="panel err"><?=h($err)?></div><?php endif;?>
<?php if($blocked):?><div class="panel warn"><b>RESET BLOCKED — manual review required</b><ul><?php foreach(array_unique($blocked) as $b):?><li><?=h($b)?></li><?php endforeach;?></ul></div><?php endif;?>
<div class="panel"><h2>Preview — <?=array_sum($counts)?> records</h2><div class="grid"><?php foreach($counts as $t=>$n):?><div class="item"><?=h($t)?> <strong><?=number_format($n)?></strong></div><?php endforeach;?></div></div>
<div class="panel warn"><h2>Permanent deletion</h2><p>Προϋποθέσεις: πλήρες SQL backup, αποκλειστικά δοκιμαστικές συναλλαγές, beta installation και κανένας ενεργός εξωτερικός provisioning job. Η διαγραφή δεν αναιρεί ενέργειες σε Pointer, Revolut ή άλλους παρόχους.</p>
<?php if($externalReviewNeeded):?><p><b>ΑΠΑΙΤΕΙΤΑΙ ΕΞΩΤΕΡΙΚΟΣ ΕΛΕΓΧΟΣ:</b> υπάρχουν αναφορές παρόχου. Μόνο αφού επιβεβαιωθούν στον λογαριασμό του παρόχου μπορεί να εκτελεστεί reset.</p><?php endif;?>
<?php if(!$isBeta):?><b>LOCKED: non-beta build</b><?php elseif($blocked):?><b>LOCKED: preflight warnings</b><?php else:?>
<form method="post" onsubmit="return confirm('Οριστική διαγραφή δοκιμαστικών δεδομένων;');"><input type="hidden" name="csrf" value="<?=h(csrf())?>">
<?php if($externalReviewNeeded):?><label><input type="checkbox" name="provider_verified" value="1" required> Έλεγξα απευθείας στην Pointer και στους άλλους παρόχους ότι δεν υπάρχει πραγματική κατοχύρωση, πληρωμή ή ενεργή υπηρεσία από αυτές τις δοκιμές.</label><?php endif;?>
<label><input type="checkbox" name="backup" value="1" required> Έχω πλήρες SQL backup.</label>
<label><input type="checkbox" name="test_only" value="1" required> Δεν υπάρχουν πραγματικές πληρωμές, φορολογικά παραστατικά ή ενεργές υπηρεσίες.</label>
<label><input type="checkbox" name="understand" value="1" required> Κατανοώ ότι η διαγραφή είναι οριστική.</label>
<label>Πληκτρολόγησε RESET TEST DATA<input type="text" name="confirmation" autocomplete="off" required pattern="RESET TEST DATA"></label>
<button type="submit">Delete test data</button></form><?php endif;?></div><small>Μετά τον έλεγχο, αφαιρέστε το test-reset-audit.php από τον server. Το reset επιτρέπεται μόνο όσο το περιβάλλον παραμένει beta.</small></main><script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>

<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require __DIR__.'/includes/customer-account-functions.php';
require __DIR__.'/includes/wn-customer360-shared.php';
header('Cache-Control: no-store, private');
if(empty($_SESSION['uid'])||($_SESSION['role']??'')!=='client'||!empty($_SESSION['preauth_uid'])){header('Location: /customer-login.php');exit;}
$uid=(int)$_SESSION['uid'];
if(!empty($_SESSION['last_activity'])&&time()-(int)$_SESSION['last_activity']>1800){$_SESSION=[];session_destroy();header('Location: /customer-login.php?expired=1');exit;}
if(!function_exists('touch_session')||!touch_session($pdo,$uid)){$_SESSION=[];session_destroy();header('Location: /customer-login.php');exit;}
$_SESSION['last_activity']=time();$error='';$success='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 if(!verify_csrf())$error='Η συνεδρία έληξε. Ανανέωσε τη σελίδα.';
 else try{
  $d=wn26_validate($pdo);
  $pdo->beginTransaction();
  $check=$pdo->prepare('SELECT id FROM users WHERE email=? AND id<>? LIMIT 1');$check->execute([$d['email'],$uid]);if($check->fetchColumn())throw new RuntimeException('Το email χρησιμοποιείται ήδη.');
  // Changing login email requires a separate verified-email workflow.
  $old=$pdo->prepare('SELECT email FROM users WHERE id=?');$old->execute([$uid]);
  if(strcasecmp((string)$old->fetchColumn(),$d['email'])!==0)throw new RuntimeException('Η αλλαγή email απαιτεί ξεχωριστή επαλήθευση. Διατήρησε το υπάρχον email.');
  wn26_store($pdo,$uid,$d);$pdo->commit();require_once __DIR__.'/includes/wn-iphost-auto-sync.php';$syncStatus=wn_iphost_auto_sync($pdo,$uid);$success='Τα στοιχεία του λογαριασμού αποθηκεύτηκαν.';if($syncStatus!=='synced'&&$syncStatus!=='already_synced')$success.=' Η ενημέρωση IPHOST εκκρεμεί (' . $syncStatus . ').';
 }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();$error=$e instanceof RuntimeException?$e->getMessage():'Δεν ήταν δυνατή η αποθήκευση.';error_log('WebNexus self profile: '.get_class($e));}
}
try{$c=wn26_load($pdo,$uid);}catch(Throwable $e){http_response_code(503);exit('Το προφίλ δεν είναι διαθέσιμο.');}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Τα στοιχεία μου | WebNexus</title><link rel="stylesheet" href="/assets/wn-customer360-v25.css?v=25"><link rel="stylesheet" href="/assets/wn-customer360-v28.css?v=28"><link rel="stylesheet" href="/assets/wn-customer-register-v26.css?v=26"><script defer src="/assets/wn-customer360-v28.js?v=30"></script></head><body class="wn22-editor"><main class="wn22-shell"><div class="wn22-top"><a class="wn22-back" href="/customer-dashboard.php">← Ο λογαριασμός μου</a><span class="wn22-flag">WEBNEXUS · CUSTOMER 360</span></div><div class="wn22-card"><div class="wn22-hero"><small>WEBNEXUS · CUSTOMER AREA</small><h1>Τα στοιχεία μου</h1><p>Ενιαίο προφίλ για WebNexus και IPHOST</p></div><?php if($error):?><div class="wn26-alert" role="alert"><?=e($error)?></div><?php endif;?><?php if($success):?><div class="wn26-alert wn26-ok" role="status"><?=e($success)?></div><?php endif;?><?php wn_customer_editor($c,$uid); ?></div></main></body></html>

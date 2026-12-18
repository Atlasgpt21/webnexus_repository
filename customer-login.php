<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
header('Cache-Control: no-store, private');
$back=isset($_SESSION['wn_pending_domain'])?'/domain-store.php':'/customer-dashboard.php';
if (isset($_GET['return']) && is_string($_GET['return'])) {
  $candidate=$_GET['return']; $parts=parse_url($candidate);
  if (is_array($parts) && ($parts['scheme']??'')==='https' && in_array(strtolower($parts['host']??''),['webnexus.gr','www.webnexus.gr'],true) && !isset($parts['user']) && !isset($parts['pass'])) $back=$candidate;
}
if ($_SERVER['REQUEST_METHOD']==='POST') {
  $candidate=(string)($_POST['return']??''); $parts=parse_url($candidate);
  if(is_array($parts)&&($parts['scheme']??'')==='https'&&in_array(strtolower($parts['host']??''),['webnexus.gr','www.webnexus.gr'],true)&&!isset($parts['user'])&&!isset($parts['pass'])) $back=$candidate;
}
// Only explicitly approved local pages can receive the authenticated customer.
$localReturn = (string)($_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['return'] ?? '') : ($_GET['return'] ?? ''));
if (in_array($localReturn, ['/customer-dashboard.php','/customer-shop.php','/domain-store.php'], true)) {
  $back = $localReturn;
}
$registerUrl = 'customer-register.php?return=' . rawurlencode($back);
$error='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
  if(!verify_csrf()) { http_response_code(403); $error='Η συνεδρία έληξε. Δοκιμάστε ξανά.'; }
  else {
    $email=strtolower(trim((string)($_POST['email']??''))); $pass=(string)($_POST['password']??'');
    $user=null;
    if(filter_var($email,FILTER_VALIDATE_EMAIL) && strlen($pass)<=1024) { $s=$pdo->prepare('SELECT id,name,email,password_hash,role,status FROM users WHERE email=? LIMIT 1'); $s->execute([$email]); $user=$s->fetch()?:null; }
    if($user && $user['role']==='client' && $user['status']==='active' && password_verify($pass,(string)$user['password_hash'])) {
      session_regenerate_id(true);
      $wnPending=$_SESSION['wn_pending_domain']??null;
      $_SESSION=['uid'=>(int)$user['id'],'role'=>'client','name'=>$user['name'],'last_activity'=>time(),'csrf'=>bin2hex(random_bytes(32))];
      if(is_string($wnPending)) $_SESSION['wn_pending_domain']=$wnPending;
      register_session($pdo,(int)$user['id']);
      audit($pdo,'customer.login.success',(int)$user['id']);
      // Preserve the originating shopping journey (or return to the public homepage).
      // Customer session remains on portal.webnexus.gr; never expose its cookie to other hosts.
      session_write_close();
      header('Location: '.$back, true, 303); exit;
    }
    usleep(350000); $error='Μη έγκυρα στοιχεία σύνδεσης.';
    audit($pdo,'customer.login.failed',null);
  }
}
?><!doctype html>
<html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><meta name="theme-color" content="#09142b"><title>Σύνδεση πελάτη | WebNexus</title>
<link rel="stylesheet" href="/assets/css/customer-login.css?v=1.0.0"><link rel="stylesheet" href="/assets/css/webnexus-premium-global.css?v=9.0.0"></head><body>
<div class="shell"><aside class="hero" aria-label="WebNexus"><div class="hero-content"><div class="eyebrow">Your digital infrastructure</div><h1>Ο ψηφιακός σου κόσμος.<br><span>Σε ένα μέρος.</span></h1><p>Ο λογαριασμός σου στη WebNexus είναι το σημείο εκκίνησης για τη διαχείριση των ψηφιακών σου υπηρεσιών.</p></div><div class="hero-foot">© <?=date('Y')?> WebNexus · Customer Access</div></aside>
<main class="panel"><div class="content"><a class="brand customer-logo" href="https://webnexus.gr/"><img class="official-logo" src="assets/webnexus-logo.png" alt="WebNexus — Build Connect Grow" width="340" loading="eager"></a><span class="pill"><span class="dot"></span>WEBNEXUS CUSTOMER ACCESS</span><h2>Καλώς ήρθες ξανά.</h2><p class="intro">Συνδέσου με τα στοιχεία του λογαριασμού WebNexus για να συνεχίσεις με ασφάλεια.</p>
<?php if($error): ?><div class="error" role="alert"><?=e($error)?></div><?php endif; ?>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="return" value="<?=e($back)?>"><div class="field"><label for="email">Διεύθυνση email</label><input id="email" type="email" name="email" autocomplete="username" placeholder="name@example.com" value="<?=e((string)($_POST['email']??''))?>" required autofocus></div><div class="field"><label for="password">Κωδικός πρόσβασης</label><input id="password" type="password" name="password" autocomplete="current-password" placeholder="Εισάγετε τον κωδικό σας" required></div><button class="submit" type="submit">Σύνδεση στον λογαριασμό →</button></form><div class="account-links"><a href="<?=e($registerUrl)?>">Δημιουργία λογαριασμού</a><a href="customer-recover.php">Ξέχασα τον κωδικό μου</a></div>
<div class="secure"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg><span>Η σύνδεση πραγματοποιείται μέσω του WebNexus Portal. Δεν χρειάζεται λογαριασμός WordPress.</span></div><div class="bottom"><a class="back" href="https://webnexus.gr/">← Επιστροφή στο webnexus.gr</a><span class="support">Χρειάζεσαι βοήθεια; <a class="back" href="mailto:info@webnexus.gr">Επικοινωνία</a></span></div></div></main></div></body></html>

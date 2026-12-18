<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if(!admin()){http_response_code(403);exit('Forbidden');}
require_once __DIR__.'/../includes/iphost-order-monitor.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'");
function wnom_h($s):string{return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
$result=null;$error=null;
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
 try{
  if(!verify_csrf())throw new RuntimeException('Μη έγκυρο CSRF token.');
  $id=trim((string)($_POST['iphost_order_id']??''));
  $result=wn_iphost_order_probe($pdo,$id);
 }catch(Throwable $e){$error=$e instanceof InvalidArgumentException||$e instanceof RuntimeException?$e->getMessage():'Αποτυχία ελέγχου.';}
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · IPHOST Order Monitor</title><style>*{box-sizing:border-box}body{font:15px system-ui,Arial;background:#f1f5fb;color:#162b4b;margin:0}.wrap{max-width:920px;margin:30px auto;padding:0 18px}.hero{background:linear-gradient(110deg,#10223e,#245eb3);color:#fff;border-radius:16px;padding:26px}.card{background:#fff;border:1px solid #dbe5f3;border-radius:13px;padding:24px;margin-top:18px}.badge{background:#ffedce;color:#825100;padding:8px 12px;border-radius:8px;display:inline-block;font-weight:700}input{padding:12px;border:1px solid #cbd8ea;border-radius:8px;width:290px;max-width:100%}button{background:#245ec4;color:#fff;padding:12px 18px;border:0;border-radius:8px;cursor:pointer}pre{white-space:pre-wrap;overflow-wrap:anywhere;background:#112541;color:#eef5ff;padding:20px;border-radius:10px}a{color:#245ec4}p{line-height:1.6}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><small>WEBNEXUS · IPHOST</small><h1>Order Monitoring</h1><span class="badge">READ ONLY · LIVE PURCHASE DISABLED</span><p>Έλεγχος πραγματικού IPHOST Order ID. Δεν πραγματοποιείται δημιουργία επαφής, αγορά domain ή μεταβολή δεδομένων.</p></header><section class="card"><a href="/admin/orders.php">← Παραγγελίες</a><h2>Έλεγχος παραγγελίας</h2><form method="post"><label for="order">IPHOST Order ID (όχι WebNexus Order ID)</label><p><input id="order" name="iphost_order_id" inputmode="numeric" pattern="[0-9]+" maxlength="32" required value="<?=wnom_h($_POST['iphost_order_id']??'')?>"> <button type="submit">Έλεγχος IPHOST</button></p><input type="hidden" name="csrf" value="<?=wnom_h(csrf())?>"></form><p>Οι άγνωστες ή κενές απαντήσεις παραμένουν σε αναμονή επαλήθευσης. Το HTTP 200 και το success:true δεν αποδεικνύουν κατοχύρωση.</p></section><?php if($error!==null):?><section class="card"><strong><?=wnom_h($error)?></strong></section><?php endif;?><?php if($result!==null):?><section class="card"><h2>Αποτέλεσμα</h2><span class="badge">Αναμονή επαλήθευσης</span><pre><?=wnom_h(json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE))?></pre><p>Εμφανίζονται μόνο τεχνικά μεταδεδομένα και ονόματα πεδίων, όχι το πλήρες σώμα απάντησης ή προσωπικά στοιχεία.</p></section><?php endif;?></main></body></html>

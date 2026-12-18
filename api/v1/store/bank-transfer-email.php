<?php
declare(strict_types=1);
require dirname(__DIR__,3).'/includes/bootstrap.php';
require_once dirname(__DIR__,3).'/includes/pointer-checkout-settings.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
$origin=(string)($_SERVER['HTTP_ORIGIN']??'');
$allowed=['https://webnexus.gr','https://www.webnexus.gr','https://portal.webnexus.gr'];
if($origin!=='' && in_array($origin,$allowed,true)){
 header('Access-Control-Allow-Origin: '.$origin);
 header('Access-Control-Allow-Credentials: true');
 header('Access-Control-Allow-Headers: Content-Type');
 header('Access-Control-Allow-Methods: POST, OPTIONS');
 header('Vary: Origin');
}
if($_SERVER['REQUEST_METHOD']==='OPTIONS'){http_response_code(204);exit;}
function bank_out(int $code,array $data):never {http_response_code($code);echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;}
if($_SERVER['REQUEST_METHOD']!=='POST')bank_out(405,['ok'=>false,'message'=>'Method not allowed.']);
if($origin!==''&&!in_array($origin,$allowed,true))bank_out(403,['ok'=>false,'message'=>'Origin denied.']);
$d=json_decode(file_get_contents('php://input')?:'',true);
$oid=is_array($d)?(int)($d['order_id']??0):0;
if($oid<1)bank_out(422,['ok'=>false,'message'=>'Invalid order.']);
$grant=$_SESSION['wn_checkout_order_grants'][(string)$oid]??null;
if(!is_array($grant)||($grant['expires']??0)<time()||($grant['user_id']??0)<1)bank_out(403,['ok'=>false,'message'=>'Checkout session expired.']);
$uid=(int)$grant['user_id'];
$st=$pdo->prepare("SELECT o.id,o.user_id,o.total,o.currency,o.payment_status,o.status,o.order_source,u.email,u.name FROM orders o JOIN users u ON u.id=o.user_id WHERE o.id=? LIMIT 1");
$st->execute([$oid]);$order=$st->fetch();
if(!$order||(int)$order['user_id']!==$uid||$order['payment_status']!=='unpaid'||$order['status']!=='pending_payment'||$order['currency']!=='EUR')bank_out(409,['ok'=>false,'message'=>'Order is not eligible.']);
// Require explicit bank-transfer selection in the audit event created by checkout.
// This is enforced via the dedicated order flag below, set by the patched checkout endpoint.
$methodCheck=$pdo->prepare('SELECT payment_method FROM wn_bank_transfer_orders WHERE order_id=? LIMIT 1');
$methodCheck->execute([$oid]);
if($methodCheck->fetchColumn()!=='bank_transfer')bank_out(409,['ok'=>false,'message'=>'Bank transfer was not selected for this order.']);
if ($order['order_source']==='pointer_manual') {
 try {
  $bank=WnPointerCheckoutSettings::bank($pdo);
 } catch (RuntimeException $e) {
  error_log('Pointer bank instructions configuration unavailable.');
  bank_out(503,['ok'=>false,'message'=>'Οι τραπεζικές οδηγίες δεν είναι διαθέσιμες. Επικοινώνησε με τη WebNexus.']);
 }
} else {
 $bank=['iban'=>'TEST - NO TRANSFER','bic'=>'TEST','beneficiary'=>'TEST'];
}
// One-time delivery guard. Failed sends can be retried by a new request after 5 minutes.
try{
 $pdo->beginTransaction();
 $lock=$pdo->prepare('SELECT mail_state,attempted_at FROM wn_bank_transfer_orders WHERE order_id=? FOR UPDATE');$lock->execute([$oid]);$row=$lock->fetch();
 if(!$row){$pdo->rollBack();bank_out(409,['ok'=>false]);}
 if($row['mail_state']==='sent'){$pdo->commit();bank_out(200,['ok'=>true,'already_sent'=>true]);}
 if($row['mail_state']==='sending' && strtotime((string)$row['attempted_at'])>time()-300){$pdo->rollBack();bank_out(409,['ok'=>false,'message'=>'Email delivery already in progress.']);}
 $pdo->prepare("UPDATE wn_bank_transfer_orders SET mail_state='sending',attempted_at=NOW() WHERE order_id=?")->execute([$oid]);$pdo->commit();
}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();error_log('Bank instructions storage: '.get_class($e));bank_out(503,['ok'=>false,'message'=>'Email delivery unavailable.']);}
$iban=$bank['iban'];$bic=$bank['bic'];$beneficiary=$bank['beneficiary'];
$amount=number_format((float)$order['total'],2,',','.').' €';
$reference='WEBNEXUS-'.$oid;
$e=static fn(string $x):string=>htmlspecialchars($x,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$items=$pdo->prepare('SELECT description,quantity FROM order_items WHERE order_id=? ORDER BY id');$items->execute([$oid]);
$lines='';foreach($items->fetchAll() as $item)$lines.='<tr><td style="padding:10px 0;border-bottom:1px solid #e8edf5">'.$e((string)$item['description']).'</td><td style="text-align:right;border-bottom:1px solid #e8edf5">'.(int)$item['quantity'].'</td></tr>';
$html='<!doctype html><html lang="el"><meta charset="utf-8"><body style="margin:0;background:#f3f6fb;font-family:Arial,sans-serif;color:#1a2943"><div style="max-width:640px;margin:30px auto;background:#fff;border-radius:18px;overflow:hidden"><div style="padding:28px 34px;background:#0b1b39;color:white"><div style="font-size:27px;font-weight:bold">Web<span style="color:#53a6ff">Nexus</span></div><div style="font-size:11px;letter-spacing:2px;margin-top:5px">BUILD · CONNECT · GROW</div></div><div style="padding:34px"><div style="padding:12px 15px;background:#fff4d8;border-radius:9px;color:#865400;font-weight:bold">SAFE TEST — ΜΗΝ ΠΡΑΓΜΑΤΟΠΟΙΗΣΕΤΕ ΠΡΑΓΜΑΤΙΚΗ ΚΑΤΑΘΕΣΗ</div><h2 style="margin:26px 0 8px">Οδηγίες τραπεζικής κατάθεσης</h2><p>Αγαπητέ/ή '.$e((string)$order['name']).',</p><p>Η παραγγελία <strong>#'.$oid.'</strong> καταχωρήθηκε με κατάσταση <strong>Αναμονή πληρωμής</strong>. Παρακάτω θα βρείτε τα στοιχεία κατάθεσης για μελλοντική χρήση όταν ενεργοποιηθούν οι πραγματικές πληρωμές.</p><table style="width:100%;border-collapse:collapse">'.$lines.'</table><p style="font-size:24px;font-weight:bold">'.$e($amount).'</p><div style="background:#f4f8ff;border:1px solid #dce9ff;padding:20px;border-radius:12px"><p><strong>Τράπεζα:</strong> Revolut Bank UAB</p><p><strong>Δικαιούχος:</strong> '.$e($beneficiary).'</p><p><strong>IBAN:</strong> <span style="font-size:18px;font-weight:bold">TEST - NO TRANSFER</span></p><p><strong>BIC/SWIFT:</strong> '.$bic.'</p><p><strong>Αιτιολογία:</strong> '.$reference.'</p></div><p>Όταν ενεργοποιηθούν οι πραγματικές πληρωμές, η παραγγελία θα εξοφλείται μόνο μετά από επιβεβαίωση της πίστωσης. Καμία υπηρεσία hosting ή domain δεν ενεργοποιείται αυτόματα στο SAFE TEST.</p><p>Για βοήθεια: <a href="mailto:info@webnexus.gr">info@webnexus.gr</a></p></div><div style="padding:20px 34px;background:#f4f7fc;font-size:12px;color:#6c7890">WebNexus · Αυτοματοποιημένο ενημερωτικό μήνυμα δοκιμαστικού περιβάλλοντος</div></div></body></html>';
try{
 if ($order['order_source']==='pointer_manual') {
  $html='<!doctype html><html lang="el"><meta charset="utf-8"><body>'.
   '<h1>Οδηγίες τραπεζικής κατάθεσης</h1><p>Αγαπητέ/ή '.$e((string)$order['name']).',</p>'.
   '<p>Η παραγγελία #'.$oid.' αναμένει επιβεβαίωση πληρωμής.</p><table>'.$lines.'</table>'.
   '<p><strong>Σύνολο: '.$e($amount).'</strong></p><p>Τράπεζα: Revolut Bank UAB<br>'.
   'Δικαιούχος: '.$e($beneficiary).'<br>IBAN: '.$e($iban).'<br>BIC/SWIFT: '.$e($bic).
   '<br>Αιτιολογία: '.$e($reference).'</p>'.
   '<p>Η πληρωμή επιβεβαιώνεται μόνο μετά τον έλεγχο της τραπεζικής πίστωσης. '.
   'Η διαθεσιμότητα δεν είναι κράτηση: μετά την εξόφληση η WebNexus ελέγχει και αγοράζει το domain χειροκίνητα.</p>'.
   '<p>Για βοήθεια: <a href="mailto:info@webnexus.gr">info@webnexus.gr</a></p></body></html>';
 }
 $cfg=wn_mail_cfg($pdo,'info');
 if(empty($cfg['smtp_host'])||empty($cfg['username'])||empty($cfg['password']))throw new RuntimeException('SMTP not configured');
 $from=(string)$cfg['username'];
 if(!filter_var($from,FILTER_VALIDATE_EMAIL))throw new RuntimeException('Invalid SMTP sender');
 wn_smtp_send($cfg,$from,'WebNexus',[(string)$order['email']],[],'WebNexus | Οδηγίες τραπεζικής κατάθεσης #'.$oid,$html,[],['html'=>true]);
 $pdo->prepare("UPDATE wn_bank_transfer_orders SET mail_state='sent',sent_at=NOW(),last_error=NULL WHERE order_id=?")->execute([$oid]);
 audit($pdo,'store.bank_transfer.instructions_sent',$uid,['order_id'=>$oid,'mode'=>$order['order_source']==='pointer_manual'?'live':'safe_test']);
 bank_out(200,['ok'=>true,'sent'=>true,'order_id'=>$oid]);
}catch(Throwable $ex){
  error_log('Bank instructions delivery: '.get_class($ex));
 $pdo->prepare("UPDATE wn_bank_transfer_orders SET mail_state='failed',last_error='smtp_delivery_failed' WHERE order_id=?")->execute([$oid]);
 bank_out(503,['ok'=>false,'message'=>'The order exists, but email delivery could not be confirmed.']);
}

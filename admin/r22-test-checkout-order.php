<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
$message=''; $newId=0;
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!verify_csrf()) { http_response_code(403); $message='Μη έγκυρη επιβεβαίωση ασφαλείας.'; }
    elseif (($_POST['confirm'] ?? '') !== 'CREATE TEST ORDER') { $message='Απαιτείται ρητή επιβεβαίωση.'; }
    else {
        $customer=(int)($_POST['customer_id'] ?? 0);
        try {
            $st=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='client' AND status='active' LIMIT 1");
            $st->execute([$customer]);
            if (!$st->fetchColumn()) throw new RuntimeException('Επίλεξε ενεργό πελάτη.');
            $pdo->beginTransaction();
            $st=$pdo->prepare("INSERT INTO orders(user_id,created_by,status,total,currency,payment_status,provisioning_status,order_source,created_at) VALUES(?,?,'draft',1.00,'EUR','unpaid','not_started','admin',NOW())");
            $st->execute([$customer,(int)$_SESSION['uid']]);
            $newId=(int)$pdo->lastInsertId();
            $st=$pdo->prepare("INSERT INTO order_items(order_id,item_type,description,reference,quantity,unit_gross,unit_net,vat_pct,vat_amount,provider_cost,billing_type,pricing_mode,price_override_reason) VALUES(?,'custom_service','INTERNAL CHECKOUT TEST - DO NOT FULFIL',NULL,1,1.00,0.81,24.00,0.19,0.00,'one_off','custom','Internal non-production checkout test')");
            $st->execute([$newId]);
            $pdo->commit();
            audit($pdo,'checkout.test_order.created',(int)$_SESSION['uid'],['order_id'=>$newId,'customer_id'=>$customer,'amount'=>'1.00','no_gateway_call'=>true]);
            $message='Δημιουργήθηκε δοκιμαστική ανεξόφλητη παραγγελία #'.$newId.'. Δεν πραγματοποιήθηκε χρέωση.';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('WN checkout test order creation failed: '.get_class($e));
            $message='Δεν δημιουργήθηκε παραγγελία. Έλεγξε τη δομή της βάσης ή τα logs.';
        }
    }
}
$customers=$pdo->query("SELECT id,name,email FROM users WHERE role='client' AND status='active' ORDER BY id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
function wn_test_h($v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Δοκιμαστική παραγγελία | WebNexus</title><style>body{font-family:system-ui,Arial;background:#f2f6fd;color:#112b52;margin:0;padding:32px}.panel{max-width:740px;margin:25px auto;background:#fff;border:1px solid #dce6f4;border-radius:20px;padding:32px;box-shadow:0 15px 45px #173b6810}.head{background:linear-gradient(115deg,#102750,#1956a1);color:white;padding:28px;border-radius:16px}h1{margin:0 0 8px}p{line-height:1.6}label{display:block;font-weight:700;margin:20px 0 8px}select,input,button{font:inherit;padding:12px;border-radius:9px;border:1px solid #a8bdd8}select,input{width:100%;box-sizing:border-box}button{margin-top:20px;background:#1459c7;color:white;font-weight:700;cursor:pointer;border:0}.note{background:#edf5ff;border-radius:10px;padding:14px}.result{background:#eaf8f1;padding:14px;border-radius:10px}a{color:#1956a1}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="panel"><div class="head"><h1>WebNexus · Checkout Test Order</h1><div>Δημιουργία μίας ανεξόφλητης παραγγελίας 1,00 € χωρίς εξωτερικές ενέργειες.</div></div><p class="note"><strong>Ασφαλής δοκιμή:</strong> Δεν καλεί τη Revolut, δεν δημιουργεί τιμολόγιο, δεν ενεργοποιεί υπηρεσία και δεν αλλάζει το Production Gate. Η παραγγελία είναι πραγματική εγγραφή στη βάση, αποκλειστικά για εσωτερικό έλεγχο. Μην τη χρησιμοποιήσεις για πραγματική χρέωση.</p><?php if($message):?><p class="result"><?=wn_test_h($message)?></p><?php endif;?><?php if($newId):?><p><a href="/admin/order.php?id=<?=$newId?>">Άνοιγμα παραγγελίας #<?=$newId?></a></p><?php endif;?><form method="post"><input type="hidden" name="csrf" value="<?=wn_test_h(csrf())?>"><label for="customer">Πελάτης</label><select id="customer" name="customer_id" required><option value="">Επίλεξε πελάτη</option><?php foreach($customers as $c):?><option value="<?=(int)$c['id']?>">#<?=(int)$c['id']?> · <?=wn_test_h($c['name'] ?? '')?> · <?=wn_test_h($c['email'] ?? '')?></option><?php endforeach;?></select><label for="confirm">Πληκτρολόγησε CREATE TEST ORDER</label><input id="confirm" name="confirm" autocomplete="off" required placeholder="CREATE TEST ORDER"><button type="submit">Δημιουργία δοκιμαστικής παραγγελίας 1,00 €</button></form><p><a href="/admin/orders.php">← Παραγγελίες</a></p></main></body></html>

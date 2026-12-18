<?php
require_once __DIR__.'/offer-cash.php';
function wn_quote_num(int $id):string{return 'WN-Q-'.date('Y').'-'.str_pad((string)$id,5,'0',STR_PAD_LEFT);}
function wn_quote_recalc(PDO $pdo,int $qid):void{$s=$pdo->prepare("SELECT COALESCE(SUM(quantity*unit_net),0) n,COALESCE(SUM(quantity*vat_amount),0) v,COALESCE(SUM(quantity*unit_gross),0) g FROM quote_items WHERE quote_id=?");$s->execute([$qid]);$r=$s->fetch();$pdo->prepare('UPDATE quotes SET subtotal_net=?,vat_total=?,total_gross=? WHERE id=?')->execute([(float)$r['n'],(float)$r['v'],(float)$r['g'],$qid]);}
function wn_quote_event(PDO $pdo,int $qid,string $event,?int $uid,array $meta=[]):void{$pdo->prepare('INSERT INTO quote_events(quote_id,event,meta,created_by) VALUES(?,?,?,?)')->execute([$qid,$event,json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$uid]);}
function wn_quote_load(PDO $pdo,int $id):array{$s=$pdo->prepare('SELECT q.*,u.name customer_name,u.email customer_email FROM quotes q JOIN users u ON u.id=q.user_id WHERE q.id=?');$s->execute([$id]);$q=$s->fetch();if(!$q)throw new RuntimeException('Quote not found.');$s=$pdo->prepare('SELECT qi.*,hp.name hosting_name,hp.provider_package FROM quote_items qi LEFT JOIN hosting_packages hp ON hp.id=qi.hosting_package_id WHERE qi.quote_id=? ORDER BY qi.sort_order,qi.id');$s->execute([$id]);$q['items']=$s->fetchAll();return $q;}
function wn_quote_public_url(array $q):string{return 'https://portal.webnexus.gr/quote.php?t='.rawurlencode((string)$q['public_token']);}

/** R20.13: Create a pending-payment order from an accepted public quote. */
function wn_quote_payment_order(PDO $pdo,array $q): int {
    $ownsTransaction=!$pdo->inTransaction();
    if($ownsTransaction)$pdo->beginTransaction();
    try{
        $lock=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $s=$pdo->prepare('SELECT * FROM quotes WHERE id=?'.$lock);$s->execute([(int)$q['id']]);$current=$s->fetch(PDO::FETCH_ASSOC);
        if(!is_array($current))throw new RuntimeException('Η προσφορά δεν είναι πλέον διαθέσιμη.');
        $q=$current;
        if(($q['payment_method']??'online')==='cash'){
            wn_offer_cash_require_storage($pdo,false);
            if($q['status']!=='accepted')throw new RuntimeException('Απαιτείται πρώτα αποδοχή της προσφοράς μετρητών.');
        }
        $existing=(int)($q['payment_order_id']??0);
        if($existing>0){
            $s=$pdo->prepare('SELECT id FROM orders WHERE id=? AND user_id=?');$s->execute([$existing,(int)$q['user_id']]);
            if(!$s->fetchColumn())throw new RuntimeException('Η συνδεδεμένη παραγγελία χρειάζεται έλεγχο.');
            if($ownsTransaction)$pdo->commit();return $existing;
        }
        $loaded=wn_quote_load($pdo,(int)$q['id']);$items=$loaded['items'];
        if(!$items)throw new RuntimeException('Η προσφορά δεν περιέχει υπηρεσίες.');
        $pdo->prepare("INSERT INTO orders(user_id,created_by,status,total,currency,payment_status,provisioning_status,order_source,created_at) VALUES(?,NULL,'pending_payment',?,'EUR','unpaid','not_started','public_quote',NOW())")->execute([(int)$q['user_id'],(float)$q['total_gross']]);
        $oid=(int)$pdo->lastInsertId();
        if(($q['payment_method']??'online')==='cash'){
            $pdo->prepare("UPDATE orders SET status='processing',provisioning_status='not_started' WHERE id=?")->execute([$oid]);
            wn_offer_cash_audit($pdo,(int)$q['created_by'],'quote.cash.accepted_unpaid',['quote_id'=>(int)$q['id'],'portal_order_id'=>$oid,'payment_recorded'=>false]);
        }
        $ins=$pdo->prepare('INSERT INTO order_items(order_id,item_type,description,reference,hosting_package_id,quantity,unit_gross,unit_net,vat_pct,vat_amount,provider_cost,billing_type,billing_interval_months,pricing_mode,catalog_unit_gross,price_override_reason) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        foreach($items as $i){$itype=($i['item_type']??'')==='existing_domain'?'custom_service':$i['item_type'];$ins->execute([$oid,$itype,$i['description'],$i['reference'],$i['hosting_package_id']?:null,$i['quantity'],$i['unit_gross'],$i['unit_net'],$i['vat_pct'],$i['vat_amount'],$i['provider_cost'],$i['billing_type'],$i['billing_interval_months'],$i['pricing_mode']??'catalog',$i['catalog_unit_gross']??null,$i['price_override_reason']??null]);}
        $pdo->prepare('UPDATE quotes SET payment_order_id=? WHERE id=?')->execute([$oid,(int)$q['id']]);
        if($ownsTransaction)$pdo->commit();return $oid;
    }catch(Throwable $e){if($ownsTransaction&&$pdo->inTransaction())$pdo->rollBack();throw $e;}
}

function wn_quote_cash_accept(PDO $pdo, int $quoteId): int
{
    if ($pdo->inTransaction()) throw new RuntimeException('Η αποδοχή απαιτεί χωριστή συναλλαγή.');
    wn_offer_cash_require_storage($pdo, false);
    $pdo->beginTransaction();
    try {
        $query = $pdo->prepare('SELECT * FROM quotes WHERE id=?' . wn_offer_cash_lock($pdo));
        $query->execute([$quoteId]);
        $quote = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($quote) || ($quote['payment_method'] ?? 'online') !== 'cash'
            || !in_array($quote['status'], ['draft', 'sent', 'accepted'], true)) {
            throw new RuntimeException('Η προσφορά δεν δέχεται αποδοχή μετρητών.');
        }
        if ($quote['status'] !== 'accepted') {
            if (!empty($quote['valid_until']) && $quote['valid_until'] < date('Y-m-d')) throw new RuntimeException('Η προσφορά έχει λήξει.');
            $pdo->prepare("UPDATE quotes SET status='accepted',accepted_at=NOW() WHERE id=?")->execute([$quoteId]);
        }
        $orderId = wn_quote_payment_order($pdo, ['id' => $quoteId]);
        if ($quote['status'] !== 'accepted') wn_quote_event($pdo, $quoteId, 'accepted_customer', null, ['payment_order_id' => $orderId, 'payment_method' => 'cash']);
        $pdo->commit();
        return $orderId;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}

function wn_quote_final_domain_check(PDO $pdo,array $items): void {
    foreach($items as $i){if(($i['item_type']??'')!=='domain_registration')continue;$d=wn_domain_normalize((string)($i['reference']??''));[$ok,$available,$err]=pointer_exact_domain_availability($pdo,$d);if(!$ok)throw new RuntimeException('Δεν ήταν δυνατός ο τελικός έλεγχος διαθεσιμότητας για '.$d.'. '.($err?:''));if(!$available)throw new RuntimeException('Το domain '.$d.' δεν είναι πλέον διαθέσιμο. Η πληρωμή δεν ξεκίνησε.');}
}

/** Build the branded HTML email body for a quote (multi-product, email-client safe inline styles). */
function wn_quote_email_html(array $q): string {
    $e = static function ($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); };
    $items = $q['items'] ?? [];
    $rows = '';
    foreach ($items as $i) {
        $qty = (float)($i['quantity'] ?? 0);
        $ug = (float)($i['unit_gross'] ?? 0);
        $line = $qty * $ug;
        $bt = ($i['billing_type'] ?? '') === 'recurring'
            ? 'Recurring · ' . (int)($i['billing_interval_months'] ?? 0) . ' μήνες'
            : 'One-off';
        $rows .= '<tr>'
            . '<td style="padding:14px 8px;border-bottom:1px solid #eef2f8;vertical-align:top;font-size:14px"><b style="color:#0f2140">' . $e($i['description'] ?? '') . '</b><span style="display:block;color:#6b7a93;font-size:11.5px;margin-top:3px">' . $e($bt) . '</span></td>'
            . '<td style="padding:14px 8px;border-bottom:1px solid #eef2f8;text-align:right;font-size:14px;white-space:nowrap">' . number_format($qty, 0, ',', '.') . '</td>'
            . '<td style="padding:14px 8px;border-bottom:1px solid #eef2f8;text-align:right;font-size:14px;white-space:nowrap">' . number_format($ug, 2, ',', '.') . ' €</td>'
            . '<td style="padding:14px 8px;border-bottom:1px solid #eef2f8;text-align:right;font-size:14px;white-space:nowrap"><b style="color:#0f2140">' . number_format($line, 2, ',', '.') . ' €</b></td>'
            . '</tr>';
    }
    $sub = (float)($q['subtotal_net'] ?? 0);
    $vat = (float)($q['vat_total'] ?? 0);
    $total = (float)($q['total_gross'] ?? 0);
    $isCash = ($q['payment_method'] ?? 'online') === 'cash';
    if ($isCash) {
        $payText = '<b>Τρόπος πληρωμής:</b> μετρητά. Ο σύνδεσμος ζητά αποδοχή της χρέωσης και έναρξης υλοποίησης, χωρίς online πληρωμή. Η είσπραξη καταγράφεται χωριστά.';
    } else {
        $payText = '<b>Τρόπος πληρωμής:</b> κάρτα (Revolut) ή τραπεζική κατάθεση κατά την αποδοχή. Δεν αποθηκεύουμε στοιχεία κάρτας.';
    }
    $url = wn_quote_public_url($q);
    $created = !empty($q['created_at']) ? date('d/m/Y', strtotime((string)$q['created_at'])) : date('d/m/Y');
    $valid = !empty($q['valid_until']) ? date('d/m/Y', strtotime((string)$q['valid_until'])) : '—';
    $num = $e($q['quote_number'] ?? '');
    $cust = $e($q['customer_name'] ?? '');
    return '<!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
        . '<body style="margin:0;background:#eef2f8;font-family:Inter,system-ui,-apple-system,Segoe UI,Arial,sans-serif;color:#0f2140;padding:28px 14px">'
        . '<div style="max-width:600px;margin:0 auto;background:#fff;border-radius:16px;overflow:hidden;border:1px solid #e6ecf6">'
        . '<div style="height:6px;background:linear-gradient(90deg,#1264f5,#00bfe8 55%,#7458ff)"></div>'
        . '<div style="padding:34px 36px">'
        . '<div style="display:flex;justify-content:space-between;align-items:center"><div style="font-size:20px;font-weight:900;color:#1264f5">WEB<span style="color:#0b4fd0">NEXUS</span><span style="display:block;font-size:10px;font-weight:700;letter-spacing:2px;color:#6b7a93;margin-top:2px">BUILD · CONNECT · GROW</span></div><div style="text-align:right;color:#6b7a93;font-size:12px">webnexus.gr<br>sales@webnexus.gr</div></div>'
        . '<div style="font-size:11px;font-weight:800;letter-spacing:2px;color:#1264f5;margin-top:26px">ΕΜΠΟΡΙΚΗ ΠΡΟΣΦΟΡΑ</div>'
        . '<div style="font-size:30px;font-weight:850;letter-spacing:-.8px;margin:6px 0 4px;color:#0f2140">' . $num . '</div>'
        . '<div style="margin:14px 0 4px"><span style="display:inline-block;margin-right:26px"><span style="display:block;font-size:10px;text-transform:uppercase;letter-spacing:1px;color:#6b7a93;font-weight:700">Ημερομηνία</span><b style="font-size:14px;color:#0f2140">' . $e($created) . '</b></span><span style="display:inline-block"><span style="display:block;font-size:10px;text-transform:uppercase;letter-spacing:1px;color:#6b7a93;font-weight:700">Ισχύει έως</span><b style="font-size:14px;color:#0f2140">' . $e($valid) . '</b></span></div>'
        . '<p style="margin:24px 0 6px;font-size:15px;color:#33475f">Καλησπέρα σας ' . $cust . ',</p>'
        . '<p style="color:#43567a;font-size:14px;margin:0">Σας αποστέλλουμε την προσφορά <b>' . $num . '</b> της WebNexus με τα παρακάτω προϊόντα/υπηρεσίες.</p>'
        . '<table style="width:100%;border-collapse:collapse;margin:18px 0"><thead><tr>'
        . '<th style="font-size:10.5px;text-transform:uppercase;letter-spacing:.6px;color:#6b7a93;text-align:left;padding:10px 8px;border-bottom:2px solid #0f2140">Προϊόν / Υπηρεσία</th>'
        . '<th style="font-size:10.5px;text-transform:uppercase;letter-spacing:.6px;color:#6b7a93;text-align:right;padding:10px 8px;border-bottom:2px solid #0f2140">Ποσ.</th>'
        . '<th style="font-size:10.5px;text-transform:uppercase;letter-spacing:.6px;color:#6b7a93;text-align:right;padding:10px 8px;border-bottom:2px solid #0f2140">Τιμή</th>'
        . '<th style="font-size:10.5px;text-transform:uppercase;letter-spacing:.6px;color:#6b7a93;text-align:right;padding:10px 8px;border-bottom:2px solid #0f2140">Αξία</th>'
        . '</tr></thead><tbody>' . $rows . '</tbody></table>'
        . '<div style="display:flex;justify-content:flex-end;margin:8px 0 4px"><div style="width:300px">'
        . '<div style="display:flex;justify-content:space-between;padding:6px 0;font-size:14px;color:#43567a"><span>Καθαρή αξία</span><b>' . number_format($sub, 2, ',', '.') . ' €</b></div>'
        . '<div style="display:flex;justify-content:space-between;padding:6px 0;font-size:14px;color:#43567a"><span>ΦΠΑ</span><b>' . number_format($vat, 2, ',', '.') . ' €</b></div>'
        . '<div style="display:flex;justify-content:space-between;border-top:2px solid #0f2140;margin-top:6px;padding-top:12px;font-size:21px;font-weight:850;color:#0f2140"><span>Σύνολο</span><span>' . number_format($total, 2, ',', '.') . ' €</span></div>'
        . '</div></div>'
        . '<div style="margin:22px 0 6px;padding:14px 16px;background:#f6f9ff;border:1px solid #e6ecf6;border-radius:12px;font-size:13px;color:#43567a">' . $payText . '</div>'
        . '<div style="text-align:center;margin:26px 0 8px"><a href="' . $e($url) . '" style="display:inline-block;background:linear-gradient(135deg,#1264f5,#0b4fd0);color:#fff;text-decoration:none;font-weight:800;padding:14px 26px;border-radius:12px">Προβολή &amp; Αποδοχή προσφοράς →</a></div>'
        . '</div>'
        . '<div style="border-top:1px solid #eef2f8;margin-top:26px;padding:16px 36px;background:#fafcff;text-align:center;color:#6b7a93;font-size:12px"><b style="color:#0f2140">WebNexus</b> · Build · Connect · Grow<br>Η προσφορά ισχύει έως την ημερομηνία λήξης. Οι τιμές περιλαμβάνουν ΦΠΑ.</div>'
        . '</div></body></html>';
}

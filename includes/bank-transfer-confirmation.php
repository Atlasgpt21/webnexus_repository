<?php
declare(strict_types=1);
require_once __DIR__.'/r22-production-storage.php';
require_once __DIR__.'/r22-production-checkout-policy.php';

final class WnBankTransferConfirmation {
    public static function storageChecks(PDO $pdo):array {
        $checks=[];
        foreach(['orders','payments','users','audit_log','notifications','wn_bank_transfer_credits','wn_revolut_checkout_attempts','wn_bank_receipts','wn_bank_receipt_allocations','wn_guest_live_bank_credits'] as $table){
            $q=$pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
            $q->execute([$table]);
            $checks[]=['label'=>$table.' / InnoDB','ok'=>strcasecmp((string)$q->fetchColumn(),'InnoDB')===0];
        }
        foreach(['wn_bank_transfer_credits'=>['bank_reference'],'payments'=>['gateway','gateway_reference'],
            'wn_bank_receipts'=>['bank_reference'],'wn_bank_receipt_allocations'=>['receipt_id','order_id'],
            'wn_guest_live_bank_credits'=>['bank_reference']] as $table=>$key){
            $q=$pdo->prepare('SELECT INDEX_NAME,SEQ_IN_INDEX,COLUMN_NAME,NON_UNIQUE,SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
            $q->execute([$table]);
            $checks[]=['label'=>$table.' / UNIQUE ('.implode(', ',$key).')','ok'=>WnR22ProductionStorage::hasUniqueIndex($q->fetchAll(PDO::FETCH_ASSOC),$key)];
        }
        $q=$pdo->prepare('SELECT INDEX_NAME,SEQ_IN_INDEX,COLUMN_NAME,NON_UNIQUE,SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
        $q->execute(['wn_bank_receipt_allocations']);
        $checks[]=['label'=>'wn_bank_receipt_allocations / UNIQUE (credit_reference)',
            'ok'=>WnR22ProductionStorage::hasUniqueIndex($q->fetchAll(PDO::FETCH_ASSOC),['credit_reference'])];
        return $checks;
    }

    public static function validate(array $input):array {
        foreach(['amount','bank_reference','credited_on','evidence'] as $key){
            if(!is_string($input[$key]??null))throw new InvalidArgumentException('Λείπουν στοιχεία τραπεζικής κατάθεσης.');
        }
        $amount=str_replace(',','.',trim($input['amount']));
        $minor=WnR22ProductionCheckoutPolicy::amountMinor($amount);
        $reference=trim($input['bank_reference']);$evidence=trim($input['evidence']);$date=trim($input['credited_on']);
        if($minor===null)throw new InvalidArgumentException('Το ποσό πρέπει να είναι θετικό, με δύο δεκαδικά, π.χ. 25,00.');
        if(!preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/-]{5,189}$/D',$reference)){
            throw new InvalidArgumentException('Χρησιμοποίησε το μοναδικό αναγνωριστικό της πίστωσης στην εταιρική Revolut, όχι την αιτιολογία του πελάτη.');
        }
        $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
        if(!$parsed || $parsed->format('Y-m-d')!==$date || $date>date('Y-m-d')){
            throw new InvalidArgumentException('Μη έγκυρη ημερομηνία πίστωσης.');
        }
        if(mb_strlen($evidence,'UTF-8')<20 || mb_strlen($evidence,'UTF-8')>2000 || ($input['credited_checked']??null)!=='1'){
            throw new InvalidArgumentException('Επιβεβαίωσε την πραγματική πίστωση και πρόσθεσε τεκμηρίωση 20–2000 χαρακτήρων.');
        }
        return ['amount_minor'=>$minor,'bank_reference'=>$reference,'credited_on'=>$date,'evidence'=>$evidence];
    }

    public static function hasFullEvidence(PDO $pdo,int $orderId):bool {
        $q=$pdo->prepare("SELECT COUNT(*) FROM payments p JOIN orders o ON o.id=p.order_id
            WHERE o.id=? AND o.payment_status='paid' AND o.status='processing' AND o.currency='EUR'
              AND p.user_id=o.user_id AND p.gateway='bank' AND p.gateway_reference=CONCAT('WN-BANK-',o.id)
              AND p.mode='live' AND p.status='paid' AND p.currency='EUR' AND p.amount=o.total
              AND CAST(ROUND(o.total*100,0) AS UNSIGNED)=
                (SELECT SUM(c.amount_minor) FROM wn_bank_transfer_credits c
                 WHERE c.order_id=o.id AND c.payment_id=p.id AND c.customer_id=o.user_id)");
        $q->execute([$orderId]);
        return (int)$q->fetchColumn()===1;
    }

    public static function confirm(PDO $pdo,int $adminId,int $orderId,array $input):array {
        $data=self::validate($input);
        if(str_starts_with(strtoupper($data['bank_reference']),'WN-ALLOC-'))throw new InvalidArgumentException('Το πρόθεμα WN-ALLOC- προορίζεται για εσωτερικές κατανομές.');
        if(str_starts_with(strtoupper($data['bank_reference']),'WN-DOC-'))throw new InvalidArgumentException('Η τεκμηρίωση PDF καταγράφεται μόνο ως συνολική κατάθεση και κατανέμεται μετά στην παραγγελία.');
        return self::recordCredit($pdo,$adminId,$orderId,$data);
    }

    public static function allocate(PDO $pdo,int $adminId,int $orderId,int $receiptId,array $input):array {
        if($receiptId<1)throw new InvalidArgumentException('Επίλεξε πραγματική καταγεγραμμένη πίστωση.');
        $input['bank_reference']='WN-ALLOC-'.$receiptId.'-'.$orderId;
        // The bank credit date is loaded from the immutable receipt inside the transaction.
        $input['credited_on']=date('Y-m-d');
        $data=self::validate($input);
        return self::recordCredit($pdo,$adminId,$orderId,$data,$receiptId);
    }

    private static function recordCredit(PDO $pdo,int $adminId,int $orderId,array $data,?int $receiptId=null):array {
        if($adminId<1 || $orderId<1 || $pdo->inTransaction())throw new InvalidArgumentException('Invalid bank confirmation context');
        foreach(self::storageChecks($pdo) as $check){
            if(!$check['ok'])throw new RuntimeException('Η αποθήκευση τραπεζικών επιβεβαιώσεων δεν είναι έτοιμη.');
        }
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
        $pdo->beginTransaction();
        try{
            $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND status='active' FOR UPDATE");
            $q->execute([$adminId]);
            if(!$q->fetchColumn())throw new RuntimeException('Απαιτείται ενεργός διαχειριστής.');
            $receipt=null;
            if($receiptId!==null){
                $q=$pdo->prepare('SELECT * FROM wn_bank_receipts WHERE id=? FOR UPDATE');
                $q->execute([$receiptId]);$receipt=$q->fetch(PDO::FETCH_ASSOC);
                if(!$receipt)throw new RuntimeException('Η πραγματική πίστωση δεν βρέθηκε.');
                $data['credited_on']=$receipt['credited_on'];
            }else{
                $q=$pdo->prepare('SELECT id FROM wn_bank_receipts WHERE bank_reference=? FOR UPDATE');
                $q->execute([$data['bank_reference']]);
                if($q->fetchColumn())throw new RuntimeException('Η συναλλαγή έχει ήδη καταγραφεί ως συνολική πίστωση. Χρησιμοποίησε κατανομή, όχι δεύτερη επιβεβαίωση.');
            }
            $q=$pdo->prepare('SELECT id,user_id,total,currency,status,payment_status,provisioning_status FROM orders WHERE id=? FOR UPDATE');
            $q->execute([$orderId]);$order=$q->fetch(PDO::FETCH_ASSOC);
            if(!$order)throw new RuntimeException('Η παραγγελία δεν βρέθηκε.');
            if($receiptId===null){
                $q=$pdo->prepare("SELECT id FROM wn_bank_receipts WHERE customer_id=? AND credited_on=? AND amount_minor=? AND bank_reference LIKE 'WN-DOC-%' LIMIT 1 FOR UPDATE");
                $q->execute([$order['user_id'],$data['credited_on'],$data['amount_minor']]);
                if($q->fetchColumn())throw new RuntimeException('Υπάρχει πιθανή ίδια κατάθεση με τεκμηρίωση PDF. Χρησιμοποίησε την υπάρχουσα κατάθεση ή κάνε συμφωνία πριν από νέα εγγραφή.');
            }
            if($receipt && (int)$receipt['customer_id']!==(int)$order['user_id'])throw new RuntimeException('Η πίστωση ανήκει σε διαφορετικό πελάτη.');
            $allocation=null;
            if($receipt){
                $q=$pdo->prepare('SELECT * FROM wn_bank_receipt_allocations WHERE receipt_id=? AND order_id=? FOR UPDATE');
                $q->execute([$receiptId,$orderId]);$allocation=$q->fetch(PDO::FETCH_ASSOC);
            }
            $q=$pdo->prepare('SELECT * FROM wn_bank_transfer_credits WHERE bank_reference=? FOR UPDATE');
            $q->execute([$data['bank_reference']]);$existing=$q->fetch(PDO::FETCH_ASSOC);
            $q=$pdo->prepare('SELECT id FROM wn_guest_live_bank_credits WHERE bank_reference=? FOR UPDATE');
            $q->execute([$data['bank_reference']]);
            if($q->fetchColumn()!==false)throw new RuntimeException('Η συναλλαγή έχει ήδη καταγραφεί σε προσφορά χωρίς λογαριασμό. Απαιτείται συμφωνία.');
            if($existing){
                if($receipt && (!$allocation || (int)$allocation['amount_minor']!==$data['amount_minor'] ||
                    $allocation['credit_reference']!==$data['bank_reference'] || $allocation['evidence']!==$data['evidence'])){
                    throw new RuntimeException('Η κατανομή δεν συμφωνεί με την υπάρχουσα πίστωση παραγγελίας.');
                }
                if((int)$existing['order_id']!==$orderId || (int)$existing['customer_id']!==(int)$order['user_id'])throw new RuntimeException('Η κατάθεση έχει ήδη αντιστοιχιστεί σε άλλη παραγγελία.');
                foreach($data as $key=>$value){
                    if((string)$existing[$key]!== (string)$value)throw new RuntimeException('Η κατάθεση έχει ήδη καταγραφεί με διαφορετικά στοιχεία.');
                }
                $pdo->commit();
                return ['decision'=>'ALREADY_RECORDED','order_paid'=>$order['payment_status']==='paid','provisioning_triggered'=>false];
            }
            if($receipt){
                if($allocation)throw new RuntimeException('Υπάρχει κατανομή χωρίς αντίστοιχη πίστωση. Απαιτείται έλεγχος.');
                $q=$pdo->prepare('SELECT COALESCE(SUM(amount_minor),0) FROM wn_bank_receipt_allocations WHERE receipt_id=?');
                $q->execute([$receiptId]);$used=(int)$q->fetchColumn();
                if($used<0 || $used+$data['amount_minor']>(int)$receipt['amount_minor'])throw new RuntimeException('Η κατανομή υπερβαίνει το διαθέσιμο υπόλοιπο της πραγματικής κατάθεσης.');
            }
            $total=WnR22ProductionCheckoutPolicy::amountMinor((string)$order['total']);
            if($total===null || $order['currency']!=='EUR' || $order['status']!=='pending_payment'
                || !in_array($order['payment_status'],['unpaid','partially_paid'],true) || $order['provisioning_status']!=='not_started'){
                throw new RuntimeException('Η παραγγελία δεν δέχεται τραπεζική επιβεβαίωση. Δεν αλλάζει δοκιμαστική ή εξοφλημένη παραγγελία.');
            }
            $q=$pdo->prepare('SELECT id FROM wn_revolut_checkout_attempts WHERE order_id=? LIMIT 1 FOR UPDATE');
            $q->execute([$orderId]);
            if($q->fetchColumn()!==false)throw new RuntimeException('Υπάρχει προσπάθεια πληρωμής κάρτας. Απαιτείται συμφωνία πριν καταγραφεί τραπεζική πληρωμή.');
            $q=$pdo->prepare('SELECT * FROM payments WHERE order_id=? FOR UPDATE');
            $q->execute([$orderId]);$payments=$q->fetchAll(PDO::FETCH_ASSOC);
            $reference='WN-BANK-'.$orderId;
            $q=$pdo->prepare('SELECT COALESCE(SUM(amount_minor),0) FROM wn_bank_transfer_credits WHERE order_id=?');
            $q->execute([$orderId]);$before=(int)$q->fetchColumn();
            if(count($payments)>1)throw new RuntimeException('Υπάρχουν άλλες πληρωμές. Απαιτείται συμφωνία.');
            $payment=$payments[0]??null;
            if($payment && ($payment['gateway']!=='bank' || $payment['gateway_reference']!==$reference
                || $payment['mode']!=='live' || $payment['status']!=='partially_paid' || $payment['currency']!=='EUR'
                || (int)$payment['user_id']!==(int)$order['user_id']
                || WnR22ProductionCheckoutPolicy::amountMinor((string)$payment['amount'])!==$before)){
                throw new RuntimeException('Η υπάρχουσα πληρωμή δεν συμφωνεί με τις καταγεγραμμένες πιστώσεις.');
            }
            if(!$payment && $before!==0)throw new RuntimeException('Λείπει η πληρωμή προηγούμενων πιστώσεων.');
            $sum=$before+$data['amount_minor'];
            if($sum>$total)throw new RuntimeException('Το ποσό υπερβαίνει το υπόλοιπο της παραγγελίας. Απαιτείται ξεχωριστή συμφωνία.');
            $paid=$sum===$total;
            $amount=intdiv($sum,100).'.'.str_pad((string)($sum%100),2,'0',STR_PAD_LEFT);
            if(!$payment){
                $q=$pdo->prepare("INSERT INTO payments(order_id,user_id,gateway,gateway_reference,amount,fee_amount,currency,status,mode,paid_at)
                    VALUES(?,?,'bank',?,?,0,'EUR',?,'live',IF(?=1,NOW(),NULL))");
                $q->execute([$orderId,$order['user_id'],$reference,$amount,$paid?'paid':'partially_paid',$paid?1:0]);
                $paymentId=(int)$pdo->lastInsertId();
            }else{
                $paymentId=(int)$payment['id'];
                $q=$pdo->prepare("UPDATE payments SET amount=?,status=?,paid_at=IF(?=1,NOW(),NULL) WHERE id=? AND status='partially_paid'");
                $q->execute([$amount,$paid?'paid':'partially_paid',$paid?1:0,$paymentId]);
                if($q->rowCount()!==1)throw new RuntimeException('Η πληρωμή άλλαξε.');
            }
            $q=$pdo->prepare('INSERT INTO wn_bank_transfer_credits(order_id,payment_id,customer_id,bank_reference,amount_minor,credited_on,evidence,confirmed_by) VALUES(?,?,?,?,?,?,?,?)');
            $q->execute([$orderId,$paymentId,$order['user_id'],$data['bank_reference'],$data['amount_minor'],$data['credited_on'],$data['evidence'],$adminId]);
            if($receipt){
                $q=$pdo->prepare('INSERT INTO wn_bank_receipt_allocations(receipt_id,order_id,customer_id,credit_reference,amount_minor,evidence,confirmed_by) VALUES(?,?,?,?,?,?,?)');
                $q->execute([$receiptId,$orderId,$order['user_id'],$data['bank_reference'],$data['amount_minor'],$data['evidence'],$adminId]);
            }
            $q=$pdo->prepare("UPDATE orders SET status=?,payment_status=? WHERE id=? AND status='pending_payment' AND payment_status IN ('unpaid','partially_paid') AND provisioning_status='not_started'");
            $q->execute([$paid?'processing':'pending_payment',$paid?'paid':'partially_paid',$orderId]);
            if($q->rowCount()!==1 && ($paid || $before===0))throw new RuntimeException('Η παραγγελία άλλαξε.');
            $q=$pdo->prepare('INSERT INTO audit_log(user_id,event,ip,meta,created_at) VALUES(?,?,?,?,NOW())');
            $q->execute([$adminId,'payment.bank_credit.confirmed',client_ip(),json_encode(
                ['order_id'=>$orderId,'payment_id'=>$paymentId,'amount_minor'=>$data['amount_minor'],'order_paid'=>$paid,
                    'receipt_id'=>$receiptId,'source'=>$receipt?'receipt_allocation':'direct_bank_credit'],JSON_THROW_ON_ERROR)]);
            $q=$pdo->prepare('INSERT INTO notifications(user_id,title,body) VALUES(?,?,?)');
            $q->execute([$order['user_id'],'Επιβεβαίωση τραπεζικής κατάθεσης',
                ($receipt?'Κατανεμήθηκε ποσό από την καταγεγραμμένη συνολική κατάθεσή σας. ':'').
                ($paid?'Η παραγγελία #'.$orderId.' εξοφλήθηκε. Η εκτέλεση της παραγγελίας δεν έχει ακόμη επιβεβαιωθεί.':'Καταγράφηκε προκαταβολή για την παραγγελία #'.$orderId.'. Παραμένει υπόλοιπο προς εξόφληση.')]);
            if($paid){
                require_once __DIR__.'/pointer-manual-paid.php';
                WnPointerManualPaid::enqueue($pdo,$orderId);
            }
            $pdo->commit();
            return ['decision'=>$paid?'BANK_PAYMENT_CONFIRMED':'BANK_DEPOSIT_RECORDED','order_paid'=>$paid,
                'remaining_minor'=>$total-$sum,'provisioning_triggered'=>false];
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
}

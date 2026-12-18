<?php
declare(strict_types=1);
require_once __DIR__.'/bank-transfer-confirmation.php';

final class WnBankReceipts {
    public static function money(int $minor):string {
        return intdiv($minor,100).'.'.str_pad((string)($minor%100),2,'0',STR_PAD_LEFT);
    }

    public static function record(PDO $pdo,int $adminId,int $customerId,array $input):int {
        $document=($input['reference_kind']??'bank')==='document';
        if(!in_array($input['reference_kind']??'bank',['bank','document'],true))throw new InvalidArgumentException('Επίλεξε τρόπο τεκμηρίωσης της πίστωσης.');
        if($document){
            if(!is_string($input['document_sha256']??null) || !preg_match('/^[a-f0-9]{64}$/D',$input['document_sha256']) ||
                ($input['document_checked']??null)!=='1' || !is_string($input['evidence']??null) ||
                mb_strlen(trim($input['evidence']),'UTF-8')<20 || mb_strlen(trim($input['evidence']),'UTF-8')>1900){
                throw new InvalidArgumentException('Επίλεξε το τραπεζικό PDF και επιβεβαίωσε τον έλεγχο χωρίς τραπεζικό ID.');
            }
            $input['bank_reference']='WN-DOC-'.$input['document_sha256'];
            $input['evidence']="Internal PDF SHA256 reference; no bank transaction ID.\n".$input['evidence'];
        }elseif(is_string($input['bank_reference']??null) && str_starts_with(strtoupper(trim($input['bank_reference'])),'WN-DOC-')){
            throw new InvalidArgumentException('Το WN-DOC- είναι εσωτερικό αποτύπωμα εγγράφου, όχι τραπεζικό ID. Χρησιμοποίησε την επιλογή PDF.');
        }
        $data=WnBankTransferConfirmation::validate($input);
        if($adminId<1 || $customerId<1 || $pdo->inTransaction())throw new InvalidArgumentException('Μη έγκυρο πλαίσιο καταγραφής κατάθεσης.');
        if(str_starts_with(strtoupper($data['bank_reference']),'WN-ALLOC-'))throw new InvalidArgumentException('Το πρόθεμα WN-ALLOC- προορίζεται για εσωτερικές κατανομές.');
        foreach(WnBankTransferConfirmation::storageChecks($pdo) as $check){
            if(!$check['ok'])throw new RuntimeException('Η αποθήκευση καταθέσεων/κατανομών δεν είναι έτοιμη.');
        }
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
        $pdo->beginTransaction();
        try{
            $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND status='active' FOR UPDATE");
            $q->execute([$adminId]);
            if(!$q->fetchColumn())throw new RuntimeException('Απαιτείται ενεργός διαχειριστής.');
            $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='client' AND status='active' FOR UPDATE");
            $q->execute([$customerId]);
            if(!$q->fetchColumn())throw new RuntimeException('Απαιτείται ενεργός πελάτης.');
            $q=$pdo->prepare('SELECT * FROM wn_bank_receipts WHERE bank_reference=? FOR UPDATE');
            $q->execute([$data['bank_reference']]);$existing=$q->fetch(PDO::FETCH_ASSOC);
            if($existing){
                if((int)$existing['customer_id']!==$customerId)throw new RuntimeException('Η συναλλαγή έχει ήδη αντιστοιχιστεί σε άλλον πελάτη.');
                foreach($data as $key=>$value){
                    if((string)$existing[$key]!== (string)$value)throw new RuntimeException('Η συναλλαγή υπάρχει με διαφορετικά στοιχεία. Δεν επανακαταχωρίζεται.');
                }
                $pdo->commit();return (int)$existing['id'];
            }
            $q=$pdo->prepare('SELECT id FROM wn_bank_transfer_credits WHERE bank_reference=? FOR UPDATE');
            $q->execute([$data['bank_reference']]);
            if($q->fetchColumn())throw new RuntimeException('Η συναλλαγή έχει ήδη καταγραφεί απευθείας σε παραγγελία. Απαιτείται συμφωνία, όχι δεύτερη εγγραφή.');
            $q=$pdo->prepare('SELECT id FROM wn_guest_live_bank_credits WHERE bank_reference=? FOR UPDATE');
            $q->execute([$data['bank_reference']]);
            if($q->fetchColumn()!==false)throw new RuntimeException('Η συναλλαγή έχει ήδη καταγραφεί σε προσφορά χωρίς λογαριασμό. Απαιτείται συμφωνία.');
            // A re-exported PDF has a different hash; ambiguous same-day credits require reconciliation.
            $q=$pdo->prepare("SELECT id FROM wn_bank_receipts WHERE customer_id=? AND credited_on=? AND amount_minor=? AND (?=1 OR bank_reference LIKE 'WN-DOC-%') LIMIT 1 FOR UPDATE");
            $q->execute([$customerId,$data['credited_on'],$data['amount_minor'],$document?1:0]);
            if($q->fetchColumn())throw new RuntimeException('Υπάρχει πιθανή ίδια κατάθεση του πελάτη με ίδιο ποσό και ημερομηνία. Απαιτείται συμφωνία πριν από νέα καταχώριση, ακόμη και αν το PDF είναι διαφορετικό.');
            if($document){
                $q=$pdo->prepare('SELECT id FROM wn_guest_live_bank_credits WHERE credited_on=? AND amount_minor=? LIMIT 1 FOR UPDATE');
                $q->execute([$data['credited_on'],$data['amount_minor']]);
                if($q->fetchColumn()!==false)throw new RuntimeException('Υπάρχει πιθανή ίδια πίστωση σε προσφορά χωρίς λογαριασμό. Απαιτείται συμφωνία πριν από νέα καταχώριση με PDF.');
                $q=$pdo->prepare('SELECT id FROM wn_bank_transfer_credits WHERE customer_id=? AND credited_on=? AND amount_minor=? LIMIT 1 FOR UPDATE');
                $q->execute([$customerId,$data['credited_on'],$data['amount_minor']]);
                if($q->fetchColumn())throw new RuntimeException('Υπάρχει πιθανή ίδια απευθείας πίστωση με ίδιο ποσό και ημερομηνία. Απαιτείται συμφωνία, όχι δεύτερη εγγραφή με PDF.');
            }
            $q=$pdo->prepare('INSERT INTO wn_bank_receipts(customer_id,bank_reference,amount_minor,credited_on,evidence,confirmed_by) VALUES(?,?,?,?,?,?)');
            $q->execute([$customerId,$data['bank_reference'],$data['amount_minor'],$data['credited_on'],$data['evidence'],$adminId]);
            $id=(int)$pdo->lastInsertId();
            $q=$pdo->prepare('INSERT INTO audit_log(user_id,event,ip,meta,created_at) VALUES(?,?,?,?,NOW())');
            $q->execute([$adminId,'bank.receipt.recorded',client_ip(),json_encode([
                'receipt_id'=>$id,'customer_id'=>$customerId,'amount_minor'=>$data['amount_minor'],
                'allocation_created'=>false,'order_paid'=>false,
            ],JSON_THROW_ON_ERROR)]);
            $pdo->commit();return $id;
        }catch(Throwable $e){
            if($pdo->inTransaction())$pdo->rollBack();
            throw $e;
        }
    }
}

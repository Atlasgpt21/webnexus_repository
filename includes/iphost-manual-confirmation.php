<?php
declare(strict_types=1);
require_once __DIR__.'/iphost-create-pipeline.php';

final class WnIphostManualConfirmation {
    public static function storageChecks(PDO $pdo):array {
        $checks=WnIphostCreateOutcomeGuard::storageChecks($pdo);
        foreach(['wn_iphost_manual_confirmations','domains','notifications','audit_log'] as $table){
            $q=$pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
            $q->execute([$table]);
            $checks[]=['label'=>$table.' / InnoDB','ok'=>strcasecmp((string)$q->fetchColumn(),'InnoDB')===0];
        }
        foreach(['wn_iphost_manual_confirmations'=>[['order_item_id'],['domain'],['provider_order_id'],['provider_domain_id']],
            'domains'=>[['domain']]] as $table=>$keys){
            $q=$pdo->prepare('SELECT INDEX_NAME,SEQ_IN_INDEX,COLUMN_NAME,NON_UNIQUE,SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
            $q->execute([$table]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
            foreach($keys as $key)$checks[]=['label'=>$table.' / UNIQUE ('.implode(', ',$key).')',
                'ok'=>WnR22ProductionStorage::hasUniqueIndex($rows,$key)];
        }
        return array_merge($checks,WnBankTransferConfirmation::storageChecks($pdo));
    }

    public static function validate(array $input):array {
        $required=['domain','provider_order_id','provider_domain_id','owner_contact_id','registered_at','expires_at','evidence'];
        $data=[];
        foreach($required as $key){
            if(!is_string($input[$key]??null))throw new InvalidArgumentException('Λείπουν στοιχεία επιβεβαίωσης.');
            $data[$key]=trim($input[$key]);
        }
        if(!preg_match('/^(?=.{3,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$data['domain'])){
            throw new InvalidArgumentException('Γράψε ακριβώς το domain της παραγγελίας, με πεζά λατινικά.');
        }
        foreach(['provider_order_id','provider_domain_id','owner_contact_id'] as $key){
            if(!preg_match('/^[1-9][0-9]{0,31}$/D',$data[$key]))throw new InvalidArgumentException('Μη έγκυρο αναγνωριστικό IPHOST.');
        }
        foreach(['registered_at','expires_at'] as $key){
            $date=DateTimeImmutable::createFromFormat('!Y-m-d',$data[$key]);
            if(!$date || $date->format('Y-m-d')!==$data[$key])throw new InvalidArgumentException('Μη έγκυρη ημερομηνία.');
        }
        $today=date('Y-m-d');
        if($data['registered_at']>$today || $data['expires_at']<=$today || $data['expires_at']<=$data['registered_at']){
            throw new InvalidArgumentException('Ελέγξτε τις πραγματικές ημερομηνίες κατοχύρωσης και λήξης.');
        }
        if(mb_strlen($data['evidence'],'UTF-8')<20 || mb_strlen($data['evidence'],'UTF-8')>2000){
            throw new InvalidArgumentException('Η τεκμηρίωση ελέγχου πρέπει να έχει 20–2000 χαρακτήρες.');
        }
        if(($input['checked_owner']??null)!=='1' || ($input['checked_registration']??null)!=='1' || ($input['checked_duration']??null)!=='1'){
            throw new InvalidArgumentException('Απαιτείται ρητός έλεγχος κατόχου, διάρκειας και ολοκληρωμένης κατοχύρωσης.');
        }
        return $data;
    }

    public static function reserveManual(PDO $pdo,int $adminId,int $orderId,int $itemId,string $domain):array {
        $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND status='active'");
        $q->execute([$adminId]);
        if(!$q->fetchColumn())throw new RuntimeException('Απαιτείται ενεργός διαχειριστής.');
        foreach(self::storageChecks($pdo) as $check){
            if(!$check['ok'])throw new RuntimeException('Απαιτείται εγκατάσταση και έλεγχος της συναλλακτικής αποθήκευσης.');
        }
        wn_sl_apply($pdo,$orderId);
        $payload=WnIphostCreatePipeline::payloadForOrder($pdo,$orderId,$itemId,false,true);
        if($domain!==$payload['domains'][0]['name'])throw new RuntimeException('Γράψε ακριβώς το domain της παραγγελίας.');
        $hash=hash('sha256',json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
        $reserved=WnIphostCreateOutcomeGuard::reserve($pdo,$orderId,$itemId,$domain,$hash,
            static function()use($pdo,$orderId,$itemId,$payload,$adminId):void {
                $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND status='active'");
                $q->execute([$adminId]);
                if(!$q->fetchColumn())throw new RuntimeException('Απαιτείται ενεργός διαχειριστής.');
                $check=WnIphostCreatePipeline::preflight($pdo,$orderId,$itemId,$payload,false,true);
                if(!$check['ready'])throw new RuntimeException('Τα στοιχεία της παραγγελίας άλλαξαν.');
                $q=$pdo->prepare('INSERT INTO audit_log(user_id,event,ip,meta,created_at) VALUES(?,?,?,?,NOW())');
                $q->execute([$adminId,'iphost.registration.manual_reserved',client_ip(),
                    json_encode(['order_id'=>$orderId,'item_id'=>$itemId],JSON_THROW_ON_ERROR)]);
            });
        return ['decision'=>$reserved['created']?'MANUAL_RESERVED_NOT_SUBMITTED':'EXISTING_ATTEMPT_DO_NOT_RESUBMIT','retry_allowed'=>false];
    }

    /** Human attestation only; no provider call, payment change or retry. */
    public static function confirm(PDO $pdo,int $adminId,int $orderId,int $itemId,array $input):array {
        $data=self::validate($input);
        if($adminId<1 || $orderId<1 || $itemId<1 || $pdo->inTransaction())throw new InvalidArgumentException('Invalid confirmation context');
        foreach(self::storageChecks($pdo) as $check){
            if(!$check['ok'])throw new RuntimeException('Απαιτείται εγκατάσταση και έλεγχος της συναλλακτικής αποθήκευσης.');
        }
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
        $pdo->beginTransaction();
        try{
            $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND status='active' FOR UPDATE");
            $q->execute([$adminId]);
            if(!$q->fetchColumn())throw new RuntimeException('Απαιτείται ενεργός διαχειριστής.');
            $q=$pdo->prepare("SELECT o.user_id,oi.reference FROM orders o JOIN order_items oi ON oi.order_id=o.id
                WHERE o.id=? AND oi.id=? AND oi.item_type='domain_registration' FOR UPDATE");
            $q->execute([$orderId,$itemId]);$order=$q->fetch(PDO::FETCH_ASSOC);
            if(!$order || strtolower(trim((string)$order['reference']))!==$data['domain'])throw new RuntimeException('Το domain δεν αντιστοιχεί στην παραγγελία.');
            $q=$pdo->prepare('SELECT * FROM wn_iphost_manual_confirmations WHERE order_item_id=? FOR UPDATE');
            $q->execute([$itemId]);$existing=$q->fetch(PDO::FETCH_ASSOC);
            if($existing){
                foreach($data as $key=>$value){
                    if((string)$existing[$key]!==$value)throw new RuntimeException('Υπάρχει διαφορετική επιβεβαίωση. Δεν επιτρέπεται αντικατάσταση.');
                }
                $pdo->commit();
                return ['decision'=>'ALREADY_MANUALLY_CONFIRMED','retry_allowed'=>false];
            }
            $payload=WnIphostCreatePipeline::payloadForOrder($pdo,$orderId,$itemId,true,true);
            if((string)$payload['domains'][0]['owner']!==$data['owner_contact_id'])throw new RuntimeException('Ο κάτοχος IPHOST διαφέρει από τον επιβεβαιωμένο πελάτη.');
            $q=$pdo->prepare('SELECT * FROM wn_iphost_domain_create_outcomes WHERE order_item_id=? FOR UPDATE');
            $q->execute([$itemId]);$attempt=$q->fetch(PDO::FETCH_ASSOC);
            $hash=hash('sha256',json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
            if(!$attempt || (int)$attempt['order_id']!==$orderId || (string)$attempt['domain']!==$data['domain']
                || !hash_equals((string)$attempt['request_sha256'],$hash)
                || !in_array($attempt['state'],['accepted_unverified','uncertain'],true)
                || (!empty($attempt['provider_order_id']) && (string)$attempt['provider_order_id']!==$data['provider_order_id'])){
                throw new RuntimeException('Η αρχική απόπειρα δεν συμφωνεί με την επιβεβαίωση.');
            }
            $q=$pdo->prepare('SELECT order_item_id,provider_order_id FROM iphost_order_tracking WHERE order_item_id=? OR provider_order_id=? FOR UPDATE');
            $q->execute([$itemId,$data['provider_order_id']]);$tracking=$q->fetchAll(PDO::FETCH_ASSOC);
            foreach($tracking as $row){
                if((int)$row['order_item_id']!==$itemId || (string)$row['provider_order_id']!==$data['provider_order_id']){
                    throw new RuntimeException('Σύγκρουση αναγνωριστικού παραγγελίας IPHOST.');
                }
            }
            // Do not set verified_at: the legacy automatic poller must not interpret human evidence as API verification.
            if(!$tracking){
                $q=$pdo->prepare("INSERT INTO iphost_order_tracking(order_id,order_item_id,provider_order_id,last_state) VALUES(?,?,?,'verification_pending')");
                $q->execute([$orderId,$itemId,$data['provider_order_id']]);
            }
            $q=$pdo->prepare('SELECT id,user_id,source_order_item_id,status FROM domains WHERE domain=? OR source_order_item_id=? FOR UPDATE');
            $q->execute([$data['domain'],$itemId]);$domains=$q->fetchAll(PDO::FETCH_ASSOC);
            if($domains)throw new RuntimeException('Υπάρχει ήδη domain ή σύνδεση υπηρεσίας. Απαιτείται έλεγχος, χωρίς αντικατάσταση.');
            $q=$pdo->prepare('INSERT INTO wn_iphost_manual_confirmations
                (order_id,order_item_id,customer_id,domain,provider_order_id,provider_domain_id,owner_contact_id,registered_at,expires_at,evidence,confirmed_by)
                VALUES(?,?,?,?,?,?,?,?,?,?,?)');
            $q->execute([$orderId,$itemId,$order['user_id'],$data['domain'],$data['provider_order_id'],$data['provider_domain_id'],
                $data['owner_contact_id'],$data['registered_at'],$data['expires_at'],$data['evidence'],$adminId]);
            $q=$pdo->prepare("INSERT INTO domains(user_id,domain,status,registered_at,expires_at,provider_ref,source_order_item_id)
                VALUES(?,?,'active',?,?,?,?)");
            $q->execute([$order['user_id'],$data['domain'],$data['registered_at'],$data['expires_at'],$data['provider_domain_id'],$itemId]);
            $q=$pdo->prepare("SELECT COUNT(*) FROM order_items oi WHERE oi.order_id=? AND
                (oi.item_type<>'domain_registration' OR NOT EXISTS
                 (SELECT 1 FROM wn_iphost_manual_confirmations c WHERE c.order_item_id=oi.id AND c.order_id=oi.order_id))");
            $q->execute([$orderId]);$complete=(int)$q->fetchColumn()===0;
            if($complete){
                $q=$pdo->prepare("UPDATE orders SET status='completed',provisioning_status='provisioned' WHERE id=? AND payment_status='paid' AND status='processing' AND provisioning_status='not_started'");
                $q->execute([$orderId]);
                if($q->rowCount()!==1)throw new RuntimeException('Η κατάσταση παραγγελίας άλλαξε.');
            }
            $q=$pdo->prepare('INSERT INTO notifications(user_id,title,body) VALUES(?,?,?)');
            $q->execute([$order['user_id'],'Επιβεβαίωση κατοχύρωσης domain','Η κατοχύρωση του '.$data['domain'].' επιβεβαιώθηκε από διαχειριστή. Λήξη: '.$data['expires_at'].'.']);
            // Unlike best-effort audit(), this audit insert must commit with fulfillment.
            $q=$pdo->prepare('INSERT INTO audit_log(user_id,event,ip,meta,created_at) VALUES(?,?,?,?,NOW())');
            $q->execute([$adminId,'iphost.registration.manually_confirmed',client_ip(),
                json_encode(['order_id'=>$orderId,'item_id'=>$itemId,'provider_order_id'=>$data['provider_order_id'],
                    'confirmation_source'=>'human','order_completed'=>$complete],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
            $pdo->commit();
            return ['decision'=>'MANUALLY_CONFIRMED','order_completed'=>$complete,'retry_allowed'=>false];
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
}

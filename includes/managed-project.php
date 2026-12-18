<?php
declare(strict_types=1);
require_once __DIR__.'/bank-receipts.php';

final class WnManagedProject {
    public static function storageChecks(PDO $pdo):array {
        $q=$pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $q->execute(['wn_managed_projects']);
        $checks=[['label'=>'wn_managed_projects / InnoDB','ok'=>strcasecmp((string)$q->fetchColumn(),'InnoDB')===0]];
        $q=$pdo->prepare('SELECT INDEX_NAME,SEQ_IN_INDEX,COLUMN_NAME,NON_UNIQUE,SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
        $q->execute(['wn_managed_projects']);$indexes=$q->fetchAll(PDO::FETCH_ASSOC);
        foreach(['domain_order_id','service_order_id'] as $key)$checks[]=['label'=>'wn_managed_projects / UNIQUE ('.$key.')','ok'=>WnR22ProductionStorage::hasUniqueIndex($indexes,[$key])];
        foreach(['users','orders','order_items','domain_registration_snapshots','audit_log','wn_bank_transfer_orders'] as $table){
            $q=$pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
            $q->execute([$table]);$checks[]=['label'=>$table.' / InnoDB','ok'=>strcasecmp((string)$q->fetchColumn(),'InnoDB')===0];
        }
        return $checks;
    }

    public static function create(PDO $pdo,int $adminId,int $domainOrderId,array $input):int {
        if(!is_string($input['project_total']??null)||!is_string($input['project_evidence']??null)||($input['project_checked']??null)!=='1'){
            throw new InvalidArgumentException('Επιβεβαίωσε το πραγματικό συμφωνημένο συνολικό ποσό με ΦΠΑ, μαζί με το domain.');
        }
        $total=WnR22ProductionCheckoutPolicy::amountMinor(str_replace(',','.',trim($input['project_total'])));
        $evidence=trim($input['project_evidence']);
        if($total===null || mb_strlen($evidence,'UTF-8')<20 || mb_strlen($evidence,'UTF-8')>1000 ||
            $adminId<1 || $domainOrderId<1 || $pdo->inTransaction())throw new InvalidArgumentException('Μη έγκυρο ποσό ή τεκμηρίωση συμφωνίας (20–1000 χαρακτήρες).');
        foreach(self::storageChecks($pdo) as $check)if(!$check['ok'])throw new RuntimeException('Η αποθήκευση συνολικού έργου δεν είναι έτοιμη.');
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
        $pdo->beginTransaction();
        try{
            $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND status='active' FOR UPDATE");
            $q->execute([$adminId]);if(!$q->fetchColumn())throw new RuntimeException('Απαιτείται ενεργός διαχειριστής.');
            $q=$pdo->prepare("SELECT * FROM orders WHERE id=? FOR UPDATE");$q->execute([$domainOrderId]);$order=$q->fetch(PDO::FETCH_ASSOC);
            if(!$order || $order['order_source']!=='admin' || !in_array($order['status'],['pending_payment','processing','completed'],true) ||
                !in_array($order['payment_status'],['unpaid','partially_paid','paid'],true) ||
                $order['currency']!=='EUR')throw new RuntimeException('Χρειάζεται πραγματική παραγγελία domain από admin.');
            $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='client' AND status='active' FOR UPDATE");
            $q->execute([$order['user_id']]);if(!$q->fetchColumn())throw new RuntimeException('Απαιτείται ενεργός πελάτης.');
            $q=$pdo->prepare('SELECT * FROM wn_managed_projects WHERE domain_order_id=? OR service_order_id=? FOR UPDATE');
            $q->execute([$domainOrderId,$domainOrderId]);$existing=$q->fetch(PDO::FETCH_ASSOC);
            if($existing){
                if((int)$existing['domain_order_id']!==$domainOrderId || (int)$existing['total_minor']!==$total || $existing['evidence']!==$evidence){
                    throw new RuntimeException('Υπάρχει ήδη συνολικό έργο με διαφορετικά στοιχεία. Δεν αλλάζει η συμφωνία ή δημιουργείται δεύτερη παραγγελία.');
                }
                $pdo->commit();return (int)$existing['service_order_id'];
            }
            $q=$pdo->prepare('SELECT id FROM domain_registration_snapshots WHERE order_id=? AND registrant_confirmed=1 AND pointer_contact_handle IS NOT NULL AND pointer_contact_verified_at IS NOT NULL LIMIT 1');
            $q->execute([$domainOrderId]);
            if(!$q->fetchColumn())throw new RuntimeException('Λείπει επιβεβαιωμένο στιγμιότυπο κατόχου της παραγγελίας domain.');
            $q=$pdo->prepare('SELECT item_type,quantity,unit_gross FROM order_items WHERE order_id=? FOR UPDATE');
            $q->execute([$domainOrderId]);$items=$q->fetchAll(PDO::FETCH_ASSOC);
            $domain=WnR22ProductionCheckoutPolicy::amountMinor((string)$order['total']);
            if(count($items)!==1 || $items[0]['item_type']!=='domain_registration' || (int)$items[0]['quantity']!==1 ||
                $domain===null || WnR22ProductionCheckoutPolicy::amountMinor((string)$items[0]['unit_gross'])!==$domain || $total<=$domain){
                throw new RuntimeException('Το συνολικό ποσό πρέπει να υπερβαίνει τη μοναδική γραμμή domain της παραγγελίας.');
            }
            $service=$total-$domain;$gross=WnBankReceipts::money($service);
            // Same 24% VAT-inclusive convention as catalog domain and existing custom-service orders.
            $net=(int)round($service/1.24);$vat=$service-$net;
            $q=$pdo->prepare("INSERT INTO orders(user_id,created_by,status,total,currency,payment_status,provisioning_status,order_source,created_at) VALUES(?,?,'pending_payment',?,'EUR','unpaid','not_started','admin',NOW())");
            $q->execute([$order['user_id'],$adminId,$gross]);$serviceId=(int)$pdo->lastInsertId();
            $q=$pdo->prepare("INSERT INTO order_items(order_id,item_type,description,quantity,unit_gross,unit_net,vat_pct,vat_amount,provider_cost,billing_type,pricing_mode,price_override_reason) VALUES(?,'custom_service',?,1,?,?,24.00,?,0,'one_off','custom',?)");
            $q->execute([$serviceId,'Website construction - balance of agreed project excluding domain',$gross,WnBankReceipts::money($net),WnBankReceipts::money($vat),'Agreed project total less existing domain order #'.$domainOrderId]);
            $pdo->prepare("INSERT INTO wn_bank_transfer_orders(order_id,payment_method,mail_state) VALUES(?,'bank_transfer','pending')")->execute([$serviceId]);
            $q=$pdo->prepare('INSERT INTO wn_managed_projects(customer_id,domain_order_id,service_order_id,total_minor,domain_minor,evidence,created_by) VALUES(?,?,?,?,?,?,?)');
            $q->execute([$order['user_id'],$domainOrderId,$serviceId,$total,$domain,$evidence,$adminId]);
            $q=$pdo->prepare('INSERT INTO audit_log(user_id,event,ip,meta,created_at) VALUES(?,?,?,?,NOW())');
            $q->execute([$adminId,'managed_project.created',client_ip(),json_encode(['customer_id'=>(int)$order['user_id'],
                'domain_order_id'=>$domainOrderId,'service_order_id'=>$serviceId,'total_minor'=>$total,'domain_minor'=>$domain,
                'service_minor'=>$service,'payment_confirmed'=>false,'provider_called'=>false],JSON_THROW_ON_ERROR)]);
            $pdo->commit();return $serviceId;
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }

    public static function find(PDO $pdo,int $orderId):?array {
        $q=$pdo->prepare('SELECT p.*,d.total AS domain_total,d.currency AS domain_currency,d.user_id AS domain_customer_id,s.total AS service_total,s.currency AS service_currency,s.user_id AS service_customer_id FROM wn_managed_projects p LEFT JOIN orders d ON d.id=p.domain_order_id LEFT JOIN orders s ON s.id=p.service_order_id WHERE p.domain_order_id=? OR p.service_order_id=?');
        $q->execute([$orderId,$orderId]);$project=$q->fetch(PDO::FETCH_ASSOC);
        if(!$project)return null;
        $domain=WnR22ProductionCheckoutPolicy::amountMinor((string)$project['domain_total']);
        $service=WnR22ProductionCheckoutPolicy::amountMinor((string)$project['service_total']);
        if((int)$project['domain_customer_id']!==(int)$project['customer_id'] || (int)$project['service_customer_id']!==(int)$project['customer_id'] ||
            $domain!== (int)$project['domain_minor'] || $domain===null || $service===null ||
            $domain+$service!==(int)$project['total_minor'] || $project['domain_currency']!=='EUR' || $project['service_currency']!=='EUR'){
            throw new RuntimeException('Οι παραγγελίες δεν συμφωνούν με το συνολικό έργο. Απαιτείται οικονομικός έλεγχος.');
        }
        $q=$pdo->prepare("SELECT COUNT(*) FROM payments WHERE order_id IN (?,?) AND (COALESCE(gateway,'')<>'bank' OR COALESCE(mode,'')<>'live' OR COALESCE(currency,'')<>'EUR' OR COALESCE(user_id,0)<>?)");
        $q->execute([$project['domain_order_id'],$project['service_order_id'],$project['customer_id']]);
        if((int)$q->fetchColumn()!==0)throw new RuntimeException('Το έργο περιέχει διαφορετική ή δοκιμαστική πληρωμή. Χρειάζεται συμφωνία πριν τον υπολογισμό υπολοίπου.');
        $q=$pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM payments WHERE order_id IN (?,?) AND gateway='bank' AND mode='live' AND status IN ('paid','partially_paid') AND currency='EUR' AND user_id=?");
        $q->execute([$project['domain_order_id'],$project['service_order_id'],$project['customer_id']]);
        $raw=(string)$q->fetchColumn();
        $project['paid_minor']=$raw==='0'||$raw==='0.00'?0:WnR22ProductionCheckoutPolicy::amountMinor($raw);
        if($project['paid_minor']===null || $project['paid_minor']>(int)$project['total_minor'])throw new RuntimeException('Ασυμφωνία συνολικών πληρωμών.');
        $project['remaining_minor']=(int)$project['total_minor']-$project['paid_minor'];
        return $project;
    }
}

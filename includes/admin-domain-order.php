<?php
declare(strict_types=1);
require_once __DIR__.'/wn-iphost-auto-sync.php';
require_once __DIR__.'/wn-iphost-retail-preview.php';

final class WnAdminDomainOrder {
    public static function input(array $input):array {
        foreach(['customer_id','domain','years'] as $key){
            if(!is_string($input[$key]??null))throw new InvalidArgumentException('Συμπλήρωσε πελάτη, domain και διάρκεια.');
        }
        $customer=trim($input['customer_id']);
        $domain=strtolower(rtrim(trim($input['domain']),'.'));
        $years=trim($input['years']);
        if(!preg_match('/^[1-9][0-9]{0,8}$/D',$customer) ||
            !preg_match('/^(?=.{3,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$domain) ||
            ($years!==''&&!preg_match('/^(?:[1-9]|1[0-9]|20)$/D',$years))){
            throw new InvalidArgumentException('Μη έγκυρος πελάτης, domain ή διάρκεια (1–20 έτη). Χρησιμοποίησε λατινικό domain ή punycode, χωρίς https://.');
        }
        return ['customer_id'=>(int)$customer,'domain'=>$domain,'months'=>$years===''?null:(int)$years*12];
    }

    public static function fingerprint(array $value):string {
        return hash('sha256',json_encode($value,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
    }

    public static function customer(PDO $pdo,int $id):array {
        $q=$pdo->prepare("SELECT u.name,p.country_code FROM users u JOIN customer_profiles p ON p.user_id=u.id WHERE u.id=? AND u.role='client' AND u.status='active'");
        $q->execute([$id]);$customer=$q->fetch(PDO::FETCH_ASSOC);
        if(!$customer)throw new RuntimeException('Επίλεξε ενεργό πελάτη με πλήρες προφίλ.');
        $p=wn_sync_payload($pdo,$id);
        $q=$pdo->prepare('SELECT contact_id,state,synced_at,payload_hash FROM wn_iphost_auto_contacts WHERE customer_id=?');
        $q->execute([$id]);$contact=$q->fetch(PDO::FETCH_ASSOC);
        $hash=self::fingerprint($p);
        if(!$contact || $contact['state']!=='synced' || empty($contact['synced_at']) ||
            !preg_match('/^[1-9][0-9]{0,17}$/D',(string)$contact['contact_id']) ||
            !is_string($contact['payload_hash']) || !hash_equals($hash,$contact['payload_hash'])){
            throw new RuntimeException('Η επαφή IPHOST πρέπει να είναι συγχρονισμένη και να συμφωνεί με τα τρέχοντα στοιχεία. Δεν δημιουργείται νέα επαφή εδώ.');
        }
        $phone=$p['mobiles'][0]??$p['telephones'][0]??null;
        if(!is_string($phone))throw new RuntimeException('Λείπει τηλέφωνο κατόχου.');
        $snapshot=['customer_type'=>$p['type']===2?'business':'individual',
            'full_name'=>$p['type']===2?$customer['name']:trim($p['name'].' '.$p['surname']),
            'organization'=>$p['type']===2?$p['name']:null,'email'=>$p['email'],'phone'=>$phone,
            'address_line1'=>$p['address'],'city'=>$p['city'],'state_province'=>$p['province'],
            'postal_code'=>$p['postcode'],'country_code'=>$customer['country_code']];
        return ['snapshot'=>$snapshot,'contact_id'=>(string)$contact['contact_id'],
            'synced_at'=>$contact['synced_at'],'payload_hash'=>$hash];
    }

    public static function quote(PDO $pdo,string $domain,?int $months):array {
        $quote=wn_iphost_retail_preview($domain,40.0,$months);
        if($quote===null)throw new RuntimeException('Δεν υπάρχει ενεργή τιμή IPHOST για αυτό το domain και τη διάρκεια. Άφησε τη διάρκεια κενή για τη συντομότερη διαθέσιμη.');
        if(!preg_match('/^(\.[a-z0-9-]+)(?: (?:2 )?(?:latin|greek) chars)?$/D',(string)$quote['category'],$match) ||
            !str_ends_with($domain,$match[1]) || strlen($domain)<=strlen($match[1]) ||
            !is_int($quote['months']) || $quote['months']<12 || $quote['months']>240 || $quote['months']%12!==0){
            throw new RuntimeException('Μη έγκυρη προσφορά IPHOST.');
        }
        foreach(['gross','net','cost'] as $key){
            if(!is_numeric($quote[$key]??null)||!is_finite((float)$quote[$key])||(float)$quote[$key]<0)throw new RuntimeException('Μη έγκυρη τιμή καταλόγου.');
        }
        if((float)$quote['gross']<=0)throw new RuntimeException('Η ροή τραπεζικής πληρωμής απαιτεί θετικό σύνολο.');
        $ns=[];
        foreach(['nameserver1','nameserver2'] as $key){
            $host=strtolower(rtrim(trim(provider_get($pdo,'domain_defaults',$key,'')),'.'));
            if(!preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$host))throw new RuntimeException('Δεν έχουν ρυθμιστεί έγκυροι nameservers.');
            $ns[]=$host;
        }
        if($ns[0]===$ns[1])throw new RuntimeException('Απαιτούνται δύο διαφορετικοί nameservers.');
        return ['domain'=>$domain,'category'=>$quote['category'],'months'=>$quote['months'],
            'gross'=>number_format((float)$quote['gross'],2,'.',''),'net'=>number_format((float)$quote['net'],2,'.',''),
            'cost'=>number_format((float)$quote['cost'],2,'.',''),'nameservers'=>$ns,'suffix'=>$match[1]];
    }

    public static function available(PDO $pdo,array $quote):void {
        $base=substr($quote['domain'],0,-strlen($quote['suffix']));
        [$ok,$rows,$error]=wn_iphost_check($pdo,$base,[$quote['suffix']]);
        if(!$ok){
            error_log('WN admin domain availability failed: '.$error);
            throw new RuntimeException('Ο έλεγχος διαθεσιμότητας IPHOST απέτυχε. Δεν δημιουργήθηκε παραγγελία.');
        }
        $matches=array_values(array_filter($rows,static fn($r)=>is_array($r)&&strtolower((string)($r['domain']??''))===$quote['domain']));
        if(count($matches)!==1 || ($matches[0]['available']??null)!==true)throw new RuntimeException('Το domain δεν επιβεβαιώθηκε διαθέσιμο. Δεν δημιουργήθηκε παραγγελία.');
    }

    public static function preview(PDO $pdo,array $input):array {
        $data=self::input($input);
        $customer=self::customer($pdo,$data['customer_id']);
        $quote=self::quote($pdo,$data['domain'],$data['months']);
        self::available($pdo,$quote);
        return ['customer_id'=>$data['customer_id'],'customer'=>$customer,'quote'=>$quote];
    }

    public static function create(PDO $pdo,int $adminId,array $preview,string $requestKey,string $evidence):int {
        if($adminId<1 || !preg_match('/^[a-f0-9]{64}$/D',$requestKey) ||
            mb_strlen(trim($evidence),'UTF-8')<20 || mb_strlen($evidence,'UTF-8')>1000){
            throw new InvalidArgumentException('Χρειάζεται τεκμηρίωση ανάθεσης 20–1000 χαρακτήρων, χωρίς κωδικούς ή ευαίσθητα στοιχεία.');
        }
        if($pdo->inTransaction())throw new RuntimeException('Υπάρχει ήδη ενεργή συναλλαγή.');
        $tables=['users','customer_profiles','wn_customer_regions','wn_customer_iphost_fields','wn_iphost_auto_contacts',
            'orders','order_items','domain_registration_snapshots','wn_bank_transfer_orders','audit_log','domains','wn_iphost_domain_create_outcomes'];
        $q=$pdo->prepare('SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('.implode(',',array_fill(0,count($tables),'?')).')');
        $q->execute($tables);$engines=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$engines[$row['TABLE_NAME']]=$row['ENGINE'];
        foreach($tables as $table){
            if(strcasecmp((string)($engines[$table]??''),'InnoDB')!==0)throw new RuntimeException('Λείπει απαιτούμενη εγκατάσταση ή InnoDB: '.$table);
        }
        // Check before acquiring database locks; availability is checked again by the registrar workflow.
        self::available($pdo,$preview['quote']);
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
        $pdo->beginTransaction();
        try{
            $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND status='active' FOR UPDATE");
            $q->execute([$adminId]);
            if(!$q->fetchColumn())throw new RuntimeException('Απαιτείται ενεργός διαχειριστής.');
            $q=$pdo->prepare("SELECT meta FROM audit_log WHERE user_id=? AND event='domain.admin_order.created' AND meta LIKE ? LIMIT 1 FOR UPDATE");
            $q->execute([$adminId,'%"request_key":"'.$requestKey.'"%']);
            $saved=$q->fetchColumn();
            if($saved!==false){
                $record=json_decode((string)$saved,true,512,JSON_THROW_ON_ERROR);
                if(!is_array($record)||($record['preview_hash']??null)!==self::fingerprint($preview) ||
                    ($record['evidence_hash']??null)!==hash('sha256',trim($evidence)) || !is_int($record['order_id']??null)){
                    throw new RuntimeException('Η προηγούμενη υποβολή έχει διαφορετικά στοιχεία. Απαιτείται έλεγχος.');
                }
                $pdo->commit();return $record['order_id'];
            }
            $current=self::customer($pdo,$preview['customer_id']);
            $quote=self::quote($pdo,$preview['quote']['domain'],$preview['quote']['months']);
            if(self::fingerprint($current)!==self::fingerprint($preview['customer']) || self::fingerprint($quote)!==self::fingerprint($preview['quote'])){
                throw new RuntimeException('Τα στοιχεία κατόχου, η τιμή, η διάρκεια ή οι nameservers άλλαξαν. Ζήτησε νέα προεπισκόπηση.');
            }
            $domain=$quote['domain'];
            $q=$pdo->prepare("SELECT oi.id FROM order_items oi JOIN orders o ON o.id=oi.order_id WHERE oi.item_type='domain_registration' AND oi.reference=? AND o.status NOT IN ('cancelled','failed') LIMIT 1 FOR UPDATE");
            $q->execute([$domain]);
            if($q->fetchColumn())throw new RuntimeException('Υπάρχει ήδη παραγγελία για αυτό το domain. Έλεγξε τις παραγγελίες, μην δημιουργήσεις δεύτερη.');
            foreach(['SELECT id FROM domains WHERE domain=? LIMIT 1 FOR UPDATE',
                'SELECT order_item_id FROM wn_iphost_domain_create_outcomes WHERE domain=? LIMIT 1 FOR UPDATE'] as $sql){
                $q=$pdo->prepare($sql);$q->execute([$domain]);
                if($q->fetchColumn())throw new RuntimeException('Υπάρχει ήδη domain ή απόπειρα κατοχύρωσης. Απαιτείται συμφωνία.');
            }
            $q=$pdo->prepare("INSERT INTO orders(user_id,created_by,status,total,currency,payment_status,provisioning_status,order_source,created_at) VALUES(?,?,'pending_payment',?,'EUR','unpaid','not_started','admin',NOW())");
            $q->execute([$preview['customer_id'],$adminId,$quote['gross']]);$orderId=(int)$pdo->lastInsertId();
            $vat=number_format(round((float)$quote['gross']-(float)$quote['net'],2),2,'.','');
            $q=$pdo->prepare("INSERT INTO order_items(order_id,item_type,description,reference,quantity,unit_gross,unit_net,vat_pct,vat_amount,provider_cost,billing_type,pricing_mode,catalog_unit_gross) VALUES(?,'domain_registration',?,?,1,?,?,24.00,?,?,'one_off','catalog',?)");
            $q->execute([$orderId,'Domain registration · '.$domain.' · '.intdiv($quote['months'],12).' years',$domain,$quote['gross'],$quote['net'],$vat,$quote['cost'],$quote['gross']]);
            $itemId=(int)$pdo->lastInsertId();
            $q=$pdo->prepare('INSERT INTO domain_registration_snapshots(order_id,order_item_id,domain,registration_months,registration_years,nameserver1,nameserver2,registrant_json,registrant_confirmed,pointer_contact_handle,pointer_contact_verified_at,created_at) VALUES(?,?,?,?,?,?,?,?,1,?,?,NOW())');
            $q->execute([$orderId,$itemId,$domain,$quote['months'],intdiv($quote['months'],12),$quote['nameservers'][0],$quote['nameservers'][1],
                json_encode($current['snapshot'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),$current['contact_id'],$current['synced_at']]);
            $pdo->prepare("INSERT INTO wn_bank_transfer_orders(order_id,payment_method,mail_state) VALUES(?,'bank_transfer','pending')")->execute([$orderId]);
            $q=$pdo->prepare('INSERT INTO audit_log(user_id,event,ip,meta,created_at) VALUES(?,?,?,?,NOW())');
            $q->execute([$adminId,'domain.admin_order.created',client_ip(),json_encode([
                'request_key'=>$requestKey,'preview_hash'=>self::fingerprint($preview),'evidence_hash'=>hash('sha256',trim($evidence)),
                'order_id'=>$orderId,'item_id'=>$itemId,'customer_id'=>$preview['customer_id'],'domain'=>$domain,
                'contact_id'=>$current['contact_id'],'quote'=>$quote,'payload_hash'=>$current['payload_hash'],
                'operator_mandate_confirmed'=>true,'mandate_evidence'=>trim($evidence),'customer_self_acceptance_recorded'=>false,
                'payment_confirmed'=>false,'provider_create_called'=>false,
            ],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
            $pdo->commit();return $orderId;
        }catch(Throwable $e){
            if($pdo->inTransaction())$pdo->rollBack();
            throw $e;
        }
    }
}

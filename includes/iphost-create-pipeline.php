<?php
declare(strict_types=1);
/**
 * WebNexus IPHOST domain-create pipeline (STAGED / NOT AUTHORISED).
 * The LIVE gate is deliberately hard-locked.
 * Never infer registration success from POST /domain or GET /domain alone.
 */
require_once __DIR__.'/iphost-create-outcome-guard.php';
require_once __DIR__.'/iphost-create-binding-bridge.php';
require_once __DIR__.'/iphost-domain.php';
require_once __DIR__.'/wn-iphost-snapshot-link.php';
require_once __DIR__.'/bank-transfer-confirmation.php';
require_once __DIR__.'/wn-iphost-retail-preview.php';
final class WnIphostCreatePipeline {
    private const LIVE_CREATE_AUTHORISED = false;
    // Operator-approved technical contact, checked read-only in IPHOST on 2026-10-29.
    private const TECHNICAL_CONTACT_ID = '141415';

    public static function liveEnabled(): bool { return self::LIVE_CREATE_AUTHORISED; }

    /** Build the managed-domain request locally; never submit or reserve an attempt. */
    public static function payloadForOrder(PDO $pdo,int $orderId,int $itemId,bool $existingAttempt=false,bool $allowBank=false): array {
        $q=$pdo->prepare("SELECT s.domain,s.registration_years,s.nameserver1,s.nameserver2,s.pointer_contact_handle,s.registrar_provider FROM domain_registration_snapshots s JOIN order_items oi ON oi.id=s.order_item_id WHERE s.order_id=? AND oi.order_id=? AND oi.id=? AND oi.item_type='domain_registration' LIMIT 1");
        $q->execute([$orderId,$orderId,$itemId]);
        $snapshot=$q->fetch(PDO::FETCH_ASSOC);
        if(!$snapshot)throw new RuntimeException('Registration snapshot not found');
        if($snapshot['registrar_provider']!=='iphost')throw new RuntimeException('Domain snapshot is assigned to another registrar.');
        $contact=trim((string)($snapshot['pointer_contact_handle']??''));
        $payload=['domains'=>[[
            'name'=>strtolower(trim((string)$snapshot['domain'])),
            'period'=>(int)$snapshot['registration_years'],
            'owner'=>$contact,
            'dns'=>array_map(static fn(string $host):string => strtolower(rtrim(trim($host),'.')),
                [(string)$snapshot['nameserver1'],(string)$snapshot['nameserver2']]),
            'administrator'=>[$contact],
            'technical'=>[self::TECHNICAL_CONTACT_ID],
            'billing'=>[$contact],
            'autoRenew'=>0,
        ]]];
        $check=self::preflight($pdo,$orderId,$itemId,$payload,$existingAttempt,$allowBank);
        if(!$check['ready'])throw new RuntimeException('IPHOST payload preflight failed: '.implode('; ',$check['errors']));
        return $payload;
    }

    /** Validate the exact domain registration contract without changing data. */
    public static function preflight(PDO $pdo, int $orderId, int $itemId, array $payload,bool $existingAttempt=false,bool $allowBank=false): array {
        $errors=[];
        $q=$pdo->prepare("SELECT o.id AS order_id,o.payment_status,o.currency,o.status AS order_status,o.provisioning_status,oi.id AS item_id,oi.reference,oi.quantity,s.id AS snapshot_id,s.domain AS snapshot_domain,s.registration_years,s.nameserver1,s.nameserver2,s.registrant_confirmed,s.registrar_provider,s.pointer_contact_handle,s.pointer_contact_verified_at FROM orders o JOIN order_items oi ON oi.order_id=o.id LEFT JOIN domain_registration_snapshots s ON s.order_item_id=oi.id WHERE o.id=? AND oi.id=? AND oi.item_type='domain_registration' LIMIT 1");
        $q->execute([$orderId,$itemId]);$r=$q->fetch(PDO::FETCH_ASSOC);
        if(!$r)return ['ready'=>false,'errors'=>['Order/item not found'],'live_create_enabled'=>false];
        if(($r['registrar_provider']??null)!=='iphost')$errors[]='Domain snapshot is not assigned to IPHOST';
        $q=$pdo->prepare("SELECT id FROM users WHERE id=(SELECT user_id FROM orders WHERE id=?) AND role='client' AND status='active'");
        $q->execute([$orderId]);
        if(!$q->fetchColumn())$errors[]='Active customer required';
        $domain=strtolower(trim((string)$r['reference']));
        if(!preg_match('/^(?=.{3,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$domain))$errors[]='Invalid domain';
        if($domain!==strtolower(trim((string)$r['snapshot_domain'])))$errors[]='Snapshot domain mismatch';
        if((int)$r['quantity']!==1)$errors[]='Quantity must be one';
        if((int)$r['registration_years']<1||(int)$r['registration_years']>10)$errors[]='Invalid registration period';
        if((int)$r['registrant_confirmed']!==1)$errors[]='Registrant not confirmed';
        $contactMatch=wn_sl_match($pdo,$orderId);
        $boundContact=trim((string)($r['pointer_contact_handle']??''));
        if(!in_array((int)($r['snapshot_id']??0),$contactMatch['eligible'],true)
            || $boundContact==='' || empty($r['pointer_contact_verified_at'])
            || $boundContact!==(string)($contactMatch['contact_id']??'')){
            $errors[]='Current registrant must match the verified snapshot contact binding';
        }
        if((string)$r['currency']!=='EUR')$errors[]='Unexpected currency';
        if((string)$r['payment_status']!=='paid')$errors[]='Payment not marked paid (test_paid forbidden)';
        if((string)$r['order_status']!=='processing')$errors[]='Order is not in processing state';
        if((string)$r['provisioning_status']!=='not_started')$errors[]='Provisioning already started or completed';
        // A paid flag alone is NOT proof of a settled production Revolut payment.
        // Match the exact settled Revolut provider identity to this order and payment.
        // The audit table has transaction_id, NOT order_id. EXISTS avoids multiplying
        // payment rows when multiple audit records exist for the same transaction.
        $q=$pdo->prepare("SELECT COUNT(*) FROM payments p
            JOIN wn_revolut_production_transactions t
              ON t.provider='revolut' AND t.environment='live'
             AND t.provider_order_id=p.gateway_reference
             AND t.webnexus_order_id=p.order_id AND t.state='settled'
            WHERE p.order_id=? AND p.status='paid' AND p.mode='live'
              AND p.gateway='revolut' AND p.currency='EUR'
              AND t.currency='EUR' AND t.merchant_reference=CONCAT('WN-',p.order_id)
              AND t.amount_minor=CAST(ROUND(p.amount*100,0) AS UNSIGNED)
              AND t.amount_minor=CAST(ROUND((SELECT o.total FROM orders o WHERE o.id=p.order_id)*100,0) AS UNSIGNED)
              AND EXISTS (SELECT 1 FROM wn_revolut_production_settlement_audit a
                          WHERE a.transaction_id=t.id AND a.event_type='settled'
                            AND a.reason_code='verified_provider_atomic_commit')");
        $q->execute([$orderId]);
        $merchantPayment=(int)$q->fetchColumn()===1;
        if(!$merchantPayment && !($allowBank && WnBankTransferConfirmation::hasFullEvidence($pdo,$orderId))){
            $errors[]=$allowBank?'Verified full payment required (LIVE Merchant or administrator-confirmed bank credits)':'Exactly one matching settled LIVE Revolut payment required';
        }
        // A second paid payment (even from another gateway) must block provisioning.
        // This check is intentionally stricter than the matched Revolut evidence above.
        $q=$pdo->prepare("SELECT COUNT(*) FROM payments WHERE order_id=? AND status='paid'");
        $q->execute([$orderId]);
        if((int)$q->fetchColumn()!==1)$errors[]='Order must have exactly one paid payment';
        $q=$pdo->prepare('SELECT COUNT(*) FROM wn_iphost_domain_create_outcomes WHERE order_item_id=?');
        $q->execute([$itemId]);
        $attempts=(int)$q->fetchColumn();
        if(!$existingAttempt && $attempts>0)$errors[]='A Create attempt already exists; never retry automatically';
        if($existingAttempt && $attempts!==1)$errors[]='Exactly one existing attempt required for manual confirmation';
        $items=$payload['domains']??null;
        if(!is_array($items)||!array_is_list($items)||count($items)!==1||!is_array($items[0]))$errors[]='Expected exactly one domain in payload';
        else {
            $d=$items[0];
            if(array_diff(array_keys($payload),['domains'])!==[]
                || array_diff(array_keys($d),['name','period','owner','dns','administrator','technical','billing','autoRenew'])!==[]){
                $errors[]='Unsupported registration payload fields';
            }
            if(!is_string($d['name']??null) || strtolower(trim($d['name']))!==$domain)$errors[]='Payload domain mismatch';
            if(!is_int($d['period']??null) || $d['period']!==(int)$r['registration_years'])$errors[]='Registration period mismatch';
            $dns=$d['dns']??null;
            if(!is_array($dns)||count($dns)!==2||!array_is_list($dns)||!is_string($dns[0])||!is_string($dns[1])) {
                $errors[]='Exactly two DNS hosts required';
            } else {
                $normalizedDns=array_map(static fn(string $host):string => strtolower(rtrim(trim($host),'.')), $dns);
                sort($normalizedDns,SORT_STRING);
                if($normalizedDns!==['ns1.webnexus.gr','ns2.webnexus.gr']) {
                    $errors[]='Only WebNexus nameservers are permitted';
                }
                $snapshotDns=[strtolower(rtrim(trim((string)$r['nameserver1']),'.')),strtolower(rtrim(trim((string)$r['nameserver2']),'.'))];
                sort($snapshotDns,SORT_STRING);
                if($normalizedDns!==$snapshotDns) {
                    $errors[]='Nameservers do not match confirmed order snapshot';
                }
            }
            $validContactId=static fn(mixed $id):bool =>
                (is_int($id)||is_string($id)) && preg_match('/^[1-9][0-9]{0,17}$/D',(string)$id)===1;
            if(!$validContactId($d['owner']??null))$errors[]='Verified IPHOST contact ID required for owner';
            elseif((string)$d['owner']!==$boundContact)$errors[]='Owner must equal the verified registrant contact';
            foreach(['administrator','technical','billing'] as $key){
                $ids=$d[$key]??null;
                if(!is_array($ids)||!array_is_list($ids)||$ids===[]){
                    $errors[]='Non-empty IPHOST contact ID list required for '.$key;
                    continue;
                }
                foreach($ids as $id){
                    if(!$validContactId($id)){
                        $errors[]='Verified IPHOST contact ID required in '.$key;
                        break;
                    }
                    $expected=$key==='technical'?self::TECHNICAL_CONTACT_ID:$boundContact;
                    if(count($ids)!==1 || !$validContactId($ids[0]??null) || (string)$ids[0]!==$expected){
                        $errors[]='Contact role does not match approved managed-domain policy: '.$key;
                    }
                }
            }
            // Renewal billing is not wired; never opt a customer into provider autorenew.
            if(($d['autoRenew']??null)!==0)$errors[]='Explicit autoRenew=0 required';
        }
        return ['ready'=>count($errors)===0,'errors'=>$errors,'domain'=>$domain,'live_create_enabled'=>self::LIVE_CREATE_AUTHORISED];
    }

    /**
     * One-way guarded Create. Hard-locked until explicit user authorisation AND a separately
     * reviewed deployment. Do not toggle based on a request parameter or environment variable.
     */
    public static function execute(PDO $pdo,int $orderId,int $itemId,array $payload): array {
        if(!self::LIVE_CREATE_AUTHORISED)throw new RuntimeException('IPHOST LIVE Create is not authorised');
        $check=self::preflight($pdo,$orderId,$itemId,$payload);
        if(!$check['ready'])throw new RuntimeException('IPHOST Create preflight failed');
        $token=wn_iphost_token($pdo);
        if($token==='' || !function_exists('curl_init'))throw new RuntimeException('IPHOST transport unavailable');
        $parts=explode('.',$check['domain']);
        $tld=array_pop($parts);
        [$availableOk,$availability]=wn_iphost_check($pdo,implode('.',$parts),[$tld]);
        if(!$availableOk || count($availability)!==1 || $availability[0]['domain']!==$check['domain']
            || $availability[0]['available']!==true)throw new RuntimeException('Fresh domain availability not confirmed');
        $raw=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $hash=hash('sha256',$raw);
        // Durable reservation must commit BEFORE the network request.
        $reservation=WnIphostCreateOutcomeGuard::reserve($pdo,$orderId,$itemId,$check['domain'],$hash,
            static function()use($pdo,$orderId,$itemId,$payload):void {
                $current=self::preflight($pdo,$orderId,$itemId,$payload);
                if(!$current['ready'])throw new RuntimeException('Registration changed before reservation');
            });
        if(!$reservation['created'])throw new RuntimeException('IPHOST Create already reserved: retry forbidden');
        return self::sendReserved($pdo,$orderId,$itemId,$check['domain'],$hash,$raw,$token);
    }

    /** Queue-only release; legacy manual/merchant-only submit remains locked. */
    public static function executeQueued(PDO $pdo,array $job,array $payload):array {
        WnIphostRegistrationAutomation::requireStorage($pdo);
        $settings=WnIphostRegistrationAutomation::settings($pdo);
        if(!$settings['enabled'] || $settings['min_item']===null)throw new RuntimeException('Automatic registration is disabled.');
        $orderId=(int)$job['order_id'];$itemId=(int)$job['order_item_id'];$manual=(int)$job['existing_manual']===1;
        if($pdo->inTransaction())throw new RuntimeException('Registration transport cannot run inside a transaction.');
        $check=self::preflight($pdo,$orderId,$itemId,$payload,$manual,true);
        if(!$check['ready'])throw new RuntimeException('Queued registration preflight failed: '.implode('; ',$check['errors']));
        $raw=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $hash=hash('sha256',$raw);
        if(!hash_equals((string)$job['request_sha256'],$hash))throw new RuntimeException('Queue payload mismatch.');
        $q=$pdo->prepare('SELECT provider_cost FROM order_items WHERE id=? AND order_id=?');
        $q->execute([$itemId,$orderId]);$cost=WnR22ProductionCheckoutPolicy::amountMinor((string)$q->fetchColumn());
        $quote=wn_iphost_retail_preview($check['domain'],40.0,$payload['domains'][0]['period']*12);
        if($cost===null || $quote===null || WnR22ProductionCheckoutPolicy::amountMinor(number_format((float)$quote['cost'],2,'.',''))!==$cost){
            throw new RuntimeException('Catalog provider cost changed or unavailable. Administrator review required.');
        }
        $token=wn_iphost_token($pdo);
        if($token==='' || !function_exists('curl_init'))throw new RuntimeException('IPHOST transport unavailable.');
        $parts=explode('.',$check['domain']);$tld=array_pop($parts);
        [$ok,$availability]=wn_iphost_check($pdo,implode('.',$parts),[$tld]);
        if(!$ok || count($availability)!==1 || $availability[0]['domain']!==$check['domain'] || $availability[0]['available']!==true){
            throw new RuntimeException('Fresh domain availability not confirmed.');
        }
        if(!$manual){
            $reserved=WnIphostCreateOutcomeGuard::reserve($pdo,$orderId,$itemId,$check['domain'],$hash,
                static function()use($pdo,$orderId,$itemId,$payload):void{
                    $current=self::preflight($pdo,$orderId,$itemId,$payload,false,true);
                    if(!$current['ready'])throw new RuntimeException('Registration changed before reservation.');
                });
            if(!$reserved['created'])throw new RuntimeException('Existing attempt blocks another Create.');
        }
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');$pdo->beginTransaction();
        try{
            $q=$pdo->prepare('SELECT * FROM wn_iphost_registration_queue WHERE id=? AND order_id=? AND order_item_id=? FOR UPDATE');
            $q->execute([$job['id'],$orderId,$itemId]);$current=$q->fetch(PDO::FETCH_ASSOC);
            if(!$current || $current['domain']!==$check['domain'] || $current['state']!=='dispatching' || $current['transport_started_at']!==null ||
                (int)$current['existing_manual']!==($manual?1:0) || !hash_equals((string)$current['request_sha256'],$hash)){
                throw new RuntimeException('Transport already started or queue identity changed. Retry forbidden.');
            }
            if(!WnIphostRegistrationAutomation::settings($pdo)['enabled'])throw new RuntimeException('Automation disabled before transport.');
            $q=$pdo->prepare('SELECT * FROM wn_iphost_domain_create_outcomes WHERE order_item_id=? FOR UPDATE');
            $q->execute([$itemId]);$attempt=$q->fetch(PDO::FETCH_ASSOC);
            if(!$attempt || (int)$attempt['order_id']!==$orderId || $attempt['domain']!==$check['domain'] ||
                $attempt['state']!=='uncertain' || $attempt['http_status']!==null || $attempt['provider_order_id']!==null ||
                $attempt['observed_at']!==null || !hash_equals((string)$attempt['request_sha256'],$hash)){
                throw new RuntimeException('Original reservation changed. Reconciliation required.');
            }
            $fresh=self::preflight($pdo,$orderId,$itemId,$payload,true,true);
            if(!$fresh['ready'])throw new RuntimeException('Registration changed before transport.');
            $q=$pdo->prepare("UPDATE wn_iphost_registration_queue SET transport_started_at=NOW() WHERE id=? AND state='dispatching' AND transport_started_at IS NULL");
            $q->execute([$job['id']]);if($q->rowCount()!==1)throw new RuntimeException('Transport claim lost.');
            $q=$pdo->prepare('SELECT created_by,user_id FROM orders WHERE id=?');$q->execute([$orderId]);$owner=$q->fetch(PDO::FETCH_ASSOC);
            $q=$pdo->prepare('INSERT INTO audit_log(user_id,event,ip,meta,created_at) VALUES(?,?,?,?,NOW())');
            $q->execute([(int)($owner['created_by']?:$owner['user_id']),'iphost.registration.api_transport_reserved',client_ip(),
                json_encode(['order_id'=>$orderId,'item_id'=>$itemId,'queue_id'=>(int)$job['id'],'request_sha256'=>$hash,'existing_manual'=>$manual,'actor_type'=>'automatic_worker'],JSON_THROW_ON_ERROR)]);
            $pdo->commit();
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        return self::sendReserved($pdo,$orderId,$itemId,$check['domain'],$hash,$raw,$token);
    }

    private static function sendReserved(PDO $pdo,int $orderId,int $itemId,string $domain,string $hash,string $raw,string $token):array {
        $http=null;$id=null;$outcome='uncertain';
        try {
            $response='';$tooLarge=false;
            $ch=curl_init('https://api.portal.iphost.net/domain');
            if($ch===false)throw new RuntimeException('cURL unavailable');
            curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$raw,CURLOPT_RETURNTRANSFER=>false,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>30,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Accept: application/json','Content-Type: application/json'],CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk)use(&$response,&$tooLarge):int{if(strlen($response)+strlen($chunk)>262144){$tooLarge=true;return 0;}$response.=$chunk;return strlen($chunk);}]);
            $ok=curl_exec($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
            if($ok!==false&&!$tooLarge){
                $decoded=json_decode($response,true,64,JSON_BIGINT_AS_STRING);
                if(is_array($decoded)&&($decoded['success']??null)===true&&$http>=200&&$http<300){
                    $candidate=$decoded['order_id']??null;
                    if((is_string($candidate)||is_int($candidate))&&preg_match('/^[1-9][0-9]{0,31}$/D',(string)$candidate)){
                        $id=(string)$candidate;$outcome='accepted_unverified';
                    }
                }
                // Non-2xx is NOT necessarily a definitive rejection; retain uncertain.
            }
        } catch(Throwable $e) {error_log('IPHOST Create uncertain for item '.$itemId.': '.get_class($e));}
        // Persistence failure must not lead to a retry; durable reservation remains uncertain.
        return WnIphostCreateBindingBridge::capture($pdo,$orderId,$itemId,$domain,$hash,
            $http!==null && $http>=100 && $http<=599?$http:null,$id,$outcome);
    }
}

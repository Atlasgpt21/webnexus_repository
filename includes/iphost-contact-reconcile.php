<?php
declare(strict_types=1);
require_once __DIR__.'/wn-iphost-auto-sync.php';

function wn_contact_reconcile_hash(array $payload):string {
    return hash('sha256',json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
}

/** API fields only corroborate the operator's separate company-form inspection. */
function wn_contact_reconcile_checks(string $id,array $response,array $payload):array {
    if(!preg_match('/^[1-9][0-9]{0,17}$/D',$id) || ($payload['type']??null)!==2 ||
        ($response['success']??null)!==true || !is_array($response['contact']??null)){
        throw new RuntimeException('HOLD: unconfirmed business contact response.');
    }
    $remote=$response['contact'];
    if((!is_string($remote['id']??null)&&!is_int($remote['id']??null)) || (string)$remote['id']!==$id){
        throw new RuntimeException('HOLD: provider contact ID mismatch.');
    }
    $checks=['contact_id'=>true];
    foreach(['email','address','city','postcode','organization','tax_id'] as $field){
        $checks[$field]=is_string($remote[$field]??null) && is_string($payload[$field]??null) &&
            trim($payload[$field])!=='' && trim($remote[$field])===trim($payload[$field]);
    }
    // Missing GET fields remain an explicit human attestation, not an inferred match.
    foreach(['type','name','int_name','int_organization','province','int_province','int_address','int_city','country_id'] as $field){
        if(array_key_exists($field,$remote)){
            $checks[$field]=(is_string($remote[$field])||is_int($remote[$field])) &&
                (string)$remote[$field]===(string)$payload[$field];
        }
    }
    return $checks;
}

function wn_contact_reconcile_get(PDO $pdo,string $id,array $payload):array {
    [$status,$response]=wn_sync_http($pdo,'GET','/contact/'.rawurlencode($id));
    if($status!==200)throw new RuntimeException('HOLD: contact GET returned HTTP '.$status.'.');
    $checks=wn_contact_reconcile_checks($id,$response,$payload);
    if(in_array(false,$checks,true))throw new RuntimeException('HOLD: existing contact fields differ from the current profile.');
    return $checks;
}

function wn_contact_reconcile_bind(PDO $pdo,int $adminId,int $customerId,string $contactId,string $expectedHash,string $evidence):void {
    if($adminId<1 || $customerId<1 || !preg_match('/^[1-9][0-9]{0,17}$/D',$contactId) ||
        !preg_match('/^[a-f0-9]{64}$/D',$expectedHash) || mb_strlen(trim($evidence),'UTF-8')<20 ||
        mb_strlen($evidence,'UTF-8')>1000){
        throw new RuntimeException('HOLD: invalid reconciliation input.');
    }
    $payload=wn_sync_payload($pdo,$customerId);
    if(wn_iphost_business_name_limit_exceeded($payload) || !hash_equals($expectedHash,wn_contact_reconcile_hash($payload))){
        throw new RuntimeException('HOLD: customer changed or name exceeds the provider limit.');
    }
    $checks=wn_contact_reconcile_get($pdo,$contactId,$payload);
    $tables=['users','customer_profiles','wn_customer_regions','wn_customer_iphost_fields',
        'wn_iphost_auto_contacts','wn_iphost_contact_live_attempts','audit_log'];
    $q=$pdo->prepare('SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('.implode(',',array_fill(0,count($tables),'?')).')');
    $q->execute($tables);$engines=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$engines[$row['TABLE_NAME']]=$row['ENGINE'];
    foreach($tables as $table){
        if(strcasecmp((string)($engines[$table]??''),'InnoDB')!==0)throw new RuntimeException('HOLD: reconciliation requires InnoDB storage.');
    }
    if($pdo->inTransaction())throw new RuntimeException('HOLD: transaction already active.');
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
    $pdo->beginTransaction();
    try{
        $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND status='active' FOR UPDATE");
        $q->execute([$adminId]);
        if(!$q->fetchColumn())throw new RuntimeException('HOLD: active administrator required.');
        $current=wn_sync_payload($pdo,$customerId);
        if(!hash_equals($expectedHash,wn_contact_reconcile_hash($current)))throw new RuntimeException('HOLD: profile changed during review.');
        $q=$pdo->prepare('SELECT contact_id,state,last_error,payload_hash FROM wn_iphost_auto_contacts WHERE customer_id=? FOR UPDATE');
        $q->execute([$customerId]);$attempt=$q->fetch(PDO::FETCH_ASSOC);
        if(!$attempt || $attempt['state']!=='uncertain' || $attempt['contact_id']!==null ||
            $attempt['last_error']!=='IPHOST response not confirmed, HTTP 422'){
            throw new RuntimeException('HOLD: only an unbound HTTP 422 attempt can be reconciled here.');
        }
        $q=$pdo->prepare('SELECT customer_id FROM wn_iphost_auto_contacts WHERE contact_id=? FOR UPDATE');
        $q->execute([$contactId]);
        if($q->fetchColumn())throw new RuntimeException('HOLD: contact already bound.');
        $q=$pdo->prepare('SELECT customer_id FROM wn_iphost_contact_live_attempts WHERE customer_id=? OR contact_id=? FOR UPDATE');
        $q->execute([$customerId,$contactId]);
        if($q->fetchColumn())throw new RuntimeException('HOLD: legacy attempt requires separate review.');
        $q=$pdo->prepare("UPDATE wn_iphost_auto_contacts SET contact_id=?,state='synced',payload_hash=?,synced_at=NOW(),last_error=NULL,updated_at=NOW() WHERE customer_id=? AND state='uncertain' AND contact_id IS NULL");
        $q->execute([$contactId,$expectedHash,$customerId]);
        if($q->rowCount()!==1)throw new RuntimeException('HOLD: reconciliation state conflict.');
        $q=$pdo->prepare('INSERT INTO audit_log(user_id,event,ip,meta,created_at) VALUES(?,?,?,?,NOW())');
        $q->execute([$adminId,'iphost.contact.manual_reconciled',client_ip(),json_encode([
            'customer_id'=>$customerId,'contact_id'=>$contactId,'source'=>'operator_created_business_contact',
            'previous_state'=>$attempt['state'],'previous_error'=>$attempt['last_error'],
            'previous_payload_hash'=>$attempt['payload_hash'],'payload_hash'=>$expectedHash,
            'api_checks'=>$checks,'operator_attested_company_form'=>true,'evidence'=>trim($evidence),
        ],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
        $pdo->commit();
    }catch(Throwable $e){
        if($pdo->inTransaction())$pdo->rollBack();
        throw $e;
    }
}

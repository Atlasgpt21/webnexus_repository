<?php
/** Stage 3D-aware read-only mapping. Snapshot is immutable order-time registration intent. */
final class WnPointerStage3CMapping {
    public static function preview(PDO $pdo, array $job): array {
        $errors=[];
        try {
            $s=$pdo->prepare('SELECT o.user_id, oi.reference AS domain, oi.item_type, oi.description, u.name, u.email FROM orders o INNER JOIN order_items oi ON oi.order_id=o.id AND oi.id=? INNER JOIN users u ON u.id=o.user_id WHERE o.id=? LIMIT 1');
            $s->execute([(int)$job['item_id'],(int)$job['order_id']]);
            $order=$s->fetch(PDO::FETCH_ASSOC);
            if (!$order || (string)$order['item_type']!=='domain_registration') return ['errors'=>['Linked domain registration order item not found.'],'preview'=>[]];
            $domain=strtolower(trim((string)$order['domain']));
            $s=$pdo->prepare('SELECT * FROM domain_registration_snapshots WHERE order_item_id=? AND order_id=? LIMIT 1');
            $s->execute([(int)$job['item_id'],(int)$job['order_id']]);
            $snap=$s->fetch(PDO::FETCH_ASSOC)?:[];
            if(!$snap){$errors[]='Legacy order: immutable domain registration snapshot is missing. Create a new TEST order after Stage 3D checkout is deployed.';return ['errors'=>$errors,'preview'=>['domain'=>$domain,'source_order_id'=>(int)$job['order_id'],'source_item_id'=>(int)$job['item_id'],'provider_payload_ready'=>false,'live_execution_allowed'=>false]];}
            $registrant=json_decode((string)($snap['registrant_json']??''),true);if(!is_array($registrant)){$registrant=[];$errors[]='Registrant snapshot is unreadable.';}
            if(empty($snap['registrant_confirmed']))$errors[]='Registrant ownership was not explicitly confirmed at checkout.';
            $years=(int)($snap['registration_years']??0);if($years<1)$errors[]='Invalid immutable registration period.';
            $ns1=strtolower(trim((string)($snap['nameserver1']??'')));$ns2=strtolower(trim((string)($snap['nameserver2']??'')));if($ns1===''||$ns2===''||$ns1===$ns2)$errors[]='Two distinct nameservers are required.';
            foreach(['full_name','email','phone','address_line1','city','postal_code','country_code'] as $field)if(trim((string)($registrant[$field]??''))==='')$errors[]='Missing registrant snapshot: '.$field;
            $handle=trim((string)($snap['pointer_contact_handle']??''));if($handle==='')$errors[]='Pointer contact handle is not verified or mapped.';
            $ready=count($errors)===0;
            return ['errors'=>$errors,'preview'=>['domain'=>$domain,'source_order_id'=>(int)$job['order_id'],'source_item_id'=>(int)$job['item_id'],'registrant_snapshot'=>$registrant,'registration_years'=>$years,'registration_months'=>(int)$snap['registration_months'],'nameservers'=>[$ns1,$ns2],'pointer_contact_handle'=>$handle?:null,'provider_payload_ready'=>$ready,'live_execution_allowed'=>false]];
        }catch(Throwable $e){return ['errors'=>['Could not read Stage 3D registration snapshot; apply the Stage 3D migration first.'],'preview'=>[]];}
    }
}

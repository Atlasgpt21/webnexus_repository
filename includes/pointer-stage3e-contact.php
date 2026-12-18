<?php
/** Stage 3E: offline-only, immutable order snapshot -> Pointer contact XML preview. No network, DB writes or credentials. */
final class WnPointerStage3EContact {
    private static function pointerPhone(string $raw, string $country): ?string {
        $v=trim($raw);
        if($v==='') return null;
        if(preg_match('/^\+[1-9][0-9]{0,2}\.[0-9]{5,14}$/D',$v)) return $v;
        $digits=preg_replace('/[^0-9+]/','',$v);
        if($country==='GR'){
            if(str_starts_with($digits,'0030')) $digits='+'.substr($digits,2);
            if(str_starts_with($digits,'+30')) { $national=substr($digits,3); }
            else { $national=ltrim($digits,'+'); if(str_starts_with($national,'30') && strlen($national)>10)$national=substr($national,2); }
            if(preg_match('/^[0-9]{10}$/D',$national)) return '+30.'.$national;
        }
        if(preg_match('/^\+([1-9][0-9]{0,2})([0-9]{5,14})$/D',$digits,$m)) return '+'.$m[1].'.'.$m[2];
        return null;
    }
    public static function preview(PDO $pdo, array $job): array {
        $errors=[];
        if (strtolower((string)($job['provider']??''))!=='pointer' || strtolower((string)($job['action']??''))!=='register_domain' || strtolower((string)($job['mode']??''))!=='test') {
            return ['valid'=>false,'errors'=>['Pointer TEST registration job required.'],'xml'=>null,'external_request'=>false,'live_execution_allowed'=>false];
        }
        try {
            $q=$pdo->prepare('SELECT s.* FROM domain_registration_snapshots s INNER JOIN order_items oi ON oi.id=s.order_item_id AND oi.order_id=s.order_id AND oi.item_type=? WHERE s.order_id=? AND s.order_item_id=? LIMIT 1');
            $q->execute(['domain_registration',(int)$job['order_id'],(int)$job['item_id']]);
            $s=$q->fetch(PDO::FETCH_ASSOC);
            if(!$s) throw new RuntimeException('Immutable registration snapshot is missing.');
            $domain=strtolower(trim((string)$s['domain']));
            if (!preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$domain))$errors[]='Invalid domain.';
            $labels=explode('.',$domain);$label=array_shift($labels);$tld=implode('.',$labels);
            // The API documentation uses domain label without TLD. Multi-label suffixes need explicit registry policy.
            if(count($labels)!==1)$errors[]='Multi-label TLD needs verified Pointer registry mapping; not inferred.';
            $r=json_decode((string)$s['registrant_json'],true);
            if(!is_array($r)){$r=[];$errors[]='Invalid registrant JSON.';}
            $name=trim((string)($r['full_name']??''));
            $street=trim((string)($r['address_line1']??''));
            $city=trim((string)($r['city']??''));
            // Never fabricate a state/province from the city or country.
            $region=trim((string)($r['state_province']??$r['region']??''));
            $pc=trim((string)($r['postal_code']??''));
            $country=strtoupper(trim((string)($r['country_code']??'')));
            $email=trim((string)($r['email']??''));
            $phoneRaw=trim((string)($r['phone']??''));$phone=self::pointerPhone($phoneRaw,$country);
            foreach(['name'=>$name,'street'=>$street,'city'=>$city,'sp'=>$region,'pc'=>$pc,'country'=>$country,'phone'=>$phoneRaw,'email'=>$email] as $k=>$v)if($v==='')$errors[]='Missing Pointer contact field: '.$k;
            if($country!==''&&!preg_match('/^[A-Z]{2}$/D',$country))$errors[]='Country must be ISO alpha-2.';
            if($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL))$errors[]='Invalid registrant email.';
            // Pointer documents ITU format +CC.number; do not silently alter unverified customer phone values.
            if($phoneRaw!==''&&$phone===null)$errors[]='Phone cannot be safely normalized to Pointer ITU format.';
            if(empty($s['registrant_confirmed']))$errors[]='Registrant confirmation flag is absent; confirm the checkout consent semantics before LIVE.';
            $values=['domain'=>$label,'name'=>$name,'street'=>$street,'city'=>$city,'sp'=>$region,'pc'=>$pc,'country'=>$country,'phone'=>$phoneRaw,'email'=>$email,'tld'=>$tld];
            $xml=null;
            if(!$errors){
                $xml="<pointer>\n  <contact-domain>\n    <create>\n";
                foreach($values as $k=>$v)$xml.='      <'.$k.'>'.htmlspecialchars($v,ENT_XML1|ENT_QUOTES,'UTF-8').'</'.$k.">\n";
                $xml.="    </create>\n  </contact-domain>\n  <!-- key and checksum intentionally omitted; NO SEND -->\n</pointer>";
            }
            return ['valid'=>!$errors,'errors'=>$errors,'xml'=>$xml,'domain'=>$domain,'source_order_id'=>(int)$job['order_id'],'source_item_id'=>(int)$job['item_id'],'contact_handle_status'=>trim((string)($s['pointer_contact_handle']??''))!==''?'stored_unverified_in_this_stage':'not_created','external_request'=>false,'database_write'=>false,'live_execution_allowed'=>false];
        } catch(Throwable $e){return ['valid'=>false,'errors'=>['Stage 3E snapshot read failed or snapshot is unavailable.'],'xml'=>null,'external_request'=>false,'live_execution_allowed'=>false];}
    }
}

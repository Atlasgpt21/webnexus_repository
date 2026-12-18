<?php
declare(strict_types=1);

function wn_iphost_international(string $value,string $field,bool $required=true):string {
    $latin=wn_elot743($value);
    if ($latin==='') {
        if ($required) throw new RuntimeException('IPHOST: απαιτείται διεθνής μορφή για '.$field.'.');
        return '';
    }
    if (preg_match('/^[\p{Latin}\p{M}\p{N}\p{P}\p{Zs}]+$/uD',$latin)!==1) {
        throw new RuntimeException('IPHOST: μη υποστηριζόμενοι χαρακτήρες στη διεθνή μορφή του '.$field.'.');
    }
    return $latin;
}

function wn_iphost_contact_payload(array $c,array $countries):array {
    $kind=$c['customer_type']??'individual';
    if (!in_array($kind,['individual','business'],true)) throw new RuntimeException('IPHOST: μη έγκυρος τύπος επαφής.');
    $type=$kind==='business'?2:1;
    $parts=preg_split('/\s+/u',trim((string)($c['name']??'')),-1,PREG_SPLIT_NO_EMPTY)?:[];
    $fallbackFirst=(string)array_shift($parts);
    $first=trim((string)($c['ip_contact_first']??$fallbackFirst));
    $last=trim((string)($c['ip_contact_last']??implode(' ',$parts)));
    $company=trim((string)($c['company_name']??''));
    $trade=trim((string)($c['ip_trade_name']??''));
    $country=strtoupper(trim((string)($c['country_code']??'')));
    $countryId=$countries[$country]['id']??null;
    if ((!is_int($countryId) && !(is_string($countryId) && ctype_digit($countryId))) || (int)$countryId<1) {
        throw new RuntimeException('IPHOST: μη αντιστοιχισμένη χώρα.');
    }
    $street=trim((string)($c['billing_address']??'').' '.(string)($c['billing_number']??''));
    $city=trim((string)($c['billing_city']??''));
    $province=trim((string)($c['billing_region']??''));
    $postcode=trim((string)($c['billing_postcode']??''));
    $email=trim((string)($c['email']??''));
    if (($type===1 && ($first==='' || $last==='')) || ($type===2 && ($company==='' || $trade==='')) ||
        $street==='' || $city==='' || $province==='' || $postcode==='' || !filter_var($email,FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('IPHOST: ελλιπή στοιχεία επαφής, διεύθυνσης ή email.');
    }
    $providerName=$type===2?$company:$first;
    $p=['type'=>$type,'name'=>$providerName,'int_name'=>wn_iphost_international($providerName,'name')];
    if ($type===1) {
        $p['surname']=$last;
        $p['int_surname']=wn_iphost_international($last,'surname');
    }
    $p+=['email'=>$email,'address'=>$street,'int_address'=>wn_iphost_international($street,'address'),
        'city'=>$city,'int_city'=>wn_iphost_international($city,'city'),
        'province'=>$province,'int_province'=>wn_iphost_international($province,'province'),
        'postcode'=>$postcode,'country_id'=>(int)$countryId,'telephones'=>[],'mobiles'=>[],'faxes'=>[]];
    if ($type===2) {
        $p['organization']=$trade;
        $p['int_organization']=wn_iphost_international($trade,'organization');
    }
    foreach (['telephones','mobiles','faxes'] as $key) {
        $numbers=json_decode((string)($c['ip_'.$key.'_json']??'[]'),true,512,JSON_THROW_ON_ERROR);
        if (!is_array($numbers) || !array_is_list($numbers) || count($numbers)>8) throw new RuntimeException('IPHOST: μη έγκυρη λίστα τηλεφώνων.');
        foreach ($numbers as $n) {
            if (!is_string($n) || preg_match('/^\+[1-9][0-9]{0,2}\.[0-9]{5,14}$/D',$n)!==1) {
                throw new RuntimeException('IPHOST: το τηλέφωνο πρέπει να έχει μορφή +κωδικός.αριθμός.');
            }
        }
        $p[$key]=array_values(array_unique($numbers));
    }
    if (!$p['telephones'] && !$p['mobiles']) throw new RuntimeException('IPHOST: απαιτείται σταθερό ή κινητό.');
    foreach (['tax_id'=>'tax_id','tax_office'=>'tax_office','occupation'=>'ip_occupation'] as $target=>$source) {
        $value=trim((string)($c[$source]??''));
        if ($value!=='') $p[$target]=$value;
    }
    return $p;
}

function wn_iphost_created_contact_id(array $result):string {
    $id=$result['contact_id']??null;
    if (($result['success']??null)!==true || (!is_int($id) && !is_string($id)) ||
        preg_match('/^[1-9][0-9]{0,17}$/D',(string)$id)!==1) {
        throw new RuntimeException('IPHOST: η απάντηση δημιουργίας δεν περιέχει έγκυρο contact_id.');
    }
    return (string)$id;
}

function wn_iphost_business_name_limit_exceeded(array $payload):bool {
    if (($payload['type']??null)!==2) return false;
    foreach (['name','int_name'] as $field) {
        if (mb_strlen((string)($payload[$field]??''),'UTF-8')>60) return true;
    }
    return false;
}

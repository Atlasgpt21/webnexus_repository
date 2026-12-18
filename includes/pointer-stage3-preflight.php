<?php
declare(strict_types=1);
/** Offline-only preflight for Pointer domain jobs. Does not store contacts, issue requests or modify jobs. */
final class WnPointerStage3Preflight
{
    public static function check(string $operation, array $input): array
    {
        $errors=[];
        $ops=['register_domain','renew_domain','transfer_domain','update_nameservers'];
        if (!in_array($operation,$ops,true)) $errors[]='Unsupported Pointer operation.';
        $domain=strtolower(trim((string)($input['domain']??'')));
        if (!preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$domain)) $errors[]='Invalid domain name.';
        $years=null;
        if (in_array($operation,['register_domain','renew_domain'],true)) {
            $years=filter_var($input['years']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>10]]);
            if ($years===false) $errors[]='Duration must be 1–10 years (TLD rules require separate verification).';
        }
        $ns=[];
        if (in_array($operation,['register_domain','update_nameservers'],true)) {
            foreach (['ns1','ns2'] as $key) {
                $value=strtolower(trim((string)($input[$key]??'')));
                if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$value)) $errors[]='Invalid '.$key.'.';
                $ns[$key]=$value;
            }
            if ($ns['ns1']!=='' && $ns['ns1']===$ns['ns2']) $errors[]='Nameservers must differ.';
        }
        if ($operation==='register_domain') {
            $contact=trim((string)($input['registrant']??''));
            if (!preg_match('/^[a-zA-Z0-9_.:-]{1,128}$/D',$contact)) $errors[]='Existing verified Pointer registrant contact code required.';
        }
        if ($operation==='transfer_domain') {
            $auth=(string)($input['auth_code']??'');
            if ($auth===''||strlen($auth)>256||preg_match('/[\x00-\x1F\x7F]/',$auth)) $errors[]='Valid transfer authorization code required.';
        }
        return ['valid'=>count($errors)===0,'errors'=>$errors,'domain'=>$domain,'operation'=>$operation,'external_request'=>false,'live_allowed'=>false,'note'=>'Field validation only. Provider-side ownership, TLD rules, payment, idempotency and expiry are NOT verified.'];
    }
}

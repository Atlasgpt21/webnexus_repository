<?php
declare(strict_types=1);
/** IPHOST read-only domain availability; no registrations, renewals or payments. */
function wn_iphost_token(PDO $pdo): string {
    $env=trim((string)getenv('WN_IPHOST_API_TOKEN'));
    return $env!==''?$env:trim(provider_get($pdo,'iphost','api_token'));
}
function wn_iphost_check(PDO $pdo,string $base,array $tlds): array {
    $token=wn_iphost_token($pdo);
    if($token==='') return [false,[],'IPHOST API token is not configured.'];
    $base=strtolower(trim($base));
    if(!preg_match('/^[a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?$/D',$base)) return [false,[],'Invalid domain name.'];
    $domains=[];
    foreach(array_unique($tlds) as $tld){
        $tld=strtolower(ltrim(trim((string)$tld),'.'));
        if(!preg_match('/^[a-z0-9-]{2,63}$/D',$tld))continue;
        $domain=$base.'.'.$tld;
        if(strlen($domain)>253 || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/D',$domain))continue;
        $domains[]=$domain;
    }
    if(!$domains || count($domains)>20)return [false,[],'Invalid domain search request.'];
    $ch=curl_init('https://api.portal.iphost.net/domain/check');
    curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode(['domains'=>$domains],JSON_THROW_ON_ERROR),CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>20,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Accept: application/json','Content-Type: application/json']]);
    $raw=curl_exec($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    if($raw===false)return [false,[],'IPHOST connection failed.'];
    if($http===401||$http===403)return [false,[],'IPHOST authentication failed (HTTP '.$http.').'];
    if($http!==200)return [false,[],'IPHOST returned HTTP '.$http.'.'];
    if(strlen($raw)>262144)return [false,[],'IPHOST response too large.'];
    $json=json_decode($raw,true);
    if(!is_array($json))return [false,[],'IPHOST returned non-JSON or malformed JSON (HTTP 200).'];
    // Diagnostic is deliberately limited to documented field names and types;
    // never echo the raw API response or secrets to the browser.
    if(($json['success']??null)!==true){
        // Show a narrowly sanitized registrar error; never expose raw JSON, tokens or URLs.
        $error=$json['error']??null;
        // Observed on two already-registered .com domains. Only this exact
        // registrar response for a SINGLE domain is interpreted as unavailable.
        // Other failures (including multi-domain batches) remain errors.
        if (count($domains) === 1 && is_string($error)
            && trim($error) === 'Check domain failed.Domain registered is prohibited') {
            return [true, [['domain'=>$domains[0], 'available'=>false]], ''];
        }
        if(is_array($error)) $error=$error['message']??$error['description']??$error['code']??null;
        $reason='';
        if(is_string($error) && strlen($error)<=500){
            $reason=trim($error);
            // Fail closed when the error contains potentially sensitive content.
            if(preg_match('/https?:|www\.|@|bearer|token|secret|password|key|[\r\n\x00-\x1f]|[A-Za-z0-9_\-]{40,}/i',$reason)) $reason='';
            elseif(!preg_match('/^[\p{L}\p{N} .,:;_()\/\-]{1,180}$/u',$reason)) $reason='';
        }
        return [false,[],$reason!==''?'IPHOST rejected domain check: '.$reason:'IPHOST rejected domain check (reason not safe to display).'];
    }
    if(!isset($json['domains'])||!is_array($json['domains'])){
        $keys=implode(', ',array_slice(array_filter(array_keys($json),'is_string'),0,8));
        return [false,[],'IPHOST response has no domains map (fields: '.$keys.').'];
    }
    $out=[];
    foreach($domains as $domain){
        $entry=$json['domains'][$domain]??null;
        if(!is_array($entry))return [false,[],'IPHOST returned no structured availability result for '.$domain.'.'];
        if(!array_key_exists('avail',$entry))return [false,[],'IPHOST availability field missing for '.$domain.'.'];
        if(!in_array($entry['avail'],[0,1,'0','1'],true))return [false,[],'IPHOST availability value not recognized for '.$domain.' (type '.gettype($entry['avail']).').'];
        $out[]=['domain'=>$domain,'available'=>(int)$entry['avail']===1];
    }
    return [true,$out,''];
}

<?php
declare(strict_types=1);
/** IPHOST registrar safe read-only gateway. Never sends POST/PUT/PATCH/DELETE. */
function wn_iphost_registrar_read(PDO $pdo,string $resource,?string $domain=null): array {
    $allowed=['domains'=>'/domain','orders'=>'/order','contacts'=>'/contact','accounts'=>'/account','countries'=>'/country'];
    if(!isset($allowed[$resource]))return [false,[],'Unsupported read operation.'];
    $path=$allowed[$resource];
    if($domain!==null){
        if($resource!=='domains'||!preg_match('/^(?=.{3,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$domain))return [false,[],'Invalid domain.'];
        $path.='/'.rawurlencode($domain);
    }
    require_once __DIR__.'/iphost-domain.php';
    $token=wn_iphost_token($pdo);
    if($token==='')return [false,[],'IPHOST API token is not configured.'];
    $ch=curl_init('https://api.portal.iphost.net'.$path);
    curl_setopt_array($ch,[CURLOPT_HTTPGET=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>20,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Accept: application/json']]);
    $body=curl_exec($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    if(!is_string($body))return [false,[],'IPHOST network error.'];
    if(strlen($body)>1048576)return [false,[],'IPHOST response exceeds safety limit.'];
    if($http===401||$http===403)return [false,[],'IPHOST authentication or permissions rejected (HTTP '.$http.').'];
    if($http!==200)return [false,[],'IPHOST returned HTTP '.$http.'.'];
    $data=json_decode($body,true);
    if(!is_array($data))return [false,[],'IPHOST returned invalid JSON.'];
    if(($data['success']??null)!==true)return [false,[],'IPHOST did not confirm success for this read operation.'];
    return [true,$data,''];
}

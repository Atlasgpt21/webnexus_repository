<?php
declare(strict_types=1);
/** Read-only provider polling. Never interprets undocumented statuses as registration. */
require_once __DIR__.'/iphost-domain.php';
function wn_iphost_order_probe(PDO $pdo,string $id): array {
    if (!preg_match('/^[0-9]{1,32}$/D',$id)) throw new InvalidArgumentException('Invalid IPHOST order ID');
    $token=wn_iphost_token($pdo);
    if ($token==='') throw new RuntimeException('IPHOST API token is not configured');
    if (!function_exists('curl_init')) throw new RuntimeException('PHP cURL unavailable');
    $body='';$overflow=false;
    $ch=curl_init('https://api.portal.iphost.net/order/'.rawurlencode($id));
    curl_setopt_array($ch,[CURLOPT_HTTPGET=>true,CURLOPT_RETURNTRANSFER=>false,CURLOPT_CONNECTTIMEOUT=>6,CURLOPT_TIMEOUT=>18,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Accept: application/json'],CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk)use(&$body,&$overflow):int{if(strlen($body)+strlen($chunk)>262144){$overflow=true;return 0;}$body.=$chunk;return strlen($chunk);}]);
    $ok=curl_exec($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$errno=curl_errno($ch);curl_close($ch);
    $result=['http_status'=>$http,'response_bytes'=>strlen($body),'provider_success'=>null,'state'=>'verification_pending','reason'=>'unknown_response','fields'=>[]];
    if($overflow){$result['reason']='response_too_large';return $result;}
    if($ok===false){$result['reason']='transport_error_'.$errno;return $result;}
    if($body===''){$result['reason']='empty_response';return $result;}
    $json=json_decode($body,true,64,JSON_BIGINT_AS_STRING);
    if(json_last_error()!==JSON_ERROR_NONE || !is_array($json)){$result['reason']='invalid_json';return $result;}
    $result['fields']=array_slice(array_values(array_filter(array_keys($json),static fn($k)=>is_string($k)&&preg_match('/^[A-Za-z][A-Za-z0-9_]{0,60}$/D',$k))),0,30);
    if(isset($json['success']) && is_bool($json['success']))$result['provider_success']=$json['success'];
    $result['reason']=$http>=200&&$http<300?'unverified_provider_response':'provider_http_error';
    if($result['provider_success']===false)$result['reason']='provider_rejected_or_not_found';
    // Even success:true does not prove domain registration.
    return $result;
}

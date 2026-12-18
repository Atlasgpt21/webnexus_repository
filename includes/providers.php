<?php
declare(strict_types=1);

function provider_get(PDO $pdo,string $provider,string $key,string $default=''): string {
    try{$s=$pdo->prepare('SELECT setting_value,is_secret FROM provider_settings WHERE provider=? AND setting_key=? LIMIT 1');$s->execute([$provider,$key]);$r=$s->fetch();if(!$r)return $default;$v=(string)($r['setting_value']??'');return (int)$r['is_secret']===1?secret_decrypt($v):$v;}catch(Throwable $e){return $default;}
}
function provider_has(PDO $pdo,string $provider,string $key): bool { return provider_get($pdo,$provider,$key,'')!==''; }
function provider_set(PDO $pdo,string $provider,string $key,string $value,bool $secret,int $uid): void {
    $stored=$secret?secret_encrypt($value):$value;
    $s=$pdo->prepare('INSERT INTO provider_settings(provider,setting_key,setting_value,is_secret,updated_by,updated_at) VALUES(?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value),is_secret=VALUES(is_secret),updated_by=VALUES(updated_by),updated_at=NOW()');
    $s->execute([$provider,$key,$stored,$secret?1:0,$uid]);
}
function http_post_xml(string $url,string $xml,array $headers=[]): array {
    if(!filter_var($url,FILTER_VALIDATE_URL)||strtolower((string)parse_url($url,PHP_URL_SCHEME))!=='https') return [false,'HTTPS endpoint required',0];
    $ch=curl_init($url);curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$xml,CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>false,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>20,CURLOPT_HTTPHEADER=>array_merge(['Content-Type: text/xml','Accept: application/xml'],$headers),CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
    $body=curl_exec($ch);$err=curl_error($ch);$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);return [$body!==false,$body===false?$err:(string)$body,$code];
}
function pointer_test(PDO $pdo): array {
    $url=provider_get($pdo,'pointer','api_url','https://www.pointer.gr/api');$u=provider_get($pdo,'pointer','username');$p=provider_get($pdo,'pointer','password');
    if($u===''||$p==='')return [false,'Pointer credentials are not configured.'];
    $checksum=md5($u.$p.'login');
    $xml='<?xml version="1.0" encoding="UTF-8" standalone="no"?><pointer><login><password>'.md5($p).'</password></login><username>'.htmlspecialchars($u,ENT_XML1|ENT_QUOTES,'UTF-8').'</username><chksum>'.$checksum.'</chksum></pointer>';
    [$ok,$body,$http]=http_post_xml($url,$xml,['testserver: 0']); if(!$ok)return [false,'Connection failed: '.$body]; if($http<200||$http>=300)return [false,'Pointer returned HTTP '.$http.'.'];
    libxml_use_internal_errors(true);$sx=simplexml_load_string($body);if(!$sx)return [false,'Pointer returned an invalid XML response.'];
    $code=(string)($sx->code??'');$key=(string)($sx->login->key??'');if($code!==''&&$code!=='200')return [false,'Pointer API rejected the request (code '.$code.').'];if($key==='')return [false,'Pointer connection reached the API but no session key was returned.'];
    $sum=md5($u.$p.'logout'.$key);$logout='<?xml version="1.0" encoding="UTF-8"?><pointer><logout></logout><key>'.htmlspecialchars($key,ENT_XML1|ENT_QUOTES,'UTF-8').'</key><username>'.htmlspecialchars($u,ENT_XML1|ENT_QUOTES,'UTF-8').'</username><chksum>'.$sum.'</chksum></pointer>';http_post_xml($url,$logout,['testserver: 0']);
    return [true,'Pointer API authentication successful.'];
}
function whm_test(PDO $pdo): array {
    $host=trim(provider_get($pdo,'whm','host'));
    $user=trim(provider_get($pdo,'whm','username'));
    $token=trim(provider_get($pdo,'whm','token'));
    if($host===''||$user===''||$token==='') return [false,'WHM credentials are not configured.'];

    // Accept a hostname, hostname:port or an https:// URL, but always use WHM's secure API port.
    $host=preg_replace('#^https?://#i','',$host);
    $host=preg_replace('#/.*$#','',$host);
    $host=preg_replace('#:\\d+$#','',$host);
    if($host==='' || !preg_match('/^[A-Za-z0-9.-]+$/',$host)) return [false,'WHM hostname is invalid.'];

    // cPanel documents applist as a safe WHM API 1 token-authentication call.
    // It performs no provisioning or configuration changes.
    $url='https://'.$host.':2087/json-api/applist?api.version=1';
    $ch=curl_init($url);
    curl_setopt_array($ch,[
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_HEADER=>false,
        CURLOPT_CONNECTTIMEOUT=>10,
        CURLOPT_TIMEOUT=>25,
        CURLOPT_HTTPHEADER=>[
            'Authorization: whm '.$user.':'.$token,
            'Accept: application/json',
            'User-Agent: WebNexus-Portal/'.app_version()
        ],
        CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_FOLLOWLOCATION=>false,
    ]);
    $body=curl_exec($ch);
    $err=curl_error($ch);
    $errno=curl_errno($ch);
    $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    curl_close($ch);

    if($body===false) return [false,'WHM connection failed'.($errno?' (cURL '.$errno.')':'').': '.$err];

    $j=json_decode((string)$body,true);
    if($http===401) return [false,'WHM authentication rejected (HTTP 401). Verify the reseller username and API token.'];
    if($http===403){
        $reason='';
        if(is_array($j)) $reason=trim((string)($j['metadata']['reason']??$j['cpanelresult']['error']??''));
        return [false,'WHM denied the API request (HTTP 403).'.($reason!==''?' '.$reason:' Check token privileges or server/API access restrictions.')];
    }
    if($http!==200) return [false,'WHM returned HTTP '.$http.'.'];
    if(!is_array($j)) return [false,'WHM returned HTTP 200 but the response was not valid JSON.'];

    $result=$j['metadata']['result']??null;
    if($result!==null && (int)$result!==1){
        $reason=trim((string)($j['metadata']['reason']??'Request rejected.'));
        return [false,'WHM API rejected the request: '.$reason];
    }

    return [true,'WHM API authentication successful over HTTPS/2087.'];
}


function pointer_domain_check(PDO $pdo,string $domain,array $extraTlds=[]): array {
    // IPHOST takes precedence when configured; never silently fall back on an API error.
    require_once __DIR__.'/iphost-domain.php';
    if(wn_iphost_token($pdo)!=='') return wn_iphost_check($pdo,$domain,$extraTlds?:['.gr','.eu','.com','.net']);

    $url=provider_get($pdo,'pointer','api_url','https://www.pointer.gr/api');
    $u=provider_get($pdo,'pointer','username'); $p=provider_get($pdo,'pointer','password');
    if($u===''||$p==='') return [false,[],'Pointer credentials are not configured.'];
    $loginSum=md5($u.$p.'login');
    $login='<?xml version="1.0" encoding="UTF-8" standalone="no"?><pointer><login><password>'.md5($p).'</password></login><username>'.htmlspecialchars($u,ENT_XML1|ENT_QUOTES,'UTF-8').'</username><chksum>'.$loginSum.'</chksum></pointer>';
    [$ok,$body,$http]=http_post_xml($url,$login,['testserver: 0']);
    if(!$ok) return [false,[],'Registrar connection failed.'];
    if($http<200||$http>=300) return [false,[],'Registrar returned HTTP '.$http.'.'];
    libxml_use_internal_errors(true); $sx=simplexml_load_string($body);
    $key=$sx?(string)($sx->login->key??''):'';
    if($key==='') return [false,[],'Registrar authentication did not return a session key.'];
    try {
        $requested=array_map(static function($v){$v=strtolower(trim((string)$v));return $v!==''&&$v[0]!=='.'?'.'.$v:$v;},$extraTlds);
        $tlds=array_values(array_unique($requested ?: ['.gr','.eu','.com','.net']));
        $tldXml=''; foreach($tlds as $tld){ if(preg_match('/^\.[a-z0-9-]{2,63}$/',$tld)) $tldXml.='<tld>'.htmlspecialchars($tld,ENT_XML1|ENT_QUOTES,'UTF-8').'</tld>'; }
        $sum=md5($u.$p.'domainCheck'.$key);
        $xml='<?xml version="1.0" encoding="UTF-8"?><pointer><domain-check><tlds>'.$tldXml.'</tlds><domains><domain>'.htmlspecialchars($domain,ENT_XML1|ENT_QUOTES,'UTF-8').'</domain></domains></domain-check><username>'.htmlspecialchars($u,ENT_XML1|ENT_QUOTES,'UTF-8').'</username><chksum>'.$sum.'</chksum></pointer>';
        [$rok,$rbody,$rhttp]=http_post_xml($url,$xml,['testserver: 0']);
        if(!$rok) return [false,[],'Domain availability request failed.'];
        if($rhttp<200||$rhttp>=300) return [false,[],'Registrar returned HTTP '.$rhttp.' during domain search.'];
        $rx=simplexml_load_string($rbody); if(!$rx) return [false,[],'Registrar returned an invalid availability response.'];
        $items=$rx->xpath('/pointer/domain-check/result/item')?:[]; $out=[];
        foreach($items as $item){
            $name=strtolower(trim((string)$item->domain)); $raw=strtolower(trim((string)$item->available));
            if($name==='') continue;
            $available=in_array($raw,['1','true','yes','available'],true);
            $out[]=['domain'=>$name,'available'=>$available];
        }
        if(!$out) return [false,[],'The registrar returned no availability results for this search.'];
        usort($out,static fn($a,$b)=>strcmp($a['domain'],$b['domain']));
        return [true,$out,''];
    } finally {
        $sum=md5($u.$p.'logout'.$key); $logout='<?xml version="1.0" encoding="UTF-8"?><pointer><logout></logout><key>'.htmlspecialchars($key,ENT_XML1|ENT_QUOTES,'UTF-8').'</key><username>'.htmlspecialchars($u,ENT_XML1|ENT_QUOTES,'UTF-8').'</username><chksum>'.$sum.'</chksum></pointer>'; http_post_xml($url,$logout,['testserver: 0']);
    }
}


/** Exact, read-only availability guard for a fully-qualified catalog domain. */
function pointer_exact_domain_availability(PDO $pdo,string $domain): array {
    $domain=wn_domain_normalize($domain);
    $tld=wn_catalog_tld($pdo,$domain);
    if($domain===''||$tld==='') return [false,false,'Enter a valid domain from the active TLD catalog.'];
    $base=rtrim(substr($domain,0,-strlen($tld)),'.');
    if($base==='') return [false,false,'Enter a valid domain name.'];
    [$ok,$rows,$err]=pointer_domain_check($pdo,$base,[$tld]);
    if(!$ok) return [false,false,$err?:'Live domain availability check failed.'];
    foreach($rows as $row){
        if(strtolower((string)($row['domain']??''))===$domain){
            return [true,!empty($row['available']),''];
        }
    }
    return [false,false,'Pointer did not return a result for '.$domain.'.'];
}

/**
 * Read-only Pointer domain cost sync.
 * Mirrors Pointer's official WHMCS GetTldPricing implementation: <products>,
 * checksum action getProducts, and categoryId 1 for domain products.
 */
function pointer_domain_pricing(PDO $pdo): array {
    $url=provider_get($pdo,'pointer','api_url','https://www.pointer.gr/api');
    $u=provider_get($pdo,'pointer','username');
    $p=provider_get($pdo,'pointer','password');
    if($u===''||$p==='') return [false,[],'Pointer credentials are not configured.'];

    $sum=md5($u.$p.'getProducts');
    $xml='<?xml version="1.0" encoding="UTF-8"?><pointer><products></products><username>'.htmlspecialchars($u,ENT_XML1|ENT_QUOTES,'UTF-8').'</username><chksum>'.$sum.'</chksum></pointer>';
    [$ok,$body,$http]=http_post_xml($url,$xml,['testserver: 0']);
    if(!$ok) return [false,[],'Pointer pricing connection failed: '.$body];
    if($http<200||$http>=300) return [false,[],'Pointer returned HTTP '.$http.' during pricing sync.'];
    libxml_use_internal_errors(true);
    $sx=simplexml_load_string($body);
    if(!$sx) return [false,[],'Pointer returned an invalid pricing XML response.'];
    $code=trim((string)($sx->code??''));
    if($code!==''&&$code!=='200') return [false,[],'Pointer rejected the pricing request (code '.$code.').'];

    $out=[];
    foreach(($sx->products->item??[]) as $product){
        if((int)($product->categoryId??0)!==1) continue;
        $tld=strtolower(trim((string)($product->tld??'')));
        if($tld==='' ) continue;
        if($tld[0]!=='.') $tld='.'.$tld;
        if(!preg_match('/^\.[a-z0-9-]{2,38}$/',$tld)) continue;
        $price=$product->prices->item[0]??null;
        $toFloat=static function($v){$s=trim((string)$v);return $s!==''&&is_numeric($s)?round((float)$s,2):null;};
        $out[]=[
            'tld'=>$tld,
            'registration'=>$price?$toFloat($price->registrationPrice??''):null,
            'renewal'=>$price?$toFloat($price->renewPrice??''):null,
            'transfer'=>$toFloat($product->transferPrice??''),
            'min_months'=>max(0,(int)($product->min_months??0))?:null,
            'max_months'=>max(0,(int)($product->max_months??0))?:null,
        ];
    }
    if(!$out) return [false,[],'Pointer returned no domain pricing products (categoryId 1).'];
    usort($out,static fn($a,$b)=>strcmp($a['tld'],$b['tld']));
    return [true,$out,''];
}

function pointer_sync_domain_pricing(PDO $pdo,int $uid): array {
    [$ok,$items,$error]=pointer_domain_pricing($pdo);
    if(!$ok) return [false,0,$error];
    $sql='INSERT INTO domain_pricing (tld,currency,active,provider_registration_cost,provider_renewal_cost,provider_transfer_cost,provider_min_months,provider_max_months,provider_synced_at,updated_by) VALUES (?,\'EUR\',1,?,?,?,?,?,NOW(),?) ON DUPLICATE KEY UPDATE provider_registration_cost=VALUES(provider_registration_cost),provider_renewal_cost=VALUES(provider_renewal_cost),provider_transfer_cost=VALUES(provider_transfer_cost),provider_min_months=VALUES(provider_min_months),provider_max_months=VALUES(provider_max_months),provider_synced_at=NOW(),updated_by=VALUES(updated_by)';
    $q=$pdo->prepare($sql); $count=0;
    $pdo->beginTransaction();
    try{
        foreach($items as $i){$q->execute([$i['tld'],$i['registration'],$i['renewal'],$i['transfer'],$i['min_months'],$i['max_months'],$uid]);$count++;}
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();return [false,0,'Could not save Pointer pricing data.'];}
    audit($pdo,'domain.pricing.pointer_sync',$uid,['count'=>$count]);
    return [true,$count,''];
}

function portal_notify(PDO $pdo,string $type,string $severity,string $title,string $message,string $link='',?string $dedupe=null): void {
    try{$q=$pdo->prepare('INSERT INTO portal_notifications(notification_type,severity,title,message,link_url,dedupe_key) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE message=VALUES(message),link_url=VALUES(link_url),severity=VALUES(severity),is_read=0,read_at=NULL,created_at=NOW()');$q->execute([$type,$severity,substr($title,0,190),substr($message,0,500),$link?:null,$dedupe]);}catch(Throwable $e){}
}
function pointer_sync_domain_pricing_monitored(PDO $pdo,int $uid): array {
    [$ok,$items,$error]=pointer_domain_pricing($pdo); if(!$ok)return [false,0,0,$error];
    $old=[]; try{foreach($pdo->query('SELECT tld,provider_registration_cost,provider_renewal_cost,provider_transfer_cost FROM domain_pricing') as $r)$old[$r['tld']]=$r;}catch(Throwable $e){}
    $ins=$pdo->prepare('INSERT INTO provider_price_changes(provider,tld,price_type,old_price,new_price) VALUES(\'pointer\',?,?,?,?)');
    $sql='INSERT INTO domain_pricing (tld,currency,active,provider_registration_cost,provider_renewal_cost,provider_transfer_cost,provider_min_months,provider_max_months,provider_synced_at,updated_by) VALUES (?,\'EUR\',1,?,?,?,?,?,NOW(),?) ON DUPLICATE KEY UPDATE provider_registration_cost=VALUES(provider_registration_cost),provider_renewal_cost=VALUES(provider_renewal_cost),provider_transfer_cost=VALUES(provider_transfer_cost),provider_min_months=VALUES(provider_min_months),provider_max_months=VALUES(provider_max_months),provider_synced_at=NOW(),updated_by=VALUES(updated_by)';
    $q=$pdo->prepare($sql);$changes=0;$count=0;$pdo->beginTransaction();
    try{foreach($items as $i){$prev=$old[$i['tld']]??null;if($prev){foreach(['registration'=>'provider_registration_cost','renewal'=>'provider_renewal_cost','transfer'=>'provider_transfer_cost'] as $type=>$col){$a=$prev[$col]===null?null:(float)$prev[$col];$b=$i[$type]===null?null:(float)$i[$type];if($a!==null&&$b!==null&&abs($a-$b)>=0.005){$ins->execute([$i['tld'],$type,$a,$b]);$changes++;}}}$q->execute([$i['tld'],$i['registration'],$i['renewal'],$i['transfer'],$i['min_months'],$i['max_months'],$uid]);$count++;}$pdo->commit();}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();return [false,0,0,'Could not save Pointer pricing data.'];}
    if($changes>0){$open=$changes;try{$open=(int)$pdo->query('SELECT COUNT(*) FROM provider_price_changes WHERE reviewed_at IS NULL')->fetchColumn();}catch(Throwable $e){}portal_notify($pdo,'pointer_price','warning','Pointer pricing changed',$open.' provider price change'.($open===1?'':'s').' require review. Your WebNexus retail prices were not changed.','/admin/provider-price-changes.php','pointer-price-open');}
    try{$s=$pdo->prepare("INSERT INTO provider_sync_state(provider,sync_type,last_run_at,last_status,last_message) VALUES('pointer','pricing',NOW(),'ok',?) ON DUPLICATE KEY UPDATE last_run_at=NOW(),last_status='ok',last_message=VALUES(last_message)");$s->execute([$count.' TLDs synced; '.$changes.' changes']);}catch(Throwable $e){}
    audit($pdo,'domain.pricing.pointer_monitored_sync',$uid,['count'=>$count,'changes'=>$changes]);return [true,$count,$changes,''];
}
function wn_parse_whois_text(string $body): array {
    $text=html_entity_decode(strip_tags(str_replace(['<br>','<br/>','<br />'], "\n", $body)), ENT_QUOTES|ENT_HTML5, 'UTF-8');
    $text=preg_replace('/[\t ]+/', ' ', $text);
    $expiry=null;$registrar=null;
    $patterns=[
        '/Expiration\s*Date\s*:\s*([^\r\n<]+)/i',
        '/Expiry\s*Date\s*:\s*([^\r\n<]+)/i',
        '/Expires?\s*:\s*([^\r\n<]+)/i'
    ];
    foreach($patterns as $re){if(preg_match($re,$text,$m)){ $raw=trim($m[1]); $ts=strtotime(str_replace('/','-',$raw)); if($ts){$expiry=date('Y-m-d',$ts);break;} }}
    foreach(['/Registrar\s*:\s*([^\r\n<]+)/i','/Registrar\s+Name\s*:\s*([^\r\n<]+)/i'] as $re){if(preg_match($re,$text,$m)){ $registrar=trim($m[1]); if($registrar!=='')break; }}
    return [$expiry,$registrar?:null];
}
function wn_pointer_public_whois_lookup(string $domain): array {
    // Pointer's public WHOIS is a web tool rather than a documented reseller API method.
    // Try only same-site public requests and parse public registrar/expiry metadata; no credentials/cookies are sent.
    $base='https://www.pointer.gr/domain-names/whois';
    $attempts=[
        ['GET',$base.'?domain='.rawurlencode($domain),null],
        ['GET',$base.'?domainName='.rawurlencode($domain),null],
        ['POST',$base,http_build_query(['domain'=>$domain])],
        ['POST',$base,http_build_query(['domainName'=>$domain])],
        ['POST',$base,http_build_query(['name'=>$domain])]
    ];
    foreach($attempts as [$method,$url,$post]){
        $ch=curl_init($url);
        $opts=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>false,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>10,
            CURLOPT_FOLLOWLOCATION=>true,CURLOPT_MAXREDIRS=>3,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_HTTPHEADER=>['Accept: text/html,application/xhtml+xml','User-Agent: Mozilla/5.0 WebNexusPortal/0.4']];
        if($method==='POST'){$opts[CURLOPT_POST]=true;$opts[CURLOPT_POSTFIELDS]=$post;$opts[CURLOPT_HTTPHEADER][]='Content-Type: application/x-www-form-urlencoded';}
        curl_setopt_array($ch,$opts);$body=curl_exec($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
        if(!is_string($body)||$http<200||$http>=300)continue;
        [$expiry,$registrar]=wn_parse_whois_text($body);
        if($expiry)return [true,$expiry,$registrar,'Expiration and registrar refreshed automatically from Pointer public WHOIS.'];
    }
    return [false,null,null,'Pointer public WHOIS did not return machine-readable expiry data.'];
}
function wn_public_whois_lookup(string $domain): array {
    // Open-source public WHOIS fallback. It is used only for non-sensitive public registration metadata.
    $url='https://who-dat.as93.net/'.rawurlencode($domain);
    $ch=curl_init($url);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>false,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>10,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>['Accept: application/json','User-Agent: WebNexus-Portal/'.app_version()]]);
    $body=curl_exec($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    if($body===false||$http<200||$http>=300)return [false,null,null,'Public WHOIS fallback unavailable.'];
    $j=json_decode((string)$body,true);if(!is_array($j))return [false,null,null,'Public WHOIS fallback returned invalid JSON.'];
    $flat=json_encode($j,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    $expiry=null;$registrar=null;
    $walk=function($v,$k='') use (&$walk,&$expiry,&$registrar){
        if(is_array($v)){foreach($v as $kk=>$vv)$walk($vv,(string)$kk);return;}
        if(!is_scalar($v))return;$key=strtolower($k);$val=trim((string)$v);
        if(!$expiry && preg_match('/expir|expiry|expires/',$key) && $val!==''){$ts=strtotime($val);if($ts)$expiry=date('Y-m-d',$ts);}
        if(!$registrar && preg_match('/registrar/',$key) && $val!=='')$registrar=$val;
    };$walk($j);
    if(!$expiry)return [false,null,$registrar,'Public WHOIS fallback did not expose an expiration date.'];
    return [true,$expiry,$registrar,'Expiration and registrar refreshed automatically from public WHOIS fallback.'];
}

function wn_ipdb_whois_lookup(string $domain): array {
    $url='https://whois.ip-db.com/api/v1/domain/'.rawurlencode($domain);
    $ch=curl_init($url);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>false,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>20,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>['Accept: application/json','User-Agent: WebNexus-Portal/'.app_version()]]);
    $body=curl_exec($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    if($body===false||$http<200||$http>=300)return [false,null,null,'IP-DB WHOIS fallback unavailable.'];
    $j=json_decode((string)$body,true);if(!is_array($j)||empty($j['ok']))return [false,null,null,'IP-DB WHOIS did not return a usable record.'];
    $reg=is_array($j['registration']??null)?$j['registration']:[];
    $raw=(string)($reg['expires']??$reg['expiration']??$reg['expiry']??'');$expiry=null;
    if($raw!==''){$ts=strtotime($raw);if($ts)$expiry=date('Y-m-d',$ts);}
    $registrar=$reg['registrar']??null;if(is_array($registrar))$registrar=$registrar['name']??null;$registrar=trim((string)$registrar)?:null;
    return $expiry?[true,$expiry,$registrar,'Expiration and registrar refreshed automatically from IP-DB WHOIS.']:[false,null,$registrar,'IP-DB WHOIS did not expose an expiration date.'];
}


function wn_whoisfreaks_lookup(PDO $pdo,string $domain): array {
    $token=trim((string)provider_get($pdo,'whoisfreaks','api_key',''));
    if($token==='')return [false,null,null,'WhoisFreaks is not configured.'];
    $url='https://api.whoisfreaks.com/v2.0/whois/live?format=json&domainName='.rawurlencode($domain).'&apiKey='.rawurlencode($token);
    $ch=curl_init($url);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>false,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>25,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>['Accept: application/json','User-Agent: WebNexus-Portal/'.app_version()]]);
    $body=curl_exec($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$err=curl_error($ch);curl_close($ch);
    if($body===false)return [false,null,null,'WhoisFreaks request failed'.($err!==''?' (network error)':'').'.'];
    if($http<200||$http>=300)return [false,null,null,'WhoisFreaks WHOIS lookup unavailable (HTTP '.$http.').'];
    $j=json_decode((string)$body,true);if(!is_array($j))return [false,null,null,'WhoisFreaks returned invalid JSON.'];
    $raw=trim((string)($j['expiry_date']??($j['registry_data']['expiry_date']??'')));$expiry=null;
    if($raw!==''){$ts=strtotime($raw);if($ts)$expiry=date('Y-m-d',$ts);}
    $registrar=$j['domain_registrar']['registrar_name']??($j['registry_data']['domain_registrar']['registrar_name']??null);
    $registrar=trim((string)$registrar)?:null;
    return $expiry?[true,$expiry,$registrar,'Expiration and registrar refreshed automatically from WhoisFreaks Live WHOIS.']:[false,null,$registrar,'WhoisFreaks Live WHOIS did not expose an expiration date.'];
}
function whoisfreaks_test(PDO $pdo): array {
    if(!provider_has($pdo,'whoisfreaks','api_key'))return [false,'WhoisFreaks API key is not configured.'];
    [$ok,$expiry,$registrar,$msg]=wn_whoisfreaks_lookup($pdo,'aknutrition.gr');
    if(!$ok)return [false,'WhoisFreaks connected, but the .gr acceptance test failed: '.$msg];
    return [true,'WhoisFreaks verified on aknutrition.gr. Expiry: '.$expiry.($registrar?' · Registrar: '.$registrar:'').'.'];
}

function wn_domscan_lookup(PDO $pdo,string $domain): array {
    $token=trim((string)provider_get($pdo,'domscan','api_key',''));
    if($token==='')return [false,null,null,'DomScan is not configured.'];
    $url='https://domscan.net/v1/whois?domain='.rawurlencode($domain);
    $ch=curl_init($url);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>false,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>20,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>['Accept: application/json','X-API-Key: '.$token,'User-Agent: WebNexus-Portal/'.app_version()]]);
    $body=curl_exec($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    if($body===false||$http<200||$http>=300)return [false,null,null,'DomScan WHOIS lookup unavailable (HTTP '.$http.').'];
    $j=json_decode((string)$body,true);if(!is_array($j))return [false,null,null,'DomScan returned invalid JSON.'];
    $raw=(string)($j['expiry_date']??'');$expiry=null;if($raw!==''){$ts=strtotime($raw);if($ts)$expiry=date('Y-m-d',$ts);}
    $registrar=$j['registrar']??null;if(is_array($registrar))$registrar=$registrar['name']??null;$registrar=trim((string)$registrar)?:null;
    return $expiry?[true,$expiry,$registrar,'Expiration and registrar refreshed automatically from DomScan WHOIS.']:[false,null,$registrar,'DomScan WHOIS did not expose an expiration date.'];
}
function domscan_test(PDO $pdo): array {
    if(!provider_has($pdo,'domscan','api_key'))return [false,'DomScan API key is not configured.'];
    [$ok,$expiry,$registrar,$msg]=wn_domscan_lookup($pdo,'example.com');
    return $ok?[true,'DomScan connection verified. Test WHOIS record returned successfully.']:[false,$msg];
}

function wn_whoisjson_lookup(PDO $pdo,string $domain): array {
    $token=trim((string)provider_get($pdo,'whoisjson','api_key',''));
    if($token==='')return [false,null,null,'WhoisJSON is not configured.'];
    $url='https://whoisjson.com/api/v1/whois?domain='.rawurlencode($domain);
    $ch=curl_init($url);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>false,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>20,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>['Accept: application/json','Authorization: TOKEN='.$token,'User-Agent: WebNexus-Portal/'.app_version()]]);
    $body=curl_exec($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    if($body===false||$http<200||$http>=300)return [false,null,null,'WhoisJSON lookup unavailable (HTTP '.$http.').'];
    $j=json_decode((string)$body,true);if(!is_array($j))return [false,null,null,'WhoisJSON returned invalid JSON.'];
    $raw=(string)($j['expires']??'');$expiry=null;if($raw!==''){$ts=strtotime($raw);if($ts)$expiry=date('Y-m-d',$ts);}
    $registrar=$j['registrar']??null;if(is_array($registrar))$registrar=$registrar['name']??null;$registrar=trim((string)$registrar)?:null;
    return $expiry?[true,$expiry,$registrar,'Expiration and registrar refreshed automatically from WhoisJSON.']:[false,null,$registrar,'WhoisJSON did not expose an expiration date.'];
}
function whoisjson_test(PDO $pdo): array {
    if(!provider_has($pdo,'whoisjson','api_key'))return [false,'WhoisJSON API key is not configured.'];
    [$ok,$expiry,$registrar,$msg]=wn_whoisjson_lookup($pdo,'example.com');
    return $ok?[true,'WhoisJSON connection verified. Test WHOIS record returned successfully.']:[false,$msg];
}
function wn_rdap_parse_domain_response(string $body,string $sourceLabel='RDAP'): array {
    $j=json_decode($body,true);if(!is_array($j))return [false,null,null,$sourceLabel.' returned invalid JSON.'];
    $expiry=null;$provider=null;
    foreach(($j['events']??[]) as $ev){$action=strtolower(trim((string)($ev['eventAction']??'')));if(in_array($action,['expiration','expiry','registration expiration'],true)&&!empty($ev['eventDate'])){$ts=strtotime((string)$ev['eventDate']);if($ts){$expiry=date('Y-m-d',$ts);break;}}}
    foreach(($j['entities']??[]) as $entity){$roles=array_map(static fn($v)=>strtolower((string)$v),$entity['roles']??[]);if(in_array('registrar',$roles,true)){
        $name='';foreach(($entity['vcardArray'][1]??[]) as $v){if(is_array($v)&&strtolower((string)($v[0]??''))==='fn'){$name=trim((string)($v[3]??''));break;}}
        $provider=$name!==''?$name:trim((string)($entity['handle']??''));break;
    }}
    $provider=trim((string)$provider)?:null;
    return $expiry?[true,$expiry,$provider,'Expiration and registrar refreshed automatically from '.$sourceLabel.'.']:[false,null,$provider,$sourceLabel.' did not expose an expiration date.'];
}
function wn_https_json_get(string $url,int $timeout=12): array {
    $ch=curl_init($url);curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>$timeout,CURLOPT_FOLLOWLOCATION=>true,CURLOPT_MAXREDIRS=>3,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>['Accept: application/rdap+json, application/json','User-Agent: WebNexus-Portal/'.app_version()]]);
    $body=curl_exec($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$final=(string)curl_getinfo($ch,CURLINFO_EFFECTIVE_URL);curl_close($ch);
    return [is_string($body)&&$http>=200&&$http<300,(string)$body,$http,$final];
}
function wn_iana_rdap_base(string $domain): ?string {
    $parts=explode('.',strtolower(rtrim($domain,'.')));$tld=end($parts);if(!$tld)return null;
    // IANA is the authoritative bootstrap registry for RDAP service discovery.
    [$ok,$body]=wn_https_json_get('https://data.iana.org/rdap/dns.json',10);if(!$ok)return null;
    $j=json_decode($body,true);if(!is_array($j))return null;
    foreach(($j['services']??[]) as $service){$zones=$service[0]??[];$urls=$service[1]??[];if(!is_array($zones)||!is_array($urls))continue;
        foreach($zones as $zone){if(strtolower((string)$zone)===$tld){foreach($urls as $url){$url=trim((string)$url);if(str_starts_with(strtolower($url),'https://'))return rtrim($url,'/').'/';}return null;}}
    }
    return null;
}
function wn_rdap_lookup(string $domain): array {
    $base=wn_iana_rdap_base($domain);
    if($base){[$ok,$body,$http]=wn_https_json_get($base.'domain/'.rawurlencode($domain),12);if($ok){$r=wn_rdap_parse_domain_response($body,'authoritative RDAP (IANA bootstrap)');if($r[0]||$r[2])return $r;}}
    // Discovery fallback for TLDs not currently published in the IANA RDAP bootstrap.
    [$ok,$body,$http]=wn_https_json_get('https://rdap.org/domain/'.rawurlencode($domain),12);
    if(!$ok)return [false,null,null,'No authoritative RDAP expiry was available for this TLD.'];
    return wn_rdap_parse_domain_response($body,'RDAP discovery fallback');
}
function domain_watch_refresh_monitoring(PDO $pdo,int $id): void {
    $s=$pdo->prepare("SELECT * FROM domain_watchlist WHERE id=?");$s->execute([$id]);$row=$s->fetch();
    if(!$row||empty($row['expires_at'])||($row['status']??'')==='transferred')return;
    $domain=strtolower(trim((string)$row['domain_name']));$effective=(string)$row['expires_at'];
    $days=(int)floor((strtotime($effective)-strtotime(date('Y-m-d')))/86400);$lead=max(1,(int)($row['transfer_days_before']??30));
    $newStatus=$days<=$lead?'transfer_ready':'watching';
    $pdo->prepare("UPDATE domain_watchlist SET status=? WHERE id=? AND status<>'transferred'")->execute([$newStatus,$id]);
    if($days<=$lead){$sev=$days<=7?'danger':'warning';portal_notify($pdo,'domain_transfer',$sev,'Domain transfer reminder',$domain.' expires in '.$days.' days ('.$effective.'). Transfer target reached.','/admin/domain-watchlist.php','domain-watch-'.$id.'-'.$effective);}
    foreach([91,61,31,16,6,3,1] as $milestone){if($days<=$milestone&&$days>=0){portal_notify($pdo,'domain_expiry',$days<=6?'danger':'warning','Domain expiry milestone',$domain.' has '.$days.' days remaining until '.$effective.'.','/admin/domain-watchlist.php','domain-expiry-'.$id.'-'.$effective.'-'.$milestone);break;}}
}
function domain_watch_check(PDO &$pdo,int $id): array {
    $s=$pdo->prepare("SELECT * FROM domain_watchlist WHERE id=? AND status IN ('watching','transfer_ready','needs_attention')");
    $s->execute([$id]);$row=$s->fetch();if(!$row)return [false,'Domain not found.'];
    $domain=strtolower(trim((string)$row['domain_name']));
    if(!preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\\.)+[a-z0-9-]{2,63}$/i',$domain))return [false,'Invalid domain.'];
    $expiry=null;$provider=null;$source=null;$messages=[];
    $hasWhoisFreaks=provider_has($pdo,'whoisfreaks','api_key');

    // Universal chain: authoritative RDAP discovered via IANA first, then WhoisFreaks.
    // Existing saved/manual expiry is never erased when public sources do not expose one.
    [$ok,$rexp,$rprov,$rmsg]=wn_rdap_lookup($domain);$provider=$rprov?:$provider;$messages[]=$rmsg;
    if($ok){$expiry=$rexp;$source='rdap-iana';}
    elseif($hasWhoisFreaks){
        wn_db_ensure_alive($pdo);[$wok,$wexp,$wprov,$wmsg]=wn_whoisfreaks_lookup($pdo,$domain);$provider=$wprov?:$provider;$messages[]=$wmsg;
        if($wok){$expiry=$wexp;$source='whoisfreaks';}
    }

    wn_db_ensure_alive($pdo);
    $manualExpiry=$row['expires_at']??null;$effective=$expiry?:$manualExpiry;$status=$effective?'watching':'needs_attention';
    $provider=($provider!==null&&trim($provider)!=='')?trim($provider):null;$lastStatus=$expiry?'ok':($effective?'manual_ok':'needs_expiry');
    if($expiry)$msg=end($messages)?:'Domain registration data refreshed.';
    elseif($effective)$msg='No newer public expiry was returned. The saved expiry remains active; monitoring continues locally.';
    else $msg='No public source exposed an expiration date. Checked authoritative RDAP via IANA'.($hasWhoisFreaks?' and WhoisFreaks Live WHOIS':'').'. Manual expiry remains available as the last-resort option.';
    $u=$pdo->prepare("UPDATE domain_watchlist SET expires_at=COALESCE(?,expires_at),current_provider=COALESCE(?,current_provider),expiry_source=CASE WHEN ? IS NOT NULL THEN ? ELSE expiry_source END,last_checked_at=NOW(),last_check_status=?,last_check_message=?,status=? WHERE id=?");
    $u->execute([$expiry,$provider,$expiry,$source,$lastStatus,$msg,$status,$id]);
    if($effective)domain_watch_refresh_monitoring($pdo,$id);else portal_notify($pdo,'domain_transfer','warning','Expiry date needed',$domain.' needs an expiry date before transfer monitoring can start.','/admin/domain-watchlist.php','domain-watch-expiry-'.$id);
    return [true,$msg];
}


/* R19.3 — PayPal Checkout */
function paypal_mode(PDO $pdo):string{return provider_get($pdo,'paypal','mode','sandbox')==='live'?'live':'sandbox';}
function paypal_base(PDO $pdo):string{return paypal_mode($pdo)==='live'?'https://api-m.paypal.com':'https://api-m.sandbox.paypal.com';}
function paypal_configured(PDO $pdo):bool{return provider_has($pdo,'paypal','client_id')&&provider_has($pdo,'paypal','client_secret');}
function paypal_client_id(PDO $pdo):string{return provider_get($pdo,'paypal','client_id','');}
function paypal_access_token(PDO $pdo):array{
 if(!paypal_configured($pdo))return[false,'','PayPal is not configured.'];$id=provider_get($pdo,'paypal','client_id');$secret=provider_get($pdo,'paypal','client_secret');
 $ch=curl_init(paypal_base($pdo).'/v1/oauth2/token');curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>'grant_type=client_credentials',CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>25,CURLOPT_USERPWD=>$id.':'.$secret,CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/x-www-form-urlencoded'],CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
 $b=curl_exec($ch);$e=curl_error($ch);$h=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);if($b===false)return[false,'','PayPal connection failed: '.$e];$j=json_decode((string)$b,true);if($h<200||$h>=300||empty($j['access_token']))return[false,'','PayPal authentication was rejected.'];return[true,(string)$j['access_token'],''];
}
function paypal_request(PDO $pdo,string $method,string $path,?array $payload=null,array $extra=[]):array{
 [$ok,$token,$err]=paypal_access_token($pdo);if(!$ok)return[false,[],0,$err];$headers=array_merge(['Authorization: Bearer '.$token,'Content-Type: application/json','Accept: application/json','Prefer: return=representation'],$extra);$ch=curl_init(paypal_base($pdo).$path);
 $o=[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>30,CURLOPT_HTTPHEADER=>$headers,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2];if($payload!==null)$o[CURLOPT_POSTFIELDS]=json_encode($payload,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);curl_setopt_array($ch,$o);$b=curl_exec($ch);$e=curl_error($ch);$h=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);if($b===false)return[false,[],0,$e];$j=json_decode((string)$b,true);if(!is_array($j))$j=[];return[$h>=200&&$h<300,$j,$h,$h>=200&&$h<300?'':'PayPal HTTP '.$h];
}
function paypal_test(PDO $pdo):array{[$ok,$t,$e]=paypal_access_token($pdo);return $ok?[true,'PayPal '.strtoupper(paypal_mode($pdo)).' authentication successful.']:[false,$e];}
/**
 * Temporary PayPal webhook diagnostics. Never logs credentials, signatures,
 * certificate URLs, raw webhook bodies or customer data.
 * Remove after the Sandbox investigation is complete.
 */
function wn_paypal_webhook_diagnostic(array $details): void {
    $allowed = ['stage', 'mode', 'event_type', 'event_id_suffix', 'webhook_id_suffix',
                'missing_headers', 'paypal_http_status', 'verification_status',
                'paypal_error_name', 'result'];
    $safe = [];
    foreach ($allowed as $key) {
        if (array_key_exists($key, $details)) {
            $safe[$key] = $details[$key];
        }
    }
    $line = gmdate('c') . ' ' . json_encode($safe, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    // The includes directory is outside the public webroot in the intended deployment.
    // Restrict file access at filesystem level and do not expose a web route to this log.
    $path = __DIR__ . '/paypal-webhook-diagnostic.php';
    if (!is_file($path)) {
        @file_put_contents($path, '<?php http_response_code(404); exit; /*' . "\n");
        @chmod($path, 0600);
    }
    @file_put_contents($path, $line, FILE_APPEND | LOCK_EX);
}
function paypal_verify_webhook(PDO $pdo,array $headers,array $event):bool{
    $wid = provider_get($pdo, 'paypal', 'webhook_id', '');
    $p = [
        'auth_algo' => $headers['paypal-auth-algo'] ?? '',
        'cert_url' => $headers['paypal-cert-url'] ?? '',
        'transmission_id' => $headers['paypal-transmission-id'] ?? '',
        'transmission_sig' => $headers['paypal-transmission-sig'] ?? '',
        'transmission_time' => $headers['paypal-transmission-time'] ?? '',
        'webhook_id' => $wid,
        'webhook_event' => $event,
    ];
    $details = [
        'mode' => paypal_mode($pdo),
        'event_type' => substr((string)($event['event_type'] ?? ''), 0, 80),
        'event_id_suffix' => substr((string)($event['id'] ?? ''), -8),
        'webhook_id_suffix' => substr($wid, -5),
    ];
    if ($wid === '') {
        wn_paypal_webhook_diagnostic($details + ['stage' => 'configuration', 'result' => 'missing_webhook_id']);
        return false;
    }
    $missing = [];
    foreach (['auth_algo','cert_url','transmission_id','transmission_sig','transmission_time'] as $key) {
        if ($p[$key] === '') $missing[] = $key;
    }
    if ($missing !== []) {
        wn_paypal_webhook_diagnostic($details + ['stage' => 'headers', 'missing_headers' => $missing, 'result' => 'missing_required_headers']);
        return false;
    }
    [$ok, $response, $http] = paypal_request($pdo, 'POST', '/v1/notifications/verify-webhook-signature', $p);
    $verification = strtoupper((string)($response['verification_status'] ?? ''));
    $success = $ok && $verification === 'SUCCESS';
    wn_paypal_webhook_diagnostic($details + [
        'stage' => 'paypal_verification',
        'paypal_http_status' => (int)$http,
        'verification_status' => in_array($verification, ['SUCCESS','FAILURE'], true) ? $verification : 'not_returned',
        'paypal_error_name' => substr((string)($response['name'] ?? ''), 0, 80),
        'result' => $success ? 'accepted' : 'rejected',
    ]);
    return $success;
}

/** R20.2 read-only WHM API helper. Never logs or returns credentials. */
function whm_api_read(PDO $pdo,string $function,array $params=[]): array {
    $host=trim(provider_get($pdo,'whm','host')); $user=trim(provider_get($pdo,'whm','username')); $token=trim(provider_get($pdo,'whm','token'));
    if($host===''||$user===''||$token==='') return [false,[], 'WHM credentials are not configured.'];
    $host=preg_replace('#^https?://#i','',$host); $host=preg_replace('#/.*$#','',$host); $host=preg_replace('#:\d+$#','',$host);
    if($host===''||!preg_match('/^[A-Za-z0-9.-]+$/',$host)||!preg_match('/^[A-Za-z0-9_]+$/',$function)) return [false,[],'Invalid WHM request.'];
    $params['api.version']=1; $url='https://'.$host.':2087/json-api/'.$function.'?'.http_build_query($params,'','&',PHP_QUERY_RFC3986);
    $ch=curl_init($url); curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>18,CURLOPT_HTTPHEADER=>['Authorization: whm '.$user.':'.$token,'Accept: application/json','User-Agent: WebNexus-Portal/'.app_version()],CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_FOLLOWLOCATION=>false]);
    $body=curl_exec($ch); $err=curl_error($ch); $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    if($body===false) return [false,[],'WHM connection failed: '.$err];
    $j=json_decode((string)$body,true); if($http!==200||!is_array($j)) return [false,[],'WHM returned HTTP '.$http.'.'];
    if(isset($j['metadata']['result']) && (int)$j['metadata']['result']!==1) return [false,[],trim((string)($j['metadata']['reason']??'WHM request rejected.'))];
    return [true,(array)($j['data']??[]),''];
}
function wn_quota_mb($value): ?float {
    if($value===null||$value==='') return null; $s=strtolower(trim((string)$value)); if(in_array($s,['unlimited','∞','none'],true)) return null;
    if(is_numeric($s)) return (float)$s; if(!preg_match('/([0-9.,]+)\s*(k|m|g|t)?b?/i',$s,$m)) return null;
    $n=(float)str_replace(',','',$m[1]); return $n*match(strtolower($m[2]??'m')){'k'=>1/1024,'g'=>1024,'t'=>1048576,default=>1};
}
/** Live reseller capacity snapshot. Read-only; missing provider limits remain unknown rather than estimated. */
function whm_capacity_snapshot(PDO $pdo): array {
    $out=['ok'=>false,'message'=>'','accounts'=>0,'active'=>0,'suspended'=>0,'plans'=>['starter'=>0,'business'=>0,'pro'=>0,'other'=>0],'disk_used_mb'=>0.0,'disk_allocated_mb'=>0.0,'disk_limit_mb'=>null,'bandwidth_used_mb'=>null,'bandwidth_limit_mb'=>null,'account_limit'=>null,'estimates'=>['starter'=>null,'business'=>null,'pro'=>null]];
    [$ok,$data,$msg]=whm_api_read($pdo,'listaccts',['searchtype'=>'owner','search'=>provider_get($pdo,'whm','username')]);
    if(!$ok){$out['message']=$msg;return $out;} $accts=(array)($data['acct']??[]);
    foreach($accts as $a){ if(!is_array($a))continue; $out['accounts']++; $suspended=((string)($a['suspended']??'0')==='1'); $suspended?$out['suspended']++:$out['active']++;
        $plan=strtoupper((string)($a['plan']??'')); if(str_contains($plan,'WN_START'))$out['plans']['starter']++; elseif(str_contains($plan,'WN_BUSINESS'))$out['plans']['business']++; elseif(str_contains($plan,'WN_PRO'))$out['plans']['pro']++; else $out['plans']['other']++;
        $u=wn_quota_mb($a['diskused']??null); $q=wn_quota_mb($a['disklimit']??null); if($u!==null)$out['disk_used_mb']+=$u; if($q!==null)$out['disk_allocated_mb']+=$q;
    }
    // Ask WHM for reseller-level limits when this server exposes them. Failure is non-fatal.
    [$rok,$rs]=whm_api_read($pdo,'getresellerstats',['reseller'=>provider_get($pdo,'whm','username')]);
    if($rok){$flat=$rs; foreach(['disklimit','disk_limit','diskquota'] as $k){if(isset($flat[$k])){$out['disk_limit_mb']=wn_quota_mb($flat[$k]);break;}} foreach(['bandwidthlimit','bandwidth_limit','bwlimit'] as $k){if(isset($flat[$k])){$out['bandwidth_limit_mb']=wn_quota_mb($flat[$k]);break;}} foreach(['bandwidthused','bandwidth_used','bwused'] as $k){if(isset($flat[$k])){$out['bandwidth_used_mb']=wn_quota_mb($flat[$k]);break;}} foreach(['accountlimit','account_limit','maxaccounts'] as $k){if(isset($flat[$k])&&is_numeric($flat[$k])){$out['account_limit']=(int)$flat[$k];break;}} }
    // Capacity estimates use only a real reseller disk limit returned by WHM and current actual usage.
    if($out['disk_limit_mb']!==null){$free=max(0,$out['disk_limit_mb']-$out['disk_used_mb']); foreach(['starter'=>750,'business'=>2048,'pro'=>10240] as $p=>$mb)$out['estimates'][$p]=(int)floor($free/$mb);}
    $out['ok']=true; return $out;
}


/** R20.5 controlled WHM write helper. Used only by the explicit Admin test runner. */
function whm_api_write(PDO $pdo,string $function,array $params=[]): array {
    $host=trim(provider_get($pdo,'whm','host')); $user=trim(provider_get($pdo,'whm','username')); $token=trim(provider_get($pdo,'whm','token'));
    if($host===''||$user===''||$token==='') return [false,[], 'WHM credentials are not configured.'];
    $host=preg_replace('#^https?://#i','',$host); $host=preg_replace('#/.*$#','',$host); $host=preg_replace('#:\\d+$#','',$host);
    if($host===''||!preg_match('/^[A-Za-z0-9.-]+$/',$host)||!preg_match('/^[A-Za-z0-9_]+$/',$function)) return [false,[],'Invalid WHM request.'];
    $params['api.version']=1;
    $url='https://'.$host.':2087/json-api/'.$function;
    $ch=curl_init($url);
    curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query($params,'','&',PHP_QUERY_RFC3986),CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>40,CURLOPT_HTTPHEADER=>['Authorization: whm '.$user.':'.$token,'Accept: application/json','Content-Type: application/x-www-form-urlencoded','User-Agent: WebNexus-Portal/'.app_version()],CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_FOLLOWLOCATION=>false]);
    $body=curl_exec($ch); $err=curl_error($ch); $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    if($body===false) return [false,[],'WHM connection failed: '.$err];
    $j=json_decode((string)$body,true); if($http!==200||!is_array($j)) return [false,[],'WHM returned HTTP '.$http.'.'];
    if(isset($j['metadata']['result']) && (int)$j['metadata']['result']!==1) return [false,[],trim((string)($j['metadata']['reason']??'WHM request rejected.'))];
    return [true,(array)($j['data']??[]),''];
}
function wn_whm_username(string $domain,int $jobId): string {
    $base=strtolower((string)preg_replace('/[^a-z0-9]/i','',explode('.',$domain)[0]??'web'));
    if($base===''||!preg_match('/^[a-z]/',$base))$base='wn'.$base;
    $suffix=(string)$jobId; $max=max(3,16-strlen($suffix));
    return substr($base,0,$max).$suffix;
}
function wn_whm_password(): string {
    // 24 chars, mixed classes, no quotes/backslashes. Never log or persist this controlled-test password.
    return 'Wn!'.bin2hex(random_bytes(8)).'9aZ#'.substr(bin2hex(random_bytes(4)),0,4);
}
function whm_controlled_createacct(PDO $pdo,array $job,array $item,array $order,array $customer): array {
    if(strtolower((string)($job['provider']??''))!=='whm'||strtolower((string)($job['action']??''))!=='create_account') return [false,[],'This job is not a WHM create-account job.'];
    if(strtolower((string)($job['mode']??''))!=='test'||!in_array(strtolower((string)($job['status']??'')),['queued','failed'],true)) return [false,[],'Only a queued or failed TEST job can use controlled WHM execution.'];
    if(strtolower((string)($order['payment_status']??''))!=='paid') return [false,[],'The linked order is not paid.'];
    $domain=strtolower(trim((string)($item['reference']??'')));
    if(!preg_match('/^(?=.{3,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\\.)+[a-z]{2,63}$/',$domain)) return [false,[],'The hosting item does not contain a valid primary domain.'];
    $desc=(string)($item['description']??''); if(!preg_match('/package\\s+([A-Za-z0-9_-]+)/i',$desc,$m)) return [false,[],'The WHM package could not be resolved from the order item.'];
    $plan=(string)$m[1];
    $ps=$pdo->prepare('SELECT id,provider_package,active FROM hosting_packages WHERE provider_package=? LIMIT 1');$ps->execute([$plan]);$pkg=$ps->fetch();
    if(!$pkg||(int)$pkg['active']!==1) return [false,[],'The mapped WebNexus hosting package is not active.'];
    // Idempotency guard: never create a second service/account for the same paid item/domain.
    $ss=$pdo->prepare("SELECT id,provider_ref,status FROM services WHERE user_id=? AND domain=? AND status IN ('active','provisioned','pending') ORDER BY id DESC LIMIT 1");$ss->execute([(int)$order['user_id'],$domain]);
    if($existing=$ss->fetch()) return [false,[],'A hosting service already exists for this customer/domain (service #'.(int)$existing['id'].').'];
    [$lok,$ld,$lmsg]=whm_api_read($pdo,'listaccts',['searchtype'=>'domain','search'=>$domain]);
    if(!$lok) return [false,[],'WHM account existence check failed; provisioning blocked: '.$lmsg];
    if(!empty($ld['acct'])) return [false,[],'WHM already contains an account for '.$domain.'.'];
    $reseller=trim(provider_get($pdo,'whm','username'));
    $whmPlan=$plan;
    // cPanel prefixes reseller-owned package names (e.g. reseller_WN_BUSINESS).
    // Resolve against WHM rather than hardcoding the prefix so the mapping remains portable.
    [$pok,$pd,$pmsg]=whm_api_read($pdo,'listpkgs');
    if(!$pok) return [false,[],'WHM package list could not be verified; provisioning blocked: '.$pmsg];
    $names=[];
    foreach((array)($pd['pkg']??[]) as $row){$n=trim((string)($row['name']??''));if($n!=='')$names[]=$n;}
    $candidates=array_values(array_unique(array_filter([$plan,$reseller!==''?$reseller.'_'.$plan:''])));
    $match=''; foreach($candidates as $candidate){foreach($names as $name){if(strcasecmp($name,$candidate)===0){$match=$name;break 2;}}}
    if($match==='') return [false,[],'WHM package mapping failed. Expected '.$plan.($reseller!==''?' or '.$reseller.'_'.$plan:'').' but neither exists in WHM.'];
    $whmPlan=$match;
    $username=wn_whm_username($domain,(int)$job['id']); $password=wn_whm_password();
    [$ok,$data,$msg]=whm_api_write($pdo,'createacct',['username'=>$username,'domain'=>$domain,'password'=>$password,'plan'=>$whmPlan,'contactemail'=>(string)($customer['email']??''),'reseller'=>$reseller]);
    if(!$ok) return [false,[],$msg];
    return [true,['domain'=>$domain,'username'=>$username,'plan'=>$plan,'whm_plan'=>$whmPlan,'whm_account_created'=>true,'password_persisted'=>false], 'WHM account created successfully.'];
}

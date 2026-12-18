<?php
declare(strict_types=1);
/** CLI ONLY. Run on hosting server; never accessible via browser. */
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$root=realpath(dirname(__DIR__));
if(!$root || basename(dirname($root))!=='public_html'){fwrite(STDERR,"Unexpected hosting layout.\n");exit(1);}
$private=dirname(dirname($root)).'/webnexus_private/revolut';
if(!is_dir($private) || !is_writable($private)){fwrite(STDERR,"Private Revolut directory unavailable.\n");exit(1);}
$key=getenv('WN_REVOLUT_SANDBOX_SECRET_KEY');
if(!is_string($key) || strlen(trim($key))<16){$f=realpath($private.'/sandbox-secret.php');$cfg=$f && dirname($f)===realpath($private)?require $f:null;$key=is_array($cfg)?($cfg['sandbox_secret_key']??null):null;}
if(!is_string($key)||strlen(trim($key))<16){fwrite(STDERR,"Sandbox Merchant API key not configured.\n");exit(1);}
if(!function_exists('curl_init')){fwrite(STDERR,"PHP cURL unavailable.\n");exit(1);}
$base='https://sandbox-merchant.revolut.com/api/webhooks';
$headers=['Authorization: Bearer '.trim($key),'Revolut-Api-Version: 2026-08-17','Accept: application/json','Content-Type: application/json'];
function requestWebhook(string $url,array $headers,?array $data=null): array {
 $c=curl_init($url);curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>20,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>$headers]);
 if($data!==null){curl_setopt($c,CURLOPT_POST,true);curl_setopt($c,CURLOPT_POSTFIELDS,json_encode($data,JSON_THROW_ON_ERROR));}
 $body=curl_exec($c);$status=(int)curl_getinfo($c,CURLINFO_HTTP_CODE);curl_close($c);
 return [$status,is_string($body)?json_decode($body,true):null];
}
$url='https://portal.webnexus.gr/api/v1/revolut/sandbox-webhook.php';
[$status,$existing]=requestWebhook($base,$headers);
if($status!==200 || !is_array($existing)){fwrite(STDERR,"Cannot list existing webhooks (HTTP $status). No changes.\n");exit(1);}
$list=array_is_list($existing)?$existing:($existing['webhooks']??$existing['data']??null);
if(!is_array($list)){fwrite(STDERR,"Unexpected webhook list response. No changes.\n");exit(1);}
foreach($list as $hook){if(is_array($hook)&&($hook['url']??null)===$url){echo "Webhook URL already exists. No new registration. Verify signing secret configuration separately.\n";exit(0);}}
if(count($list)>=10){fwrite(STDERR,"Webhook limit reached. No changes.\n");exit(1);}
[$status,$created]=requestWebhook($base,$headers,['url'=>$url,'events'=>['ORDER_COMPLETED']]);
if(!in_array($status,[200,201],true)||!is_array($created)||!is_string($created['signing_secret']??null)||strlen($created['signing_secret'])<16){fwrite(STDERR,"Registration response HTTP $status; inspect Revolut dashboard. Secret not stored.\n");exit(1);}
$target=$private.'/sandbox-webhook-secret.php';
if(file_exists($target)||is_link($target)){fwrite(STDERR,"Registration created but private signing-secret file already exists. Do not overwrite; review configuration securely.\n");exit(1);}
$body="<?php\nreturn ".var_export(['sandbox_webhook_signing_secret'=>$created['signing_secret']],true).";\n";
$tmp=tempnam($private,'.stage7-');if(!$tmp||file_put_contents($tmp,$body,LOCK_EX)!==strlen($body)){fwrite(STDERR,"Cannot save private signing secret.\n");exit(1);}
chmod($tmp,0600);if(!rename($tmp,$target)){@unlink($tmp);fwrite(STDERR,"Cannot finalize private signing secret.\n");exit(1);}
echo "Sandbox webhook registered and signing secret stored outside public_html.\n";

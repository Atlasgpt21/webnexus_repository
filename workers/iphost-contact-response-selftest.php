<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require dirname(__DIR__).'/includes/iphost-contact-response.php';
$cases = [
 ['valid_example',200,'{"success":true,"msg":"Contact created","contact_id":123005}','provider_id_received_unverified'],
 ['rejected',200,'{"success":false,"error":"not found"}','provider_rejected'],
 ['empty',200,'','verification_pending'],
 ['invalid_json',200,'not-json','verification_pending'],
 ['http_error',503,'{"success":true,"contact_id":123005}','verification_pending'],
 ['unknown_schema',200,'{"status":"ok","contact_id":123005}','verification_pending'],
 ['missing_id',200,'{"success":true}','verification_pending'],
 ['zero_id',200,'{"success":true,"contact_id":0}','verification_pending'],
];
$failed = 0;
foreach ($cases as [$name,$status,$body,$expected]) {
 $r=wn_iphost_contact_parse_response($status,$body);
 $ok=$r['state']===$expected;
 if($name==='valid_example') $ok=$ok && $r['contact_id']==='123005';
 if(!$ok) ++$failed;
 echo ($ok?'PASS ':'FAIL ').$name.' -> '.$r['state'].PHP_EOL;
}
echo 'Results: '.(count($cases)-$failed).'/'.count($cases).' passed. NO HTTP / NO SQL'.PHP_EOL;
exit($failed ? 1 : 0);

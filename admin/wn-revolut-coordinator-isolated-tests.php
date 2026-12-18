<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private'); header('X-Robots-Tag: noindex, nofollow'); header('Content-Type: text/html; charset=UTF-8');
if (empty($_SESSION['wn_fixture_csrf'])) $_SESSION['wn_fixture_csrf']=bin2hex(random_bytes(32));
$run=$_SERVER['REQUEST_METHOD']==='POST';
if ($run && !hash_equals((string)$_SESSION['wn_fixture_csrf'],(string)($_POST['csrf']??''))) {http_response_code(403);exit('CSRF failed');}
$results=[];$error='';
function check(bool $ok,string $msg):void{if(!$ok)throw new RuntimeException($msg);}
function test_case(string $name,callable $f):void{global $results;try{$f();$results[]=[$name,true,''];}catch(Throwable $e){$results[]=[$name,false,$e->getMessage()];}}
function clean(PDO $db):void{
 foreach(['wn_revolut_production_settlement_audit','wn_revolut_production_transactions','payments','wn_revolut_checkout_attempts','payment_gateways','orders'] as $t) $db->exec('DELETE FROM `'.$t.'`');
 $db->exec("INSERT INTO orders(id,user_id,total,currency,status,payment_status,provisioning_status) VALUES(1,5,1.00,'EUR','pending_payment','unpaid','not_started')");
 $db->exec("INSERT INTO payment_gateways(gateway,enabled,mode) VALUES('revolut',1,'live')");
 $db->exec("INSERT INTO wn_revolut_checkout_attempts(id,order_id,user_id,provider_order_id,amount_minor,currency,status) VALUES(1,1,5,'11111111-1111-4111-8111-111111111111',100,'EUR','pending')");
}
function evidence(int $minor=100,string $ref='WN-1',string $state='completed'):array{return ['environment'=>'live','provider'=>'revolut','provider_state'=>$state,'provider_order_id'=>'11111111-1111-4111-8111-111111111111','amount_minor'=>$minor,'currency'=>'EUR','merchant_reference'=>$ref];}
if($run){try{
 define('WN_REV_TEST_INTERNAL',true);define('WN_FIXTURE_RUNNER',true);
 $cfg=require dirname(__DIR__).'/includes/wn-revolut-test-db-config.php';
 check(($cfg['database']??'')==='u186672242_wn_rev_test' && ($cfg['username']??'')==='u186672242_wn_rev_test' && !empty($cfg['password']) && $cfg['password']!=='REPLACE_WITH_TEST_DATABASE_PASSWORD','Configure isolated test DB password');
 $prod=require dirname(__DIR__).'/config.php';
 check(!is_array($prod)||!isset($prod['db']['name'])||$prod['db']['name']!==$cfg['database'],'Production and test DB names match');
 $db=new PDO('mysql:host='.$cfg['host'].';dbname='.$cfg['database'].';charset=utf8mb4',$cfg['username'],$cfg['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
 check($db->query('SELECT DATABASE()')->fetchColumn()==='u186672242_wn_rev_test','Wrong DB');
 $schema=file_get_contents(__DIR__.'/wn-revolut-fixture/schema.sql');
 foreach(explode(";\n",$schema) as $sql){$sql=trim($sql);if($sql!=='')$db->exec($sql);}
 require_once __DIR__.'/wn-revolut-fixture/coordinator.php';
 $id='11111111-1111-4111-8111-111111111111';
 test_case('Actual coordinator method: atomic settlement',function()use($db,$id){clean($db);WnR2H5ProductionVerifier::$fixture=evidence();$r=WnR2H54SettlementCoordinator::settleCheckoutAttempt($db,$id);check(($r['ok']??false)&&($r['committed']??false),'Settlement failed: '.json_encode($r));check($db->query("SELECT payment_status FROM orders WHERE id=1")->fetchColumn()==='paid','Order unpaid');check((int)$db->query('SELECT COUNT(*) FROM payments')->fetchColumn()===1,'Payment missing');check((int)$db->query('SELECT COUNT(*) FROM wn_revolut_production_settlement_audit')->fetchColumn()===1,'Audit missing');});
 test_case('Replay is idempotent',function()use($db,$id){clean($db);WnR2H5ProductionVerifier::$fixture=evidence();$a=WnR2H54SettlementCoordinator::settleCheckoutAttempt($db,$id);$b=WnR2H54SettlementCoordinator::settleCheckoutAttempt($db,$id);check(($a['ok']??false)&&($b['already_processed']??false),'Replay failed '.json_encode($b));check((int)$db->query('SELECT COUNT(*) FROM payments')->fetchColumn()===1,'Duplicate payment');});
 test_case('Wrong amount rejected',function()use($db,$id){clean($db);WnR2H5ProductionVerifier::$fixture=evidence(200);$r=WnR2H54SettlementCoordinator::settleCheckoutAttempt($db,$id);check(!($r['ok']??false),'Accepted wrong amount');check((int)$db->query('SELECT COUNT(*) FROM payments')->fetchColumn()===0,'Payment inserted');});
 test_case('Wrong merchant reference rejected',function()use($db,$id){clean($db);WnR2H5ProductionVerifier::$fixture=evidence(100,'WN-999');$r=WnR2H54SettlementCoordinator::settleCheckoutAttempt($db,$id);check(!($r['ok']??false),'Accepted wrong reference');check((int)$db->query('SELECT COUNT(*) FROM payments')->fetchColumn()===0,'Payment inserted');});
 test_case('Database exception rolls back all changes',function()use($db,$id){clean($db);$db->exec("CREATE TRIGGER wn_fixture_force_rollback BEFORE INSERT ON payments FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture_rollback'");try{WnR2H5ProductionVerifier::$fixture=evidence();$r=WnR2H54SettlementCoordinator::settleCheckoutAttempt($db,$id);check(!($r['ok']??false),'Unexpected commit');check((int)$db->query('SELECT COUNT(*) FROM wn_revolut_production_transactions')->fetchColumn()===0,'Identity not rolled back');check($db->query("SELECT payment_status FROM orders WHERE id=1")->fetchColumn()==='unpaid','Order modified');}finally{$db->exec('DROP TRIGGER IF EXISTS wn_fixture_force_rollback');}});
 test_case('Not-completed provider state rejected',function()use($db,$id){clean($db);WnR2H5ProductionVerifier::$fixture=evidence(100,'WN-1','pending');$r=WnR2H54SettlementCoordinator::settleCheckoutAttempt($db,$id);check(!($r['ok']??false),'Pending accepted');});
 clean($db);
}catch(Throwable $e){$error=$e->getMessage();try{if(isset($db)&&$db instanceof PDO){$db->exec('DROP TRIGGER IF EXISTS wn_fixture_force_rollback');}}catch(Throwable $ignored){}}}
function h(string $s):string{return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><title>WebNexus Coordinator — isolated tests</title><style>body{font:16px system-ui;background:#f4f6fa;color:#1c2a40;margin:35px auto;max-width:860px}main{background:white;padding:26px;border-radius:14px}td,th{padding:12px;border-bottom:1px solid #ddd;text-align:left}table{width:100%;border-collapse:collapse}.ok{color:green}.bad{color:#b00}button{padding:12px 20px;background:#174481;color:white;border:0;border-radius:8px}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main><h1>Revolut — Coordinator isolated tests</h1><p>Απομονωμένη βάση · ελεγχόμενη απόκριση παρόχου · χωρίς API/πραγματική χρέωση/production writes.</p><p><b>Σημαντικό:</b> Η μέθοδος Coordinator είναι αντιγραμμένη από το v15, με αντικατάσταση μόνο του production gate και του verifier σε αυτόν τον απομονωμένο test runner. Δεν αποτελεί πραγματική LIVE πληρωμή.</p><?php if($error):?><p class="bad"><?=h($error)?></p><?php endif;?><?php if($results):?><h2><?=count(array_filter($results,fn($r)=>$r[1]))?> / <?=count($results)?> PASS</h2><table><tr><th>Δοκιμή</th><th>Αποτέλεσμα</th><th>Λεπτομέρειες</th></tr><?php foreach($results as $r):?><tr><td><?=h($r[0])?></td><td class="<?=$r[1]?'ok':'bad'?>"><?=$r[1]?'PASS':'FAIL'?></td><td><?=h($r[2])?></td></tr><?php endforeach;?></table><?php endif;?><form method="post"><input type="hidden" name="csrf" value="<?=h($_SESSION['wn_fixture_csrf'])?>"><button>Εκτέλεση δοκιμών Coordinator</button></form><p>Διέγραψε τα αρχεία δοκιμών μετά τη χρήση.</p></main></body></html>

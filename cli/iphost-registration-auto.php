<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if(count($argv)>2 || (count($argv)===2 && $argv[1]!=='--check')){
 fwrite(STDERR,"Usage: php cli/iphost-registration-auto.php [--check]\n");exit(1);
}
$locked=false;$exitCode=0;
try{
 require __DIR__.'/../includes/bootstrap.php';
 require_once __DIR__.'/../includes/iphost-registration-automation.php';
 $q=$pdo->prepare('SELECT GET_LOCK(?,0)');$q->execute(['webnexus_iphost_registration_auto_v1']);
 $locked=(int)$q->fetchColumn()===1;
 if(!$locked)throw new RuntimeException('Another automatic registration worker is running.');
 if(($argv[1]??'')==='--check'){
  WnIphostRegistrationAutomation::requireStorage($pdo);
  $settings=WnIphostRegistrationAutomation::settings($pdo);
  $report=['check_passed'=>true,'automation_enabled'=>$settings['enabled'],'provider_called'=>false];
 }else{
  $report=WnIphostRegistrationAutomation::run($pdo);
 }
 echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
 if(isset($report['items']) && (($report['attention_required']??0)>0 || $report['enrollment_errors']!==[] || in_array('held',array_column($report['items'],'state'),true) ||
    in_array('uncertain',array_column($report['items'],'state'),true)))$exitCode=2;
}catch(Throwable $e){
 fwrite(STDERR,'IPHOST automatic worker failed: '.$e->getMessage().PHP_EOL);
 error_log('WN IPHOST automatic worker: '.get_class($e));$exitCode=1;
}finally{
 if($locked){
  try{$q=$pdo->prepare('SELECT RELEASE_LOCK(?)');$q->execute(['webnexus_iphost_registration_auto_v1']);
   if((int)$q->fetchColumn()!==1)throw new RuntimeException('Worker lock release failed.');
  }catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);$exitCode=1;}
 }
}
exit($exitCode);

<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit('CLI only');}
// EXPLICITLY NO POST /contact, no registrar credentials, no domain registration.
require dirname(__DIR__).'/includes/bootstrap.php';
require dirname(__DIR__).'/includes/iphost-contact-engine.php';
$action=$argv[1]??'';
try {
 if($action==='--simulate'){
  $expired=wn_ce_quarantine_expired($pdo);
  $job=wn_ce_claim($pdo);
  if(!$job){echo "No queued jobs; quarantined expired leases: $expired\n";exit(0);}
  $ok=wn_ce_complete_simulation($pdo,$job);
  echo 'Job #'.(int)$job['id'].' '.($ok?'SIMULATED_LOCKED':'UNCERTAIN_LOCKED')."; NO HTTP\n";
 }elseif($action==='--quarantine'){
  echo 'Quarantined '.wn_ce_quarantine_expired($pdo)." expired leases.\n";
 }else {echo "Usage: php workers/iphost-contact-engine-cli.php --simulate|--quarantine\n";exit(2);}
}catch(Throwable $e){fwrite(STDERR,"Worker failed; inspect server logs. No HTTP was attempted.\n");exit(1);}

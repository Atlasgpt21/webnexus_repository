<?php
require __DIR__.'/../includes/bootstrap.php';require_auth();if(!admin()){http_response_code(403);exit('Forbidden');}
try{$pdo->query('SELECT started_at,finished_at,result_json FROM provisioning_jobs LIMIT 1');}catch(Throwable $e){header('Location: /migrate.php');exit;}
$id=(int)($_GET['id']??$_POST['id']??0);if($id<1){http_response_code(400);exit('Invalid job');}$msg='';$good=false;
if($_SERVER['REQUEST_METHOD']==='POST' && !in_array((string)($_POST['runner_action']??''),['pointer_preflight','pointer_provider_readonly','pointer_mapping_preview','pointer_contact_preview','pointer_contact_create'],true)){
 if(!verify_csrf()){$msg='Security validation failed.';}else{try{
  $action=(string)($_POST['runner_action']??'simulate');
  $s=$pdo->prepare('SELECT * FROM provisioning_jobs WHERE id=? LIMIT 1');$s->execute([$id]);$j=$s->fetch();if(!$j)throw new RuntimeException('Provisioning job not found.');if($j['mode']!=='test')throw new RuntimeException('Live provisioning is locked.');if(!in_array($j['status'],['queued','failed'],true))throw new RuntimeException('Only a queued or failed TEST job can be executed.');
  if($action==='controlled_whm'){
    // R2H.5.5: fail closed before any job mutation or external WHM API call.
    throw new RuntimeException('External WHM provisioning is locked pending independently verified production payment and explicit provisioning authorization.');
    if(strtoupper(trim((string)($_POST['confirm_text']??'')))!=='CREATE')throw new RuntimeException('Type CREATE to confirm the controlled external WHM request.');
    if(strtolower((string)$j['provider'])!=='whm'||strtolower((string)$j['action'])!=='create_account')throw new RuntimeException('Controlled execution is available only for WHM Create Account jobs.');
    $q=$pdo->prepare("SELECT o.*,u.email,u.name customer_name,oi.description item_description,oi.reference item_reference,oi.item_type,oi.hosting_package_id,oi.billing_interval_months FROM orders o JOIN users u ON u.id=o.user_id JOIN order_items oi ON oi.id=? WHERE o.id=? LIMIT 1");$q->execute([(int)$j['item_id'],(int)$j['order_id']]);$x=$q->fetch();if(!$x)throw new RuntimeException('The linked order/item could not be loaded.');
    $pdo->prepare("UPDATE provisioning_jobs SET status='running',attempts=attempts+1,started_at=NOW(),finished_at=NULL,last_error=NULL WHERE id=? AND status IN ('queued','failed')")->execute([$id]);
    $jobNow=$j; // preserve queued/failed so the controlled helper can validate a safe retry
    [$ok,$result,$reason]=whm_controlled_createacct($pdo,$jobNow,['reference'=>$x['item_reference'],'description'=>$x['item_description']],$x,['email'=>$x['email']]);
    wn_db_ensure_alive($pdo);
    if(!$ok){$pdo->prepare("UPDATE provisioning_jobs SET status='failed',finished_at=NOW(),last_error=?,result_json=? WHERE id=?")->execute([mb_substr($reason,0,1000),json_encode(['controlled_test'=>true,'external_request'=>true,'provider'=>'whm','success'=>false,'message'=>$reason],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE),$id]);audit($pdo,'provisioning.whm.controlled.failed',(int)$_SESSION['uid'],['job_id'=>$id,'order_id'=>(int)$j['order_id'],'reason'=>$reason]);throw new RuntimeException('WHM controlled test failed: '.$reason);}
    $pdo->beginTransaction();
    $pkg=$pdo->prepare('SELECT id FROM hosting_packages WHERE provider_package=? LIMIT 1');$pkg->execute([$result['plan']]);$packageId=(int)($pkg->fetchColumn()?:0);
    $pdo->prepare("INSERT INTO services(user_id,package_id,domain,status,provider_ref,source_order_item_id,provisioning_mode,billing_interval_months,started_at,expires_at,created_at) VALUES(?,?,?,'active',?,?,'api',?,CURDATE(),DATE_ADD(CURDATE(),INTERVAL ? MONTH),NOW())")->execute([(int)$x['user_id'],$packageId?:((int)($x['hosting_package_id']??0)?:null),$result['domain'],$result['username'],(int)$j['item_id'],max(1,(int)($x['billing_interval_months']??12)),max(1,(int)($x['billing_interval_months']??12))]);
    $result['service_id']=(int)$pdo->lastInsertId();$result['controlled_test']=true;$result['external_request']=true;$result['provider']='whm';$result['message']='Controlled WHM TEST execution succeeded. Password was not stored or logged.';
    $pdo->prepare("UPDATE provisioning_jobs SET status='succeeded',finished_at=NOW(),last_error=NULL,result_json=? WHERE id=?")->execute([json_encode($result,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE),$id]);
    $left=$pdo->prepare("SELECT COUNT(*) FROM provisioning_jobs WHERE order_id=? AND status<>'succeeded'");$left->execute([(int)$j['order_id']]);if((int)$left->fetchColumn()===0)$pdo->prepare("UPDATE orders SET status='completed',provisioning_status='provisioned' WHERE id=? AND payment_status IN ('paid','test_paid')")->execute([(int)$j['order_id']]);
    $pdo->commit();audit($pdo,'provisioning.whm.controlled.succeeded',(int)$_SESSION['uid'],['job_id'=>$id,'order_id'=>(int)$j['order_id'],'domain'=>$result['domain'],'username'=>$result['username'],'plan'=>$result['plan'],'service_id'=>$result['service_id']]);$good=true;$msg='Controlled WHM TEST succeeded. A real cPanel account was created; automatic LIVE provisioning remains locked.';
  } else {
    if(strtolower((string)$j['provider'])==='pointer') throw new RuntimeException('Pointer jobs cannot use generic simulation while contact/registration remains locked.');
    $pdo->beginTransaction();$pdo->prepare("UPDATE provisioning_jobs SET status='running',attempts=attempts+1,started_at=NOW(),last_error=NULL WHERE id=?")->execute([$id]);
    $result=['simulated'=>true,'provider'=>$j['provider'],'action'=>$j['action'],'external_request'=>false,'message'=>'Safe Test simulation only. No provider API was contacted.'];
    $pdo->prepare("UPDATE provisioning_jobs SET status='succeeded',finished_at=NOW(),result_json=? WHERE id=?")->execute([json_encode($result,JSON_UNESCAPED_SLASHES),$id]);
    // Materialize a TEST customer asset so the full lifecycle can be verified without contacting a provider.
    $xq=$pdo->prepare('SELECT o.user_id,oi.id item_id,oi.item_type,oi.reference,oi.description,oi.hosting_package_id,oi.billing_interval_months FROM orders o JOIN order_items oi ON oi.id=? WHERE o.id=? LIMIT 1');$xq->execute([(int)$j['item_id'],(int)$j['order_id']]);$asset=$xq->fetch();
    if($asset){
      $atype=(string)$asset['item_type'];$aref=wn_domain_normalize((string)$asset['reference']);
      if(in_array($atype,['domain_registration','domain_transfer'],true)&&$aref!==''){
        $as=$pdo->prepare("INSERT INTO domains(user_id,domain,status,registered_at,expires_at,provider_ref,source_order_item_id,created_at) VALUES(?,?,'test_simulated',NULL,NULL,?, ?,NOW()) ON DUPLICATE KEY UPDATE user_id=VALUES(user_id),status=IF(status='active',status,'test_simulated'),registered_at=registered_at,expires_at=expires_at,provider_ref=IF(status='active',provider_ref,VALUES(provider_ref)),source_order_item_id=VALUES(source_order_item_id)");
        $as->execute([(int)$asset['user_id'],$aref,'TEST-JOB-'.$id,(int)$asset['item_id']]);
      }elseif($atype==='domain_renewal'&&$aref!==''){
        $as=$pdo->prepare("UPDATE domains SET provider_ref=IF(status='active',provider_ref,?),source_order_item_id=? WHERE user_id=? AND domain=?");
        $as->execute(['TEST-JOB-'.$id,(int)$asset['item_id'],(int)$asset['user_id'],$aref]);
      }elseif($atype==='hosting'){
        $months=max(1,(int)($asset['billing_interval_months']??12));$pkg=(int)($asset['hosting_package_id']??0);
        $dq=$pdo->prepare("SELECT reference FROM order_items WHERE order_id=? AND item_type IN ('domain_registration','domain_transfer','domain_renewal','existing_domain') AND reference IS NOT NULL ORDER BY id LIMIT 1");$dq->execute([(int)$j['order_id']]);$hostDomain=wn_domain_normalize((string)($dq->fetchColumn()?:''));
        $as=$pdo->prepare("INSERT INTO services(user_id,package_id,domain,status,provider_ref,source_order_item_id,provisioning_mode,billing_interval_months,started_at,expires_at,created_at) VALUES(?,?,?,'active',?,?,'manual',?,CURDATE(),DATE_ADD(CURDATE(),INTERVAL ? MONTH),NOW())");
        $as->execute([(int)$asset['user_id'],$pkg?:null,$hostDomain?:null,'TEST-JOB-'.$id,(int)$asset['item_id'],$months,$months]);
      }
    }
    $left=$pdo->prepare("SELECT COUNT(*) FROM provisioning_jobs WHERE order_id=? AND mode='test' AND status<>'succeeded'");$left->execute([(int)$j['order_id']]);if((int)$left->fetchColumn()===0){$pdo->prepare("UPDATE orders SET status='test_completed',payment_status='test_paid',provisioning_status='test_simulated' WHERE id=? AND payment_status IN ('paid','test_paid')")->execute([(int)$j['order_id']]);}
    $pdo->commit();audit($pdo,'provisioning.job.test.succeeded',(int)$_SESSION['uid'],['job_id'=>$id,'order_id'=>(int)$j['order_id'],'provider'=>$j['provider'],'action'=>$j['action']]);$good=true;$msg='Safe Test job completed. No Pointer or WHM action was executed.';
  }
 }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();$msg=$e instanceof RuntimeException?$e->getMessage():'The provisioning operation could not be completed.';}}
}
$s=$pdo->prepare("SELECT pj.*,o.status order_status,o.payment_status,o.provisioning_status,o.user_id,u.name customer_name,u.email,oi.description item_description,oi.reference item_reference FROM provisioning_jobs pj LEFT JOIN orders o ON o.id=pj.order_id LEFT JOIN users u ON u.id=o.user_id LEFT JOIN order_items oi ON oi.id=pj.item_id WHERE pj.id=?");$s->execute([$id]);$j=$s->fetch();if(!$j){http_response_code(404);exit('Job not found');}
// Stage 3: offline-only, CSRF-protected preflight; never invokes Pointer or mutates a job.
$pointerStage3 = null;
if ($_SERVER['REQUEST_METHOD']==='POST' && (string)($_POST['runner_action']??'')==='pointer_preflight') {
    if (!verify_csrf()) {
        $pointerStage3=['valid'=>false,'errors'=>['Security validation failed.'],'external_request'=>false,'live_allowed'=>false];
    } elseif (strtolower((string)($j['provider']??'')) !== 'pointer') {
        $pointerStage3=['valid'=>false,'errors'=>['Not a Pointer job.'],'external_request'=>false,'live_allowed'=>false];
    } else {
        require_once __DIR__.'/../includes/pointer-stage3-preflight.php';
        $map=['register_domain'=>'register_domain','renew_domain'=>'renew_domain','transfer_domain'=>'transfer_domain','update_nameservers'=>'update_nameservers'];
        $operation=$map[strtolower((string)$j['action'])]??'unsupported';
        $data=$_POST;
        // Domain comes from the immutable order item, never from browser input.
        $data['domain']=(string)$j['item_reference'];
        $pointerStage3=WnPointerStage3Preflight::check($operation,$data);
    }
}
// Stage 3B: explicit read-only provider availability preflight. Never changes a job/order/domain.
$pointerProviderPreflight = null;
if ($_SERVER['REQUEST_METHOD']==='POST' && (string)($_POST['runner_action']??'')==='pointer_provider_readonly') {
    if (!verify_csrf()) {
        $pointerProviderPreflight=['ok'=>false,'message'=>'Security validation failed.'];
    } elseif (strtolower((string)($j['provider']??''))!=='pointer' || strtolower((string)($j['action']??''))!=='register_domain' || strtolower((string)($j['mode']??''))!=='test') {
        $pointerProviderPreflight=['ok'=>false,'message'=>'Read-only preflight is restricted to Pointer TEST registration jobs.'];
    } else {
        $candidate=strtolower(trim((string)($j['item_reference']??'')));
        if (!preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$candidate)) {
            $pointerProviderPreflight=['ok'=>false,'message'=>'Invalid order domain.'];
        } else {
            try {
                [$readOk,$available,$readError]=pointer_exact_domain_availability($pdo,$candidate);
                $pointerProviderPreflight=$readOk
                    ? ['ok'=>true,'available'=>(bool)$available,'message'=>$available?'Pointer reports the domain AVAILABLE at check time.':'Pointer reports the domain NOT AVAILABLE at check time.']
                    : ['ok'=>false,'message'=>'Pointer read-only availability check failed. Check provider configuration and connectivity.'];
            } catch (Throwable $ignored) {
                $pointerProviderPreflight=['ok'=>false,'message'=>'Pointer read-only availability check could not complete.'];
            }
        }
    }
}
// Stage 3C: server-side order-to-registrant mapping preview. No provider calls or writes.
$pointerMapping = null;
if ($_SERVER['REQUEST_METHOD']==='POST' && (string)($_POST['runner_action']??'')==='pointer_mapping_preview') {
    if (!verify_csrf()) {
        $pointerMapping=['errors'=>['Security validation failed.']];
    } elseif (strtolower((string)($j['provider']??''))!=='pointer' || strtolower((string)($j['action']??''))!=='register_domain' || strtolower((string)($j['mode']??''))!=='test') {
        $pointerMapping=['errors'=>['Only Pointer TEST registration jobs support this preview.']];
    } else {
        require_once __DIR__.'/../includes/pointer-stage3c-mapping.php';
        $pointerMapping=WnPointerStage3CMapping::preview($pdo,$j);
    }
}
// Stage 3E: offline-only contact request preview. No Pointer call, no contact creation, no database mutation.
$pointerContactPreview = null;
if ($_SERVER['REQUEST_METHOD']==='POST' && (string)($_POST['runner_action']??'')==='pointer_contact_preview') {
    if (!verify_csrf()) {
        $pointerContactPreview=['valid'=>false,'errors'=>['Security validation failed.']];
    } else {
        require_once __DIR__.'/../includes/pointer-stage3e-contact.php';
        $pointerContactPreview=WnPointerStage3EContact::preview($pdo,$j);
    }
}

// Stage 3F: explicit contact-only execution; never calls registration or changes job status.
$pointerContactExecution=null;
if ($_SERVER['REQUEST_METHOD']==='POST' && (string)($_POST['runner_action']??'')==='pointer_contact_create') {
 try {
  if(!verify_csrf()) throw new RuntimeException('Security validation failed.');
  if((string)($_POST['confirm_text']??'')!=='CREATE CONTACT') throw new RuntimeException('Type CREATE CONTACT to confirm.');
  require_once __DIR__.'/../includes/pointer-stage3f-contact.php';
  throw new RuntimeException('Stage 3F.2: contact creation remains disabled until Pointer confirms request/response protocol and reconciliation.');
  audit($pdo,'pointer.contact.stage3f.attempt',(int)$_SESSION['uid'],['job_id'=>$id,'status'=>$pointerContactExecution['status']]);
 }catch(Throwable $e){$pointerContactExecution=['status'=>'blocked','note'=>$e->getMessage()];}
}
// Stage 3F.1: read-only database reconciliation; never sends a second request.
$pointerContactRecorded=null;
if (strtolower((string)($j['provider']??''))==='pointer' && strtolower((string)($j['action']??''))==='register_domain') {
 try {
  $st=$pdo->prepare('SELECT id,job_id,order_id,order_item_id,status,provider_code,contact_handle,verified_at,note,created_at,updated_at FROM pointer_contact_executions WHERE job_id=? LIMIT 1');
  $st->execute([$id]);
  $pointerContactRecorded=$st->fetch(PDO::FETCH_ASSOC) ?: null;
 } catch(Throwable $ignored) { $pointerContactRecorded=['status'=>'diagnostic_unavailable','note'=>'Contact execution database read failed.']; }
}
// Stage 3F.3: strictly offline protocol and execution inspection.
$pointerProtocolInspection=null;
if (strtolower((string)($j['provider']??''))==='pointer' && strtolower((string)($j['action']??''))==='register_domain' && strtolower((string)($j['mode']??''))==='test') {
 try { require_once __DIR__.'/../includes/pointer-stage3f-protocol.php'; $pointerProtocolInspection=WnPointerStage3FProtocol::inspect($pdo,$j); }
 catch(Throwable $ignored) {$pointerProtocolInspection=['error'=>'Protocol diagnostics unavailable; all external actions remain locked.'];}
}
// Pointer domain readiness: strictly read-only, no provider calls, no credentials exposed.
$pointerReadiness = null;
if (strtolower((string)($j['provider'] ?? '')) === 'pointer') {
    $domainReference = strtolower(trim((string)($j['item_reference'] ?? '')));
    $domainValid = (bool)preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $domainReference);
    $pointerReadiness = [
        'domain' => $domainReference,
        'domain_valid' => $domainValid,
        'operation' => (string)$j['action'],
        'test_mode' => strtolower((string)$j['mode']) === 'test',
        'requirements' => [
            'Validated registrant contact code (required for registration)',
            'Confirmed registration duration and domain-specific TLD rules',
            'Two approved nameservers',
            'Provider response/reference and authoritative expiry reconciliation',
            'Idempotency and uncertain-response recovery before retry',
        ],
    ];
}
$controlled=false && in_array($j['status'],['queued','failed'],true)&&$j['mode']==='test'&&strtolower((string)$j['provider'])==='whm'&&strtolower((string)$j['action'])==='create_account'&&in_array($j['payment_status'],['paid','test_paid'],true);
?><!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Provisioning Job #<?=$id?> | WebNexus</title><link rel="stylesheet" href="/assets/css/webnexus-v2.css?v=0.4.0-beta-r20.5.1"><style>.dangerbox{border:1px solid #8a5a12;background:#1a1408;border-radius:16px;padding:22px;margin-top:18px}.dangerbox h2{margin:.2rem 0 .5rem}.dangerbox input{width:220px;max-width:100%;padding:12px;border-radius:9px;border:1px solid #6b7280;background:#0b1420;color:#fff}.dangerbtn{display:inline-block;margin-top:12px;padding:12px 18px;border:0;border-radius:10px;background:#f59e0b;color:#08111c;font-weight:800;cursor:pointer}.warn{color:#fbbf24}</style><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body class="security-page">
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<header class="security-top"><img src="/assets/img/webnexus-logo-official.png"><a href="/admin/provisioning.php">← Provisioning Queue</a></header><main class="security-content beta-content"><div class="eyebrow"><span></span> PROVISIONING JOB · CONTROLLED TEST R20.5.1</div><h1>Job #<?=$id?></h1><p class="security-lead">Automatic LIVE provisioning remains locked. This page can either simulate the job or, for an eligible paid WHM job, make one explicit controlled external request.</p><?php if($msg):?><div class="<?=$good?'security-ok':'alert'?>"><?=e($msg)?></div><?php endif;?><section class="r13-status-grid"><article><small>STATUS</small><strong><?=e(ucwords($j['status']))?></strong></article><article><small>PROVIDER</small><strong><?=e(strtoupper($j['provider']))?></strong></article><article><small>ACTION</small><strong><?=e(ucwords(str_replace('_',' ',$j['action'])))?></strong></article><article><small>MODE</small><strong><?=e(strtoupper($j['mode']))?></strong></article></section><section class="r13-two"><article class="panel"><div class="engine-head"><div><small>COMMERCIAL LINK</small><h2>Order #<?=(int)$j['order_id']?></h2></div></div><div class="r13-customer"><strong><?=e($j['customer_name']??'—')?></strong><span><?=e($j['email']??'')?></span><span><?=e($j['item_description']??'—')?></span><span><?=e($j['item_reference']??'')?></span></div></article><article class="panel"><div class="engine-head"><div><small>EXECUTION</small><h2>Controlled Runner</h2></div></div><div class="r13-fin"><span>Attempts <b><?=(int)$j['attempts']?></b></span><span>Started <b><?=e($j['started_at']??'—')?></b></span><span>Finished <b><?=e($j['finished_at']??'—')?></b></span><span>Automatic LIVE <b>LOCKED</b></span></div></article></section><?php if($j['status']==='queued'):?><section class="panel"><div class="engine-head"><div><small>SAFE SIMULATION</small><h2>No external request</h2></div></div><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="runner_action" value="simulate"><button class="primary" type="submit">Simulate provisioning job →</button></form></section><?php endif;?><?php if($pointerReadiness !== null):?><section class="panel" style="margin-top:18px"><div class="engine-head"><div><small>POINTER CONNECTOR · READ-ONLY READINESS</small><h2>LIVE domain registration is NOT enabled</h2></div></div><p>Domain: <strong><?=e($pointerReadiness['domain'])?></strong> · Format: <strong><?=$pointerReadiness['domain_valid']?'VALID':'INVALID'?></strong></p><p>Operation: <strong><?=e($pointerReadiness['operation'])?></strong> · Job mode: <strong><?=e(strtoupper((string)$j['mode']))?></strong></p><p>Provider-side execution requires verified registrant contact, nameservers, duration, response reconciliation and safe retry handling. No Pointer API call is available from this screen.</p><p style="color:#fbbf24"><strong>BLOCKED:</strong> A successful TEST simulation must never be treated as a registered domain.</p></section><?php endif;?><?php if($pointerReadiness !== null):?><section class="panel" style="margin-top:18px"><div class="engine-head"><div><small>POINTER · STAGE 3B SECURE PROVIDER PREFLIGHT</small><h2>Read-only Pointer availability check</h2></div></div><p>This explicitly checks current availability using the existing server-side Pointer integration. Credentials are never entered or shown here. No registration, payment, contact creation, order update or provisioning change is performed.</p><?php if($pointerProviderPreflight!==null):?><div class="<?=($pointerProviderPreflight['ok']??false)?'security-ok':'alert'?>"><?=e($pointerProviderPreflight['message'])?></div><?php endif;?><p><strong>Domain:</strong> <?=e((string)$j['item_reference'])?> · <strong>LIVE execution:</strong> LOCKED</p><p class="warn">Availability alone does not verify contact ownership, nameservers, TLD policy, payment, price or permission to register. A negative result is not evidence of ownership. Do not use this to authorize LIVE provisioning.</p><?php if(strtolower((string)$j['action'])==='register_domain' && strtolower((string)$j['mode'])==='test'):?><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="runner_action" value="pointer_provider_readonly"><button class="primary" type="submit">Check Pointer availability (read-only) →</button></form><?php endif;?></section><?php endif;?><?php if($pointerReadiness !== null):?><section class="panel" style="margin-top:18px"><div class="engine-head"><div><small>POINTER · STAGE 3C REGISTRANT MAPPING</small><h2>Order-derived registration preview — NO SEND</h2></div></div><p>Uses the linked customer profile and order item. Missing data is explicitly blocked. This is NOT an API-ready Pointer request, and it never calls the provider or writes to the database.</p><?php if($pointerMapping!==null):?><div class="<?=empty($pointerMapping['errors'])?'security-ok':'alert'?>"><?=empty($pointerMapping['errors'])?'Source mapping complete; provider-specific validation remains required.':'BLOCKED — '.e(implode(' | ',$pointerMapping['errors']))?></div><pre style="white-space:pre-wrap;overflow-wrap:anywhere;background:#081522;border-radius:10px;padding:16px;color:#d9e7f5"><?=e(json_encode($pointerMapping['preview']??[],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))?></pre><?php endif;?><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="runner_action" value="pointer_mapping_preview"><button class="primary" type="submit">Preview order registrant mapping →</button></form><p class="warn">Nameservers and registrant are sourced from the immutable checkout snapshot. Pointer contact handle is not collected from customers and is never invented. LIVE execution: LOCKED.</p></section><?php endif;?><?php if($pointerReadiness !== null && strtolower((string)$j['action'])==='register_domain' && strtolower((string)$j['mode'])==='test'):?><section class="panel" style="margin-top:18px"><div class="engine-head"><div><small>POINTER · STAGE 3E CONTACT · OFFLINE ONLY</small><h2>Registrant contact XML preview — NO SEND</h2></div></div><p>Builds the contact-domain/create payload from the immutable order snapshot. Does not contact Pointer, create a contact, store a handle, or authorize LIVE registration. Missing province/region and unverified phone formats are blocked, never invented.</p><?php if($pointerContactPreview!==null):?><div class="<?=!empty($pointerContactPreview['valid'])?'security-ok':'alert'?>"><?=!empty($pointerContactPreview['valid'])?'Contact payload format ready for review — NOT SENT.':'BLOCKED — '.e(implode(' | ',$pointerContactPreview['errors']??[]))?></div><?php if(!empty($pointerContactPreview['xml'])):?><pre style="white-space:pre-wrap;overflow-wrap:anywhere;background:#081522;border-radius:10px;padding:16px;color:#d9e7f5"><?=e($pointerContactPreview['xml'])?></pre><?php endif;?><?php endif;?><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="runner_action" value="pointer_contact_preview"><button class="primary" type="submit">Preview Pointer contact XML (offline) →</button></form><p class="warn">LIVE contact creation: LOCKED. This stage never calls the provider or writes to the database.</p></section><?php endif;?><?php if($pointerReadiness !== null):?><section class="panel" style="margin-top:18px"><div class="engine-head"><div><small>POINTER · STAGE 3 OFFLINE PREFLIGHT</small><h2>Validate inputs — LIVE remains disabled</h2></div></div><p>Checks input formatting only. No provider calls, payments, database writes or job status changes. Never enter a real transfer code on this page until secure secret handling is implemented.</p><?php if($pointerStage3!==null):?><div class="<?=($pointerStage3['valid']??false)?'security-ok':'alert'?>"><?php if($pointerStage3['valid']??false):?>Format checks passed. This does NOT authorize a LIVE request.<?php else:?>Preflight blocked: <?=e(implode(' | ',$pointerStage3['errors']??[]))?><?php endif;?></div><?php endif;?><form method="post" autocomplete="off"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="runner_action" value="pointer_preflight"><p>Domain: <strong><?=e((string)$j['item_reference'])?></strong> (fixed from order)</p><label>Duration (years) <input name="years" type="number" min="1" max="10" value="2" style="max-width:90px"></label> <label>NS1 <input name="ns1" placeholder="ns1.example.com"></label> <label>NS2 <input name="ns2" placeholder="ns2.example.com"></label> <label>Existing Pointer contact code <input name="registrant" placeholder="contact code"></label><p><button class="primary" type="submit">Run offline preflight →</button></p></form><p class="warn">No LIVE execution button is installed. Transfer and renewal must additionally pass provider-side reconciliation before activation.</p></section><?php endif;?><?php if($controlled):?><section class="dangerbox"><small class="warn">CONTROLLED EXTERNAL TEST</small><h2>Create one real cPanel account in WHM</h2><p>This sends <b>one real createacct request</b> for <b><?=e($j['item_reference'])?></b>. The package is resolved from the paid order. The generated cPanel password is never written to logs or the database. Automatic provisioning remains disabled after this test.</p><p>Type <b>CREATE</b> to unlock this one request. Failed TEST jobs can be retried safely after correcting the WHM package mapping.</p><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="runner_action" value="controlled_whm"><input name="confirm_text" autocomplete="off" placeholder="CREATE" required><br><button class="dangerbtn" type="submit">Execute controlled WHM test →</button></form></section><?php elseif($j['status']==='succeeded'):?><section class="panel"><span class="r13-complete">Provisioning job completed.</span></section><?php endif;?></main>
<?php if($pointerProtocolInspection!==null): ?>
<style>
.wn-diag{max-width:1120px;margin:24px auto 60px;padding:0 18px;color:#e5effb;font-family:inherit}
.wn-diag *{box-sizing:border-box}.wn-diag-head{padding:25px 28px;border:1px solid #29475c;background:linear-gradient(130deg,#0b2537,#0c1726);border-radius:18px}
.wn-diag small{color:#6bd9ee;font-size:11px;font-weight:800;letter-spacing:1.3px}.wn-diag h2{font-size:25px;margin:8px 0}.wn-diag p{line-height:1.6;color:#b8c8d8}
.wn-diag-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;margin:17px 0}
.wn-diag-stat,.wn-diag-panel{background:#0b1928;border:1px solid #244053;border-radius:13px;padding:18px}
.wn-diag-stat span{display:block;font-size:11px;color:#9eb7c8;margin-bottom:8px}.wn-diag-stat strong{font-size:15px;overflow-wrap:anywhere}
.wn-diag details{margin-top:12px;background:#0b1928;border:1px solid #244053;border-radius:12px;padding:18px}
.wn-diag summary{font-weight:750;cursor:pointer;font-size:16px}.wn-diag dl{margin:18px 0 0}.wn-diag dl div{display:flex;gap:12px;justify-content:space-between;padding:10px 0;border-bottom:1px solid #223547}.wn-diag dt{color:#aac0d2}.wn-diag dd{margin:0;text-align:right;font-weight:650;overflow-wrap:anywhere}
.wn-diag .wn-hold{color:#ffca72}.wn-diag .wn-good{color:#83e2c2}.wn-diag ul{line-height:1.9;color:#c0d1df;padding-left:20px}
@media(max-width:650px){.wn-diag dl div{display:block}.wn-diag dd{text-align:left;margin-top:4px}.wn-diag-head{padding:18px}}
</style>
<section class="wn-diag" aria-label="Pointer contact diagnostics">
 <div class="wn-diag-head"><small>POINTER · STAGE 3F.6 · R20.37.9</small><h2>Provider Verification &amp; Controlled Recovery</h2>
 <p>Local evidence only. Remote contact lookup is not available until an authenticated, read-only operation is documented and validated. No API requests or database changes occur in this dashboard.</p>
 <strong class="wn-hold">HOLD — Evidence not verified · Recovery NOT AUTHORIZED · Retry LOCKED · Registration LOCKED</strong></div>
 <div class="wn-diag-stats">
  <div class="wn-diag-stat"><span>EXECUTION</span><strong>#<?= (int)($pointerContactRecorded['id']??0) ?></strong></div>
  <div class="wn-diag-stat"><span>LOCAL STATUS</span><strong><?=e((string)($pointerContactRecorded['status']??'not recorded'))?></strong></div>
  <div class="wn-diag-stat"><span>PROVIDER CODE</span><strong><?=e((string)($pointerContactRecorded['provider_code']??'—'))?> · UNVERIFIED</strong></div>
  <div class="wn-diag-stat"><span>REMOTE CONTACT</span><strong class="wn-hold">UNKNOWN</strong></div>
 </div>
 <details open><summary>01 · Execution &amp; response evidence</summary><dl>
 <div><dt>Contact handle</dt><dd><?=e((string)($pointerContactRecorded['contact_handle']??'Not verified'))?></dd></div>
 <div><dt>Verified at</dt><dd><?=e((string)($pointerContactRecorded['verified_at']??'—'))?></dd></div>
 <div><dt>Created</dt><dd><?=e((string)($pointerContactRecorded['created_at']??'—'))?></dd></div>
 <div><dt>Updated</dt><dd><?=e((string)($pointerContactRecorded['updated_at']??'—'))?></dd></div>
 <div><dt>Historical response XML</dt><dd>NOT CAPTURED — cannot reconstruct</dd></div>
 <div><dt>Provider code 103</dt><dd>Meaning not independently verified</dd></div>
 </dl><p><?=e((string)($pointerContactRecorded['note']??'No execution record available.'))?></p></details>
 <details><summary>02 · Protocol readiness</summary>
 <?php if(isset($pointerProtocolInspection['error'])): ?><p class="wn-hold"><?=e($pointerProtocolInspection['error'])?></p><?php else: ?>
 <dl><?php foreach(($pointerProtocolInspection['flags']??[]) as $label=>$value): ?><div><dt><?=e((string)$label)?></dt><dd><?= $value?'PRESENT — NOT VERIFIED':'NOT VERIFIED / UNAVAILABLE' ?></dd></div><?php endforeach; ?></dl>
 <p><?=e((string)($pointerProtocolInspection['checksum_note']??''))?></p><?php endif; ?></details>
 <details><summary>03 · Safe XML handling</summary>
 <?php require_once __DIR__.'/../includes/pointer-stage3f4-response.php'; ?>
 <dl><?php foreach(WnPointerStage3F4Response::capabilities() as $label=>$value): ?><div><dt><?=e((string)$label)?></dt><dd><?=e((string)$value)?></dd></div><?php endforeach; ?></dl></details>
 <details open><summary>04 · Recovery authorization gates (read-only)</summary>
 <dl>
 <div><dt>Historical provider response</dt><dd class="wn-hold">MISSING — original XML was not retained</dd></div>
 <div><dt>Code 103 documented meaning</dt><dd class="wn-hold">NOT VERIFIED</dd></div>
 <div><dt>Remote contact existence</dt><dd class="wn-hold">UNKNOWN — do not infer absence</dd></div>
 <div><dt>Authenticated lookup operation</dt><dd class="wn-hold">NOT VERIFIED</dd></div>
 <div><dt>Contact identity / handle match</dt><dd class="wn-hold">NOT VERIFIED</dd></div>
 <div><dt>Administrator-approved reconciliation</dt><dd class="wn-hold">NOT IMPLEMENTED</dd></div>
 <div><dt>Recovery decision</dt><dd class="wn-hold">HOLD — NO RETRY</dd></div>
 </dl>
 <p>This release intentionally provides no manual verification toggle, no retry override and no provider request. The execution record remains unchanged. A verified provider response or authenticated lookup must precede any future state transition.</p>
 </details>
 <details><summary>05 · Evidence request to Pointer support</summary>
 <p>For execution #<?= (int)($pointerContactRecorded['id']??0) ?>, ask Pointer support to confirm the documented meaning of contact creation response code <strong><?=e((string)($pointerContactRecorded['provider_code']??'unknown'))?></strong>, whether the attempted operation created a contact, and the supported authenticated read-only contact lookup method and response schema. Share no passwords, session keys or personal data in screenshots.</p>
 <p>Record any official response outside this dashboard until an audited evidence-storage workflow is implemented. A support statement alone does not automatically mark a contact verified.</p>
 </details>
 <details open><summary>06 · Provider reconciliation checklist</summary>
 <ul><li>Obtain official Pointer documentation for contact creation and code 103.</li>
 <li>Confirm whether execution #<?= (int)($pointerContactRecorded['id']??0) ?> created any remote contact, through Pointer support or documented lookup.</li>
 <li>Validate the authenticated read-only contact lookup endpoint, checksum and response schema.</li>
 <li>Verify returned handle belongs to the intended registrant without exposing personal data in the dashboard.</li>
 <li>Only then design an audited, administrator-approved state transition. No retry until remote absence is established.</li></ul>
 <p class="wn-hold"><strong>NO SEND · NO RETRY · NO REGISTRATION.</strong> Do not enter credentials, session keys or personal contact details here.</p></details>
</section>
<?php endif; ?>
<script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>

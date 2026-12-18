<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/revolut-webhook-lease.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
$action=(string)($_POST['action']??'');
if ($action!=='') {
 header('Content-Type: application/json; charset=utf-8');
 if (!verify_csrf()) { http_response_code(403);echo json_encode(['ok'=>false,'error'=>'csrf']);exit; }
 $run=(string)($_POST['run']??'');
 if (!preg_match('/^[a-f0-9]{32}$/D',$run)) {http_response_code(400);echo json_encode(['ok'=>false,'error'=>'run']);exit;}
 if ($action==='setup') {
  if (!empty($_SESSION['wn_parallel_run'])) {echo json_encode(['ok'=>false,'error'=>'existing_run_cleanup_required']);exit;}
  $fp=hash('sha256','wn-parallel-'.bin2hex(random_bytes(32)));
  try {
   $q=$pdo->prepare("INSERT INTO wn_revolut_webhook_events(environment,event_fingerprint,event_type,provider_order_id,processing_status) VALUES ('sandbox',:fp,'ORDER_COMPLETED',:pid,'received')");
   $q->execute([':fp'=>$fp,':pid'=>'synthetic-'.bin2hex(random_bytes(12))]);
   $id=(int)$pdo->lastInsertId();
   $_SESSION['wn_parallel_run']=['run'=>$run,'id'=>$id,'fp'=>$fp,'started'=>time()];
   echo json_encode(['ok'=>true,'id'=>$id]);
  } catch(Throwable $e) {echo json_encode(['ok'=>false,'error'=>'setup_failed']);}
  exit;
 }
 $entry=$_SESSION['wn_parallel_run']??null;
 if (!is_array($entry)||!hash_equals((string)$entry['run'],$run)) {echo json_encode(['ok'=>false,'error'=>'no_matching_run']);exit;}
 $id=(int)$entry['id'];$fp=(string)$entry['fp'];
 if ($action==='worker') {
  // Release PHP session lock before issuing competing DB operations.
  session_write_close();
  $start=microtime(true);
  try {$r=WnRevolutWebhookLease::acquire($pdo,$id);$end=microtime(true);
   echo json_encode(['ok'=>true,'acquired'=>($r['ok']??false)===true && ($r['status']??'')==='leased','status'=>(string)($r['status']??'unknown'),'start'=>$start,'end'=>$end]);
  }catch(Throwable $e){echo json_encode(['ok'=>false,'error'=>'worker_failed']);}
  exit;
 }
 if ($action==='finish') {
  try {
   $q=$pdo->prepare('SELECT processing_status,lease_attempts,CASE WHEN lease_token IS NULL THEN 0 ELSE 1 END AS has_token FROM wn_revolut_webhook_events WHERE id=:id AND environment=\'sandbox\' AND event_fingerprint=:fp');
   $q->execute([':id'=>$id,':fp'=>$fp]);$row=$q->fetch(PDO::FETCH_ASSOC);
   $d=$pdo->prepare("DELETE FROM wn_revolut_webhook_events WHERE id=:id AND environment='sandbox' AND event_fingerprint=:fp");
   $d->execute([':id'=>$id,':fp'=>$fp]);
   $v=$pdo->prepare('SELECT COUNT(*) FROM wn_revolut_webhook_events WHERE id=:id OR (environment=\'sandbox\' AND event_fingerprint=:fp)');
   $v->execute([':id'=>$id,':fp'=>$fp]);$clean=$d->rowCount()===1 && (int)$v->fetchColumn()===0;
   if($clean)unset($_SESSION['wn_parallel_run']);
   echo json_encode(['ok'=>true,'row'=>$row,'cleanup'=>$clean?'PASS':'WARNING']);
  }catch(Throwable $e){echo json_encode(['ok'=>false,'error'=>'cleanup_unverified','cleanup'=>'WARNING']);}
  exit;
 }
 http_response_code(400);echo json_encode(['ok'=>false,'error'=>'unknown_action']);exit;
}
header('Content-Type: text/html; charset=utf-8');
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus parallel workers test</title><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"><style>body{margin:0;font:16px system-ui}.wn-parallel-main{max-width:850px;margin:45px auto;padding:0 18px}pre{white-space:pre-wrap;background:#f3f5f8;padding:18px;border-radius:8px}button{padding:12px 20px}</style></head><body><?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?><main class="wn-parallel-main"><h2>WebNexus — Parallel PHP worker attempts (Sandbox)</h2><p>One synthetic event; two parallel HTTP requests. No Revolut API, payments, orders or provisioning. Run once and report all output. If cleanup fails, do not retry.</p><button id="run">Run once</button><pre id="output">Ready</pre><input type="hidden" id="csrf" value="<?=htmlspecialchars(csrf(),ENT_QUOTES)?>"><script src="revolut-parallel-workers.js"></script></main></body></html>

<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
require_auth();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
if(!admin()){http_response_code(403);echo json_encode(['ok'=>false]);exit;}
$stats=['customers'=>0,'orders'=>0,'provisioning'=>0,'attention'=>0];
try{$stats['customers']=(int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='client'")->fetchColumn();}catch(Throwable $e){}
try{$stats['orders']=(int)$pdo->query("SELECT COUNT(*) FROM orders")->fetchColumn();}catch(Throwable $e){}
try{$stats['provisioning']=(int)$pdo->query("SELECT COUNT(*) FROM provisioning_jobs WHERE status IN ('queued','running','failed')")->fetchColumn();}catch(Throwable $e){}
try{$stats['attention']=(int)$pdo->query("SELECT COUNT(*) FROM portal_notifications WHERE is_read=0")->fetchColumn();}catch(Throwable $e){}
try{$c=whm_capacity_snapshot($pdo);}catch(Throwable $e){$c=['ok'=>false];}
$out=['ok'=>true,'stats'=>$stats,'capacity'=>null,'ts'=>gmdate('c')];
if(!empty($c['ok'])){$out['capacity']=['active'=>(int)$c['active'],'disk_used_gb'=>round(((float)$c['disk_used_mb'])/1024,2),'disk_allocated_gb'=>round(((float)$c['disk_allocated_mb'])/1024,2),'bandwidth_gb'=>$c['bandwidth_used_mb']===null?null:round(((float)$c['bandwidth_used_mb'])/1024,2),'starter'=>(int)$c['plans']['starter'],'business'=>(int)$c['plans']['business'],'pro'=>(int)$c['plans']['pro']];}
echo json_encode($out,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);

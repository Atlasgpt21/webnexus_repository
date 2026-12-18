<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require __DIR__.'/includes/hpf_service.php';
require_auth();
header('Content-Type: application/json; charset=utf-8');
if(!admin()){http_response_code(403);echo json_encode(['ok'=>false,'error'=>'Forbidden']);exit;}
if(!verify_csrf()){http_response_code(419);echo json_encode(['ok'=>false,'error'=>'Invalid CSRF token']);exit;}
hpf_ensure_schema($pdo);
$id=(int)($_POST['id']??0);
$q=$pdo->prepare("SELECT id,slug,site_status,provisioning_status FROM hpf_clubs WHERE id=?");$q->execute([$id]);$c=$q->fetch();
if(!$c){http_response_code(404);echo json_encode(['ok'=>false,'error'=>'Club not found']);exit;}
$host=$c['slug'].'.hpf.gr';
$check=hpf_mark_public_ready($pdo,$id,$host);
$q=$pdo->prepare("SELECT site_status,provisioning_status FROM hpf_clubs WHERE id=?");$q->execute([$id]);$state=$q->fetch();
echo json_encode(['ok'=>true,'public_ready'=>$check['ok'],'http_status'=>$check['status'],'detail'=>$check['error'],'site_status'=>$state['site_status'],'provisioning_status'=>$state['provisioning_status']],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);

<?php
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if(!admin()){http_response_code(403);exit('Forbidden');}
if($_SERVER['REQUEST_METHOD']!=='POST'||!verify_csrf()){http_response_code(400);exit('Bad request');}
$id=(int)($_POST['id']??0);
try{
    if($id>0){$s=$pdo->prepare('UPDATE portal_notifications SET is_read=1,read_at=NOW() WHERE id=?');$s->execute([$id]);}
    else{$pdo->exec('UPDATE portal_notifications SET is_read=1,read_at=NOW() WHERE is_read=0');}
}catch(Throwable $e){http_response_code(500);exit('Could not update notification.');}
if(str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT']??'')),'application/json')){header('Content-Type: application/json');echo json_encode(['ok'=>true]);exit;}
header('Location: /admin/notifications.php');

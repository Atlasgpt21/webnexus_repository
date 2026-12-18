<?php
require __DIR__.'/../includes/bootstrap.php';require_auth();if(!admin()){http_response_code(403);exit('Forbidden');}
$id=(int)($_GET['id']??0);$target='/admin/notifications.php';
if($id>0){$s=$pdo->prepare('SELECT link_url FROM portal_notifications WHERE id=? LIMIT 1');$s->execute([$id]);$r=$s->fetch();if($r){$pdo->prepare('UPDATE portal_notifications SET is_read=1,read_at=COALESCE(read_at,NOW()) WHERE id=?')->execute([$id]);$candidate=(string)($r['link_url']??'');if($candidate!==''&&str_starts_with($candidate,'/')&&!str_starts_with($candidate,'//'))$target=$candidate;}}
header('Location: '.$target);exit;

<?php
require __DIR__.'/../includes/bootstrap.php';require_auth();if(!admin()){http_response_code(403);exit('Forbidden');}if($_SERVER['REQUEST_METHOD']!=='POST'||!verify_csrf()){http_response_code(400);exit('Invalid request.');}
$key=preg_replace('/[^a-z]/','',(string)($_POST['box']??''));$uid=(int)($_POST['uid']??0);$action=(string)($_POST['action']??'');$folder=(string)($_POST['folder']??'INBOX');if(!wn_mail_account($pdo,$key)||!$uid){http_response_code(404);exit('Message not found.');}
try{wn_mail_action($pdo,$key,$uid,$action,$folder);audit($pdo,'mail.'.$action,(int)$_SESSION['uid'],['mailbox'=>$key,'uid'=>$uid]);}catch(Throwable $e){$_SESSION['mail_flash']=$e->getMessage();}
if(in_array($action,['trash','archive'],true))header('Location: /admin/mail.php?box='.urlencode($key));else header('Location: /admin/mail-message.php?box='.urlencode($key).'&uid='.$uid.'&folder='.urlencode($folder));exit;

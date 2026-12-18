<?php
require __DIR__.'/../includes/bootstrap.php';
require_auth();
header('Content-Type: application/json; charset=utf-8');
if(!admin()){http_response_code(403);echo json_encode(['ok'=>false]);exit;}
$key=preg_replace('/[^a-z]/','',(string)($_GET['box']??'all'));
$accounts=array_values(array_filter(wn_mail_accounts($pdo),fn($a)=>(int)$a['enabled']===1));
$allowed=array_column($accounts,'mailbox_key');if($key!=='all'&&!in_array($key,$allowed,true))$key='all';
$out=['ok'=>true,'box'=>$key,'counts'=>[],'total'=>0,'rows'=>[],'notifications'=>0];
try{
 foreach($accounts as $a){$mk=$a['mailbox_key'];$out['counts'][$mk]=wn_mail_unread_count($pdo,$mk);$out['total']+=$out['counts'][$mk];}
 $rows=[];
 if($key==='all'){
  foreach($accounts as $a){if(!wn_mail_ready($pdo,$a['mailbox_key']))continue;foreach(wn_mail_list($pdo,$a['mailbox_key'],20) as $r){$r['mailbox_key']=$a['mailbox_key'];$r['mailbox_email']=$a['email'];$rows[]=$r;}}
  usort($rows,fn($a,$b)=>strtotime($b['date'])<=>strtotime($a['date']));$rows=array_slice($rows,0,50);
 } else { $a=wn_mail_account($pdo,$key);if($a&&wn_mail_ready($pdo,$key)){foreach(wn_mail_list($pdo,$key,50) as $r){$r['mailbox_key']=$key;$r['mailbox_email']=$a['email'];$rows[]=$r;}} }
 foreach($rows as $r){$out['rows'][]=['uid'=>(int)$r['uid'],'mailbox_key'=>(string)$r['mailbox_key'],'mailbox_email'=>(string)($r['mailbox_email']??''),'from'=>(string)$r['from'],'from_email'=>(string)$r['from_email'],'subject'=>(string)$r['subject'],'date'=>(string)$r['date'],'unread'=>(bool)$r['unread']];}
 try{$out['notifications']=(int)$pdo->query('SELECT COUNT(*) FROM portal_notifications WHERE is_read=0')->fetchColumn();}catch(Throwable $e){}
}catch(Throwable $e){$out=['ok'=>false,'error'=>'Mail refresh temporarily unavailable.'];}
echo json_encode($out,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);

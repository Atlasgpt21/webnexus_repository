<?php
declare(strict_types=1);
require __DIR__.'/../../includes/bootstrap.php';
require_auth();if(!admin()){http_response_code(403);exit('Forbidden');}
header('Content-Type: application/json; charset=utf-8');
$vat=trim((string)($_GET['vat']??''));
if($vat===''){http_response_code(400);echo json_encode(['error'=>'Θα πρέπει να δώσετε ΑΦΜ.']);exit;}
try{
  $res=wn_aade_lookup($pdo,$vat);
  if(!$res[0]){http_response_code(404);echo json_encode(['error'=>$res[2]??'Δεν βρέθηκε στην ΑΑΔΕ.']);exit;}
  echo json_encode(['ok'=>true,'name'=>$res[1]['name']??'','company'=>$res[1]['company_name']??'','address'=>$res[1]['address']??'','city'=>$res[1]['city']??'','zip'=>$res[1]['zip']??'','country'=>$res[1]['country']??'GR','phone'=>$res[1]['phone']??'']);
}catch(Throwable $e){http_response_code(500);echo json_encode(['error'=>$e->getMessage()]);}
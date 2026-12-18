<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/iphost-create-outcome-guard.php';
// Read-only status viewer; require the same admin access as the existing order-sync page.
require_auth(); if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$item=filter_input(INPUT_GET,'item_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if (!$item) {http_response_code(400);echo json_encode(['error'=>'item_id required']);exit;}
try {
  $record=WnIphostCreateOutcomeGuard::inspect($pdo,(int)$item);
  echo json_encode(['create_attempt'=>$record,'note'=>'Read only. No IPHOST Create and no registration confirmation.'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
} catch(Throwable $e){http_response_code(500);echo json_encode(['error'=>'Status unavailable']);}

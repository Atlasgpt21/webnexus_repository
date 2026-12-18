<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/pointer-revolut-preflight.php';
$checks=WnPointerRevolutPreflight::inspect($pdo);
echo json_encode(['mode'=>'read_only','checks'=>$checks],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
exit(in_array(false,array_column($checks,'ok'),true)?1:0);

<?php
declare(strict_types=1);
if (!defined('WN_FIXTURE_RUNNER') || WN_FIXTURE_RUNNER !== true) exit;
final class WnR2H5ProductionVerifier {
 public static array $fixture=[];
 public static function retrieve(string $id): array {
  $e=self::$fixture;
  if (!$e) return ['ok'=>false,'reason'=>'no_fixture'];
  return ['ok'=>true,'evidence'=>$e];
 }
}

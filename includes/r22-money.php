<?php
declare(strict_types=1);
/** Pure calculations: never round via floats when comparing payment-provider minor units. */
final class WnR22Money {
 public static function minor(string $decimal): int {
  if (!preg_match('/^(0|[1-9][0-9]{0,11})(?:\.([0-9]{1,2}))?$/', $decimal, $m)) throw new InvalidArgumentException('Invalid amount');
  return ((int)$m[1])*100 + (int)str_pad($m[2]??'',2,'0');
 }
 public static function format(int $minor): string { return sprintf('%s%d,%02d €', $minor<0?'-':'', intdiv(abs($minor),100), abs($minor)%100); }
 public static function settle(int $gross,int $fee,int $refund): int {
  if($gross<0||$fee<0||$refund<0||$refund>$gross) throw new InvalidArgumentException('Invalid settlement components');
  return $gross-$fee-$refund;
 }
}

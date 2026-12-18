<?php
declare(strict_types=1);
require_once __DIR__.'/r22-production-secret.php';
/** Restricted Merchant API webhook administration. No payment or refund calls. */
final class WnR22WebhookManager {
 private const API='https://merchant.revolut.com/api/webhooks';
 private const VERSION='2026-03-12';
 public static function key(): ?string {
  return WnR22ProductionSecret::read();
 }
 public static function call(string $method,?array $payload=null): array {
  return self::request($method,$payload);
 }
 public static function retrieve(string $id): array {
  if (!preg_match('/^[A-Za-z0-9_-]{1,190}$/D',$id)) return ['ok'=>false,'error'=>'Invalid webhook ID'];
  return self::request('GET',null,$id);
 }
 private static function request(string $method,?array $payload=null,?string $id=null): array {
  $key=self::key(); if ($key===null) return ['ok'=>false,'error'=>'Production API key missing'];
  if (!function_exists('curl_init')) return ['ok'=>false,'error'=>'cURL unavailable'];
  if (!in_array($method,['GET','POST'],true)) return ['ok'=>false,'error'=>'Unsupported method'];
  $h=['Authorization: Bearer '.$key,'Revolut-Api-Version: '.self::VERSION,'Accept: application/json'];
  if($method==='POST') $h[]='Content-Type: application/json';
  $ch=curl_init(self::API.($id===null?'':'/'.rawurlencode($id)));
  curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>$h]);
  if($method==='POST') curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($payload,JSON_THROW_ON_ERROR)]);
  $raw=curl_exec($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
  if(!is_string($raw)) return ['ok'=>false,'error'=>'Connection failed','http'=>$http];
  $json=json_decode($raw,true);
  if($http<200||$http>=300||!is_array($json)) return ['ok'=>false,'error'=>'Revolut API rejected request','http'=>$http];
  return ['ok'=>true,'data'=>$json,'http'=>$http];
 }
}

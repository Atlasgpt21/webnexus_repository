<?php
declare(strict_types=1);
/** R20.37.7 — Safe, offline response inspection. Never stores or sends raw XML. */
final class WnPointerStage3F4Response {
 public static function inspect(string $xml): array {
  if(strlen($xml)>65536) return ['ok'=>false,'reason'=>'Response exceeds 64 KiB limit'];
  if(preg_match('/<!DOCTYPE|<!ENTITY/i',$xml)) return ['ok'=>false,'reason'=>'DTD/entities rejected'];
  if(!class_exists('DOMDocument')) return ['ok'=>false,'reason'=>'XML parser unavailable'];
  $dom=new DOMDocument();
  $old=libxml_use_internal_errors(true);
  try {$ok=$dom->loadXML($xml,LIBXML_NONET|LIBXML_NOBLANKS);}
  finally {libxml_clear_errors();libxml_use_internal_errors($old);}
  if(!$ok) return ['ok'=>false,'reason'=>'Invalid XML'];
  $root=$dom->documentElement;
  return ['ok'=>true,'root'=>$root?->localName??'unknown','bytes'=>strlen($xml),
    'sha256'=>hash('sha256',$xml),'provider_code'=>'UNVERIFIED',
    'handle'=>'NOT VERIFIED','note'=>'No field extraction until Pointer schema is confirmed'];
 }
 public static function capabilities():array {return [
  'Raw response storage'=>'DISABLED — privacy and protocol review pending',
  'XML parser'=>'DTD/ENTITY rejected; network disabled; size limited',
  'Response fingerprint'=>'SHA-256 helper available for future controlled capture',
  'Provider code 103'=>'UNVERIFIED — cannot infer contact existence',
  'Remote lookup'=>'DISABLED — official endpoint not verified',
  'Contact retry'=>'LOCKED', 'Domain registration'=>'LOCKED'];}
}

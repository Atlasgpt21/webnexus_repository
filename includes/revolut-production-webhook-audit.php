<?php
declare(strict_types=1);
/** Signed Production webhook audit only. Never settles orders. */
final class WnRevolutProductionWebhookAudit {
 public static function enabled(): bool {
  $env=getenv('WN_REVOLUT_PRODUCTION_WEBHOOK_AUDIT_ENABLED');
  if ($env!==false && $env!=='') return $env==='yes';
  $root=realpath(dirname(__DIR__));
  if ($root===false || basename(dirname($root))!=='public_html') return false;
  $publicHtml=dirname($root);
  $dir=realpath(dirname($publicHtml).'/webnexus_private/revolut');
  if ($dir===false) return false;
  if ($dir===$publicHtml || str_starts_with($dir,$publicHtml.DIRECTORY_SEPARATOR)) {
   error_log('WN LIVE audit switch directory must be outside public_html.');
   return false;
  }
  $file=realpath($dir.'/production-audit-receiver-switch.php');
  if ($file===false) return false;
  if (dirname($file)!==$dir || !is_file($file) || !is_readable($file)) {
   error_log('WN LIVE audit switch file is not a readable private file.');
   return false;
  }
  try { $settings=require $file; }
  catch (Throwable $e) {
   error_log('WN LIVE audit switch could not be loaded: '.get_class($e));
   return false;
  }
  if (!is_array($settings) || !is_bool($settings['audit_enabled']??null)) {
   error_log('WN LIVE audit switch must contain a boolean audit_enabled value.');
   return false;
  }
  return $settings['audit_enabled'];
 }
 public static function signingSecret(): ?string {
  $v=getenv('WN_REVOLUT_PRODUCTION_WEBHOOK_SIGNING_SECRET');
  if ($v!==false && $v!=='') {
   if (strlen(trim($v))>=16) return trim($v);
   error_log('WN LIVE signing secret environment value is invalid.');
   return null;
  }
  $dir=self::signingSecretDirectory();
  if ($dir===null) return null;
  $file=realpath($dir.'/production-webhook-signing-secret.php');
  if ($file===false) return null;
  if (dirname($file)!==$dir || !is_file($file) || !is_readable($file)) {
   error_log('WN LIVE signing secret file is not a readable private file.');
   return null;
  }
  try { $settings=require $file; }
  catch (Throwable $e) {
   error_log('WN LIVE signing secret file could not be loaded: '.get_class($e));
   return null;
  }
  $secret=is_array($settings)?($settings['production_webhook_signing_secret']??null):null;
  if (is_string($secret) && strlen($secret)>=16) return $secret;
  error_log('WN LIVE signing secret file format is invalid.');
  return null;
 }
 public static function signingSecretDirectory(): ?string {
  $root=realpath(dirname(__DIR__));
  if ($root===false || basename(dirname($root))!=='public_html') return null;
  $publicHtml=dirname($root);
  $dir=realpath(dirname($publicHtml).'/webnexus_private/revolut');
  if ($dir===false || $dir===$publicHtml || str_starts_with($dir,$publicHtml.DIRECTORY_SEPARATOR)) return null;
  return $dir;
 }
 public static function record(PDO $pdo,string $body,array $headers,string $secret): array {
  if(!class_exists('WnRevolutWebhookReceiverCore',false))return ['ok'=>false,'status'=>'verification_unavailable'];
  $check=WnRevolutWebhookReceiverCore::inspect($body,$headers,[$secret]);
  if(($check['ok']??false)!==true)return ['ok'=>false,'status'=>'signature_rejected'];
  $fingerprint=hash('sha256',$body);
  try {
   $q=$pdo->prepare('INSERT INTO wn_revolut_webhook_events (environment,event_fingerprint,event_type,provider_order_id,processing_status) VALUES (?,?,?,?,?)');
   $q->execute(['live',$fingerprint,$check['event_type'],$check['provider_order_id'],'received']);
   return ['ok'=>true,'status'=>'recorded'];
  }catch(PDOException $e){
   if((string)$e->getCode()==='23000'){
    try{$q=$pdo->prepare('SELECT id FROM wn_revolut_webhook_events WHERE environment=? AND event_fingerprint=? LIMIT 1');$q->execute(['live',$fingerprint]);if($q->fetchColumn()!==false)return ['ok'=>true,'status'=>'already_recorded'];}catch(PDOException $ignored){}
   }
   return ['ok'=>false,'status'=>'storage_unavailable'];
  }
 }
}

<?php
declare(strict_types=1);
/** R20.37.6: strictly offline protocol diagnostics. Never calls provider. */
final class WnPointerStage3FProtocol {
 public static function inspect(PDO $pdo,array $job):array {
  $file=__DIR__.'/pointer-stage3f-contact.php';
  $source=is_file($file)?file_get_contents($file):'';
  $flags=[
   'Login handshake present'=>str_contains($source,'<login>'),
   'Contact creation request present'=>str_contains($source,'contactDomainCreate'),
   'Logout cleanup present'=>str_contains($source,'<logout>'),
   'Provider response XML persisted'=>false,
   'Contact handle parsed and verified'=>false,
   'Official code 103 meaning confirmed'=>false,
   'Authenticated remote contact lookup verified'=>false,
  ];
  $st=$pdo->prepare('SELECT id,status,provider_code,contact_handle,verified_at,created_at,updated_at FROM pointer_contact_executions WHERE job_id=? LIMIT 1');
  $st->execute([(int)$job['id']]);$row=$st->fetch(PDO::FETCH_ASSOC)?:null;
  return ['flags'=>$flags,'execution'=>$row,'reconciliation'=>'HOLD','retry_allowed'=>false,'domain_registration_allowed'=>false,
   'checksum_note'=>'The existing code calculates MD5 over username/password/action/session key. Its action spelling and field order are NOT confirmed by official provider documentation.',
   'response_note'=>'Stage 3F did not persist response XML. Historic payload cannot be reconstructed. Never treat code 103 as proof of non-creation.',
   'lookup_note'=>'No verified Pointer contact lookup command is configured. No remote call is attempted.'];
 }
}

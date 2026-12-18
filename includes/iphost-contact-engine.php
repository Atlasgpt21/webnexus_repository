<?php
declare(strict_types=1);
/** No HTTP methods are implemented here. This module is locked by construction. */
function wn_ce_seed(PDO $pdo,int $ledgerId): string {
 $pdo->beginTransaction();
 try {
  $q=$pdo->prepare("SELECT l.id,l.order_item_id,l.payload_sha256,l.status,l.queue_id,q.state queue_state,q.payload_sha256 queue_hash,o.payment_status,s.registrant_confirmed,d.confirmed_at FROM iphost_contact_attempt_ledger l JOIN iphost_contact_queue_locked q ON q.id=l.queue_id AND q.order_item_id=l.order_item_id JOIN order_items oi ON oi.id=l.order_item_id JOIN orders o ON o.id=oi.order_id JOIN domain_registration_snapshots s ON s.order_item_id=l.order_item_id JOIN iphost_contact_drafts d ON d.order_item_id=l.order_item_id WHERE l.id=? FOR UPDATE");
  $q->execute([$ledgerId]);$r=$q->fetch(PDO::FETCH_ASSOC);
  if(!$r || $r['status']!=='prepared_locked' || $r['queue_state']!=='approved_locked' || $r['payment_status']!=='paid' || (int)$r['registrant_confirmed']!==1 || empty($r['confirmed_at']) || !hash_equals((string)$r['payload_sha256'],(string)$r['queue_hash'])) throw new RuntimeException('Preflight mismatch. No job created.');
  $q=$pdo->prepare("INSERT IGNORE INTO iphost_contact_engine_jobs(ledger_id,order_item_id,payload_sha256) VALUES(?,?,?)");$q->execute([(int)$r['id'],(int)$r['order_item_id'],$r['payload_sha256']]);
  $inserted=$q->rowCount()===1;
  if($inserted){$id=(int)$pdo->lastInsertId();$q=$pdo->prepare("INSERT INTO iphost_contact_engine_events(job_id,event,detail) VALUES(?,'seeded_locked','Preflight verified')");$q->execute([$id]);}
  $pdo->commit();return $inserted?'CREATED_LOCKED':'ALREADY_EXISTS';
 }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
function wn_ce_claim(PDO $pdo): ?array {
 $pdo->beginTransaction();
 try {
  $r=$pdo->query("SELECT id,ledger_id,order_item_id,payload_sha256 FROM iphost_contact_engine_jobs WHERE state='queued_locked' ORDER BY id LIMIT 1 FOR UPDATE")->fetch(PDO::FETCH_ASSOC);
  if(!$r){$pdo->commit();return null;}
  $token=bin2hex(random_bytes(32));
  $q=$pdo->prepare("UPDATE iphost_contact_engine_jobs SET state='simulating',lease_token=?,lease_expires_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 5 MINUTE),attempts=attempts+1 WHERE id=? AND state='queued_locked'");$q->execute([$token,$r['id']]);
  if($q->rowCount()!==1)throw new RuntimeException('Claim conflict');
  $q=$pdo->prepare("INSERT INTO iphost_contact_engine_events(job_id,event,detail) VALUES(?,'claimed_simulation','No HTTP permitted')");$q->execute([$r['id']]);
  $pdo->commit();$r['lease_token']=$token;return $r;
 }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
function wn_ce_complete_simulation(PDO $pdo,array $job): bool {
 $pdo->beginTransaction();
 try {
  $q=$pdo->prepare("UPDATE iphost_contact_engine_jobs SET state='simulated_locked',lease_token=NULL,lease_expires_at=NULL WHERE id=? AND state='simulating' AND lease_token=? AND lease_expires_at>UTC_TIMESTAMP()");$q->execute([(int)$job['id'],$job['lease_token']]);$ok=$q->rowCount()===1;
  if($ok){$q=$pdo->prepare("INSERT INTO iphost_contact_engine_events(job_id,event,detail) VALUES(?,'simulated_locked','No provider request')");$q->execute([(int)$job['id']]);}
  $pdo->commit();return $ok;
 }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
function wn_ce_quarantine_expired(PDO $pdo): int {
 // Never auto-retry expired leases. Their outcome is treated as uncertain.
 $pdo->beginTransaction();
 try {
  $rows=$pdo->query("SELECT id FROM iphost_contact_engine_jobs WHERE state='simulating' AND lease_expires_at<=UTC_TIMESTAMP() FOR UPDATE")->fetchAll(PDO::FETCH_COLUMN);
  $u=$pdo->prepare("UPDATE iphost_contact_engine_jobs SET state='uncertain_locked',lease_token=NULL,lease_expires_at=NULL,last_error='lease_expired_review_required' WHERE id=? AND state='simulating'");
  $ev=$pdo->prepare("INSERT INTO iphost_contact_engine_events(job_id,event,detail) VALUES(?,'uncertain_locked','Expired lease; manual review')");
  foreach($rows as $id){$u->execute([(int)$id]);if($u->rowCount()===1)$ev->execute([(int)$id]);}
  $pdo->commit();return count($rows);
 }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

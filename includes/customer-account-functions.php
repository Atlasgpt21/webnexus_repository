<?php
declare(strict_types=1);
function wn_customer_email(string $value): string {return strtolower(trim($value));}
function wn_customer_safe_return(string $candidate,string $fallback): string {
 $candidate=trim($candidate);
 if($candidate===''||preg_match('/[\x00-\x20\x7f\\\\]/',$candidate))return $fallback;
 if(in_array($candidate,['/customer-dashboard.php','/customer-shop.php','/domain-store.php','/domain-store.php?resume=1'],true))return $candidate;
 $parts=parse_url($candidate);
 if(!is_array($parts)||($parts['scheme']??'')!=='https'||!in_array(strtolower((string)($parts['host']??'')),['webnexus.gr','www.webnexus.gr'],true)
  ||isset($parts['user'])||isset($parts['pass'])||isset($parts['fragment'])||isset($parts['port'])&&$parts['port']!==443)return $fallback;
 return $candidate;
}
function wn_customer_token(PDO $pdo,int $uid,string $purpose): string {
 $token=bin2hex(random_bytes(32));$hash=hash('sha256',$token);
 $pdo->prepare('DELETE FROM customer_auth_tokens WHERE user_id=? AND purpose=?')->execute([$uid,$purpose]);
 $pdo->prepare('INSERT INTO customer_auth_tokens(user_id,purpose,token_hash,expires_at,created_at) VALUES(?,?,?,DATE_ADD(NOW(), INTERVAL 30 MINUTE),NOW())')->execute([$uid,$purpose,$hash]);
 return $token;
}
function wn_customer_send(PDO $pdo,string $to,string $subject,string $message): void {
 if(!wn_mail_ready($pdo,'info'))throw new RuntimeException('Email service is not configured.');
 $c=wn_mail_cfg($pdo,'info');$from=$c['username'];
 wn_smtp_send($c,$from,'WebNexus',[$to],[],$subject,$message,[],['html'=>str_starts_with(ltrim($message),'<!doctype html>')]);
}
function wn_customer_consume(PDO $pdo,string $token,string $purpose): ?int {
 if(!preg_match('/^[a-f0-9]{64}$/D',$token))return null;
 $pdo->beginTransaction();
 try {
  $s=$pdo->prepare('SELECT id,user_id FROM customer_auth_tokens WHERE token_hash=? AND purpose=? AND expires_at>NOW() LIMIT 1 FOR UPDATE');$s->execute([hash('sha256',$token),$purpose]);$row=$s->fetch();
  if(!$row){$pdo->rollBack();return null;}
  $pdo->prepare('DELETE FROM customer_auth_tokens WHERE id=?')->execute([$row['id']]);
  $pdo->commit();return (int)$row['user_id'];
 }catch(Throwable $e){$pdo->rollBack();throw $e;}
}

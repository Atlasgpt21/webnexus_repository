<?php
declare(strict_types=1);
function b32_encode(string $data): string { $alphabet='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $bits=''; foreach(str_split($data) as $c)$bits.=str_pad(decbin(ord($c)),8,'0',STR_PAD_LEFT); $out=''; foreach(str_split($bits,5) as $chunk){$chunk=str_pad($chunk,5,'0');$out.=$alphabet[bindec($chunk)];} return $out; }
function b32_decode(string $s): string { $alphabet='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $s=strtoupper(preg_replace('/[^A-Z2-7]/','',$s)); $bits=''; foreach(str_split($s) as $c){$p=strpos($alphabet,$c); if($p===false)continue; $bits.=str_pad(decbin($p),5,'0',STR_PAD_LEFT);} $out=''; foreach(str_split($bits,8) as $b)if(strlen($b)===8)$out.=chr(bindec($b)); return $out; }
function totp_secret(): string { return b32_encode(random_bytes(20)); }
function totp_code(string $secret, ?int $time=null): string { $counter=intdiv($time??time(),30); $bin=pack('N*',0).pack('N*',$counter); $hash=hash_hmac('sha1',$bin,b32_decode($secret),true); $o=ord($hash[19])&15; $n=((ord($hash[$o])&127)<<24)|((ord($hash[$o+1])&255)<<16)|((ord($hash[$o+2])&255)<<8)|(ord($hash[$o+3])&255); return str_pad((string)($n%1000000),6,'0',STR_PAD_LEFT); }
function totp_verify(string $secret,string $code): bool { if(!preg_match('/^\d{6}$/',$code))return false; $now=time(); for($i=-1;$i<=1;$i++) if(hash_equals(totp_code($secret,$now+$i*30),$code)) return true; return false; }
function security_key_path(): string {
    $env=getenv('WEBNEXUS_SECURITY_KEY_FILE');
    if(is_string($env) && trim($env)!=='') return trim($env);
    $outside=dirname(__DIR__,2).'/.webnexus/security.key';
    $outsideDir=dirname($outside);
    if((is_dir($outsideDir) && is_writable($outsideDir)) || (!is_dir($outsideDir) && is_writable(dirname($outsideDir)))) return $outside;
    return __DIR__.'/../storage/security.key';
}
function security_key(): string {
    $envKey=getenv('WEBNEXUS_SECURITY_KEY_B64');
    if(is_string($envKey) && trim($envKey)!==''){
        $k=base64_decode(trim($envKey),true);
        if($k===false||strlen($k)!==32) throw new RuntimeException('WEBNEXUS_SECURITY_KEY_B64 is invalid.');
        return $k;
    }
    $path=security_key_path(); $dir=dirname($path);
    if(!is_dir($dir) && !@mkdir($dir,0700,true) && !is_dir($dir)) throw new RuntimeException('Unable to create the private security-key directory.');
    if(!is_file($path)){
        $k=random_bytes(32); $encoded=base64_encode($k);
        $tmp=$path.'.tmp.'.bin2hex(random_bytes(4));
        if(@file_put_contents($tmp,$encoded,LOCK_EX)===false) throw new RuntimeException('Unable to initialize the Portal security key. Check directory write permissions.');
        @chmod($tmp,0600);
        if(!@rename($tmp,$path)){@unlink($tmp);throw new RuntimeException('Unable to finalize the Portal security key.');}
        @chmod($path,0600); return $k;
    }
    $k=base64_decode(trim((string)@file_get_contents($path)),true);
    if($k===false||strlen($k)!==32) throw new RuntimeException('Invalid Portal security key.');
    return $k;
}
function secret_encrypt(string $plain): string { $iv=random_bytes(12); $tag=''; $ct=openssl_encrypt($plain,'aes-256-gcm',security_key(),OPENSSL_RAW_DATA,$iv,$tag); if($ct===false)throw new RuntimeException('Encryption failed.'); return base64_encode($iv.$tag.$ct); }
function secret_decrypt(string $blob): string { $raw=base64_decode($blob,true); if($raw===false||strlen($raw)<29)return ''; $iv=substr($raw,0,12);$tag=substr($raw,12,16);$ct=substr($raw,28);$p=openssl_decrypt($ct,'aes-256-gcm',security_key(),OPENSSL_RAW_DATA,$iv,$tag); return $p===false?'':$p; }
function recovery_codes(): array { $a=[]; for($i=0;$i<10;$i++)$a[]=strtoupper(bin2hex(random_bytes(4))).'-'.strtoupper(bin2hex(random_bytes(4))); return $a; }
function ua_label(): string { $ua=(string)($_SERVER['HTTP_USER_AGENT']??'Unknown device'); return substr($ua,0,240); }
function register_session(PDO $pdo,int $uid): void { $h=hash('sha256',session_id()); $_SESSION['session_hash']=$h; try{$pdo->prepare('INSERT INTO user_sessions(user_id,session_hash,ip,user_agent,last_seen_at,created_at) VALUES(?,?,?,?,NOW(),NOW()) ON DUPLICATE KEY UPDATE ip=VALUES(ip),user_agent=VALUES(user_agent),last_seen_at=NOW(),revoked_at=NULL')->execute([$uid,$h,client_ip(),ua_label()]);}catch(Throwable $e){} }
function touch_session(PDO $pdo,int $uid): bool { $h=(string)($_SESSION['session_hash']??hash('sha256',session_id())); $_SESSION['session_hash']=$h; try{$s=$pdo->prepare('SELECT revoked_at FROM user_sessions WHERE user_id=? AND session_hash=? LIMIT 1');$s->execute([$uid,$h]);$r=$s->fetch(); if(!$r){register_session($pdo,$uid);return true;} if($r['revoked_at']!==null)return false; $pdo->prepare('UPDATE user_sessions SET last_seen_at=NOW() WHERE user_id=? AND session_hash=?')->execute([$uid,$h]); return true;}catch(Throwable $e){return false;} }

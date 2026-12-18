<?php
declare(strict_types=1);
// Resolve from the actual API location: portal/api/v1/store -> portal.
$bootstrap = dirname(__DIR__, 3).'/includes/bootstrap.php';
if (!is_file($bootstrap)) {
    error_log('[WebNexus AADE public] bootstrap_missing');
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok'=>false,'error'=>'bootstrap_missing','message'=>'Η υπηρεσία αναζήτησης δεν έχει εγκατασταθεί πλήρως (bootstrap).'], JSON_UNESCAPED_UNICODE);
    exit;
}
require $bootstrap;
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
$origin=(string)($_SERVER['HTTP_ORIGIN']??'');
$allowed=['https://webnexus.gr','https://www.webnexus.gr','https://portal.webnexus.gr'];
if($origin!==''&&in_array($origin,$allowed,true)){header('Access-Control-Allow-Origin: '.$origin);header('Vary: Origin');header('Access-Control-Allow-Headers: Content-Type');header('Access-Control-Allow-Methods: POST, OPTIONS');}
if($_SERVER['REQUEST_METHOD']==='OPTIONS'){http_response_code(204);exit;}
function aade_out(int $s,array $p):never{http_response_code($s);echo json_encode($p,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;}
function aade_limited(PDO $pdo):bool{$h=hash('sha256',client_ip().'|webnexus-public-aade');try{$pdo->beginTransaction();$q=$pdo->prepare('SELECT window_start,request_count FROM public_api_rate_limits WHERE ip_hash=? FOR UPDATE');$q->execute([$h]);$r=$q->fetch();if(!$r){$pdo->prepare('INSERT INTO public_api_rate_limits(ip_hash,window_start,request_count) VALUES(?,NOW(),1)')->execute([$h]);$pdo->commit();return false;}$age=time()-(strtotime((string)$r['window_start'])?:0);if($age>=60){$pdo->prepare('UPDATE public_api_rate_limits SET window_start=NOW(),request_count=1 WHERE ip_hash=?')->execute([$h]);$pdo->commit();return false;}if((int)$r['request_count']>=8){$pdo->rollBack();return true;}$pdo->prepare('UPDATE public_api_rate_limits SET request_count=request_count+1 WHERE ip_hash=?')->execute([$h]);$pdo->commit();return false;}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();return true;}}
if($_SERVER['REQUEST_METHOD']!=='POST')aade_out(405,['ok'=>false,'error'=>'method_not_allowed']);
if($origin!==''&&!in_array($origin,$allowed,true))aade_out(403,['ok'=>false,'error'=>'origin_not_allowed']);
if(aade_limited($pdo)){header('Retry-After: 60');aade_out(429,['ok'=>false,'message'=>'Προσπάθησε ξανά σε λίγο.']);}
$d=json_decode(file_get_contents('php://input')?:'',true);if(!is_array($d))aade_out(400,['ok'=>false,'error'=>'invalid_json']);
$vat=preg_replace('/\\D+/','',(string)($d['vat']??''));if(!preg_match('/^\\d{9}$/',$vat))aade_out(422,['ok'=>false,'message'=>'Συμπλήρωσε έγκυρο ελληνικό ΑΦΜ 9 ψηφίων.']);
if(!wn_aade_configured($pdo))aade_out(503,['ok'=>false,'configured'=>false,'message'=>'Η σύνδεση με το Μητρώο ΑΑΔΕ δεν έχει ενεργοποιηθεί ακόμη.']);
try {
    [$ok,$data,$message] = wn_aade_lookup($pdo,$vat);
} catch (Throwable $e) {
    $ref = strtoupper(bin2hex(random_bytes(4)));
    error_log('[WebNexus AADE public] lookup_exception ref='.$ref.' type='.get_class($e));
    aade_out(502,['ok'=>false,'error'=>'lookup_exception','message'=>'Η υπηρεσία ΑΑΔΕ δεν ολοκλήρωσε την αναζήτηση. Κωδικός ελέγχου: '.$ref]);
}
if (!$ok) aade_out(422,['ok'=>false,'configured'=>true,'error'=>'registry_lookup_failed','message'=>$message]);
try {
    $token=wn_aade_verification_token($data);
} catch (Throwable $e) {
    error_log('[WebNexus AADE public] token_generation_failed type='.get_class($e));
    aade_out(503,['ok'=>false,'error'=>'token_generation_failed','message'=>'Δεν ήταν δυνατή η επιβεβαίωση των στοιχείων.']);
}
try { audit($pdo,'store.wordpress.aade.lookup',null,['vat_suffix'=>substr($vat,-4),'mode'=>'registry_lookup']); }
catch (Throwable $e) { error_log('[WebNexus AADE public] audit_failed type='.get_class($e)); }
aade_out(200,['ok'=>true,'configured'=>true,'verified'=>true,'data'=>$data,'verification_token'=>$token,'expires_in'=>900]);

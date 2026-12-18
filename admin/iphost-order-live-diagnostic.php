<?php
declare(strict_types=1);
/** Read-only IPHOST order response shape inspection. No personal values, no SQL writes. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/iphost-domain.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'");
function wnod_h($s): string {return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function wnod_shape($value, int $depth=0): array {
    if ($depth>=5) return ['type'=>get_debug_type($value),'nested'=>'omitted'];
    if (!is_array($value)) return ['type'=>get_debug_type($value)];
    $out=['type'=>array_is_list($value)?'array':'object','count'=>count($value)];
    if (array_is_list($value)) {if ($value) $out['first_item_structure']=wnod_shape($value[0],$depth+1);return $out;}
    $fields=[];
    foreach ($value as $key=>$item) {
        if (!is_string($key) || !preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,60}$/D',$key)) continue;
        $fields[$key]=wnod_shape($item,$depth+1);
        if (count($fields)>=60) break;
    }
    $out['fields']=$fields;
    return $out;
}
$result=null;
if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    try {
        if (!verify_csrf()) throw new RuntimeException('Μη έγκυρο CSRF token.');
        $id=trim((string)($_POST['iphost_order_id']??''));
        if (!preg_match('/^[0-9]{1,32}$/D',$id)) throw new RuntimeException('Το IPHOST Order ID πρέπει να περιέχει μόνο αριθμούς.');
        $token=wn_iphost_token($pdo);
        if ($token==='') throw new RuntimeException('Δεν υπάρχει διαμορφωμένο IPHOST API token.');
        if (!function_exists('curl_init')) throw new RuntimeException('Δεν είναι διαθέσιμη η PHP cURL.');
        $body='';$overflow=false;
        $ch=curl_init('https://api.portal.iphost.net/order/'.rawurlencode($id));
        curl_setopt_array($ch,[CURLOPT_HTTPGET=>true,CURLOPT_RETURNTRANSFER=>false,CURLOPT_CONNECTTIMEOUT=>6,CURLOPT_TIMEOUT=>18,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Accept: application/json'],CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk) use (&$body,&$overflow):int {if(strlen($body)+strlen($chunk)>262144){$overflow=true;return 0;}$body.=$chunk;return strlen($chunk);}]);
        $ok=curl_exec($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$err=curl_errno($ch);curl_close($ch);
        $result=['http_status'=>$http,'response_bytes'=>strlen($body),'read_only'=>true,'sql_writes'=>false];
        if ($overflow) $result['error']='Response exceeded 256KB limit.';
        elseif ($ok===false) $result['error']='cURL error code '.$err;
        else {
            $json=json_decode($body,true,64,JSON_BIGINT_AS_STRING);
            if (json_last_error()!==JSON_ERROR_NONE) $result['error']='Invalid JSON response.';
            else $result['response_structure_only']=wnod_shape($json);
        }
        unset($token,$body,$json);
    } catch(Throwable $e) {$result=['error'=>$e instanceof RuntimeException?$e->getMessage():'Αποτυχία διαγνωστικού ελέγχου.'];}
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · IPHOST Order Read-Only Diagnostic</title><style>*{box-sizing:border-box}body{background:#f0f4fc;color:#14294b;font:14px system-ui,Arial;margin:0}.wrap{max-width:940px;margin:28px auto;padding:0 16px}.hero{background:linear-gradient(115deg,#102343,#1d58a8);color:white;border-radius:17px;padding:28px}.hero h1{margin:10px 0}.warn{display:inline-block;background:#ffe8e8;color:#a52525;padding:8px 11px;border-radius:8px;font-weight:800}.card{background:white;border:1px solid #dce7f5;border-radius:14px;margin-top:16px;padding:23px}input{padding:10px;border:1px solid #ccd8ea;border-radius:7px;max-width:100%;width:270px}button{padding:11px 17px;border:0;border-radius:8px;background:#2460d8;color:white;font-weight:700;cursor:pointer}pre{background:#0b1e3b;color:#e8f2ff;padding:20px;border-radius:10px;overflow:auto;white-space:pre-wrap;overflow-wrap:anywhere}p{line-height:1.6}a{color:#2460d8}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><small>WEBNEXUS · IPHOST · ORDER MONITORING</small><h1>Order API — Read-Only Diagnostic</h1><span class="warn">GET ONLY · NO CONTACT CREATION · NO DOMAIN REGISTRATION</span><p>Ελέγχει τη δομή απάντησης του GET /order/{order_id} χωρίς να εμφανίζει τιμές πεδίων, στοιχεία πελατών ή API token.</p></header><section class="card"><p><a href="/admin/orders.php">← Παραγγελίες</a></p><form method="post"><input type="hidden" name="csrf" value="<?=wnod_h(csrf())?>"><label for="order">IPHOST Order ID (όχι αριθμός παραγγελίας WebNexus)</label><p><input id="order" name="iphost_order_id" type="text" inputmode="numeric" pattern="[0-9]+" maxlength="32" required placeholder="IPHOST order ID"> <button type="submit">Έλεγχος GET /order</button></p></form><p>Η κλήση εκτελείται μόνο όταν πατήσετε το κουμπί. Χρησιμοποιήστε υπαρκτό IPHOST Order ID που σας ανήκει. Το αποτέλεσμα είναι μόνο διαγνωστικό και δεν επιβεβαιώνει κατοχύρωση.</p></section><?php if($result!==null):?><section class="card"><h2>Αποτέλεσμα (μόνο δομή)</h2><pre><?=wnod_h(json_encode($result,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_INVALID_UTF8_SUBSTITUTE))?></pre><p>Δεν πραγματοποιήθηκε καμία μεταβολή στη βάση ούτε POST προς IPHOST.</p></section><?php endif;?></main></body></html>

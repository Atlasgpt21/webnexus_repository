<?php
declare(strict_types=1);
/** IPHOST ownership diagnostic. GET-only to provider, no database writes. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/iphost-registrar-read.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'");
function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
$domain='aknutrition.gr'; $out=null; $error='';
if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    if (!verify_csrf()) { http_response_code(403); $error='Μη έγκυρο CSRF token.'; }
    else {
        try {
            [$ok,$data,$reason]=wn_iphost_registrar_read($pdo,'domains',$domain);
            if (!$ok) {
                $out=['result'=>'NOT_CONFIRMED','reason'=>str_contains((string)$reason,'403')?'HTTP 403: Το domain δεν είναι προσβάσιμο από τον API χρήστη (ή δεν του ανήκει).':(str_contains((string)$reason,'401')?'HTTP 401: Έλεγχος token/δικαιωμάτων.':'Αποτυχία ανάγνωσης: '.$reason)];
            } else {
                $entry=$data['domain']??null;
                $returned=is_array($entry)?strtolower(trim((string)($entry['name']??''))):'';
                $id=is_array($entry)?($entry['id']??null):null;
                $status=is_array($entry)?($entry['status']??null):null;
                $statusLabel=is_array($status)?(string)($status['title']??''):(is_scalar($status)?(string)$status:'');
                $out=['result'=>$returned===$domain?'FOUND_IN_API_ACCOUNT':'RESPONSE_MISMATCH','requested_domain'=>$domain,'returned_domain'=>$returned?:'—','domain_id'=>is_scalar($id)?(string)$id:'—','domain_status'=>$statusLabel?:'—'];
            }
        } catch (Throwable $e) { $error='Σφάλμα κατά την ανάγνωση. Ελέγξτε τα server logs.'; }
    }
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · IPHOST Ownership Test</title><style>body{font:15px system-ui,Arial;background:#f3f6fa;color:#193250;margin:0}main{max-width:760px;margin:36px auto;padding:0 18px}.hero{background:#17365b;color:white;padding:25px;border-radius:12px}.card{background:white;border:1px solid #dce3ec;padding:23px;border-radius:12px;margin-top:15px}button{background:#245eb0;color:white;border:0;border-radius:6px;padding:12px 17px;cursor:pointer}dt{font-weight:700;margin-top:12px}dd{margin:4px 0;overflow-wrap:anywhere}.error{color:#a22}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main><header class="hero"><small>WEBNEXUS · IPHOST · READ ONLY</small><h1>Έλεγχος domain στον λογαριασμό IPHOST</h1><p><?=h($domain)?></p></header><section class="card"><p>Η δοκιμή καλεί μόνο <code>GET /domain/<?=h($domain)?></code> μέσω του ήδη ρυθμισμένου API token. Δεν αλλάζει παραγγελίες ή δεδομένα και δεν επιχειρεί κατοχύρωση.</p><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><button type="submit">Έλεγχος aknutrition.gr</button></form><?php if($error):?><p class="error"><?=h($error)?></p><?php endif;?></section><?php if($out):?><section class="card"><h2>Αποτέλεσμα</h2><dl><?php foreach($out as $key=>$value):?><dt><?=h($key)?></dt><dd><?=h($value)?></dd><?php endforeach;?></dl><p>Δεν εμφανίζονται token, πλήρες JSON ή στοιχεία ιδιοκτήτη.</p></section><?php endif;?></main></body></html>

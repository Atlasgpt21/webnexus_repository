<?php
declare(strict_types=1);
/** WebNexus IPHOST contact matching, read-only diagnostic. Never creates or links contacts. */
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/iphost-domain.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'");
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
if (!isset($_SESSION['wn_contact_match_csrf'])) $_SESSION['wn_contact_match_csrf'] = bin2hex(random_bytes(24));
function wnm_h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function wnm_norm($s): string { return mb_strtolower(trim(preg_replace('/\s+/u',' ',(string)$s) ?? ''),'UTF-8'); }
function wnm_get(string $token,int $page): array {
    $payload = json_encode(['pagination'=>5,'page'=>$page]);
    $raw=''; $overflow=false;
    $ch=curl_init('https://api.portal.iphost.net/contact');
    curl_setopt_array($ch,[CURLOPT_CUSTOMREQUEST=>'GET',CURLOPT_POSTFIELDS=>$payload,
        CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/json','Authorization: Bearer '.$token],
        CURLOPT_FOLLOWLOCATION=>false,CURLOPT_RETURNTRANSFER=>false,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>12,
        CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_WRITEFUNCTION=>static function($c,string $part) use (&$raw,&$overflow): int {
            if(strlen($raw)+strlen($part)>131072){$overflow=true;return 0;} $raw.=$part;return strlen($part);
        }]);
    $ok=curl_exec($ch); $status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
    if($overflow || $ok===false || $status!==200) return ['error'=>'Η ανάγνωση IPHOST απέτυχε (HTTP '.$status.').','http'=>$status];
    $json=json_decode($raw,true);unset($raw);
    if(!is_array($json) || ($json['success']??null)!==true || !isset($json['contacts']) || !is_array($json['contacts']))
        return ['error'=>'Μη αναγνωρισμένη δομή απόκρισης. Δεν έγινε αντιστοίχιση.','http'=>$status];
    $box=$json['contacts'];
    if(!isset($box['data']) || !is_array($box['data']) || !array_is_list($box['data']))
        return ['error'=>'Δεν υπάρχει αναγνωρίσιμη λίστα contacts.data.','http'=>$status];
    $last=filter_var($box['last_page']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    return ['data'=>$box['data'],'last_page'=>$last ?: null,'http'=>$status];
}
$orderId=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 20;
$result=null;
if($_SERVER['REQUEST_METHOD']==='POST') {
    $orderId=filter_var($_POST['order_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
    if(!hash_equals((string)$_SESSION['wn_contact_match_csrf'],(string)($_POST['csrf']??''))) {
        http_response_code(403);$result=['error'=>'Μη έγκυρο CSRF token.'];
    } elseif(!$orderId) {$result=['error'=>'Μη έγκυρος αριθμός παραγγελίας.'];}
    else {
        try {
            $q=$pdo->prepare("SELECT oi.id, s.registrant_json, s.registrant_confirmed FROM order_items oi LEFT JOIN domain_registration_snapshots s ON s.order_item_id=oi.id WHERE oi.order_id=? AND oi.item_type='domain_registration' ORDER BY oi.id");
            $q->execute([$orderId]);$items=$q->fetchAll(PDO::FETCH_ASSOC);
            if(!$items){$result=['error'=>'Δεν βρέθηκαν domain items στην παραγγελία.'];}
            else {
                $token=wn_iphost_token($pdo);
                if($token==='' || !function_exists('curl_init')) {$result=['error'=>'Δεν είναι διαθέσιμη η σύνδεση IPHOST.'];}
                else {
                    $remote=[];$page=1;$last=null;$error=null;
                    do {
                        $response=wnm_get($token,$page);
                        if(isset($response['error'])) {$error=$response['error'];break;}
                        foreach($response['data'] as $entry) if(is_array($entry)) $remote[]=$entry;
                        $last=$response['last_page'];$page++;
                        if($last===null) break; // Unknown pagination: do not assume more pages.
                    } while($page<=$last && $page<=5);
                    unset($token);
                    if($error!==null) $result=['error'=>$error,'pages_checked'=>$page-1];
                    else {
                        $summaries=[];
                        foreach($items as $item) {
                            $snap=json_decode((string)($item['registrant_json']??''),true);
                            if(!is_array($snap)) $snap=[];
                            $email=wnm_norm($snap['email']??'');$full=wnm_norm($snap['full_name']??'');
                            $country=strtoupper(trim((string)($snap['country_code']??'')));
                            $possible=0;$needsReview=0;
                            foreach($remote as $contact) {
                                // Matching rules are provisional: the API has not yet returned a real contact example.
                                // Never claim a confirmed match, never expose an ID, never persist results.
                                $ce=wnm_norm($contact['email']??'');
                                if($email==='' || !filter_var($email,FILTER_VALIDATE_EMAIL) || $ce!==$email) continue;
                                $cn=wnm_norm(trim((string)($contact['name']??'').' '.(string)($contact['surname']??'')));
                                if($cn!=='' && $full!=='' && $cn===$full) $possible++;
                                else $needsReview++;
                            }
                            $summaries[]=['item_id'=>(int)$item['id'],'confirmed_snapshot'=>(int)$item['registrant_confirmed']===1,
                                'possible'=>$possible,'review'=>$needsReview,'ready'=>($email!=='' && $full!=='' && $country!=='')];
                        }
                        $result=['pages_checked'=>$page-1,'records_scanned'=>count($remote),'last_page_reported'=>$last,
                            'scan_complete'=>($last!==null && ($page-1)>=$last),'items'=>$summaries,
                            'notice'=>'Οι πιθανές αντιστοιχίες είναι ενδείξεις, όχι επιβεβαιωμένα contact IDs. Δεν έγινε καμία σύνδεση ή αλλαγή.'];
                    }
                }
            }
        } catch(Throwable $e) {$result=['error'=>'Αδυναμία ολοκλήρωσης ελέγχου. Δεν έγινε καμία αλλαγή.'];}
    }
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · Contact Matching Read Only</title><style>
*{box-sizing:border-box}body{margin:0;background:#f2f6fc;color:#152c4f;font:14px system-ui,Arial}.wrap{max-width:960px;margin:30px auto;padding:0 18px}.hero{background:linear-gradient(120deg,#081d3c,#1559b0);color:#fff;padding:30px;border-radius:18px}.hero h1{margin:8px 0;font-size:26px}.hero p{color:#d5e4fb;line-height:1.6}.hero small{letter-spacing:2px;color:#acd3ff}.locked{display:inline-block;background:#ffe7e5;color:#a12727;padding:8px 11px;border-radius:9px;font-weight:800}.panel{background:#fff;border:1px solid #dae5f5;border-radius:16px;margin-top:16px;padding:22px;box-shadow:0 10px 25px #0c2b5010}.links{display:flex;gap:10px;flex-wrap:wrap;margin:16px 0}.links a,button{background:#205ed5;color:#fff;text-decoration:none;padding:10px 14px;border:0;border-radius:9px;font-weight:700;cursor:pointer}.links a+ a{background:#e5edfc;color:#184a96}input{padding:10px;border:1px solid #bfcde0;border-radius:8px;width:110px}pre{background:#0b1d37;color:#e3f0ff;padding:18px;border-radius:12px;white-space:pre-wrap;overflow-wrap:anywhere;line-height:1.6}.muted{color:#607592}
</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><small>WEBNEXUS · IPHOST · READ-ONLY</small><h1>IPHOST Contact Matching</h1><span class="locked">NO CONTACT CREATION · NO DOMAIN REGISTRATION</span><p>Έλεγχος έως 5 σελίδων από GET /contact, μόνο μετά από χειροκίνητη εντολή. Δεν εμφανίζονται προσωπικά δεδομένα, IDs επαφών ή token. Καμία εγγραφή στη βάση.</p></header>
<nav class="links"><a href="/admin/iphost-contact-diagnostic.php">← API Diagnostic</a><a href="/admin/iphost-contacts-locked.php?order_id=<?= (int)$orderId ?>">Contacts Preview</a></nav>
<section class="panel"><h2>Έλεγχος παραγγελίας</h2><form method="post"><input type="hidden" name="csrf" value="<?= wnm_h($_SESSION['wn_contact_match_csrf']) ?>"><label>Order # <input type="number" min="1" name="order_id" value="<?= (int)$orderId ?>" required></label> <button type="submit">Έλεγχος επαφών (GET only)</button></form><p class="muted">Ο έλεγχος είναι ενδεικτικός έως ότου επιβεβαιωθεί η δομή πραγματικής εγγραφής επαφής. Δεν πραγματοποιείται αυτόματη επιλογή contact_id.</p></section>
<?php if($result!==null): ?><section class="panel"><h2>Αποτέλεσμα (χωρίς προσωπικά δεδομένα)</h2><pre><?= wnm_h(json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE)) ?></pre></section><?php endif; ?>
<section class="panel"><strong>Περιορισμός:</strong> Ελέγχονται έως 5 σελίδες × 5 επαφές. Αν υπάρχουν περισσότερες, ο έλεγχος χαρακτηρίζεται μη πλήρης. Ακόμη και σε πιθανή αντιστοιχία απαιτείται επιβεβαίωση πριν από οποιαδήποτε μελλοντική LIVE ενέργεια.</section></main></body></html>

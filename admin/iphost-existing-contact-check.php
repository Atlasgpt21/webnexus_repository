<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
require_once __DIR__.'/../includes/iphost-domain.php';
require_once __DIR__.'/../includes/iphost-existing-contact-check.php';
if (empty($_SESSION['wn_existing_contact_csrf'])) $_SESSION['wn_existing_contact_csrf']=bin2hex(random_bytes(32));
$customerId=''; $contactId=''; $result=null; $error='';
if (($_SERVER['REQUEST_METHOD']??'')==='POST') {
    if (!hash_equals((string)$_SESSION['wn_existing_contact_csrf'],(string)($_POST['csrf']??''))) {
        http_response_code(403); exit('Invalid CSRF token');
    }
    $customerId=is_string($_POST['customer_id']??null)?trim($_POST['customer_id']):'';
    $contactId=is_string($_POST['contact_id']??null)?trim($_POST['contact_id']):'';
    if (!preg_match('/^[1-9][0-9]{0,17}$/D',$customerId) || !preg_match('/^[1-9][0-9]{0,17}$/D',$contactId)) {
        http_response_code(422); $error='Invalid customer or contact ID.';
    } else {
        try {
            $q=$pdo->prepare("SELECT u.name,u.email,p.customer_type,p.company_name,p.tax_id,p.billing_address,p.billing_number,p.billing_city,p.billing_postcode FROM users u JOIN customer_profiles p ON p.user_id=u.id WHERE u.id=? AND u.role='client' LIMIT 1");
            $q->execute([$customerId]); $customer=$q->fetch(PDO::FETCH_ASSOC);
            if (!$customer) { $error='Customer profile not found. No provider request sent.'; }
            elseif (!function_exists('curl_init')) { $error='cURL unavailable. No provider request sent.'; }
            else {
                $q=$pdo->prepare('SELECT trade_name FROM wn_customer_iphost_fields WHERE user_id=? LIMIT 1');
                $q->execute([$customerId]);
                $trade=$q->fetchColumn();
                $customer['ip_trade_name']=$trade===false?null:$trade;
                $q=$pdo->prepare('SELECT draft_json FROM wn_iphost_customer_contact_drafts WHERE customer_id=? LIMIT 1');
                $q->execute([$customerId]); $saved=$q->fetchColumn();
                $draft=null;
                if ($saved!==false) {
                    $draft=json_decode((string)$saved,true,32,JSON_THROW_ON_ERROR);
                    if (!is_array($draft) || array_is_list($draft)) throw new RuntimeException('invalid_saved_contact_draft');
                }
                $token=wn_iphost_token($pdo);
                if ($token==='') { $error='IPHOST credential unavailable. No provider request sent.'; }
                else {
                    $body=''; $overflow=false;
                    $ch=curl_init('https://api.portal.iphost.net/contact/'.$contactId);
                    if ($ch===false) throw new RuntimeException('curl_initialization_failed');
                    try {
                        curl_setopt_array($ch,[CURLOPT_HTTPGET=>true,CURLOPT_RETURNTRANSFER=>false,
                            CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>20,CURLOPT_FOLLOWLOCATION=>false,
                            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
                            CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Accept: application/json'],
                            CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$body,&$overflow):int {
                                if (strlen($body)+strlen($chunk)>131072) { $overflow=true; return 0; }
                                $body.=$chunk; return strlen($chunk);
                            }]);
                        $ok=curl_exec($ch); $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
                    } finally { curl_close($ch); unset($token); }
                    if ($ok===false || $overflow) $error='HOLD: provider transport or response-size failure.';
                    elseif ($http!==200) $error='HOLD: provider returned HTTP '.$http.'.';
                    else {
                        try { $json=json_decode($body,true,32,JSON_THROW_ON_ERROR); }
                        catch (JsonException $e) { $json=null; }
                        unset($body);
                        if (!is_array($json)) $error='HOLD: provider JSON invalid.';
                        else $result=WnIphostExistingContactCheck::compare($contactId,$json,$customer,$draft);
                    }
                }
            }
            if ($error!=='') error_log('WN existing contact check held: '.$error);
        } catch (Throwable $e) {
            error_log('WN existing contact check failed: '.get_class($e));
            http_response_code(503); $error='HOLD: check failed. Inspect server logs privately.';
        }
    }
}
?>
<!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Existing IPHOST Contact Check | WebNexus</title><link rel="stylesheet" href="/assets/css/r22-control.css?v=2">
<link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main><header><h1>Υπάρχουσα IPHOST επαφή — έλεγχος υποψηφίου</h1>
<p>GET μόνο μετά το κουμπί. Χωρίς SQL writes, δημιουργία/ενημέρωση επαφής, σύνδεση ID ή κατοχύρωση.</p></header>
<section class="panel"><form method="post"><input type="hidden" name="csrf" value="<?=e($_SESSION['wn_existing_contact_csrf'])?>">
<p><label>WebNexus Customer ID <input name="customer_id" inputmode="numeric" pattern="[1-9][0-9]{0,17}" required value="<?=e($customerId)?>"></label></p>
<p><label>IPHOST Contact ID <input name="contact_id" inputmode="numeric" pattern="[1-9][0-9]{0,17}" required value="<?=e($contactId)?>"></label></p>
<button type="submit">Έλεγχος υπάρχουσας επαφής — GET only</button></form>
<?php if($error!==''): ?><p role="alert"><?=e($error)?></p><?php endif; ?>
<?php if($result!==null): ?><h2><?=e($result['status'])?> — <?=e($result['reason'])?></h2>
<p>same: <?=(int)$result['summary']['same']?> / different: <?=(int)$result['summary']['different']?> / review: <?=(int)$result['summary']['review']?></p>
<table><tr><th>Πεδίο</th><th>Αποτέλεσμα</th></tr><?php foreach($result['rows'] as $row): ?><tr><td><?=e($row['field'])?></td><td><?=e($row['state'])?></td></tr><?php endforeach; ?></table>
<?php if(isset($result['diagnostics'])): ?><h3>Διάγνωση πηγής διαφοράς — v2</h3>
<p>Ελέγχεται και το αποθηκευμένο προσχέδιο επαφής. Ίδιες λέξεις με άλλη σειρά παραμένουν για έλεγχο, όχι πιστοποιημένο match. Συμφωνία με προσχέδιο δεν αποδεικνύει ιστορικό δημιουργίας ή σωστό κάτοχο. Δεν γίνεται μεταγραφή ούτε αφαίρεση τόνων.</p>
<table><tr><th>Έλεγχος</th><th>Διάγνωση</th></tr><?php foreach($result['diagnostics'] as $field=>$diagnosis): ?><tr><td><?=e($field)?></td><td><?=e($diagnosis)?></td></tr><?php endforeach; ?></table>
<?php endif; ?>
<?php endif; ?>
<p>Σύγκριση με το τρέχον Customer 360, όχι πιστοποίηση ταυτότητας. Κενά ή άγνωστα πεδία είναι review, όχι match. Ονόματα: κεφαλαία/κενά, χωρίς μεταγραφή. Τα υπόλοιπα κείμενα συγκρίνονται μετά από κανονικοποίηση κενών.</p>
<p>Χώρα, τηλέφωνα, snapshot παραγγελίας και ρόλοι επαφής παραμένουν για έλεγχο. Το HOLD είναι σκόπιμο ακόμη και όταν τα συγκρίσιμα πεδία συμφωνούν. Δεν αποθηκεύτηκε σύνδεση και δεν εγκρίθηκε κατοχύρωση. Εμφανίζονται μόνο ονόματα πεδίων και αποτελέσματα, όχι προσωπικές τιμές.</p>
</section></main></body></html>

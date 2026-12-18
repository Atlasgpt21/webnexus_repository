<?php
declare(strict_types=1);
/** IPHOST contact GET-only diagnostic. No raw contact values are printed or stored. */
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/iphost-domain.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'");
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
if (empty($_SESSION['wn_iphost_contact_diag_csrf'])) {
    $_SESSION['wn_iphost_contact_diag_csrf'] = bin2hex(random_bytes(24));
}
function wne($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function wnkeys($a): array {
    if (!is_array($a)) return [];
    $keys = [];
    foreach (array_keys($a) as $k) {
        // Do not disclose arbitrary API keys: whitelist known structural names only.
        if (is_string($k) && in_array($k, ['success','msg','data','contacts','results','items','pagination','page','total','total_pages','per_page','current_page','last_page','meta','links','id','contact_id','type','name','surname','organization','email','address','city','province','country_id','postcode','telephones','mobiles','faxes'], true)) $keys[] = $k;
    }
    return $keys;
}
$result = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals((string)$_SESSION['wn_iphost_contact_diag_csrf'], (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403); $result = ['status'=>'Απορρίφθηκε: μη έγκυρο CSRF token.'];
    } else {
        $token = wn_iphost_token($pdo);
        if ($token === '') {
            $result = ['status'=>'Δεν υπάρχει διαπιστευτήριο IPHOST στις υπάρχουσες ρυθμίσεις του Portal. Δεν έγινε αίτημα.'];
        } elseif (!function_exists('curl_init')) {
            $result = ['status'=>'Η επέκταση PHP cURL δεν είναι διαθέσιμη. Δεν έγινε αίτημα.'];
        } else {
            $payload = '{"pagination":5,"page":1}';
            $response = '';
            $tooLarge = false;
            $ch = curl_init('https://api.portal.iphost.net/contact');
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => 'GET',
                CURLOPT_POSTFIELDS => $payload, // Exactly as shown in IPHOST Postman cURL example.
                CURLOPT_HTTPHEADER => ['Accept: application/json','Content-Type: application/json','Authorization: Bearer '.$token],
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 12,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$response, &$tooLarge): int {
                    if (strlen($response) + strlen($chunk) > 131072) { $tooLarge = true; return 0; }
                    $response .= $chunk;
                    return strlen($chunk);
                },
            ]);
            $ok = curl_exec($ch);
            $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $curlCode = curl_errno($ch);
            curl_close($ch);
            $result = ['status'=>'Ο διαγνωστικός έλεγχος ολοκληρώθηκε.', 'http'=>$http, 'bytes'=>strlen($response)];
            if ($tooLarge) $result['status'] = 'Η απάντηση υπερβαίνει το όριο 128 KB. Διακόπηκε η ανάγνωση.';
            elseif ($ok === false) $result['status'] = 'Αποτυχία επικοινωνίας (κωδικός cURL '.$curlCode.').';
            else {
                $json = json_decode($response, true);
                $result['json_valid'] = json_last_error() === JSON_ERROR_NONE ? 'Ναι' : 'Όχι';
                if (is_array($json)) {
                    $result['root_type'] = array_is_list($json) ? 'list' : 'object';
                    $result['root_keys'] = wnkeys($json);
                    $result['root_count'] = count($json);
                    foreach (['data','contacts','results','items','pagination','meta'] as $key) {
                        if (isset($json[$key]) && is_array($json[$key])) {
                            $v = $json[$key];
                            $result[$key.'_type'] = array_is_list($v) ? 'list' : 'object';
                            $result[$key.'_count'] = count($v);
                            $result[$key.'_keys'] = wnkeys($v);
                            if (array_is_list($v) && isset($v[0]) && is_array($v[0])) $result[$key.'_item_keys'] = wnkeys($v[0]);
                            if (isset($v['data']) && is_array($v['data'])) {
                                $result[$key.'_data_type'] = array_is_list($v['data']) ? 'list' : 'object';
                                $result[$key.'_data_count'] = count($v['data']);
                                if (isset($v['data'][0]) && is_array($v['data'][0])) $result[$key.'_data_item_keys'] = wnkeys($v['data'][0]);
                            }
                        }
                    }
                    if (array_is_list($json) && isset($json[0]) && is_array($json[0])) $result['item_keys'] = wnkeys($json[0]);
                } else $result['root_type'] = get_debug_type($json);
            }
            unset($response, $json, $token);
        }
    }
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · IPHOST Contact Diagnostic</title>
<style>*{box-sizing:border-box}body{margin:0;background:#f2f6fc;color:#152c4f;font:14px system-ui,Arial}.wrap{max-width:950px;margin:32px auto;padding:0 18px}.hero{background:linear-gradient(120deg,#081d3c,#1559b0);color:white;padding:30px;border-radius:19px}.hero small{letter-spacing:2px;color:#a9d2ff}.hero h1{font-size:27px;margin:10px 0}.hero p{color:#d3e3fa;line-height:1.6}.panel{background:white;border:1px solid #dae5f5;border-radius:16px;margin-top:16px;padding:22px;box-shadow:0 10px 25px #0c2b5010}.locked{display:inline-block;background:#ffe7e5;color:#a12727;padding:8px 11px;border-radius:9px;font-weight:800}.links{display:flex;gap:10px;flex-wrap:wrap;margin:17px 0}.links a,button{background:#e5edfc;color:#184a96;text-decoration:none;padding:10px 14px;border:0;border-radius:9px;font-weight:700;cursor:pointer}.links a:first-child,button{background:#205ed5;color:white}ul{line-height:1.8}pre{background:#0b1d37;color:#e3f0ff;padding:19px;border-radius:12px;white-space:pre-wrap;overflow-wrap:anywhere;line-height:1.6}button{background:#205ed5;color:white}.muted{color:#607592}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap">
<header class="hero"><small>WEBNEXUS · IPHOST · GET-ONLY DIAGNOSTIC</small><h1>IPHOST Contact API Diagnostic</h1><span class="locked">CONTACT CREATION / DOMAIN REGISTRATION DISABLED</span><p>Ελεγχόμενη ανάγνωση GET /contact. Εμφανίζονται μόνο HTTP status, μέγεθος απάντησης και επιτρεπόμενα ονόματα πεδίων. Καμία τιμή επαφής, κανένα token, καμία εγγραφή στη βάση.</p></header>
<nav class="links"><a href="/admin/iphost-contacts-locked.php">← Contacts Preview</a><a href="/admin/orders.php">Παραγγελίες</a></nav>
<section class="panel"><h2>Διαγνωστικό αίτημα</h2><p><strong>GET</strong> https://api.portal.iphost.net/contact</p><p><code>{"pagination":5,"page":1}</code></p><p class="muted">Το GET με JSON body προέρχεται από το παράδειγμα cURL της IPHOST. Ενδέχεται να μην υποστηρίζεται από όλους τους ενδιάμεσους διακομιστές. Δεν εκτελείται αίτημα κατά το άνοιγμα της σελίδας.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=wne($_SESSION['wn_iphost_contact_diag_csrf'])?>"><button type="submit">Εκτέλεση ασφαλούς GET</button></form></section>
<?php if ($result !== null): ?><section class="panel"><h2>Αποτέλεσμα (χωρίς προσωπικά δεδομένα)</h2><pre><?=wne(json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE))?></pre><p class="muted">Μπορείς να στείλεις screenshot αυτού του αποτελέσματος. Δεν εμφανίζονται τιμές από εγγραφές επαφών.</p></section><?php endif; ?>
<section class="panel"><strong>Ασφάλεια:</strong> Δεν γίνεται POST /contact, POST /domain, αλλαγή βάσης ή αυτόματη αντιστοίχιση πελάτη. Χρησιμοποιείται η υφιστάμενη ασφαλής ρύθμιση IPHOST του Portal μέσω <code>wn_iphost_token($pdo)</code>. Το διαπιστευτήριο δεν εμφανίζεται στη σελίδα.</section></main></body></html>

<?php
/** WebNexus: pricing LIVE readiness — strictly read-only. */
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
function wnpr_e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function wnpr_money($v): string { return $v === null ? '—' : number_format((float)$v, 2, ',', '.') . ' €'; }
$settingsFile=__DIR__.'/../config/iphost-pricing-settings.json';
$csvFile=__DIR__.'/../data/iphost-reseller-pricelist.csv';
$settings=is_readable($settingsFile)?json_decode((string)file_get_contents($settingsFile),true):null;
$markup=is_array($settings) && is_numeric($settings['default_markup']??null)?(float)$settings['default_markup']:null;
$rows=[];$warnings=[];
if (!is_readable($csvFile)) $warnings[]='Δεν βρέθηκε ο τιμοκατάλογος IPHOST.';
else {
 $fp=fopen($csvFile,'rb');
 if ($fp) {
  $header=fgetcsv($fp);
  $expected=['Product','Charge Period','create','renew','transfer','reregister','change_owner'];
  if ($header && isset($header[0])) $header[0]=preg_replace('/^\xEF\xBB\xBF/','',$header[0]);
  if ($header!==$expected) $warnings[]='Οι στήλες CSV δεν έχουν την αναμενόμενη μορφή.';
  else while (($r=fgetcsv($fp))!==false) {
   if(count($r)!==7)continue;
   $product=trim($r[0]);
   if (!in_array($product,['.gr latin chars','.gr greek chars','.ελ latin chars','.ελ greek chars'],true))continue;
   $cost=is_numeric($r[2])?(float)$r[2]:null;
   $renew=is_numeric($r[3])?(float)$r[3]:null;
   $rows[]=['product'=>$product,'period'=>$r[1],'cost'=>$cost,'renew'=>$renew,'suggest'=>$cost!==null&&$markup!==null?round($cost*(1+$markup/100),2):null];
  }
  fclose($fp);
 } else $warnings[]='Αδυναμία ανάγνωσης CSV.';
}
if ($markup===null) $warnings[]='Δεν βρέθηκε έγκυρη προσαύξηση στο config.';
if (!$rows) $warnings[]='Δεν βρέθηκαν οι βασικές κατηγορίες .gr/.ελ.';
$live=[];
try {
 $st=$pdo->query("SELECT tld, registration_price, renewal_price, billing_period_months, active FROM domain_pricing WHERE tld IN ('.gr','.ελ') ORDER BY tld");
 $live=$st->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $warnings[]='Δεν κατέστη δυνατή η ανάγνωση των ενεργών τιμών από τη βάση.'; }
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>WebNexus | Domain Pricing Readiness</title><style>
*{box-sizing:border-box}body{font:15px system-ui,Arial,sans-serif;background:#f0f4fc;color:#142d52;margin:0}.wrap{max-width:1100px;margin:32px auto;padding:0 18px}.hero{background:linear-gradient(110deg,#102a4c,#275da2);color:white;padding:26px;border-radius:15px}.card{background:#fff;padding:24px;border:1px solid #dce5f3;border-radius:14px;margin-top:16px;overflow:auto}table{border-collapse:collapse;width:100%;min-width:690px}th,td{text-align:left;border-bottom:1px solid #e0e8f3;padding:12px}th{font-size:13px;color:#516889}.muted{color:#58708d}.warning{color:#a62c25}a{color:#1e5cab}.pill{display:inline-block;background:#fce9e9;color:#a32d2d;border-radius:7px;padding:7px 10px;font-weight:700}
</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><section class="hero"><small>WEBNEXUS · READ ONLY / NO PRICE WRITES</small><h1>Τελικές τιμές domain · Έλεγχος πριν το LIVE</h1><p>Σύγκριση κόστους IPHOST, ενδεικτικής προσαύξησης και τρεχουσών τιμών Portal.</p><strong>Καμία αλλαγή σε checkout, βάση ή IPHOST</strong></section><section class="card"><span class="pill">ΟΧΙ ΕΓΚΕΚΡΙΜΕΝΟΣ LIVE ΤΙΜΟΚΑΤΑΛΟΓΟΣ</span><p>Προσαύξηση ρυθμίσεων: <b><?=wnpr_e($markup===null?'—':number_format($markup,1,',','.').'%')?></b>. Η προτεινόμενη τιμή υπολογίζεται απλώς ως κόστος × (1 + προσαύξηση). <b>Δεν έχει επιβεβαιωθεί αν το κόστος είναι καθαρό ή μικτό και δεν έχει προστεθεί ΦΠΑ.</b></p><?php foreach($warnings as $w):?><p class="warning"><?=wnpr_e($w)?></p><?php endforeach;?></section><section class="card"><h2>Επιλεγμένες κατηγορίες IPHOST</h2><table><thead><tr><th>Κατηγορία</th><th>Περίοδος</th><th>Κόστος δημιουργίας</th><th>Κόστος ανανέωσης</th><th>Ενδεικτική τιμή (+markup)</th></tr></thead><tbody><?php foreach($rows as $r):?><tr><td><?=wnpr_e($r['product'])?></td><td><?=wnpr_e($r['period'])?></td><td><?=wnpr_money($r['cost'])?></td><td><?=wnpr_money($r['renew'])?></td><td><?=wnpr_money($r['suggest'])?></td></tr><?php endforeach;?></tbody></table><p class="muted">Οι ειδικές κατηγορίες δεν συγχωνεύονται αυτόματα με το σκέτο .gr.</p></section><section class="card"><h2>Τρέχουσες τιμές στο Portal</h2><table><thead><tr><th>TLD</th><th>Διάρκεια (μήνες)</th><th>Τιμή κατοχύρωσης</th><th>Τιμή ανανέωσης</th><th>Ενεργό</th></tr></thead><tbody><?php foreach($live as $r):?><tr><td><?=wnpr_e($r['tld'])?></td><td><?=wnpr_e($r['billing_period_months'])?></td><td><?=wnpr_money($r['registration_price'])?></td><td><?=wnpr_money($r['renewal_price'])?></td><td><?=wnpr_e($r['active'])?></td></tr><?php endforeach;?><?php if(!$live):?><tr><td colspan="5">Δεν βρέθηκαν καταχωρίσεις .gr/.ελ.</td></tr><?php endif;?></tbody></table></section><section class="card"><h2>Απαραίτητη απόφαση</h2><p>Πριν οριστικοποιηθούν οι τιμές πρέπει να επιβεβαιωθούν: φορολογική βάση κόστους IPHOST, ΦΠΑ πώλησης, επιθυμητό περιθώριο και τελική στρογγυλοποίηση. Η σελίδα αυτή δεν ενεργοποιεί καμία εμπορική ροή.</p><p><a href="/admin/domain-pricing.php">Επιστροφή στο Domain Pricing</a></p></section></main></body></html>

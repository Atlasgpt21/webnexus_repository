<?php
/** WebNexus — pricing consistency audit v1. Read-only; no provider requests. */
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/wn-iphost-retail-preview.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
function wn_audit_h($x): string { return htmlspecialchars((string)$x, ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
$cases=['example.gr'=>24,'example.com'=>12,'example.eu'=>12,'example.net'=>12,'ab.gr'=>24];
$results=[];
foreach ($cases as $domain=>$expectedMonths) {
    try {
        $quote=wn_iphost_retail_preview($domain);
        $results[]=['domain'=>$domain,'category'=>$quote['category']??'—','months'=>$quote['months']??null,'expected'=>$expectedMonths,'gross'=>$quote['gross']??null,'cost'=>$quote['cost']??null,'ok'=>$quote!==null && (int)$quote['months']===$expectedMonths];
    } catch (Throwable $e) { $results[]=['domain'=>$domain,'category'=>'—','months'=>null,'expected'=>$expectedMonths,'gross'=>null,'cost'=>null,'ok'=>false]; }
}
$files=['Public domain search'=>'domain-search.php','Public search API'=>'api/v1/domains/search.php','Portal checkout'=>'checkout.php','Store checkout API'=>'api/v1/store/checkout.php'];
$uses=[];
foreach ($files as $label=>$file) {
    $content=@file_get_contents(__DIR__.'/../'.$file);
    $uses[]=['label'=>$label,'file'=>$file,'ok'=>is_string($content)&&str_contains($content,'wn_iphost_retail_preview(')];
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus Pricing Consistency Audit</title><style>body{font:15px system-ui,sans-serif;background:#081427;color:#e8f1ff;max-width:1100px;margin:32px auto;padding:0 18px}table{border-collapse:collapse;width:100%;margin:15px 0 30px;background:#11233c}td,th{border-bottom:1px solid #2c415e;padding:12px;text-align:left}th{color:#a4c4eb}.ok{color:#71e7b5}.bad{color:#ffb69b}.note{background:#182c43;border:1px solid #34516f;padding:18px;border-radius:10px;line-height:1.65}a{color:#8edbff}h1{font-size:26px}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<h1>WebNexus · Pricing Consistency Audit</h1><p>Μόνο ανάγνωση · Δεν καλεί IPHOST / Revolut · Δεν αλλάζει τιμές ή παραγγελίες.</p><h2>Έλεγχος κοινής πηγής τιμών</h2><table><tr><th>Διαδρομή</th><th>Αρχείο</th><th>Χρήση κοινής συνάρτησης</th></tr><?php foreach($uses as $x):?><tr><td><?=wn_audit_h($x['label'])?></td><td><code><?=wn_audit_h($x['file'])?></code></td><td class="<?=$x['ok']?'ok':'bad'?>"><?=$x['ok']?'ΝΑΙ':'ΟΧΙ / ΕΛΕΓΧΟΣ'?></td></tr><?php endforeach;?></table><h2>Δείγματα τρέχουσας τιμής</h2><table><tr><th>Domain</th><th>IPHOST κατηγορία</th><th>Διάρκεια</th><th>Αναμενόμενη</th><th>Κόστος</th><th>Πώληση με ΦΠΑ</th><th>Έλεγχος</th></tr><?php foreach($results as $r):?><tr><td><?=wn_audit_h($r['domain'])?></td><td><?=wn_audit_h($r['category'])?></td><td><?=wn_audit_h($r['months']??'—')?></td><td><?=wn_audit_h($r['expected'])?></td><td><?=wn_audit_h($r['cost']===null?'—':number_format((float)$r['cost'],2,',','.').' €')?></td><td><?=wn_audit_h($r['gross']===null?'—':number_format((float)$r['gross'],2,',','.').' €')?></td><td class="<?=$r['ok']?'ok':'bad'?>"><?=$r['ok']?'OK':'ΕΛΕΓΧΟΣ'?></td></tr><?php endforeach;?></table><div class="note"><strong>Όρια ελέγχου:</strong> Επιβεβαιώνει στατικά ότι οι τέσσερις διαδρομές καλούν την ίδια συνάρτηση και εμφανίζει τρέχουσες τιμές. Δεν εκτελεί πραγματική αναζήτηση, δημιουργία καλαθιού ή checkout. Δεν επιβεβαιώνει αυτόματο συγχρονισμό τιμών IPHOST. Η τιμή στο checkout επανυπολογίζεται πριν τη δημιουργία παραγγελίας. Αν αλλάξει τιμή, ο πελάτης πρέπει να ενημερώνεται πριν πληρώσει.</div><p><a href="/admin/wn-dynamic-domain-pricing.php">Dynamic Domain Pricing</a></p></body></html>

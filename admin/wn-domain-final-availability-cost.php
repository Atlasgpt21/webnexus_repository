<?php
declare(strict_types=1);
/** WebNexus Stage 4: explicit, read-only availability and price/cost check. NEVER a registration authorization. */
require __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/iphost-domain.php';
require_once __DIR__.'/../includes/wn-iphost-retail-preview.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
function wn4h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
$orderId=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if (!$orderId) $orderId=1;
$run=isset($_GET['check']) && $_GET['check']==='1';
$results=[];$errors=[];
try {
    $stmt=$pdo->prepare("SELECT oi.id AS item_id, oi.reference, oi.unit_gross, oi.provider_cost, oi.quantity, oi.billing_interval_months, o.currency, s.domain AS snapshot_domain, s.registration_months FROM order_items oi JOIN orders o ON o.id=oi.order_id LEFT JOIN domain_registration_snapshots s ON s.order_item_id=oi.id WHERE oi.order_id=? AND oi.item_type='domain_registration' ORDER BY oi.id");
    $stmt->execute([$orderId]);$items=$stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$items) $errors[]='Δεν υπάρχουν στοιχεία κατοχύρωσης domain για αυτή την παραγγελία.';
    foreach ($items as $item) {
        $domain=strtolower(trim((string)($item['snapshot_domain']??'')));
        $reference=strtolower(trim((string)$item['reference']));
        $checks=[];
        $add=static function(string $label,bool $pass,string $detail) use (&$checks):void {$checks[]=['label'=>$label,'pass'=>$pass,'detail'=>$detail];};
        $add('Στοιχείο παραγγελίας / snapshot',$domain!=='' && $domain===$reference,'Domain: '.$reference);
        $add('Νόμισμα και ποσότητα',(string)$item['currency']==='EUR' && (int)$item['quantity']===1,'EUR · 1 domain');
        $quote=($domain!=='' && $domain===$reference)?wn_iphost_retail_preview($domain):null;
        $add('Ενεργός τιμοκατάλογος',$quote!==null,$quote===null?'Δεν υπάρχει ενεργή εγγραφή':'Κατηγορία: '.$quote['category']);
        if ($quote!==null) {
            $months=(int)$item['registration_months'];
            $add('Διάρκεια', $months>0 && $months===(int)$quote['months'] && ((int)$item['billing_interval_months']===0 || (int)$item['billing_interval_months']===$months), 'Παραγγελία '.$months.' μήνες · κατάλογος '.(int)$quote['months'].' μήνες');
            $savedGross=round((float)$item['unit_gross'],2);
            $currentGross=round((float)$quote['gross'],2);
            $add('Τιμή πελάτη',abs($savedGross-$currentGross)<0.011,'Παραγγελία '.number_format($savedGross,2).' € · τρέχουσα '.number_format($currentGross,2).' €');
            $savedCost=round((float)$item['provider_cost'],2);
            $currentCost=round((float)$quote['cost'],2);
            $add('Όριο κόστους IPHOST',$savedCost>0 && $currentCost<=$savedCost+0.001,'Αποθηκευμένο '.number_format($savedCost,2).' € · τρέχον '.number_format($currentCost,2).' € (χωρίς ΦΠΑ)');
        } else {
            $add('Διάρκεια',false,'Δεν υπάρχει αξιόπιστη τρέχουσα τιμή.');
            $add('Τιμή πελάτη',false,'Αδύνατη η σύγκριση.');
            $add('Όριο κόστους IPHOST',false,'Αδύνατη η σύγκριση.');
        }
        if (!$run) {
            $add('Νωπή διαθεσιμότητα',false,'Δεν έχει ζητηθεί νέος έλεγχος IPHOST.');
        } elseif ($quote===null || !preg_match('/^(\.[a-z0-9-]+)(?: (?:2 )?(?:latin|greek) chars)?$/D',(string)$quote['category'],$m)) {
            $add('Νωπή διαθεσιμότητα',false,'Μη υποστηριζόμενη κατηγορία domain.');
        } else {
            $suffix=$m[1];$base=substr($domain,0,-strlen($suffix));
            if ($base==='' || !str_ends_with($domain,$suffix)) {
                $add('Νωπή διαθεσιμότητα',false,'Ασυμφωνία domain/TLD.');
            } else {
                try {
                    [$ok,$matches,$err]=wn_iphost_check($pdo,$base,[$suffix]);
                    $available=false;
                    if ($ok && count($matches)===1 && strtolower((string)($matches[0]['domain']??''))===$domain) $available=!empty($matches[0]['available']);
                    $add('Νωπή διαθεσιμότητα',$ok && $available,$ok?($available?'Διαθέσιμο κατά τον τρέχοντα έλεγχο IPHOST.':'Μη διαθέσιμο ή μη επιβεβαιωμένο.'):'Η IPHOST δεν επιβεβαίωσε διαθεσιμότητα: '.(string)$err);
                } catch(Throwable $e) {$add('Νωπή διαθεσιμότητα',false,'Αδυναμία επαλήθευσης IPHOST.');}
            }
        }
        $allPass=$run && count($checks)>0 && !in_array(false,array_column($checks,'pass'),true);
        $results[]=['domain'=>$reference,'checks'=>$checks,'pass'=>$allPass];
    }
} catch(Throwable $e) { $errors[]='Αδυναμία ανάγνωσης στοιχείων παραγγελίας. Καμία μεταβολή δεν πραγματοποιήθηκε.'; }
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · Domain Stage 4</title><style>*{box-sizing:border-box}body{margin:0;background:#f1f5fb;color:#183251;font:14px system-ui,Arial}.wrap{max-width:1000px;margin:30px auto;padding:0 15px}.hero{background:linear-gradient(115deg,#102847,#275db1);color:white;border-radius:17px;padding:27px}.hero h1{margin:8px 0}.card{background:white;border:1px solid #dbe4f1;border-radius:14px;margin:17px 0;padding:23px}table{border-collapse:collapse;width:100%}th,td{text-align:left;padding:12px 8px;border-bottom:1px solid #e5eaf2;vertical-align:top}th{color:#60738d}.pass{color:#07744d;font-weight:700}.fail{color:#ad3333;font-weight:700}.btn{background:#245cba;color:white;border:0;border-radius:9px;padding:12px 17px;font-weight:700;cursor:pointer}.lock{display:inline-block;background:#fff0f0;color:#a12e2e;border-radius:9px;padding:10px;font-weight:700}a{color:#2056a9}small{color:#d8e5ff}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><small>WEBNEXUS · STAGE 4 / READ-ONLY</small><h1>Διαθεσιμότητα & κόστος IPHOST</h1><p>Παραγγελία #<?=wn4h(str_pad((string)$orderId,6,'0',STR_PAD_LEFT))?> · Χωρίς κατοχύρωση, πληρωμή ή μεταβολή βάσης</p><strong>LIVE REGISTRATION: ΑΠΕΝΕΡΓΟΠΟΙΗΜΕΝΟ</strong></header><section class="card"><p>Ο έλεγχος συγκρίνει τα αποθηκευμένα στοιχεία παραγγελίας με τον τρέχοντα τοπικό τιμοκατάλογο και, μόνο αν το ζητήσεις, ελέγχει ξανά τη διαθεσιμότητα στην IPHOST.</p><form method="get"><input type="hidden" name="order_id" value="<?=wn4h($orderId)?>"><input type="hidden" name="check" value="1"><button class="btn" type="submit">Έλεγχος τώρα (χωρίς κατοχύρωση)</button></form></section><?php foreach($errors as $err):?><section class="card fail"><?=wn4h($err)?></section><?php endforeach;?><?php foreach($results as $r):?><section class="card"><h2><?=wn4h($r['domain'])?></h2><p class="lock">ΚΑΤΟΧΥΡΩΣΗ ΚΛΕΙΔΩΜΕΝΗ</p><table><thead><tr><th>Έλεγχος</th><th>Κατάσταση</th><th>Στοιχεία</th></tr></thead><tbody><?php foreach($r['checks'] as $c):?><tr><td><?=wn4h($c['label'])?></td><td class="<?=$c['pass']?'pass':'fail'?>"><?=$c['pass']?'PASS':'BLOCKED'?></td><td><?=wn4h($c['detail'])?></td></tr><?php endforeach;?></tbody></table><p><strong>Συμπέρασμα:</strong> <?=$r['pass']?'Οι συγκεκριμένοι έλεγχοι πέρασαν, αλλά δεν αποτελούν έγκριση κατοχύρωσης.':'Η εκτέλεση δεν επιτρέπεται.'?></p></section><?php endforeach;?><section class="card"><p><strong>Περιορισμός:</strong> Η διαθεσιμότητα μπορεί να αλλάξει αμέσως μετά τον έλεγχο. Η οριστική LIVE εντολή θα πρέπει να εκτελεί αυτούς τους ελέγχους ξανά, με κλείδωμα, μέσα στην ασφαλή ροή εκτέλεσης. Η σελίδα δεν δημιουργεί έγκριση ή token κατοχύρωσης.</p><a href="/admin/wn-live-order-monitor.php">Επιστροφή στον Live Order Monitor</a></section></main></body></html>

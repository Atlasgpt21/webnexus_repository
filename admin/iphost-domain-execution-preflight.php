<?php
declare(strict_types=1);
/** WebNexus domain execution preflight v1.1. Read-only: provider GET verification, no SQL writes or registrar calls. */
require __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/wn-domain-live-payment-evidence.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; base-uri 'none'; form-action 'none'");
function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
$orderId=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if (!$orderId) $orderId=1;
$checks=[];$errors=[];$rows=[];
function check_row(array &$checks,string $label,bool $ok,string $detail): void { $checks[]=['label'=>$label,'ok'=>$ok,'detail'=>$detail]; }
try {
 $q=$pdo->prepare("SELECT o.id AS order_id,o.user_id,o.status AS order_status,o.payment_status,o.currency,oi.id AS item_id,oi.reference,oi.quantity,s.domain,s.registration_months,s.nameserver1,s.nameserver2,s.registrant_confirmed,s.registrant_json,s.pointer_contact_handle,s.pointer_contact_verified_at,a.contact_id AS synced_contact,a.state AS contact_state,a.synced_at FROM orders o JOIN order_items oi ON oi.order_id=o.id LEFT JOIN domain_registration_snapshots s ON s.order_item_id=oi.id LEFT JOIN wn_iphost_auto_contacts a ON a.customer_id=o.user_id WHERE o.id=? AND oi.item_type='domain_registration' ORDER BY oi.id");
 $q->execute([$orderId]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
 if (!$rows) $errors[]='Δεν βρέθηκαν domain registration items στην παραγγελία.';
} catch(Throwable $e) { $errors[]='Αδυναμία ανάγνωσης στοιχείων. Δεν έγινε καμία μεταβολή.'; }
foreach($rows as $r){
 $checks=[];
 $domain=strtolower(trim((string)($r['domain']??'')));
 $reference=strtolower(trim((string)($r['reference']??'')));
 check_row($checks,'Παραγγελία',in_array((string)$r['order_status'],['processing','paid'],true),'Κατάσταση: '.(string)$r['order_status']);
 check_row($checks,'Νόμισμα και ποσότητα',(string)$r['currency']==='EUR' && (int)$r['quantity']===1,'EUR / ποσότητα 1');
 check_row($checks,'Domain snapshot',$domain!=='' && $domain===$reference && (bool)preg_match('/^(?=.{3,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$domain),'Ακριβής αντιστοίχιση item και snapshot');
 check_row($checks,'Διάρκεια',(int)$r['registration_months']>0,'Μήνες: '.(int)$r['registration_months']);
 check_row($checks,'Επιβεβαίωση κατόχου',(int)$r['registrant_confirmed']===1 && is_string($r['registrant_json']) && json_decode($r['registrant_json'],true)!==null,'Υπάρχει έγκυρο JSON και επιβεβαίωση');
 $ns1=trim((string)$r['nameserver1']);$ns2=trim((string)$r['nameserver2']);
 check_row($checks,'Nameservers',$ns1!=='' && $ns2!=='' && strcasecmp($ns1,$ns2)!==0,'Δύο διαφορετικοί nameservers');
 $handle=trim((string)$r['pointer_contact_handle']);$synced=trim((string)$r['synced_contact']);
 check_row($checks,'IPHOST Contact',$handle!=='' && $synced!=='' && hash_equals($handle,$synced) && (string)$r['contact_state']==='synced' && !empty($r['pointer_contact_verified_at']),'Το snapshot συνδέεται με συγχρονισμένη επαφή');
 // Read-only, fail-closed verification against the LIVE Revolut provider.
 // No registrar request, no payment capture, no database write.
 if (!isset($liveEvidence)) {
     $liveEvidence = WnDomainLivePaymentEvidence::verify($pdo, (int)$orderId);
 }
 $liveOk = ($liveEvidence['ok'] ?? false) === true;
 $liveDetail = $liveOk
     ? 'Revolut LIVE completed, ποσό/νόμισμα/αναφορά επαληθεύτηκαν. Payment ID #'.(int)$liveEvidence['payment_id']
     : 'BLOCKED: '.(string)($liveEvidence['reason'] ?? 'verification_unavailable');
 check_row($checks,'Επαληθευμένη LIVE πληρωμή',$liveOk,$liveDetail);
 check_row($checks,'Διαθεσιμότητα κατά την εκτέλεση',false,'Δεν έγινε νέο registrar check. Απαιτείται άμεσος έλεγχος πριν από την πραγματική υποβολή.');
 // Read-only audit of the existing local execution registry. A reservation is NOT
 // evidence that IPHOST accepted an instruction. Keep this gate fail-closed.
 $registryDetail='Δεν βρέθηκε πιστοποιημένη τοπική δέσμευση.';
 try {
     $qRegistry=$pdo->prepare("SELECT id,domain,execution_key,status FROM wn_domain_execution_registry WHERE order_id=? AND order_item_id=? LIMIT 2");
     $qRegistry->execute([(int)$orderId,(int)$r['item_id']]);
     $registryRows=$qRegistry->fetchAll(PDO::FETCH_ASSOC);
     if (count($registryRows)===1) {
         $reg=$registryRows[0];
         $expectedKey=hash('sha256','webnexus-domain-registration-v1:'.(int)$r['item_id'].':'.$domain);
         $identityOk=hash_equals($expectedKey,(string)$reg['execution_key']) && hash_equals($domain,strtolower(trim((string)$reg['domain'])));
         $registryDetail=$identityOk
             ? 'Τοπική δέσμευση #'.(int)$reg['id'].' · κατάσταση '.(string)$reg['status'].' · σταθερό execution key: OK. Απαιτείται πιστοποίηση registrar reconciliation.'
             : 'BLOCKED: ασυμφωνία domain ή execution key στην τοπική δέσμευση.';
         if ($identityOk) {
             try {
                 $qEvent=$pdo->prepare("SELECT COUNT(*) FROM wn_domain_reconciliation_events WHERE execution_registry_id=?");
                 $qEvent->execute([(int)$reg['id']]);
                 $eventCount=(int)$qEvent->fetchColumn();
                 if ($eventCount>0) $registryDetail.=' · Reconciliation events: '.$eventCount.' (δεν πιστοποιούν αποτέλεσμα IPHOST).';
             } catch (Throwable $ignored) { $registryDetail.=' · Δεν ήταν δυνατή η ανάγνωση reconciliation events.'; }
         }
     } elseif (count($registryRows)>1) {
         $registryDetail='BLOCKED: περισσότερες από μία εγγραφές registry για το ίδιο item.';
     }
 } catch (Throwable $ignored) {
     $registryDetail='BLOCKED: μη διαθέσιμο μητρώο execution safety ή σφάλμα ανάγνωσης.';
 }
 check_row($checks,'Idempotency / reconciliation',false,$registryDetail.' LIVE submission παραμένει απαγορευμένο.');
 $r['checks']=$checks;$r['can_execute']=false;$display[]=$r;
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · IPHOST Domain Preflight</title><style>*{box-sizing:border-box}body{margin:0;background:#f1f5fc;color:#132b4c;font:14px system-ui,Arial}.wrap{max-width:1000px;margin:32px auto;padding:0 16px}.hero{padding:26px 30px;background:linear-gradient(110deg,#102747,#245ba4);border-radius:16px;color:white}.hero h1{margin:7px 0}.card{background:white;border:1px solid #dce5f3;border-radius:14px;margin-top:16px;padding:23px}table{width:100%;border-collapse:collapse}td,th{padding:12px 9px;border-bottom:1px solid #e3eaf5;text-align:left}th{color:#60728f}.ok{color:#087c50;font-weight:700}.bad{color:#a93434;font-weight:700}.lock{display:inline-block;padding:8px 12px;background:#fff0f0;color:#9a2929;border-radius:8px;font-weight:800}small{color:#647797}a{color:#2059b1}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><small style="color:#dbe7ff">WEBNEXUS · READ-ONLY / NO API WRITES</small><h1>IPHOST · Domain Execution Preflight</h1><p>Παραγγελία #<?=h(str_pad((string)$orderId,6,'0',STR_PAD_LEFT))?> · Έλεγχος προϋποθέσεων χωρίς πραγματική κατοχύρωση</p><strong>TEST MODE — ΚΑΤΟΧΥΡΩΣΗ ΚΛΕΙΔΩΜΕΝΗ</strong></header><?php foreach($errors as $err): ?><section class="card bad"><?=h($err)?></section><?php endforeach; ?><?php foreach(($display??[]) as $r): ?><section class="card"><h2><?=h($r['domain'] ?: $r['reference'])?></h2><p class="lock">ΕΚΤΕΛΕΣΗ ΑΠΑΓΟΡΕΥΜΕΝΗ</p><table><thead><tr><th>Προϋπόθεση</th><th>Αποτέλεσμα</th><th>Επεξήγηση</th></tr></thead><tbody><?php foreach($r['checks'] as $c): ?><tr><td><?=h($c['label'])?></td><td class="<?=$c['ok']?'ok':'bad'?>"><?=$c['ok']?'PASS':'BLOCKED'?></td><td><?=h($c['detail'])?></td></tr><?php endforeach; ?></tbody></table></section><?php endforeach; ?><section class="card"><p><strong>Ασφάλεια:</strong> Η σελίδα εκτελεί μόνο SELECT και read-only GET προς Revolut για επαλήθευση LIVE πληρωμής. Δεν κάνει κλήσεις στην IPHOST, δεν υποβάλλει domain, δεν δημιουργεί jobs και δεν αλλάζει πληρωμές ή παραγγελίες.</p><p><a href="/admin/wn-live-order-monitor.php">Επιστροφή στον Live Order Monitor</a></p></section></main></body></html>

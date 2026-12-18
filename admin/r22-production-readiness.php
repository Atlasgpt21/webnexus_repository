<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
$checks=[];
$add=static function(string $label,bool $ok,string $note) use (&$checks):void { $checks[]=['label'=>$label,'ok'=>$ok,'note'=>$note]; };
$add('PHP 8.3+',PHP_VERSION_ID>=80300,'Έλεγχος runtime PHP, χωρίς αλλαγές ρυθμίσεων.');
$add('OpenSSL',extension_loaded('openssl'),'Απαραίτητο για κρυπτογραφικές λειτουργίες.');
$add('cURL',extension_loaded('curl'),'Απαραίτητο για μελλοντικές HTTPS κλήσεις παρόχου.');
$add('PDO MySQL',extension_loaded('pdo_mysql'),'Σύνδεση με το υπάρχον ledger.');
foreach (['payments','wn_r22_refund_requests','wn_r22_reconciliation_audit'] as $table) {
 try { $q=$pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');$q->execute([$table]);$ok=(int)$q->fetchColumn()===1; }
 catch(Throwable $e){$ok=false;}
 $add('Πίνακας '.$table,$ok,$ok?'Διαθέσιμος.':'Δεν εντοπίστηκε.');
}
$add('Production gateway verification',false,'Δεν έχει πραγματοποιηθεί αυθεντικοποιημένη επιβεβαίωση με Revolut Production.');
$add('Production webhook end-to-end',false,'Δεν έχει επαληθευτεί πραγματική παράδοση, υπογραφή και idempotency.');
$add('Production refund end-to-end',false,'Δεν έχει πραγματοποιηθεί ελεγχόμενη πραγματική επιστροφή.');
$add('External settlement reconciliation',false,'Δεν έχουν αντιπαραβληθεί επίσημα δεδομένα εκκαθάρισης παρόχου.');
$ready=count(array_filter($checks,static fn($r)=>$r['ok']));
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>R22 Production Readiness | WebNexus</title><link rel="stylesheet" href="/assets/css/r22-control.css?v=2"><style>.r22-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.r22-check{padding:17px;border:1px solid #dbe5f2;border-radius:12px;background:#fff}.r22-check strong{display:block;color:#14345e}.r22-check p{color:#53677e;font-size:13px}.r22-state{display:inline-block;margin-bottom:7px;font-size:11px;font-weight:800;color:#8a4a10}.r22-state.ok{color:#176c4a}.r22-warning{padding:16px;border:1px solid #ebd3a5;border-radius:10px;background:#fff8e9;color:#6d4912;margin-bottom:20px}@media(max-width:800px){.r22-grid{grid-template-columns:1fr}}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php';?><main><header><small>WEBNEXUS / R22</small><h1>Production Readiness</h1><p>Έλεγχος προϋποθέσεων πραγματικών πληρωμών, συμφωνίας και refunds.</p><strong class="pill">PRODUCTION LOCKED · READ ONLY</strong></header><section class="cards"><article><span>Έλεγχοι που πέρασαν</span><strong><?= $ready ?>/<?=count($checks)?></strong></article><article><span>Production</span><strong>LOCKED</strong></article><article><span>Provider calls</span><strong>0</strong></article></section><section class="panel"><h2>Προϋποθέσεις ενεργοποίησης</h2><p class="r22-warning">Οι επιτυχείς τοπικοί έλεγχοι δεν αποτελούν άδεια ενεργοποίησης. Αυτή η σελίδα δεν πραγματοποιεί κλήσεις Revolut, δεν αλλάζει ρυθμίσεις και δεν αποστέλλει χρήματα.</p><div class="r22-grid"><?php foreach($checks as $c):?><div class="r22-check"><span class="r22-state <?=$c['ok']?'ok':''?>"><?=$c['ok']?'LOCAL PASS':'NOT VERIFIED'?></span><strong><?=e($c['label'])?></strong><p><?=e($c['note'])?></p></div><?php endforeach;?></div></section><section class="panel"><h2>Εργαλεία R22</h2><p><a href="/admin/payments.php">Πληρωμές</a> · <a href="/admin/r22-reconciliation.php">Reconciliation Review</a> · <a href="/admin/r22-refunds.php">Refund Requests</a></p></section></main></body></html>

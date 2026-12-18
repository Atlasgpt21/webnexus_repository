<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/r22-money.php';
$rows=[]; $error=null;
try {
    $sql="SELECT p.id,p.order_id,p.gateway,p.gateway_reference,p.mode,p.status,p.amount,p.fee_amount,p.currency,p.reconciliation_status,
      a.id audit_id,a.source audit_source,a.gross_minor,a.fee_minor,a.refund_minor,a.net_minor,a.currency audit_currency,a.state audit_state,a.created_at audit_at,
      COALESCE(r.reserved_minor,0) reserved_minor
      FROM payments p
      LEFT JOIN wn_r22_reconciliation_audit a ON a.id=(SELECT MAX(a2.id) FROM wn_r22_reconciliation_audit a2 WHERE a2.payment_id=p.id)
      LEFT JOIN (SELECT payment_id,SUM(amount_minor) reserved_minor FROM wn_r22_refund_requests WHERE status IN ('approved','submitted','succeeded','unknown') GROUP BY payment_id) r ON r.payment_id=p.id
      ORDER BY p.id DESC LIMIT 500";
    $rows=$pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $ex) { $error='Δεν είναι διαθέσιμη η αναφορά. Έλεγξε ότι το R22 migration έχει εγκατασταθεί.'; }
function r22minor($v): ?int { try { return WnR22Money::minor((string)$v); } catch(Throwable $e) { return null; } }
$report=[];$stats=['review'=>0,'matched'=>0,'mismatch'=>0,'missing'=>0];
foreach($rows as $r) {
    $gross=r22minor($r['amount']); $fee=r22minor($r['fee_amount']??'0');
    $reserved=(int)$r['reserved_minor'];
    $state='review'; $reason='Δεν υπάρχει εξωτερική επιβεβαίωση εκκαθάρισης';
    if($gross===null||$fee===null||$reserved<0||$reserved>$gross) { $state='mismatch';$reason='Μη έγκυρα ποσά'; }
    elseif($r['audit_id']===null) { $state='missing';$reason='Δεν υπάρχει εγγραφή reconciliation audit'; }
    elseif($r['audit_currency']!==$r['currency'] || (int)$r['gross_minor']!==$gross || (int)$r['fee_minor']!==$fee || (int)$r['net_minor']!==((int)$r['gross_minor']-(int)$r['fee_minor']-(int)$r['refund_minor'])) { $state='mismatch';$reason='Απόκλιση audit / τοπικού ledger'; }
    elseif($r['audit_state']==='matched') { $state='matched';$reason='Τοπική συμφωνία audit — όχι επιβεβαίωση payout'; }
    elseif($r['audit_state']==='mismatch') { $state='mismatch';$reason='Το audit σημειώνει απόκλιση'; }
    $stats[$state]++;
    $report[]=['row'=>$r,'state'=>$state,'reason'=>$reason,'gross'=>$gross,'fee'=>$fee,'reserved'=>$reserved];
}
// Read-only filters apply to the report and its CSV export; original ledger is never changed.
$allowedStates=['all','missing','review','mismatch','matched'];
$filterState=(string)($_GET['state']??'all');
if(!in_array($filterState,$allowedStates,true)) $filterState='all';
$allowedModes=['all','test','live'];
$filterMode=(string)($_GET['environment']??'all');
if(!in_array($filterMode,$allowedModes,true)) $filterMode='all';
$filteredReport=array_values(array_filter($report,static function(array $item)use($filterState,$filterMode):bool {
 $mode=strtolower((string)($item['row']['mode']??''));
 $isTest=in_array($mode,['test','sandbox'],true);
 return ($filterState==='all'||$item['state']===$filterState) && ($filterMode==='all'||($filterMode==='test'?$isTest:!$isTest));
}));
$filteredCount=count($filteredReport);
if(isset($_GET['export']) && $_GET['export']==='csv' && !$error) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="r22-reconciliation-report.csv"');
    header('Cache-Control: no-store');
    $out=fopen('php://output','w'); fwrite($out,"\xEF\xBB\xBF");
    fputcsv($out,['Payment ID','Order ID','Environment','Gateway','Payment status','Gross minor','Fee minor','Reserved refunds minor','Audit state','Review state','Reason']);
    foreach($filteredReport as $item) { $r=$item['row']; fputcsv($out,[$r['id'],$r['order_id'],$r['mode'],$r['gateway'],$r['status'],$item['gross'],$item['fee'],$item['reserved'],$r['audit_state'],$item['state'],$item['reason']]); }
    fclose($out); exit;
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>R22 · Reconciliation Review</title><link rel="stylesheet" href="/assets/css/r22-control.css?v=2"><style>.toolbar{display:flex;gap:12px;align-items:center;justify-content:space-between;flex-wrap:wrap}.action{display:inline-block;background:#175bce;color:white;text-decoration:none;padding:10px 15px;border-radius:9px;font-weight:700}.notice{background:#fff8e8;border:1px solid #ead8a9;padding:14px;border-radius:10px;color:#704c12}.status{font-weight:800}.status.matched{color:#13633c}.status.mismatch{color:#a42b2b}.status.missing,.status.review{color:#865b0a}td,th{font-size:13px!important;color:#183254!important;opacity:1!important}td{vertical-align:top}.r226-filters{display:flex;flex-wrap:wrap;align-items:end;gap:12px;margin:14px 0 18px}.r226-filters label{display:grid;gap:5px;font-weight:700;font-size:12px;color:#17345d}.r226-filters select{padding:10px;border:1px solid #cbd9ec;border-radius:8px;background:#fff;color:#17345d;min-width:170px}.r226-filters button{background:#1556c0;color:#fff;border:0;border-radius:8px;padding:11px 15px;font-weight:700;cursor:pointer}.r226-filters span{font-size:12px;color:#435b7c}.r226-warning{color:#7c4c12;font-size:12px}</style><link rel="stylesheet" href="/assets/css/wn-r22-shared-sidebar.css?v=2202"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main><header><small>WEBNEXUS / R22</small><h1>Reconciliation Review</h1><p>Έλεγχος αποκλίσεων μεταξύ τοπικών πληρωμών και audit. Μόνο ανάγνωση.</p><strong class="pill">NO PROVIDER CALLS · NO MONEY MOVEMENT</strong></header><section class="cards"><article><span>Χωρίς audit</span><strong><?= $stats['missing'] ?></strong></article><article><span>Για έλεγχο</span><strong><?= $stats['review'] ?></strong></article><article><span>Αποκλίσεις</span><strong><?= $stats['mismatch'] ?></strong></article><article><span>Τοπικά συμφωνημένα</span><strong><?= $stats['matched'] ?></strong></article></section><section class="panel"><div class="toolbar"><h2>Αναφορά έως 500 πληρωμών</h2><a class="action" href="/admin/r22-statement-import.php">Ιστορικό CSV</a><a class="action" href="/admin/r22-statement-preview.php">Έλεγχος CSV παρόχου</a><?php if(!$error): ?><a class="action" href="?export=csv&amp;state=<?=e($filterState)?>&amp;environment=<?=e($filterMode)?>">Εξαγωγή CSV</a><?php endif; ?></div><form method="get" class="r226-filters"><label>Κατάσταση <select name="state"><?php foreach(['all'=>'Όλες','missing'=>'Χωρίς audit','review'=>'Για έλεγχο','mismatch'=>'Αποκλίσεις','matched'=>'Τοπικά συμφωνημένα'] as $v=>$label): ?><option value="<?=e($v)?>" <?=$filterState===$v?'selected':''?>><?=e($label)?></option><?php endforeach; ?></select></label><label>Περιβάλλον <select name="environment"><option value="all" <?=$filterMode==='all'?'selected':''?>>Όλα</option><option value="test" <?=$filterMode==='test'?'selected':''?>>Sandbox / Test</option><option value="live" <?=$filterMode==='live'?'selected':''?>>Production</option></select></label><button type="submit">Εφαρμογή φίλτρων</button><span><?= $filteredCount ?> από <?= count($report) ?> εγγραφές</span></form><p class="notice">Οι εγγραφές Sandbox δεν είναι πραγματικά έσοδα. Το «matched» αφορά μόνο το τοπικό audit, όχι επιβεβαιωμένη τραπεζική εκκαθάριση. Ποσά refund με κατάσταση approved/submitted/succeeded/unknown εμφανίζονται ως δεσμευμένα, όχι ως αποδεδειγμένα επιστραφέντα.</p><?php if($error): ?><p class="alert"><?=e($error)?></p><?php else: ?><div class="scroll"><table><thead><tr><th>Payment</th><th>Order</th><th>Περιβάλλον</th><th>Ποσό</th><th>Προμήθεια</th><th>Refund reserve</th><th>Audit</th><th>Έλεγχος</th></tr></thead><tbody><?php foreach($filteredReport as $item): $r=$item['row']; ?><tr><td>#<?=(int)$r['id']?><small><?=e((string)$r['gateway'])?></small></td><td><?= $r['order_id']===null?'—':'#'.(int)$r['order_id'] ?></td><td><?=e((string)$r['mode'])?><small><?=e((string)$r['status'])?></small></td><td><?= $item['gross']===null?'—':e(WnR22Money::format($item['gross'])) ?></td><td><?= $item['fee']===null?'—':e(WnR22Money::format($item['fee'])) ?></td><td><?=e(WnR22Money::format($item['reserved']))?></td><td><?=e((string)($r['audit_state']??'—'))?></td><td><span class="status <?=e($item['state'])?>"><?=e(strtoupper($item['state']))?></span><small><?=e($item['reason'])?></small></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section></main></body></html>

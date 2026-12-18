<?php
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, no-cache, must-revalidate, private');
header('X-Robots-Tag: noindex, nofollow', true);
header('X-Content-Type-Options: nosniff');
$tables=['pointer_contact_executions','domains','domain_registration_snapshots','provisioning_jobs','hpf_provisioning_events'];
$out=[];$error='';
try {
 $schema=$pdo->query("SELECT TABLE_NAME,COLUMN_NAME,DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()")->fetchAll(PDO::FETCH_ASSOC);
 $columns=[];
 foreach($schema as $c){$columns[$c['TABLE_NAME']][$c['COLUMN_NAME']]=$c['DATA_TYPE'];}
 foreach($tables as $t){
  if(!isset($columns[$t])){$out[$t]=['exists'=>false];continue;}
  $cols=$columns[$t];
  $entry=['exists'=>true,'count'=>(int)$pdo->query('SELECT COUNT(*) FROM `'.$t.'`')->fetchColumn(),'columns'=>array_keys($cols),'groups'=>[],'references'=>[]];
  foreach($cols as $col=>$type){
   if(preg_match('/^(status|state|environment|mode|provider|action|operation|result|event_type|job_type|kind)$/i',$col)){
    $sql='SELECT `'.$col.'` AS v, COUNT(*) AS n FROM `'.$t.'` GROUP BY `'.$col.'` ORDER BY n DESC LIMIT 25';
    $rows=$pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $entry['groups'][$col]=array_map(static fn($r)=>['value'=>mb_substr((string)($r['v']??'(NULL)'),0,70),'count'=>(int)$r['n']],$rows);
   }
   if(preg_match('/(provider.*(ref|id)|external.*(ref|id)|registrar.*(ref|id)|transaction.*(ref|id))/i',$col)){
    $sql='SELECT COUNT(*) FROM `'.$t.'` WHERE `'.$col.'` IS NOT NULL AND TRIM(CAST(`'.$col.'` AS CHAR)) <> \'\'';
    $entry['references'][$col]=(int)$pdo->query($sql)->fetchColumn();
   }
  }
  $out[$t]=$entry;
 }
}catch(Throwable $ex){$error='Database metadata could not be read. Review server error logs; no data was modified.';}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>WebNexus | Provider Safety Review</title><style>body{margin:0;background:#081421;color:#edf5ff;font:14px system-ui,Arial}.wrap{max-width:1050px;margin:45px auto;padding:0 20px}h1{font-size:28px}.panel{background:#102238;border:1px solid #2a435b;border-radius:14px;padding:20px;margin:16px 0}.warning{background:#32271b;border-color:#9e733b}p,small{color:#bed0df;line-height:1.6}table{width:100%;border-collapse:collapse;margin:10px 0}td,th{text-align:left;border-bottom:1px solid #30465a;padding:9px;word-break:break-word}th{color:#9fd6f5}code{color:#a7e1ff}a{color:#9fd6f5}ul{line-height:1.8}.muted{color:#9eb4c6}</style><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><a href="test-data-reset.php">← Safe Reset</a><h1>R2C Step 2A.1 — Provider safety review</h1><div class="panel warning"><strong>READ ONLY — RESET REMAINS LOCKED.</strong><p>Εμφανίζονται μόνο πλήθη, ονόματα στηλών και συγκεντρωτικές καταστάσεις. Δεν εμφανίζονται προσωπικά στοιχεία, domain names, provider IDs ή credentials. Η αναφορά δεν αποδεικνύει ότι δεν έγινε εξωτερική κατοχύρωση.</p></div><?php if($error):?><div class="panel"><?=e($error)?></div><?php endif;?><?php foreach($out as $t=>$r):?><section class="panel"><h2><code><?=e($t)?></code></h2><?php if(!$r['exists']):?><p>Ο πίνακας δεν υπάρχει.</p><?php else:?><p><b><?=e($r['count'])?></b> εγγραφές</p><h3>Columns (schema only)</h3><p class="muted"><?=e(implode(' · ',$r['columns']))?></p><?php if($r['references']):?><h3>Non-empty external references</h3><table><tr><th>Column</th><th>Records</th></tr><?php foreach($r['references'] as $c=>$n):?><tr><td><?=e($c)?></td><td><?=e($n)?></td></tr><?php endforeach;?></table><?php endif;?><?php foreach($r['groups'] as $c=>$rows):?><h3><?=e($c)?> — grouped values</h3><table><tr><th>Value</th><th>Records</th></tr><?php foreach($rows as $v):?><tr><td><?=e($v['value'])?></td><td><?=e($v['count'])?></td></tr><?php endforeach;?></table><?php endforeach;?><?php endif;?></section><?php endforeach;?><div class="panel warning"><strong>Next step:</strong> Send a screenshot of this report. Independently verify any external registrations in the Pointer dashboard. Do not run Reset until the review is complete.</div><small>After review, remove <code>portal/admin/test-reset-provider-review.php</code> from the server.</small></main><script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>

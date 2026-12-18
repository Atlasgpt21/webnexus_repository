<?php
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
$targets=['wn_provisioning_authorizations','pointer_contact_executions','domains','domain_registration_snapshots','provisioning_jobs','hpf_provisioning_events'];
$report=[];$warnings=[];
try {
 $s=$pdo->query("SELECT TABLE_NAME,COLUMN_NAME,DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()");
 $cols=[];foreach($s as $r)$cols[$r['TABLE_NAME']][$r['COLUMN_NAME']]=$r['DATA_TYPE'];
 $fks=$pdo->query("SELECT TABLE_NAME,COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
 foreach($targets as $t){
  if(!isset($cols[$t])){$report[$t]=['present'=>false];continue;}
  $n=(int)$pdo->query('SELECT COUNT(*) FROM `'.$t.'`')->fetchColumn();
  $entry=['present'=>true,'count'=>$n,'columns'=>array_keys($cols[$t]),'groups'=>[],'external_refs'=>[],'foreign_keys'=>[]];
  foreach($cols[$t] as $c=>$type){
   if(preg_match('/^(status|state|mode|environment|action|provider|event_type)$/i',$c)){
    $rows=$pdo->query('SELECT `'.$c.'` AS v,COUNT(*) AS n FROM `'.$t.'` GROUP BY `'.$c.'` ORDER BY n DESC LIMIT 30')->fetchAll(PDO::FETCH_ASSOC);
    $entry['groups'][$c]=array_map(static fn($r)=>['value'=>mb_substr((string)($r['v']??'NULL'),0,65),'count'=>(int)$r['n']],$rows);
   }
   if(preg_match('/(provider.*(ref|id|handle)|registrar.*(ref|id)|external.*(ref|id)|transaction.*(ref|id))/i',$c)){
    $entry['external_refs'][$c]=(int)$pdo->query('SELECT COUNT(*) FROM `'.$t.'` WHERE `'.$c.'` IS NOT NULL AND TRIM(CAST(`'.$c.'` AS CHAR))<>\'\'')->fetchColumn();
   }
  }
  foreach($fks as $fk)if($fk['TABLE_NAME']===$t||$fk['REFERENCED_TABLE_NAME']===$t)$entry['foreign_keys'][]=$fk;
  $report[$t]=$entry;
  if($n && $t==='wn_provisioning_authorizations')$warnings[]='Provisioning authorizations exist: verify whether any authorizations remain valid.';
  if($n && $t==='pointer_contact_executions')$warnings[]='Pointer contact executions exist: verify externally before deleting.';
  foreach($entry['external_refs'] as $c=>$cnt)if($cnt)$warnings[]="$t.$c has $cnt external references.";
 }
}catch(Throwable $e){$warnings[]='Database inspection failed; no changes were made.';}
function esc($x){return htmlspecialchars((string)$x,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>WebNexus | Reset R2 Inspection</title><style>body{margin:0;background:#081421;color:#e9f3ff;font:15px system-ui,Arial}.wrap{max-width:1100px;margin:50px auto;padding:0 22px}.hero{padding:28px;border:1px solid #365778;border-radius:20px;background:linear-gradient(135deg,#112b4b,#0d1b2e)}.tag{color:#7bbcff;letter-spacing:.13em;font-size:12px;font-weight:800}h1{margin:12px 0;font-size:30px}p{color:#aec6dc;line-height:1.65}.panel{padding:23px;margin-top:18px;border:1px solid #29425b;border-radius:16px;background:#11243b}.warn{border-color:#b17b35;background:#30281e}code{color:#a7dcff}table{width:100%;border-collapse:collapse;margin-top:12px}th,td{border-bottom:1px solid #30465c;padding:10px;text-align:left}th{color:#8fd0ff}.muted{color:#a5bbce}a{color:#7dcaff}.chip{display:inline-block;background:#1a3d62;border-radius:8px;padding:6px 10px;margin:4px}ul{line-height:1.9}</style><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><a href="test-data-reset.php">← Safe Test Reset</a><div class="hero"><div class="tag">WEBNEXUS · SAFE TEST</div><h1>Reset R2 — Dependency Inspection</h1><p>Μόνο ανάγνωση. Ελέγχονται οι κρίσιμοι πίνακες, οι καταστάσεις, οι εξωτερικές αναφορές και τα foreign keys. Δεν εμφανίζονται προσωπικά δεδομένα ή αναγνωριστικά παρόχων.</p></div><div class="panel warn"><strong>RESET LOCKED — Δεν πραγματοποιείται διαγραφή</strong><ul><?php foreach($warnings as $w):?><li><?=esc($w)?></li><?php endforeach;?></ul><p>Ακόμη και αν τα δεδομένα χαρακτηρίζονται δοκιμαστικά, απαιτείται ανεξάρτητη επιβεβαίωση Pointer/WHM/Revolut πριν από οποιοδήποτε reset.</p></div><?php foreach($report as $name=>$r):?><section class="panel"><h2><code><?=esc($name)?></code></h2><?php if(!$r['present']):?><p>Ο πίνακας δεν υπάρχει.</p><?php else:?><p><strong><?=esc($r['count'])?></strong> εγγραφές</p><p class="muted">Στήλες: <?=esc(implode(' · ',$r['columns']))?></p><?php foreach($r['groups'] as $field=>$rows):?><h3><?=esc($field)?></h3><table><tr><th>Κατάσταση</th><th>Εγγραφές</th></tr><?php foreach($rows as $v):?><tr><td><?=esc($v['value'])?></td><td><?=esc($v['count'])?></td></tr><?php endforeach;?></table><?php endforeach;?><?php if($r['external_refs']):?><h3>Εξωτερικές αναφορές</h3><?php foreach($r['external_refs'] as $c=>$n):?><span class="chip"><?=esc($c)?>: <?=esc($n)?></span><?php endforeach;?><?php endif;?><h3>Foreign key dependencies</h3><?php if(!$r['foreign_keys']):?><p>Δεν υπάρχουν δηλωμένα foreign keys για τον πίνακα.</p><?php else:?><ul><?php foreach($r['foreign_keys'] as $fk):?><li><?=esc($fk['TABLE_NAME'].'.'.$fk['COLUMN_NAME'].' → '.$fk['REFERENCED_TABLE_NAME'].'.'.$fk['REFERENCED_COLUMN_NAME'])?></li><?php endforeach;?></ul><?php endif;?><?php endif;?></section><?php endforeach;?></main><script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>
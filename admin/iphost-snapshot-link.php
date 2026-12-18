<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();if(!admin()){http_response_code(403);exit('Forbidden');}
require_once __DIR__.'/../includes/wn-iphost-snapshot-link.php';
header('Cache-Control: no-store, private, max-age=0');
$id=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT) ?: 0;
if($id<1){http_response_code(400);exit('Missing order_id');}
$error='';$done=null;
if($_SERVER['REQUEST_METHOD']==='POST'){
 if(!verify_csrf())$error='Invalid CSRF';
 else try{$done=wn_sl_apply($pdo,$id);}catch(Throwable $e){error_log('WN snapshot link: '.$e->getMessage());$error='Link failed; inspect server logs';}
}
try{$preview=wn_sl_match($pdo,$id);}catch(Throwable $e){error_log('WN snapshot preview: '.$e->getMessage());$preview=['status'=>'error','eligible'=>[]];}
function sl_h($s){return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>IPHOST Snapshot Link</title><style>body{font:16px system-ui;background:#eff4fc;color:#15284c;margin:0;padding:35px}.panel{max-width:780px;margin:auto;background:white;padding:30px;border-radius:18px;box-shadow:0 10px 40px #203f6a20}button{background:#1764ed;color:white;border:0;padding:13px 20px;border-radius:9px;cursor:pointer}code{background:#e9eff8;padding:4px 8px}li{margin:8px 0}.warning{color:#a14c09}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="panel"><h1>IPHOST Contact → Domain Snapshot</h1><p>Παραγγελία <strong>#<?=sl_h(str_pad((string)$id,6,'0',STR_PAD_LEFT))?></strong> · Τοπική συμφωνία στοιχείων, χωρίς κλήση στην IPHOST.</p><p>Κατάσταση: <code><?=sl_h($preview['status'])?></code></p><p>Κατάλληλα snapshots: <strong><?=count($preview['eligible'])?></strong></p><?php if(!empty($preview['rejected'])):?><p class="warning">Ασυμφωνίες:</p><ul><?php foreach($preview['rejected'] as $v):?><li><?=sl_h($v)?></li><?php endforeach;?></ul><?php endif;?><?php if($error):?><p class="warning"><?=sl_h($error)?></p><?php endif;?><?php if($done):?><p>Ενημερώθηκαν <?=sl_h($done['updated']??0)?> εγγραφές.</p><?php endif;?><?php if($preview['eligible']):?><form method="post"><input type="hidden" name="csrf" value="<?=sl_h(csrf())?>"><button type="submit">Σύνδεση επαφής στο Snapshot</button></form><?php else:?><p>Δεν θα γίνει αλλαγή. Ελέγξτε τα στοιχεία του κατόχου και της επαφής.</p><?php endif;?><p><a href="wn-live-order-monitor.php">Επιστροφή στον Live Order Monitor</a></p></main></body></html>

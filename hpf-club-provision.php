<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require __DIR__.'/includes/hpf_service.php';
require __DIR__.'/includes/hpf_hostinger.php';
require_auth();
if(!admin()){http_response_code(403);exit('Forbidden');}
hpf_ensure_schema($pdo);
$id=(int)($_GET['id']??$_POST['id']??0);
$q=$pdo->prepare("SELECT * FROM hpf_clubs WHERE id=?");$q->execute([$id]);$c=$q->fetch();
if(!$c){http_response_code(404);exit('Club not found');}
$cfg=hpf_hostinger_cfg();$msg='';$kind='';$waiting=false;
$health=hpf_engine_health($cfg['engine_health_url']);
$ready=$health['ok']&&!empty($health['data']['ok'])&&($health['data']['database']??'')==='connected';
$host=$c['slug'].'.hpf.gr';
$public=hpf_public_https_check($host);
if($public['ok'] && ($c['site_status']??'')!=='ACTIVE'){
 hpf_mark_public_ready($pdo,$id,$host);
 $q=$pdo->prepare("SELECT * FROM hpf_clubs WHERE id=?");$q->execute([$id]);$c=$q->fetch();
}
if($_SERVER['REQUEST_METHOD']==='POST'){
 if(!verify_csrf()){http_response_code(419);exit('Invalid CSRF token');}
 if(($_POST['confirm']??'')!=='PROVISION'){$msg='Απαιτείται ρητή επιβεβαίωση.';$kind='bad';}
 elseif(!$ready){$msg='STOP: Το HPF Engine health check δεν είναι πράσινο.';$kind='bad';}
 elseif($cfg['sync_shared_secret']===''){$msg='STOP: Δεν έχει ρυθμιστεί το Engine Sync Secret στο private configuration του WebNexus.';$kind='bad';}
 else{
  $sub=hpf_hostinger_create_subdomain($c['slug']);
  if(!$sub['ok']){
   $msg='Hostinger provisioning failed: HTTP '.$sub['status'].' '.$sub['error'];$kind='bad';
   hpf_event($pdo,$id,'HOSTINGER_PROVISION_FAILED','FAILED',$msg,'LIVE');
  }else{
   hpf_event($pdo,$id,'HOSTINGER_SUBDOMAIN_READY','PROVISIONED',($sub['data']['already_exists']??false)?'Subdomain already existed; continuing idempotently.':'Subdomain provisioned on Hostinger.');
   $payload=hpf_build_engine_payload($pdo,$id);$sync=hpf_engine_sync($cfg,$payload);
   if(!$sync['ok']){
    $msg='Το subdomain είναι έτοιμο, αλλά το tenant sync απέτυχε (HTTP '.$sync['status'].'). Μπορείς να ξαναπατήσεις Provision με ασφάλεια.';$kind='bad';
    hpf_event($pdo,$id,'ENGINE_SYNC_FAILED','FAILED',$msg,'LIVE');
    $pdo->prepare("UPDATE hpf_clubs SET provisioning_status='PARTIAL',site_status='PROVISIONED' WHERE id=?")->execute([$id]);
   }else{
    hpf_event($pdo,$id,'ENGINE_SYNC_SUCCESS','SYNCED','Hostinger subdomain + signed tenant sync completed.','LIVE');
    $check=hpf_mark_public_ready($pdo,$id,$host);
    if($check['ok']){
     $msg='Provisioning ολοκληρώθηκε και το HTTPS site είναι διαθέσιμο.';$kind='good';
    }else{
     $msg='Subdomain + Engine Sync ολοκληρώθηκαν. Περιμένουμε ενεργοποίηση SSL/HTTPS από τη Hostinger.';$kind='wait';$waiting=true;
     hpf_event($pdo,$id,'PUBLIC_HTTPS_WAIT','WAITING_SSL','Waiting for public HTTPS readiness.','LIVE');
    }
   }
  }
  $q=$pdo->prepare("SELECT * FROM hpf_clubs WHERE id=?");$q->execute([$id]);$c=$q->fetch();
  $public=hpf_public_https_check($host);
 }
}
$complete=(($c['site_status']??'')==='ACTIVE' && $public['ok']);
$waiting=$waiting || in_array(($c['site_status']??''),['WAITING_SSL'],true);
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Provision <?=e($c['name'])?></title><link rel="stylesheet" href="/assets/css/webnexus-v2.css?v=r20.20.1"><link rel="stylesheet" href="/assets/css/webnexus-premium-global.css?v=9.0.0"></head><body class="app-page"><div class="admin-wrap"><header class="admin-header"><a class="logo" href="/"><img class="official-logo" src="/assets/img/webnexus-logo-official.png"></a><a class="back-link" href="/hpf-club.php?id=<?=$id?>">← Club 360°</a></header><main class="admin-content hpf-shell"><div class="hpf-topbar"><div class="hpf-title-wrap"><div class="eyebrow"><span></span> FULL-LIFECYCLE PROVISIONING</div><h1><?=e($host)?></h1><p class="lead">Hostinger → Engine Sync → SSL/HTTPS verification → Active.</p></div><span id="topStatus" class="hpf-status <?=$complete?'good':($cfg['live_enabled']?'bad':'test')?>"><?=$complete?'ACTIVE':($cfg['live_enabled']?'LIVE ENABLED':'LOCKED')?></span></div>
<?php if($msg):?><div id="resultLine" class="club360-statusline"><span class="club360-dot"></span><div><b><?=e($msg)?></b><small><?=$waiting?'Η σελίδα ελέγχει αυτόματα το HTTPS μέχρι να γίνει διαθέσιμο.':'Το αποτέλεσμα καταγράφηκε στο Activity Timeline.'?></small></div><span id="resultBadge" class="hpf-status <?=$kind?>"><?=$kind==='good'?'COMPLETE':($kind==='wait'?'WAITING SSL':'STOP')?></span></div><?php endif;?>
<section class="hpf-panel"><div class="hpf-panel-head"><div><h2>Provisioning lifecycle</h2><p>Ο σύλλογος γίνεται ACTIVE μόνο όταν το public HTTPS endpoint λειτουργεί πραγματικά.</p></div></div><div class="hpf-panel-body"><div class="provider-grid">
<div><small>HOSTINGER API</small><b><?=$cfg['token']!==''?'CONFIGURED':'MISSING'?></b></div>
<div><small>ENGINE HEALTH</small><b><?=$ready?'READY · DB CONNECTED':'NOT READY'?></b></div>
<div><small>SYNC SECRET</small><b><?=$cfg['sync_shared_secret']!==''?'CONFIGURED · HIDDEN':'MISSING'?></b></div>
<div><small>PUBLIC HTTPS</small><b id="httpsState"><?=$public['ok']?'READY · HTTP '.$public['status']:($waiting?'WAITING FOR SSL':'NOT READY')?></b></div>
<div><small>TARGET</small><b><?=e($host)?> → <?=e($cfg['engine_directory'])?></b></div>
<div><small>SERVICE STATUS</small><b id="serviceState"><?=e($c['site_status']??'NOT_CREATED')?></b></div>
</div><div class="provider-note">Idempotent workflow: υπάρχον subdomain δεν δημιουργείται δεύτερη φορά. Μετά το Engine Sync, το WebNexus περιμένει και επαληθεύει SSL/HTTPS πριν σημειώσει το site ως ACTIVE.</div></div></section>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="confirm" value="PROVISION"><button class="hpf-btn primary" type="submit" <?=(!$cfg['live_enabled']||!$ready||$cfg['token']===''||$cfg['username']===''||$cfg['sync_shared_secret']===''||$complete)?'disabled':''?>><?=$complete?'Provisioning Complete':'Provision & Sync'?></button></form>
</main></div>
<?php if($waiting && !$complete):?><script>
(()=>{let tries=0,max=36,timer=null;
const check=async()=>{tries++;try{
 const fd=new FormData();fd.append('id','<?=$id?>');fd.append('csrf','<?=e(csrf())?>');
 const r=await fetch('/hpf-club-provision-check.php',{method:'POST',body:fd,credentials:'same-origin'});
 const j=await r.json();
 if(j.public_ready){
  document.getElementById('httpsState').textContent='READY · HTTP '+j.http_status;
  document.getElementById('serviceState').textContent='ACTIVE';
  document.getElementById('topStatus').textContent='ACTIVE';
  document.getElementById('topStatus').className='hpf-status good';
  const b=document.getElementById('resultBadge');if(b){b.textContent='COMPLETE';b.className='hpf-status good';}
  const line=document.querySelector('#resultLine b');if(line)line.textContent='Provisioning ολοκληρώθηκε και το HTTPS site είναι διαθέσιμο.';
  clearInterval(timer);return;
 }
 document.getElementById('httpsState').textContent='WAITING FOR SSL'+(j.http_status?' · HTTP '+j.http_status:'');
 if(tries>=max)clearInterval(timer);
}catch(e){if(tries>=max)clearInterval(timer);}};
timer=setInterval(check,10000);setTimeout(check,1500);
})();
</script><?php endif;?>
</body></html>
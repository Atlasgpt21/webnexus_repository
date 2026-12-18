<?php

declare(strict_types=1);
function hpf_media_upload(string $field, string $kind, int $clubId): ?string {
    if (empty($_FILES[$field]) || !is_array($_FILES[$field]) || ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    $f=$_FILES[$field];
    if (($f['error'] ?? UPLOAD_ERR_OK)!==UPLOAD_ERR_OK) throw new RuntimeException('Η μεταφόρτωση της εικόνας απέτυχε.');
    if (($f['size'] ?? 0)>8*1024*1024) throw new RuntimeException('Η εικόνα δεν μπορεί να ξεπερνά τα 8 MB.');
    $fi=new finfo(FILEINFO_MIME_TYPE); $mime=$fi->file($f['tmp_name']);
    $ext=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'][$mime]??null;
    if(!$ext) throw new RuntimeException('Επιτρέπονται JPG, PNG και WEBP.');
    $dir=__DIR__.'/uploads/hpf/'.max(1,$clubId).'/'.$kind;
    if(!is_dir($dir)&&!mkdir($dir,0755,true)) throw new RuntimeException('Δεν ήταν δυνατή η δημιουργία φακέλου εικόνων.');
    $name=date('YmdHis').'-'.bin2hex(random_bytes(6)).'.'.$ext;
    if(!move_uploaded_file($f['tmp_name'],$dir.'/'.$name)) throw new RuntimeException('Δεν ήταν δυνατή η αποθήκευση της εικόνας.');
    $scheme=(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')?'https':'http';
    return $scheme.'://'.($_SERVER['HTTP_HOST']??'').'/uploads/hpf/'.max(1,$clubId).'/'.$kind.'/'.$name;
}

require __DIR__.'/includes/bootstrap.php';
require __DIR__.'/includes/hpf_service.php';
require __DIR__.'/includes/hpf_hostinger.php';
require_auth(); if(!admin()){http_response_code(403);exit('Forbidden');}
hpf_ensure_schema($pdo);
$id=(int)($_GET['id']??$_POST['id']??0);
$q=$pdo->prepare("SELECT * FROM hpf_clubs WHERE id=?");$q->execute([$id]);$c=$q->fetch();
if(!$c){http_response_code(404);exit('Club not found');}
$msg='';$err='';
if($_SERVER['REQUEST_METHOD']==='POST'){
    $mediaClubId=(int)($_GET['id'] ?? $_POST['club_id'] ?? 0);
    $uploadedNews=hpf_media_upload('news_image','news',$mediaClubId);
    $uploadedSponsor=hpf_media_upload('sponsor_logo','sponsors',$mediaClubId);
    $uploadedHero=hpf_media_upload('hero_image','hero',$mediaClubId);
    $uploadedSport=hpf_media_upload('sport_image','sports',$mediaClubId);
    if($uploadedNews!==null) $_POST['image_url']=$uploadedNews;
    if($uploadedSponsor!==null) $_POST['logo_url']=$uploadedSponsor;
    if($uploadedHero!==null) $_POST['hero_image_url']=$uploadedHero;
    if($uploadedSport!==null) $_POST['sport_image_url']=$uploadedSport;

 if(!verify_csrf()){http_response_code(419);exit('Invalid CSRF token');}
 $a=(string)($_POST['action']??'');
 try{
  if($a==='save_content'){
   $st=$pdo->prepare("INSERT INTO hpf_site_content(hpf_club_id,hero_kicker,hero_title,hero_text,hero_image_url,about_title,about_text,contact_title) VALUES(?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE hero_kicker=VALUES(hero_kicker),hero_title=VALUES(hero_title),hero_text=VALUES(hero_text),hero_image_url=VALUES(hero_image_url),about_title=VALUES(about_title),about_text=VALUES(about_text),contact_title=VALUES(contact_title)");
   $heroImg=$uploadedHero??(string)($x['hero_image_url']??'');$st->execute([$id,trim((string)$_POST['hero_kicker']),trim((string)$_POST['hero_title']),trim((string)$_POST['hero_text']),$heroImg,trim((string)$_POST['about_title']),trim((string)$_POST['about_text']),trim((string)$_POST['contact_title'])]);
   hpf_event($pdo,$id,'SITE_CONTENT_UPDATED','READY','Public website content updated.');$msg='Το περιεχόμενο αποθηκεύτηκε.';
  }elseif($a==='save_sports'){
   $catalog=hpf_catalog($pdo);
   $selectedSports=is_array($_POST['sports']??null)?array_values(array_filter(array_map('strval',$_POST['sports']))):[];
   if(!$selectedSports)throw new RuntimeException('Επίλεξε τουλάχιστον ένα αθλητικό τμήμα.');
   hpf_save_sports($pdo,$id,$selectedSports,$catalog);
   hpf_event($pdo,$id,'SPORTS_UPDATED','READY',count($selectedSports).' sports selected for next LIVE sync.');
   $msg=count($selectedSports).' αθλήματα αποθηκεύτηκαν. Πάτησε Publish / Sync Live για δημοσίευση.';
  }elseif($a==='save_sport_image'){
   $code=trim((string)($_POST['sport_code']??''));if($code==='')throw new RuntimeException('Μη έγκυρο άθλημα.');
   if($uploadedSport===null)throw new RuntimeException('Επίλεξε εικόνα αθλήματος.');
   $st=$pdo->prepare("INSERT INTO hpf_club_sport_media(hpf_club_id,sport_code,image_url) VALUES(?,?,?) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url)");
   $st->execute([$id,$code,$uploadedSport]);$msg='Η εικόνα του αθλήματος αποθηκεύτηκε.';
  }elseif($a==='add_news'){
   $title=trim((string)$_POST['news_title']); if($title==='')throw new RuntimeException('Ο τίτλος του νέου είναι υποχρεωτικός.');
   $dt=trim((string)$_POST['published_at']);$dt=$dt!==''?str_replace('T',' ',$dt).':00':date('Y-m-d H:i:s');
   $st=$pdo->prepare("INSERT INTO hpf_site_news(hpf_club_id,title,summary,body,image_url,published_at,is_published) VALUES(?,?,?,?,?,?,?)");
   $st->execute([$id,$title,trim((string)$_POST['summary']),trim((string)$_POST['body']),trim((string)$_POST['image_url']),$dt,isset($_POST['is_published'])?1:0]);$msg='Το νέο προστέθηκε.';
  }elseif($a==='edit_news'){
   $rid=(int)($_POST['row_id']??0);$title=trim((string)($_POST['news_title']??''));if($rid<1||$title==='')throw new RuntimeException('Μη έγκυρη ανακοίνωση.');
   $dt=trim((string)($_POST['published_at']??''));$dt=$dt!==''?str_replace('T',' ',$dt).(strlen($dt)===16?':00':''):null;
   $q=$pdo->prepare("SELECT image_url FROM hpf_site_news WHERE id=? AND hpf_club_id=?");$q->execute([$rid,$id]);$old=$q->fetchColumn();if($old===false)throw new RuntimeException('Η ανακοίνωση δεν βρέθηκε.');$img=$uploadedNews??(string)$old;
   $pdo->prepare("UPDATE hpf_site_news SET title=?,summary=?,body=?,image_url=?,published_at=?,is_published=? WHERE id=? AND hpf_club_id=?")->execute([$title,trim((string)($_POST['summary']??'')),trim((string)($_POST['body']??'')),$img,$dt,isset($_POST['is_published'])?1:0,$rid,$id]);$msg='Η ανακοίνωση ενημερώθηκε.';
  }elseif($a==='delete_news'){
   $pdo->prepare("DELETE FROM hpf_site_news WHERE id=? AND hpf_club_id=?")->execute([(int)$_POST['row_id'],$id]);$msg='Το νέο διαγράφηκε.';
  }elseif($a==='add_sponsor'){
   $name=trim((string)$_POST['sponsor_name']);if($name==='')throw new RuntimeException('Η ονομασία χορηγού είναι υποχρεωτική.');
   $pdo->prepare("INSERT INTO hpf_site_sponsors(hpf_club_id,name,logo_url,website_url,sort_order,active) VALUES(?,?,?,?,?,1)")->execute([$id,$name,trim((string)($_POST['logo_url']??'')),trim((string)$_POST['sponsor_url']),(int)$_POST['sort_order']]);$msg='Ο χορηγός προστέθηκε.';
  }elseif($a==='delete_sponsor'){
   $pdo->prepare("DELETE FROM hpf_site_sponsors WHERE id=? AND hpf_club_id=?")->execute([(int)$_POST['row_id'],$id]);$msg='Ο χορηγός διαγράφηκε.';
  }elseif($a==='publish_live'){
   $cfg=hpf_hostinger_cfg();$payload=hpf_build_engine_payload($pdo,$id);$r=hpf_engine_sync($cfg,$payload);
   if(!$r['ok']){
    $raw=is_string($r['raw']??null)?trim((string)$r['raw']):'';
    if(strlen($raw)>500)$raw=substr($raw,0,500).'…';
    throw new RuntimeException(
      'Το LIVE sync απέτυχε (HTTP '.(int)$r['status'].'). '.
      ($r['error']??'').
      ' | Config source: '.($cfg['config_source']??'NONE').
      ' | Configured URL: '.($r['configured_url']??'').
      ' | Effective URL: '.($r['effective_url']??'').
      ' | Response: '.($raw!==''?$raw:'[empty]')
    );
   }
   $rd=is_array($r['data']??null)?$r['data']:[];$ver=(string)($rd['version']??'unknown');$ep=(string)($rd['endpoint']??basename((string)($r['effective_url']??$r['configured_url']??'')));$sc=(int)($rd['sports_received']??count($payload['sports']??[]));$ss=(int)($rd['sports_saved']??$sc);
   hpf_event($pdo,$id,'CONTENT_SYNC_SUCCESS','ACTIVE','Website content published via '.$ep.' · '.$ver.' · sports sent '.$sc.' / saved '.$ss.'.','LIVE');$msg='LIVE sync επιτυχές · '.$ep.' · '.$ver.' · αθλήματα '.$sc.' σταλμένα / '.$ss.' αποθηκευμένα · HTTP '.(int)$r['status'].'.';
  }
 }catch(Throwable $e){$err=$e->getMessage();}
}
$q=$pdo->prepare("SELECT * FROM hpf_site_content WHERE hpf_club_id=?");$q->execute([$id]);$x=$q->fetch()?:[];
$q=$pdo->prepare("SELECT * FROM hpf_site_news WHERE hpf_club_id=? ORDER BY COALESCE(published_at,created_at) DESC,id DESC");$q->execute([$id]);$news=$q->fetchAll();
$q=$pdo->prepare("SELECT * FROM hpf_site_sponsors WHERE hpf_club_id=? ORDER BY sort_order,name");$q->execute([$id]);$sponsors=$q->fetchAll();
$host=$c['slug'].'.hpf.gr';
$q=$pdo->prepare("SELECT cs.sport_code,cs.sport_name,COALESCE(sm.image_url,'') image_url FROM hpf_club_sports cs LEFT JOIN hpf_club_sport_media sm ON sm.hpf_club_id=cs.hpf_club_id AND sm.sport_code=cs.sport_code WHERE cs.hpf_club_id=? AND cs.active=1 ORDER BY cs.sport_name");$q->execute([$id]);$sportMedia=$q->fetchAll();
$sportsCatalog=hpf_catalog($pdo);
$selectedSportCodes=array_map(static fn($v)=>strtoupper(str_replace('-', '_', (string)$v)),array_column($sportMedia,'sport_code'));
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Content Studio | WebNexus</title><link rel="stylesheet" href="/assets/css/webnexus-v2.css?v=r20.27.0">
<style>
.cms-tabs{display:flex;gap:10px;flex-wrap:wrap;margin:20px 0}.cms-tabs a{padding:10px 15px;border:1px solid #17354a;border-radius:12px;color:#dcecf7;text-decoration:none;background:#071826}.cms-tabs a:hover{border-color:#27c9e8}.cms-grid{display:grid;grid-template-columns:1.25fr .75fr;gap:18px}.cms-stack{display:grid;gap:18px}.cms-list{display:grid;gap:10px}.cms-row{display:grid;grid-template-columns:1fr auto;gap:14px;align-items:center;padding:14px;border:1px solid #153247;border-radius:14px;background:#071725}.cms-row small{display:block;color:#7893a7;margin-top:5px}.cms-empty{padding:24px;text-align:center;color:#7893a7;border:1px dashed #24465b;border-radius:14px}.cms-publish{display:flex;align-items:center;justify-content:space-between;gap:20px;padding:18px 20px;border:1px solid #126178;border-radius:16px;background:linear-gradient(135deg,#062330,#071827)}textarea{min-height:120px;resize:vertical}.cms-danger{background:transparent;border:1px solid #61303a;color:#ff9da8;border-radius:10px;padding:8px 11px;cursor:pointer}@media(max-width:900px){.cms-grid{grid-template-columns:1fr}}
</style><link rel="stylesheet" href="/assets/css/webnexus-premium-global.css?v=9.0.0"></head><body class="app-page"><div class="admin-wrap"><header class="admin-header"><a class="logo" href="/"><img class="official-logo" src="/assets/img/webnexus-logo-official.png" alt="WebNexus"></a><a class="back-link" href="/hpf-club.php?id=<?=$id?>">← Club 360°</a></header><main class="admin-content hpf-shell">
<div class="hpf-topbar"><div class="hpf-title-wrap"><div class="eyebrow"><span></span> HPF CONTENT STUDIO</div><h1><?=e($c['name'])?></h1><p class="lead"><?=e($host)?> · Δημόσιο Website CMS</p></div><span class="hpf-status good">HPF LIVE</span></div>
<?php if($msg):?><div class="club360-statusline"><span class="club360-dot"></span><div><b><?=e($msg)?></b><small>Οι αλλαγές του CMS παραμένουν ελεγχόμενες από το WebNexus.</small></div><span class="hpf-status good">OK</span></div><?php endif;?>
<?php if($err):?><div class="hpf-alert error"><?=e($err)?></div><?php endif;?>
<div class="cms-tabs"><a href="#identity">Αρχική & Σύλλογος</a><a href="#news">Νέα</a><a href="#sponsors">Χορηγοί</a><a href="/hpf-club-website.php?id=<?=$id?>">Branding & Modules</a><a href="https://<?=e($host)?>" target="_blank" rel="noopener">Άνοιγμα Website ↗</a></div>

<form method="post" enctype="multipart/form-data" id="identity"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="action" value="save_content">
<section class="hpf-panel"><div class="hpf-panel-head"><div><h2>Αρχική & Ταυτότητα Συλλόγου</h2><p>Το βασικό editorial περιεχόμενο που εμφανίζεται στο δημόσιο site.</p></div></div><div class="hpf-panel-body"><div class="hpf-form-grid">
<div class="hpf-field"><label>Hero eyebrow</label><input name="hero_kicker" value="<?=e((string)($x['hero_kicker']??'ΑΘΛΗΤΙΚΟΣ ΣΥΛΛΟΓΟΣ'))?>"></div>
<div class="hpf-field"><label>Hero τίτλος</label><input name="hero_title" value="<?=e((string)($x['hero_title']??$c['name']))?>"></div>
<div class="hpf-field wide"><label>Hero κείμενο</label><textarea name="hero_text"><?=e((string)($x['hero_text']??'Η επίσημη ψηφιακή παρουσία του Συλλόγου.'))?></textarea></div>
<div class="hpf-field wide"><label>Hero εικόνα</label><?php if(!empty($x['hero_image_url'])):?><div style="margin:0 0 10px"><img src="<?=e((string)$x['hero_image_url'])?>" alt="Hero" style="width:100%;max-height:180px;object-fit:cover;border-radius:12px"></div><?php endif;?><input type="file" name="hero_image" accept="image/jpeg,image/png,image/webp"><small>Αθλητική κεντρική εικόνα JPG, PNG ή WEBP έως 8 MB.</small></div><div class="hpf-field"><label>Τίτλος ενότητας Συλλόγου</label><input name="about_title" value="<?=e((string)($x['about_title']??'Ο Σύλλογός μας'))?>"></div>
<div class="hpf-field"><label>Τίτλος επικοινωνίας</label><input name="contact_title" value="<?=e((string)($x['contact_title']??'Επικοινωνία'))?>"></div>
<div class="hpf-field wide"><label>Κείμενο Συλλόγου</label><textarea name="about_text"><?=e((string)($x['about_text']??''))?></textarea></div>
</div></div><div class="hpf-form-footer"><div><strong>Draft στο WebNexus</strong><small>Αποθήκευση χωρίς αυτόματη δημοσίευση.</small></div><button class="hpf-btn primary" type="submit">Αποθήκευση περιεχομένου</button></div></section></form>

<section class="hpf-panel" style="margin-bottom:22px"><div class="hpf-panel-head"><div><h2>Αθλητικά Τμήματα</h2><p>Εδώ ορίζονται τα αθλήματα που θα σταλούν στο site στο επόμενο Publish / Sync Live.</p></div><span class="hpf-status"><?=count($selectedSportCodes)?> ενεργά</span></div><div class="hpf-panel-body"><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="action" value="save_sports"><div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:10px 18px;margin-bottom:18px"><?php foreach($sportsCatalog as $sportCode=>$sportName):$norm=strtoupper(str_replace('-','_',trim((string)$sportCode)));?><label style="display:flex;align-items:center;gap:10px;padding:10px 12px;border:1px solid #173247;border-radius:10px;background:#071725"><input type="checkbox" name="sports[]" value="<?=e($sportCode)?>" <?=in_array($norm,$selectedSportCodes,true)?'checked':''?>><span><?=e($sportName)?></span></label><?php endforeach;?></div><button class="hpf-btn primary" type="submit">Αποθήκευση Αθλημάτων</button></form></div></section>

<section class="hpf-panel" style="margin-bottom:22px"><div class="hpf-panel-head"><div><h2>Εικόνες Αθλημάτων</h2><p>Το HPF χρησιμοποιεί αυτόματα εικόνα από το Sports Media Catalog. Προαιρετικά μπορείς να ορίσεις δική σου εικόνα.</p></div></div><div class="hpf-panel-body"><div class="cms-grid"><?php foreach($sportMedia as $sp): $code=preg_replace('/[^a-z0-9_-]+/','-',strtolower((string)$sp['sport_code']));$auto='/assets/hpf/sports/'.$code.'.webp';?><div class="cms-row" style="display:block"><div style="height:150px;border-radius:12px;background:center/cover url('<?=e($sp['image_url']?:$auto)?>'),linear-gradient(135deg,#123a5a,#071722);margin-bottom:12px"></div><b><?=e($sp['sport_name'])?></b><small><?=$sp['image_url']?'Εικόνα Συλλόγου':'Αυτόματη εικόνα Sports Catalog'?></small><form method="post" enctype="multipart/form-data" style="margin-top:10px"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="action" value="save_sport_image"><input type="hidden" name="sport_code" value="<?=e($sp['sport_code'])?>"><input type="file" name="sport_image" accept="image/jpeg,image/png,image/webp" required><button class="hpf-btn primary" type="submit" style="margin-top:8px">Αλλαγή εικόνας</button></form></div><?php endforeach;?></div></div></section>
<div class="cms-grid">
<section class="hpf-panel" id="news"><div class="hpf-panel-head"><div><h2>Νέα & Ανακοινώσεις</h2><p>Δημοσιευμένο περιεχόμενο του Συλλόγου.</p></div><span class="hpf-status"><?=count($news)?> ITEMS</span></div><div class="hpf-panel-body">
<form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="action" value="add_news"><div class="hpf-form-grid">
<div class="hpf-field wide"><label>Τίτλος</label><input name="news_title" required></div><div class="hpf-field wide"><label>Σύντομη περιγραφή</label><textarea name="summary"></textarea></div><div class="hpf-field wide"><label>Κείμενο</label><textarea name="body"></textarea></div><div class="hpf-field"><label>Εικόνα ανακοίνωσης</label><input type="file" name="news_image" accept="image/jpeg,image/png,image/webp" class="form-control"></div><div class="hpf-field"><label>Ημερομηνία</label><input type="datetime-local" name="published_at"></div><div class="hpf-field"><label><input type="checkbox" name="is_published" checked> Δημοσιευμένο</label></div></div><button class="hpf-btn primary" type="submit">+ Προσθήκη Νέου</button></form>
<hr style="border:0;border-top:1px solid #173247;margin:22px 0">
<div class="cms-list"><?php if(!$news):?><div class="cms-empty">Δεν υπάρχουν ακόμη νέα.</div><?php endif;?><?php foreach($news as $n):?><details class="cms-row" style="display:block"><summary style="cursor:pointer;display:flex;justify-content:space-between;gap:12px;align-items:center"><div><b><?=e($n['title'])?></b><small><?=e((string)($n['published_at']??''))?> · <?=$n['is_published']?'Published':'Draft'?></small></div><span class="hpf-status">EDIT</span></summary><form method="post" enctype="multipart/form-data" style="margin-top:16px"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="action" value="edit_news"><input type="hidden" name="row_id" value="<?=(int)$n['id']?>"><div class="hpf-form-grid"><div class="hpf-field wide"><label>Τίτλος</label><input name="news_title" value="<?=e($n['title'])?>" required></div><div class="hpf-field wide"><label>Σύντομη περιγραφή</label><textarea name="summary"><?=e((string)$n['summary'])?></textarea></div><div class="hpf-field wide"><label>Κείμενο</label><textarea name="body"><?=e((string)$n['body'])?></textarea></div><div class="hpf-field"><label>Νέα εικόνα (προαιρετικά)</label><?php if($n['image_url']):?><img src="<?=e((string)$n['image_url'])?>" alt="" style="width:100%;max-height:130px;object-fit:cover;border-radius:10px;margin-bottom:8px"><?php endif;?><input type="file" name="news_image" accept="image/jpeg,image/png,image/webp"></div><div class="hpf-field"><label>Ημερομηνία</label><input type="datetime-local" name="published_at" value="<?=e($n['published_at']?date('Y-m-d\TH:i',strtotime((string)$n['published_at'])):'')?>"></div><div class="hpf-field"><label><input type="checkbox" name="is_published" <?=$n['is_published']?'checked':''?>> Δημοσιευμένο</label></div></div><div style="display:flex;gap:10px;justify-content:flex-end"><button class="hpf-btn primary" type="submit">Αποθήκευση αλλαγών</button></div></form><form method="post" onsubmit="return confirm('Διαγραφή του νέου;')" style="margin-top:8px;text-align:right"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="action" value="delete_news"><input type="hidden" name="row_id" value="<?=(int)$n['id']?>"><button class="cms-danger">Διαγραφή</button></form></details><?php endforeach;?></div>
</div></section>

<section class="hpf-panel" id="sponsors"><div class="hpf-panel-head"><div><h2>Χορηγοί</h2><p>Λογότυπα και σύνδεσμοι συνεργατών.</p></div></div><div class="hpf-panel-body">
<form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="action" value="add_sponsor"><div class="hpf-form-grid">
<div class="hpf-field wide"><label>Ονομασία</label><input name="sponsor_name" required></div><div class="hpf-field wide"><label>Λογότυπο Χορηγού</label><input type="file" name="sponsor_logo" accept="image/jpeg,image/png,image/webp"><small>JPG, PNG ή WEBP έως 8 MB.</small></div><div class="hpf-field wide"><label>Website URL</label><input type="url" name="sponsor_url"></div><div class="hpf-field"><label>Σειρά</label><input type="number" name="sort_order" value="0"></div></div><button class="hpf-btn primary" type="submit">+ Προσθήκη Χορηγού</button></form>
<hr style="border:0;border-top:1px solid #173247;margin:22px 0">
<div class="cms-list"><?php if(!$sponsors):?><div class="cms-empty">Δεν υπάρχουν ακόμη χορηγοί.</div><?php endif;?><?php foreach($sponsors as $sp):?><div class="cms-row"><div><b><?=e($sp['name'])?></b><small>Sort: <?=(int)$sp['sort_order']?></small></div><form method="post" enctype="multipart/form-data" onsubmit="return confirm('Διαγραφή χορηγού;')"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="action" value="delete_sponsor"><input type="hidden" name="row_id" value="<?=(int)$sp['id']?>"><button class="cms-danger">Διαγραφή</button></form></div><?php endforeach;?></div>
</div></section></div>

<?php $diagCfg=hpf_hostinger_cfg(); ?>
<div class="cms-publish" style="margin-top:18px;border-style:dashed">
 <div>
  <strong>Sync Diagnostics · R20.27.0</strong>
  <small style="display:block;color:#8aa4b6;margin-top:4px">
   Config: <?=e((string)($diagCfg['config_source']??'NONE'))?><br>
   Endpoint: <?=e((string)($diagCfg['engine_sync_url']??''))?>
  </small>
 </div>
 <span class="hpf-status <?=str_contains((string)($diagCfg['engine_sync_url']??''),'sync-r20262.php')?'good':''?>">
  <?=str_contains((string)($diagCfg['engine_sync_url']??''),'sync-r20262.php')?'SYNC TARGET OK':'CHECK TARGET'?>
 </span>
</div>
<form method="post" enctype="multipart/form-data" style="margin-top:18px"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="action" value="publish_live"><div class="cms-publish"><div><strong>Publish to HPF LIVE</strong><small style="display:block;color:#8aa4b6;margin-top:4px">Υπογεγραμμένο Tenant Sync. Δεν δημιουργεί νέο subdomain και δεν επηρεάζει άλλα WebNexus subsystems.</small></div><button class="hpf-btn primary" type="submit" onclick="return confirm('Δημοσίευση των αλλαγών στο LIVE website;')">Publish Live →</button></div></form>
</main></div></body></html>
<?php
declare(strict_types=1);
function hpf_ensure_schema(PDO $pdo): void {
 $pdo->exec("CREATE TABLE IF NOT EXISTS hpf_sports_catalog(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,sport_code VARCHAR(80) NOT NULL UNIQUE,official_name VARCHAR(190) NOT NULL,active TINYINT(1) NOT NULL DEFAULT 1,source VARCHAR(80) NOT NULL DEFAULT 'GGA/e-Kouros 2026',created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME NULL,INDEX(active),INDEX(official_name)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 $cols=['service_start'=>"DATE NULL",'service_end'=>"DATE NULL",'subscription_status'=>"VARCHAR(30) NOT NULL DEFAULT 'PENDING'",'billing_status'=>"VARCHAR(30) NOT NULL DEFAULT 'NOT_BILLED'",'site_status'=>"VARCHAR(30) NOT NULL DEFAULT 'NOT_CREATED'",'portal_status'=>"VARCHAR(30) NOT NULL DEFAULT 'NOT_INCLUDED'",'portal_admin_password_hash'=>"VARCHAR(255) NULL"];
 foreach($cols as $n=>$d){$q=$pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='hpf_clubs' AND COLUMN_NAME=?");$q->execute([$n]);if(!(int)$q->fetchColumn())$pdo->exec("ALTER TABLE hpf_clubs ADD COLUMN `$n` $d");}
 
 $pdo->exec("CREATE TABLE IF NOT EXISTS hpf_site_settings(hpf_club_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,public_name VARCHAR(190) NULL,tagline VARCHAR(255) NULL,primary_color VARCHAR(20) NOT NULL DEFAULT '#19c6df',secondary_color VARCHAR(20) NOT NULL DEFAULT '#123a5a',logo_url VARCHAR(500) NULL,contact_email VARCHAR(190) NULL,contact_phone VARCHAR(80) NULL,address VARCHAR(255) NULL,theme_code VARCHAR(40) NOT NULL DEFAULT 'SPORT_MODERN',updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 $pdo->exec("CREATE TABLE IF NOT EXISTS hpf_club_modules(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,hpf_club_id BIGINT UNSIGNED NOT NULL,module_code VARCHAR(80) NOT NULL,enabled TINYINT(1) NOT NULL DEFAULT 1,updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,UNIQUE KEY uq_club_module(hpf_club_id,module_code),INDEX(hpf_club_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 $pdo->exec("CREATE TABLE IF NOT EXISTS hpf_site_content(
  hpf_club_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  hero_kicker VARCHAR(120) NULL,hero_title VARCHAR(190) NULL,hero_text TEXT NULL,
  about_title VARCHAR(190) NULL,about_text TEXT NULL,
  contact_title VARCHAR(190) NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 foreach(['hero_image_url'=>"VARCHAR(500) NULL"] as $n=>$d){$q=$pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='hpf_site_content' AND COLUMN_NAME=?");$q->execute([$n]);if(!(int)$q->fetchColumn())$pdo->exec("ALTER TABLE hpf_site_content ADD COLUMN `$n` $d");}
 $pdo->exec("CREATE TABLE IF NOT EXISTS hpf_club_sport_media(hpf_club_id BIGINT UNSIGNED NOT NULL,sport_code VARCHAR(80) NOT NULL,image_url VARCHAR(500) NULL,updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,PRIMARY KEY(hpf_club_id,sport_code)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 $pdo->exec("CREATE TABLE IF NOT EXISTS hpf_site_news(
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,hpf_club_id BIGINT UNSIGNED NOT NULL,
  title VARCHAR(220) NOT NULL,summary TEXT NULL,body LONGTEXT NULL,image_url VARCHAR(500) NULL,
  published_at DATETIME NULL,is_published TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME NULL,
  INDEX(hpf_club_id),INDEX(is_published),INDEX(published_at)
 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 $pdo->exec("CREATE TABLE IF NOT EXISTS hpf_site_sponsors(
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,hpf_club_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(190) NOT NULL,logo_url VARCHAR(500) NULL,website_url VARCHAR(500) NULL,
  sort_order INT NOT NULL DEFAULT 0,active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX(hpf_club_id),INDEX(active),INDEX(sort_order)
 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 $pdo->exec("CREATE TABLE IF NOT EXISTS hpf_engine_jobs(
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,hpf_club_id BIGINT UNSIGNED NOT NULL,
  job_type VARCHAR(80) NOT NULL,payload_json LONGTEXT NOT NULL,status VARCHAR(30) NOT NULL DEFAULT 'QUEUED',
  attempts INT UNSIGNED NOT NULL DEFAULT 0,last_error TEXT NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL,INDEX(hpf_club_id),INDEX(status)
 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 $seed=[
 ['PETANQUE','ΕΔΑΦΟΣΦΑΙΡΙΣΗ (ΠΕΤΑΝΚ)'],['FOOTBALL','ΠΟΔΟΣΦΑΙΡΟ'],['FUTSAL','ΠΟΔΟΣΦΑΙΡΟ ΣΑΛΑΣ'],['BASKETBALL','ΚΑΛΑΘΟΣΦΑΙΡΙΣΗ'],['VOLLEYBALL','ΠΕΤΟΣΦΑΙΡΙΣΗ'],['HANDBALL','ΧΕΙΡΟΣΦΑΙΡΙΣΗ'],['TENNIS','ΑΝΤΙΣΦΑΙΡΙΣΗ'],['TABLE_TENNIS','ΕΠΙΤΡΑΠΕΖΙΑ ΑΝΤΙΣΦΑΙΡΙΣΗ'],['ATHLETICS','ΚΛΑΣΙΚΟΣ ΑΘΛΗΤΙΣΜΟΣ'],['SWIMMING','ΚΟΛΥΜΒΗΣΗ'],['ARTISTIC_SWIMMING','ΚΑΛΛΙΤΕΧΝΙΚΗ ΚΟΛΥΜΒΗΣΗ'],['WATER_POLO','ΥΔΑΤΟΣΦΑΙΡΙΣΗ'],['OPEN_WATER','ΚΟΛΥΜΒΗΣΗ ΑΝΟΙΚΤΗΣ ΘΑΛΑΣΣΑΣ'],['ROWING','ΚΩΠΗΛΑΣΙΑ'],['SAILING','ΙΣΤΙΟΠΛΟΪΑ'],['SUP','ΟΡΘΙΑ ΣΑΝΙΔΟΚΩΠΗΛΑΣΙΑ'],['CYCLING','ΠΟΔΗΛΑΣΙΑ'],['TRIATHLON','ΤΡΙΑΘΛΟ'],['BOXING','ΠΥΓΜΑΧΙΑ'],['JUDO','ΤΖΟΥΝΤΟ'],['KARATE','ΚΑΡΑΤΕ'],['TAEKWONDO','ΤΑΕΚΒΟΝΤΟ'],['KICKBOXING','ΚΙΚ-ΜΠΟΞΙΝΓΚ'],['MUAYTHAI','ΜΟΥΑΪΤΑΪ'],['WRESTLING','ΠΑΛΗ'],['FENCING','ΞΙΦΑΣΚΙΑ'],['WEIGHTLIFTING','ΑΡΣΗ ΒΑΡΩΝ'],['SHOOTING','ΣΚΟΠΟΒΟΛΗ'],['ARCHERY','ΤΟΞΟΒΟΛΙΑ'],['GYMNASTICS','ΕΝΟΡΓΑΝΗ ΓΥΜΝΑΣΤΙΚΗ'],['RHYTHMIC','ΡΥΘΜΙΚΗ ΓΥΜΝΑΣΤΙΚΗ'],['AEROBIC','ΑΕΡΟΒΙΚΗ ΓΥΜΝΑΣΤΙΚΗ'],['TRAMPOLINE','ΤΡΑΜΠΟΛΙΝΟ'],['MODERN_PENTATHLON','ΜΟΝΤΕΡΝΟ ΠΕΝΤΑΘΛΟ'],['CHESS','ΣΚΑΚΙ'],['BRIDGE','ΜΠΡΙΤΖ'],['BOWLING','ΜΠΟΟΥΛΙΝΓΚ'],['TEQBALL','ΤΕΚΜΠΟΛ (TEQBALL)'],['RUGBY','ΡΑΓΚΜΠΥ'],['HOCKEY','ΧΟΚΕΪ'],['ICE_HOCKEY','ΧΟΚΕΪ ΠΑΓΟΥ'],['CLIMBING','ΑΓΩΝΙΣΤΙΚΗ ΑΝΑΡΡΙΧΗΣΗ'],['SKIING','ΧΙΟΝΟΔΡΟΜΙΑ'],['SNOWBOARD','ΧΙΟΝΟΣΑΝΙΔΑ'],['CURLING','ΚΕΡΛΙΝΓΚ'],['FIGURE_SKATING','ΚΑΛΛΙΤΕΧΝΙΚΟ ΠΑΤΙΝΑΖ'],['PARASWIMMING','ΑΜΕΑ - ΚΟΛΥΜΒΗΣΗ'],['PARAATHLETICS','ΑΜΕΑ - ΣΤΙΒΟΣ'],['PARACYCLING','ΑΜΕΑ - ΠΟΔΗΛΑΣΙΑ'],['PARAARCHERY','ΑΜΕΑ - ΤΟΞΟΒΟΛΙΑ'],['PARASHOOTING','ΑΜΕΑ - ΣΚΟΠΟΒΟΛΗ']
 ];
 $pdo->exec("UPDATE hpf_provisioning_events SET mode='LIVE' WHERE event_type IN ('HOSTINGER_PROVISION_FAILED','HOSTINGER_SUBDOMAIN_READY','ENGINE_SYNC_FAILED','ENGINE_SYNC_SUCCESS','PUBLIC_HTTPS_WAIT','PUBLIC_HTTPS_READY') AND mode<>'LIVE'");
 $st=$pdo->prepare("INSERT INTO hpf_sports_catalog(sport_code,official_name,active) VALUES(?,?,1) ON DUPLICATE KEY UPDATE official_name=VALUES(official_name),active=1");foreach($seed as $x)$st->execute($x);
}
function hpf_catalog(PDO $pdo): array {$a=[];foreach($pdo->query("SELECT sport_code,official_name FROM hpf_sports_catalog WHERE active=1 ORDER BY official_name")->fetchAll() as $r)$a[$r['sport_code']]=$r['official_name'];return $a;}
function hpf_save_sports(PDO $pdo,int $clubId,array $codes,array $catalog):void{
 $pdo->prepare("DELETE FROM hpf_club_sports WHERE hpf_club_id=?")->execute([$clubId]);
 $st=$pdo->prepare("INSERT INTO hpf_club_sports(hpf_club_id,sport_code,sport_name,active) VALUES(?,?,?,1)");
 $normalized=[]; foreach($catalog as $k=>$v){$nk=strtoupper(str_replace('-','_',trim((string)$k)));$normalized[$nk]=(string)$v;}
 foreach(array_values(array_unique(array_map('strval',$codes))) as $raw){
   $code=strtoupper(str_replace('-','_',trim($raw))); if($code==='')continue;
   $name=$normalized[$code]??$code; // never silently drop a selected sport
   $st->execute([$clubId,$code,$name]);
 }
}
function hpf_event(PDO $pdo,int $id,string $type,string $status,string $message,string $mode='TEST'):void{
 $mode=strtoupper($mode)==='LIVE'?'LIVE':'TEST';
 $q=$pdo->prepare("INSERT INTO hpf_provisioning_events(hpf_club_id,mode,event_type,status,message) VALUES(?,?,?,?,?)");
 $q->execute([$id,$mode,$type,$status,$message]);
}

function hpf_default_modules(string $package): array {$base=['PUBLIC_HOME','PUBLIC_NEWS','PUBLIC_SPORTS','PUBLIC_CONTACT','PUBLIC_SPONSORS'];return $package==='PLUS'?array_merge($base,['PORTAL_MEMBERS','PORTAL_ATHLETES','PORTAL_FINANCE','PORTAL_ATTENDANCE','PORTAL_DOCUMENTS','PORTAL_ANNOUNCEMENTS']):$base;}
function hpf_sync_modules(PDO $pdo,int $clubId,string $package,array $enabled=[]):void{$allowed=hpf_default_modules($package);$enabled=$enabled?:$allowed;$pdo->prepare("DELETE FROM hpf_club_modules WHERE hpf_club_id=?")->execute([$clubId]);$st=$pdo->prepare("INSERT INTO hpf_club_modules(hpf_club_id,module_code,enabled) VALUES(?,?,1)");foreach($allowed as $m)if(in_array($m,$enabled,true))$st->execute([$clubId,$m]);}

function hpflabel(string $v): string {
 return match($v){
  'ACTIVE'=>'Active','READY'=>'Ready','TEST_READY'=>'Test Ready','PENDING'=>'Pending',
  'PAID'=>'Paid','NOT_BILLED'=>'Not billed','AWAITING_PAYMENT'=>'Awaiting payment',
  'NOT_CREATED'=>'Not created','NOT_INCLUDED'=>'Not included','SUSPENDED'=>'Suspended',
  'PAST_DUE'=>'Past due','CANCELLED'=>'Cancelled',
  default=>ucwords(strtolower(str_replace('_',' ',$v)))
 };
}
function hpfclass(string $v): string {
 return in_array($v,['ACTIVE','PAID'],true)?'good':
  (in_array($v,['PAST_DUE','SUSPENDED','CANCELLED'],true)?'bad':
  (in_array($v,['TEST_READY','READY'],true)?'test':'neutral'));
}

function hpf_build_engine_payload(PDO $pdo,int $clubId): array {
 $q=$pdo->prepare("SELECT * FROM hpf_clubs WHERE id=?");$q->execute([$clubId]);$c=$q->fetch();if(!$c)return [];
 $q=$pdo->prepare("SELECT * FROM hpf_site_settings WHERE hpf_club_id=?");$q->execute([$clubId]);$site=$q->fetch()?:[];
 $q=$pdo->prepare("SELECT cs.sport_code,cs.sport_name,COALESCE(sm.image_url,'') image_url FROM hpf_club_sports cs LEFT JOIN hpf_club_sport_media sm ON sm.hpf_club_id=cs.hpf_club_id AND UPPER(REPLACE(sm.sport_code,'-','_'))=UPPER(REPLACE(cs.sport_code,'-','_')) WHERE cs.hpf_club_id=? AND cs.active=1 ORDER BY cs.sport_name");$q->execute([$clubId]);$sports=$q->fetchAll();
 foreach($sports as &$sp){$code=strtolower(trim((string)$sp['sport_code']));$code=str_replace('_','-',$code);$code=preg_replace('/[^a-z0-9-]+/','-',$code);$code=trim((string)$code,'-');if(empty($sp['image_url'])){$sp['image_url']='https://'.$c['slug'].'.hpf.gr/assets/sports/'.$code.'.webp';}}unset($sp);
 $q=$pdo->prepare("SELECT module_code FROM hpf_club_modules WHERE hpf_club_id=? AND enabled=1 ORDER BY module_code");$q->execute([$clubId]);$modules=array_column($q->fetchAll(),'module_code');
 $q=$pdo->prepare("SELECT * FROM hpf_site_content WHERE hpf_club_id=?");$q->execute([$clubId]);$content=$q->fetch()?:[];
 $q=$pdo->prepare("SELECT title,summary,body,image_url,published_at FROM hpf_site_news WHERE hpf_club_id=? AND is_published=1 ORDER BY COALESCE(published_at,created_at) DESC,id DESC LIMIT 12");$q->execute([$clubId]);$news=$q->fetchAll();
 $q=$pdo->prepare("SELECT name,logo_url,website_url,sort_order FROM hpf_site_sponsors WHERE hpf_club_id=? AND active=1 ORDER BY sort_order,name");$q->execute([$clubId]);$sponsors=$q->fetchAll();
 return ['schema_version'=>2,'club'=>['external_id'=>(int)$c['id'],'code'=>$c['club_code'],'name'=>$c['name'],'slug'=>$c['slug'],'package'=>$c['package'],'status'=>$c['status']],
 'website'=>['public_name'=>$site['public_name']??$c['name'],'tagline'=>$site['tagline']??'','primary_color'=>$site['primary_color']??'#19c6df','secondary_color'=>$site['secondary_color']??'#123a5a','logo_url'=>$site['logo_url']??'','contact_email'=>$site['contact_email']??$c['contact_email'],'contact_phone'=>$site['contact_phone']??$c['contact_phone'],'address'=>$site['address']??'','theme_code'=>$site['theme_code']??'SPORT_MODERN'],
 'sports'=>$sports,'modules'=>$modules,'media_mirror'=>true,
 'content'=>['hero_kicker'=>$content['hero_kicker']??'','hero_title'=>$content['hero_title']??'','hero_text'=>$content['hero_text']??'',
                'hero_image_url' => (string)($content['hero_image_url'] ?? ''),'about_title'=>$content['about_title']??'','about_text'=>$content['about_text']??'','contact_title'=>$content['contact_title']??''],
 'news'=>$news,'sponsors'=>$sponsors,'portal'=>['access'=>($c['package']==='PLUS'&&$c['portal_status']==='ACTIVE')?'ACTIVE':($c['package']==='PLUS'?'SUSPENDED':'NOT_INCLUDED'),'admin_email'=>(string)(trim((string)($site['contact_email']??''))!==''?$site['contact_email']:($c['contact_email']??'')),'admin_password_hash'=>(string)($c['portal_admin_password_hash']??'')]];
}
function hpf_queue_engine_job(PDO $pdo,int $clubId,string $type): int {
 $payload=hpf_build_engine_payload($pdo,$clubId);
 $q=$pdo->prepare("INSERT INTO hpf_engine_jobs(hpf_club_id,job_type,payload_json,status) VALUES(?,?,?,'QUEUED')");
 $q->execute([$clubId,$type,json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
 return (int)$pdo->lastInsertId();
}

function hpf_http_json(string $method,string $url,?array $payload=null,array $headers=[]):array{
 $ch=curl_init($url);$h=array_merge(['Accept: application/json'],$headers);
 curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$h,CURLOPT_TIMEOUT=>25,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_FOLLOWLOCATION=>false]);
 if($payload!==null){$raw=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);$h[]='Content-Type: application/json';curl_setopt($ch,CURLOPT_HTTPHEADER,$h);curl_setopt($ch,CURLOPT_POSTFIELDS,$raw);}
 $body=curl_exec($ch);$err=curl_error($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);$json=is_string($body)?json_decode($body,true):null;
 return ['ok'=>$status>=200&&$status<300,'status'=>$status,'data'=>$json,'raw'=>$body,'error'=>$err];
}
function hpf_public_https_check(string $host):array{
 $url='https://'.$host.'/';
 $ch=curl_init($url);
 curl_setopt_array($ch,[
  CURLOPT_RETURNTRANSFER=>true,CURLOPT_NOBODY=>false,CURLOPT_TIMEOUT=>12,CURLOPT_CONNECTTIMEOUT=>6,
  CURLOPT_FOLLOWLOCATION=>true,CURLOPT_MAXREDIRS=>3,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
  CURLOPT_USERAGENT=>'WebNexus-HPF-Provisioning/1.0'
 ]);
 $body=curl_exec($ch);$err=curl_error($ch);$errno=curl_errno($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
 $effective=(string)curl_getinfo($ch,CURLINFO_EFFECTIVE_URL);curl_close($ch);
 return ['ok'=>$errno===0&&$status>=200&&$status<400,'status'=>$status,'error'=>$err,'effective_url'=>$effective];
}
function hpf_mark_public_ready(PDO $pdo,int $clubId,string $host):array{
 $check=hpf_public_https_check($host);
 if($check['ok']){
  $q=$pdo->prepare("SELECT provisioning_status,site_status FROM hpf_clubs WHERE id=?");$q->execute([$clubId]);$before=$q->fetch()?:[];
  $pdo->prepare("UPDATE hpf_clubs SET provisioning_status='PROVISIONED',site_status='ACTIVE' WHERE id=?")->execute([$clubId]);
  if(($before['site_status']??'')!=='ACTIVE')hpf_event($pdo,$clubId,'PUBLIC_HTTPS_READY','ACTIVE','HTTPS verification succeeded for '.$host.'.','LIVE');
 }else{
  $pdo->prepare("UPDATE hpf_clubs SET provisioning_status='WAITING_PUBLIC',site_status='WAITING_SSL' WHERE id=? AND site_status<>'ACTIVE'")->execute([$clubId]);
 }
 return $check;
}
function hpf_engine_health(string $url):array{return hpf_http_json('GET',$url);}
function hpf_engine_sync(array $cfg,array $payload):array{
 $secret=(string)($cfg['sync_shared_secret']??'');if($secret==='')return ['ok'=>false,'status'=>0,'error'=>'Engine sync secret is not configured'];
 $raw=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);$sig=hash_hmac('sha256',$raw,$secret);
 $ch=curl_init((string)$cfg['engine_sync_url']);curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/json','X-WebNexus-Signature: '.$sig],CURLOPT_POSTFIELDS=>$raw,CURLOPT_TIMEOUT=>25,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_FOLLOWLOCATION=>false]);
 $body=curl_exec($ch);$err=curl_error($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$effective=(string)curl_getinfo($ch,CURLINFO_EFFECTIVE_URL);curl_close($ch);$json=is_string($body)?json_decode($body,true):null;
 $configured=(string)($cfg['engine_sync_url']??'');$ok=$status>=200&&$status<300&&!empty($json['ok']);
 if(str_contains($configured,'sync-r20262.php')&&(($json['endpoint']??'')!=='sync-r20262'||empty($json['version'])||empty($json['ok']))){$ok=false;$err=trim($err.' Unexpected sync endpoint response.');}
 return ['ok'=>$ok,'status'=>$status,'data'=>$json,'raw'=>$body,'error'=>$err,'configured_url'=>$configured,'effective_url'=>$effective];
}


function hpf_news_slug(string $title, int $id=0): string {
    $map=['α'=>'a','β'=>'v','γ'=>'g','δ'=>'d','ε'=>'e','ζ'=>'z','η'=>'i','θ'=>'th','ι'=>'i','κ'=>'k','λ'=>'l','μ'=>'m','ν'=>'n','ξ'=>'x','ο'=>'o','π'=>'p','ρ'=>'r','σ'=>'s','ς'=>'s','τ'=>'t','υ'=>'y','φ'=>'f','χ'=>'ch','ψ'=>'ps','ω'=>'o'];
    $v=mb_strtolower(trim($title),'UTF-8'); $v=strtr($v,$map);
    $v=preg_replace('/[^a-z0-9]+/u','-',$v); $v=trim((string)$v,'-');
    if($v==='')$v='news';
    return $v.($id>0?'-'.$id:'');
}

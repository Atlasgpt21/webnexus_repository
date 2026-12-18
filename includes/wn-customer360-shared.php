<?php
declare(strict_types=1);
require_once __DIR__.'/iphost-contact-payload.php';
// Shared Customer 360 field mapping for registration and self-service profile.
function wn_elot743(string $value):string {
 $value=mb_strtoupper(trim($value),'UTF-8');
 $value=strtr($value,['Ά'=>'Α','Έ'=>'Ε','Ή'=>'Η','Ί'=>'Ι','Ό'=>'Ο','Ύ'=>'Υ','Ώ'=>'Ω','Ϊ'=>'Ι','Ϋ'=>'Υ','ΐ'=>'Ι','ΰ'=>'Υ']);
 $dig=['ΟΥ'=>'OU','ΑΙ'=>'AI','ΕΙ'=>'EI','ΟΙ'=>'OI','ΥΙ'=>'YI','ΜΠ'=>'B','ΝΤ'=>'D','ΓΚ'=>'G','ΓΓ'=>'NG','ΤΣ'=>'TS','ΤΖ'=>'TZ'];
 $single=['Α'=>'A','Β'=>'V','Γ'=>'G','Δ'=>'D','Ε'=>'E','Ζ'=>'Z','Η'=>'I','Θ'=>'TH','Ι'=>'I','Κ'=>'K','Λ'=>'L','Μ'=>'M','Ν'=>'N','Ξ'=>'X','Ο'=>'O','Π'=>'P','Ρ'=>'R','Σ'=>'S','Τ'=>'T','Υ'=>'Y','Φ'=>'F','Χ'=>'CH','Ψ'=>'PS','Ω'=>'O','·'=>'.'];
 $letters=preg_split('//u',$value,-1,PREG_SPLIT_NO_EMPTY)?:[];$out='';$n=count($letters);
 for($i=0;$i<$n;$i++){
  $two=$letters[$i].($letters[$i+1]??'');
  if($two==='ΑΥ'||$two==='ΕΥ'||$two==='ΗΥ'){
   $next=$letters[$i+2]??'';$voiceless=in_array($next,['Θ','Κ','Ξ','Π','Σ','Τ','Φ','Χ','Ψ'],true);
   $out.=($two==='ΑΥ'?'A':($two==='ΕΥ'?'E':'I')).($voiceless?'F':'V');$i++;continue;
  }
  if($two==='ΜΠ' && $i>0 && isset($single[$letters[$i-1]])){$out.='MP';$i++;continue;}
  if(isset($dig[$two])){$out.=$dig[$two];$i++;continue;}
  $out.=$single[$letters[$i]]??$letters[$i];
 }
 return $out;
}

/** Conservative verified local postcode mapping; never infer a prefecture from postcode prefix. */
function wn28_region_match(string $postcode,string $city,string $country):?string {
 if(strtoupper(trim($country))!=='GR')return null;
 $pc=preg_replace('/\s+/u','',trim($postcode));
 $ct=mb_strtoupper(trim($city),'UTF-8');
 if(in_array($ct,['ΑΘΗΝΑ','ΑΘΗΝΑΙ','ATHENS','ATHINA'],true) && in_array($pc,['11625','11525','11526','11527','11528'],true))return 'ΑΤΤΙΚΗ';
 // Confirmed New Ionia, Attica case from the AADE lookup.
 if($pc==='14233' && in_array($ct,['Ν ΙΩΝΙΑ','Ν. ΙΩΝΙΑ','ΝΕΑ ΙΩΝΙΑ','Ν.ΙΩΝΙΑ','NEA IONIA','N IONIA'],true))return 'ΑΤΤΙΚΗ';
 return null;
}

function wn_customer_phone_text(array $c,string $kind):string {
 $items=json_decode((string)($c['ip_'.$kind.'_json']??'[]'),true);
 if(!is_array($items))$items=[];
 if(!$items && $kind!=='faxes'){
  $raw=trim((string)($c['phone']??''));$digits=preg_replace('/[^0-9]/','',$raw);
  if(str_starts_with($digits,'0030'))$digits=substr($digits,4);
  elseif(str_starts_with($digits,'30') && strlen($digits)===12)$digits=substr($digits,2);
  if(strlen($digits)===10){
   if($kind==='mobiles'&&str_starts_with($digits,'69'))$items=['+30.'.$digits];
   if($kind==='telephones'&&str_starts_with($digits,'2'))$items=['+30.'.$digits];
  }
 }
 return implode("\n",$items);
}
function wn_customer_editor(array $c,int $id,bool $registration=false,bool $adminCreation=false,string $returnUrl=''):void {
 $nameParts=preg_split('/\s+/u',trim((string)($c['name']??'')),-1,PREG_SPLIT_NO_EMPTY)?:[];
 $first=trim((string)($c['ip_contact_first']??''))?:((string)array_shift($nameParts));
 $last=trim((string)($c['ip_contact_last']??''))?:implode(' ',$nameParts);
 $field=static function(string $name,string $label,string $value='',bool $required=false,string $type='text',string $extra=''):void {
  echo '<label class="wn22-field"><span>'.e($label).($required?' <b>*</b>':'').'</span><input name="'.e($name).'" type="'.e($type).'" value="'.e($value).'" '.($required?'required ':'').$extra.'></label>';
 };
 ?>
 <form method="post" class="wn22-form" id="wn22-customer-form"<?=$adminCreation?' data-admin-create="1"':''?>>
 <input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="save">
 <?php if($registration): ?><input type="hidden" name="return" value="<?=e($returnUrl)?>"><?php endif; ?>
 <input type="hidden" name="name" id="wn22-name" value="<?=e((string)$c['name'])?>">
 <div class="wn22-section"><div class="wn22-section-title"><span class="wn22-icon">01</span><div><h2>Στοιχεία πελάτη & υπευθύνου</h2><p>Μία καταχώριση για WebNexus και IPHOST</p></div></div><div class="wn22-grid">
 <label class="wn22-field"><span>Τύπος πελάτη</span><select name="customer_type" data-customer-type><option value="individual" <?=$c['customer_type']==='individual'?'selected':''?>>Ιδιώτης</option><option value="business" <?=$c['customer_type']==='business'?'selected':''?>>Εταιρεία</option></select></label>
 <?php $field('email','Email',(string)$c['email'],true,'email'); ?>
 <?php $field('ip_contact_first','Όνομα υπευθύνου',$first,true,'text','data-elot-source="first"'); ?>
 <?php $field('ip_int_contact_first','Όνομα (ΕΛΟΤ 743)',(string)(($c['ip_int_contact_first']??'')?:wn_elot743($first)),false,'text','readonly data-elot-target="first"'); ?>
 <?php $field('ip_contact_last','Επώνυμο (υποχρεωτικό για ιδιώτη)',$last,$c['customer_type']!=='business','text','data-elot-source="last" data-individual-required'); ?>
 <?php $field('ip_int_contact_last','Επώνυμο (ΕΛΟΤ 743)',(string)(($c['ip_int_contact_last']??'')?:wn_elot743($last)),false,'text','readonly data-elot-target="last"'); ?>
 <?php if($adminCreation):?><div data-individual-vat-slot></div><?php endif;?>
 </div></div>
 <div class="wn22-section" data-business-section><div class="wn22-section-title"><span class="wn22-icon">02</span><div><h2>Εταιρικά & φορολογικά</h2><p>Νομική επωνυμία και διακριτικός τίτλος απαιτούνται για την εταιρική επαφή IPHOST. Τα στοιχεία υπευθύνου παραμένουν στο Portal.</p></div></div><div class="wn22-grid">
 <div class="wn25-aade" data-aade-panel><strong>Άντληση στοιχείων ΑΑΔΕ</strong><p>Για εταιρεία, συμπλήρωσε ΑΦΜ και επαλήθευσε τα στοιχεία πριν την αποθήκευση.</p><button type="button" data-aade-lookup>Αναζήτηση ΑΑΔΕ</button><span data-aade-status role="status" aria-live="polite"></span><input type="hidden" name="wn_aade_token" data-aade-token></div>
 <?php $field('company_name','Νομική επωνυμία',(string)$c['company_name'],$c['customer_type']==='business','text','data-elot-source="org"'); ?>
 <?php $field('ip_int_organization','Νομική επωνυμία (ΕΛΟΤ 743)',(string)(($c['ip_int_organization']??'')?:wn_elot743((string)$c['company_name'])),false,'text','readonly data-elot-target="org"'); ?>
 <?php $field('ip_trade_name','Διακριτικός τίτλος',(string)($c['ip_trade_name']??''),$c['customer_type']==='business','text','data-elot-source="trade"'); ?>
 <?php $field('ip_int_trade_name','Διακριτικός τίτλος (ΕΛΟΤ 743)',(string)(($c['ip_int_trade_name']??'')?:wn_elot743((string)($c['ip_trade_name']??''))),false,'text','readonly data-elot-target="trade"'); ?>
 <?php if($adminCreation):?><div data-business-vat-slot><?php endif;?><?php $field('tax_id','ΑΦΜ',(string)$c['tax_id']); ?><?php if($adminCreation):?></div><?php endif;?><?php $field('tax_office','ΔΟΥ',(string)$c['tax_office']); ?>
 <label class="wn22-field"><span>Νομική μορφή</span><select name="legal_form" data-legal-form>
<?php foreach([''=>'Επιλογή νομικής μορφής','ΑΤΟΜΙΚΗ ΕΠΙΧΕΙΡΗΣΗ'=>'Ατομική επιχείρηση','ΙΚΕ'=>'ΙΚΕ','ΜΟΝΟΠΡΟΣΩΠΗ ΙΚΕ'=>'Μονοπρόσωπη ΙΚΕ','ΑΕ'=>'ΑΕ','ΕΠΕ'=>'ΕΠΕ','ΟΕ'=>'ΟΕ','ΕΕ'=>'ΕΕ','ΑΛΛΗ'=>'Άλλη / από ΑΑΔΕ'] as $value=>$label): ?>
<option value="<?=e($value)?>" <?=mb_strtoupper((string)($c['legal_form']??''),'UTF-8')===$value?'selected':''?>><?=e($label)?></option>
<?php endforeach; ?>
<?php $existingForm=mb_strtoupper(trim((string)($c['legal_form']??'')),'UTF-8'); if($existingForm!=='' && !in_array($existingForm,['ΑΤΟΜΙΚΗ ΕΠΙΧΕΙΡΗΣΗ','ΙΚΕ','ΜΟΝΟΠΡΟΣΩΠΗ ΙΚΕ','ΑΕ','ΕΠΕ','ΟΕ','ΕΕ','ΑΛΛΗ'],true)): ?>
<option selected value="<?=e($existingForm)?>"><?=e($existingForm)?> (ΑΑΔΕ)</option><?php endif; ?>
</select></label><?php $field('ip_occupation','Επάγγελμα',(string)($c['ip_occupation']??'')); ?>
 </div></div>
 <div class="wn22-section"><div class="wn22-section-title"><span class="wn22-icon">03</span><div><h2>Διεύθυνση & τοποθεσία</h2><p>Τα διεθνή πεδία παράγονται από την ίδια διεύθυνση</p></div></div><div class="wn22-grid">
 <?php $field('billing_address','Οδός',(string)$c['billing_address'],true,'text','data-elot-source="street"'); ?><?php $field('billing_number','Αριθμός',(string)$c['billing_number'],false,'text','data-elot-source="number"'); ?>
 <?php $field('ip_int_address','Διεύθυνση (ΕΛΟΤ 743)',(string)(($c['ip_int_address']??'')?:wn_elot743(trim((string)$c['billing_address'].' '.(string)$c['billing_number']))),false,'text','readonly data-elot-target="address"'); ?>
 <?php $field('billing_postcode','Ταχυδρομικός κώδικας',(string)$c['billing_postcode'],true); ?>
 <?php $field('billing_city','Πόλη',(string)$c['billing_city'],true,'text','data-elot-source="city"'); ?><?php $field('ip_int_city','Πόλη (ΕΛΟΤ 743)',(string)(($c['ip_int_city']??'')?:wn_elot743((string)$c['billing_city'])),false,'text','readonly data-elot-target="city"'); ?>
 <div class="wn28-region-hint" data-region-status role="status" aria-live="polite">Ο Νομός συμπληρώνεται αυτόματα μόνο όταν η αντιστοίχιση Τ.Κ. και πόλης είναι επαληθευμένη. Διαφορετικά συμπλήρωσέ τον χειροκίνητα.</div><?php $field('billing_region','Νομός',(string)($c['billing_region']??''),true,'text','data-elot-source="region"'); ?><?php $field('ip_int_province','Νομός (ΕΛΟΤ 743)',(string)(($c['ip_int_province']??'')?:wn_elot743((string)($c['billing_region']??''))),false,'text','readonly data-elot-target="region"'); ?>
 <?php $field('country_code','Χώρα (ISO 2)',(string)($c['country_code']?:'GR'),true,'text','maxlength="2"'); ?>
 </div></div>
 <div class="wn22-section"><div class="wn22-section-title"><span class="wn22-icon">04</span><div><h2>Στοιχεία επικοινωνίας</h2><p>Σταθερά, κινητά και φαξ αποθηκεύονται ξεχωριστά</p></div></div><div class="wn22-grid">
 <?php foreach(['telephones'=>'Σταθερά τηλέφωνα','mobiles'=>'Κινητά τηλέφωνα','faxes'=>'Φαξ'] as $k=>$label): ?>
 <label class="wn22-field"><span><?=e($label)?></span><textarea name="ip_<?=$k?>" rows="2" placeholder="6970000000 (ένα ανά γραμμή)" data-phone-list="<?=$k?>"><?=e(wn_customer_phone_text($c,$k))?></textarea></label>
 <?php endforeach; ?>
 </div></div>
 <?php if($registration): ?><div class="wn22-section"><div class="wn22-section-title"><span class="wn22-icon">05</span><div><h2>Ασφάλεια λογαριασμού</h2><p>Επιβεβαίωση email μετά την εγγραφή</p></div></div><div class="wn22-grid"><label class="wn22-field"><span>Κωδικός πρόσβασης <b>*</b></span><input type="password" name="password" minlength="12" autocomplete="new-password" required></label></div></div><?php endif; ?>
 <?php if($adminCreation): ?><div class="wn22-section"><h2>Πρόσβαση πελάτη</h2><p>Δημιουργείται ενεργός λογαριασμός με τυχαίο, μη γνωστοποιούμενο κωδικό. Ο πελάτης ορίζει τον δικό του μέσω «Ανάκτηση κωδικού». Δεν αποστέλλεται αυτόματα email και δεν δημιουργείται επαφή στην IPHOST από αυτή την ενέργεια.</p></div><?php endif; ?>
 <div class="wn22-actions"><span><strong>ΕΛΟΤ 743</strong> · Αυτόματη μεταγραφή · Κλειδωμένα λατινικά πεδία<br><small>Τα τηλέφωνα μετατρέπονται αυτόματα. Ο συγχρονισμός IPHOST απαιτεί πλήρη στοιχεία. Αλλαγές ήδη συνδεδεμένης εταιρικής επαφής χρειάζονται έλεγχο από την υποστήριξη.</small></span><button type="submit"><?= $registration ? 'Δημιουργία λογαριασμού' : ($adminCreation ? 'Δημιουργία πελάτη' : 'Αποθήκευση πελάτη') ?> <span>→</span></button></div>
 </form>
 <?php
}

function wn26_phone_list(string $key,string $country='GR'):array {
 $raw=trim((string)($_POST['ip_'.$key]??''));
 if($raw==='')return [];
 $items=preg_split('/[\r\n,;]+/u',$raw,-1,PREG_SPLIT_NO_EMPTY)?:[];
 if(count($items)>8)throw new RuntimeException('Πολλοί αριθμοί τηλεφώνου.');
 $out=[];
 foreach($items as $item){
  $item=trim($item);
  if(!preg_match('/^[+0-9.()\s-]+$/D',$item))throw new RuntimeException('Το τηλέφωνο περιέχει μη επιτρεπτούς χαρακτήρες.');
  $digits=preg_replace('/\D+/','',$item);
  if($country==='GR'){
   if(str_starts_with($digits,'0030'))$digits=substr($digits,4);
   elseif(str_starts_with($digits,'30')&&strlen($digits)===12)$digits=substr($digits,2);
   if(!preg_match('/^(?:69[0-9]{8}|2[0-9]{9})$/D',$digits))throw new RuntimeException('Το ελληνικό τηλέφωνο πρέπει να έχει 10 ψηφία.');
   if($key==='mobiles'&&!str_starts_with($digits,'69'))throw new RuntimeException('Στο πεδίο κινητού απαιτείται αριθμός 69XXXXXXXX.');
   if(($key==='telephones'||$key==='faxes')&&!str_starts_with($digits,'2'))throw new RuntimeException('Στο πεδίο σταθερού/φαξ απαιτείται αριθμός 2XXXXXXXXX.');
   $normalized='+30.'.$digits;
  }else{
   if(!preg_match('/^\+[1-9][0-9]{0,2}\.[0-9]{5,14}$/D',$item))throw new RuntimeException('Για άλλες χώρες συμπλήρωσε +κωδικός.αριθμός.');
   $normalized=$item;
  }
  $out[]=$normalized;
 }
 return array_values(array_unique($out));
}
function wn26_validate(PDO $pdo):array {
 $v=static fn(string $k):string=>trim((string)($_POST[$k]??''));
 $first=mb_strtoupper($v('ip_contact_first'),'UTF-8');$last=mb_strtoupper($v('ip_contact_last'),'UTF-8');
 $email=strtolower($v('email'));
 $type=$v('customer_type');
 if(!in_array($type,['individual','business'],true))throw new RuntimeException('Μη έγκυρος τύπος πελάτη.');
 if($first===''||($type==='individual'&&$last==='')||mb_strlen(trim($first.' '.$last))>150||!filter_var($email,FILTER_VALIDATE_EMAIL))throw new RuntimeException('Συμπλήρωσε όνομα, έγκυρο email και επώνυμο για ιδιώτη.');
 wn_iphost_international($first,'name');
 wn_iphost_international($last,'surname',$type==='individual');
 $country=strtoupper($v('country_code')?:'GR');if(!preg_match('/^[A-Z]{2}$/D',$country))throw new RuntimeException('Μη έγκυρη χώρα ISO 2.');
 $phones=[];foreach(['telephones','mobiles','faxes'] as $k)$phones[$k]=wn26_phone_list($k,$country);
 if(!$phones['telephones']&&!$phones['mobiles'])throw new RuntimeException('Απαιτείται σταθερό ή κινητό.');
 $vat=preg_replace('/\D+/','',$v('tax_id'));
 $verified=false;$aade=[];
 if($type==='business'){
   if(!preg_match('/^[0-9]{9}$/D',$vat))throw new RuntimeException('Για εταιρεία απαιτείται ΑΦΜ 9 ψηφίων.');
   if(!function_exists('wn_aade_verify_token'))throw new RuntimeException('Η υπηρεσία επαλήθευσης ΑΑΔΕ δεν είναι διαθέσιμη.');
   [$verified,$aade]=wn_aade_verify_token($v('wn_aade_token'),$vat);
   if(!$verified)throw new RuntimeException('Για εταιρεία απαιτείται νέα επιτυχής αναζήτηση ΑΑΔΕ πριν από την αποθήκευση.');
 }
 // Never trust browser-provided Latin fields; regenerate using server-side ELOT.
 $data=['type'=>$type,'first'=>$first,'last'=>$last,'email'=>$email,'country'=>$country,'vat'=>$vat,'phones'=>$phones,'aade_verified'=>$verified];
 foreach(['company_name','ip_trade_name','tax_office','legal_form','ip_occupation','billing_address','billing_number','billing_city','billing_postcode','billing_region'] as $k)$data[$k]=mb_strtoupper($v($k),'UTF-8');
 if($type==='business'){
   foreach(['company_name'=>'name','ip_trade_name'=>'trade_name','tax_office'=>'doy','legal_form'=>'legal_form','billing_address'=>'street','billing_number'=>'street_no','billing_city'=>'city','billing_postcode'=>'postal_code'] as $k=>$src){
     if(trim((string)($aade[$src]??''))!=='')$data[$k]=mb_strtoupper(trim((string)$aade[$src]),'UTF-8');
   }
   if($data['company_name']==='')throw new RuntimeException('Απαιτείται επωνυμία εταιρείας.');
   wn_iphost_international($data['company_name'],'name');
   wn_iphost_international($data['ip_trade_name'],'organization');
 }
 foreach(['billing_address'=>'address','billing_city'=>'city','billing_region'=>'province'] as $field=>$label){
   $value=$data[$field];
   if($field==='billing_address')$value=trim($value.' '.$data['billing_number']);
   if($field==='billing_region' && $value==='')$value=wn28_region_match($data['billing_postcode'],$data['billing_city'],$country)??'';
   wn_iphost_international($value,$label);
 }
 if($data['billing_postcode']==='')throw new RuntimeException('Απαιτείται ταχυδρομικός κώδικας.');
 $countryReference=json_decode((string)file_get_contents(__DIR__.'/../data/iphost-countries-reference.json'),true,512,JSON_THROW_ON_ERROR);
 if(!is_array($countryReference)||!isset($countryReference[$country]))throw new RuntimeException('IPHOST: μη αντιστοιχισμένη χώρα.');
 return $data;
}
function wn26_store(PDO $pdo,int $uid,array $d):void {
 $first=$d['first'];$last=$d['last'];$type=$d['type'];$email=$d['email'];$v=static fn(string $k):?string=>(($s=trim((string)($d[$k]??'')))==='')?null:$s;
 $pdo->prepare('UPDATE users SET name=?,email=? WHERE id=?')->execute([trim($first.' '.$last),$email,$uid]);
 $pdo->prepare('INSERT INTO customer_profiles(user_id,customer_type) VALUES (?,?) ON DUPLICATE KEY UPDATE user_id=user_id')->execute([$uid,$type]);
 $pdo->prepare('UPDATE customer_profiles SET customer_type=?,company_name=?,tax_id=?,tax_office=?,legal_form=?,country_code=?,tax_country=?,billing_address=?,billing_number=?,billing_city=?,billing_postcode=?,phone=? WHERE user_id=?')->execute([
 $type,$v('company_name'),$d['vat']?:null,$v('tax_office'),$v('legal_form'),$d['country'],$d['country'],$v('billing_address'),$v('billing_number'),$v('billing_city'),$v('billing_postcode'),$d['phones']['mobiles'][0]??$d['phones']['telephones'][0],$uid]);
 if($d['aade_verified'])$pdo->prepare("UPDATE customer_profiles SET vat_verified=1,vat_verified_source='aade',vat_verified_at=NOW() WHERE user_id=?")->execute([$uid]);
 $region=$d['billing_region']==='Κεντρικός Τομέας Αθηνών'?'ΑΤΤΙΚΗ':$d['billing_region'];
 if(trim($region)==='')$region=wn28_region_match((string)$d['billing_postcode'],(string)$d['billing_city'],(string)$d['country'])??'';
 $pdo->prepare('INSERT INTO wn_customer_regions(user_id,region,source) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE region=VALUES(region),source=VALUES(source)')->execute([$uid,$region?:null,($d['billing_region']===''&&$region!=='')?'postcode_verified':'manual']);
 $keys=['contact_first','contact_last','int_contact_first','int_contact_last','int_organization','trade_name','int_trade_name','int_address','int_city','int_province','occupation','telephones_json','mobiles_json','faxes_json'];
 $values=[$first,$last,wn_elot743($first),wn_elot743($last),wn_elot743($d['company_name']),$v('ip_trade_name'),wn_elot743($d['ip_trade_name']),wn_elot743(trim($d['billing_address'].' '.$d['billing_number'])),wn_elot743($d['billing_city']),wn_elot743($region),$v('ip_occupation')];
 foreach(['telephones','mobiles','faxes'] as $key)$values[]=json_encode($d['phones'][$key],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
 $sql='INSERT INTO wn_customer_iphost_fields(user_id,'.implode(',',$keys).') VALUES ('.implode(',',array_fill(0,count($keys)+1,'?')).') ON DUPLICATE KEY UPDATE '.implode(',',array_map(static fn($k)=>$k.'=VALUES('.$k.')',$keys));
 $pdo->prepare($sql)->execute(array_merge([$uid],$values));
 $pdo->prepare('INSERT INTO wn_customer_billing_preferences (user_id,billing_type,vat,company_name,trade_name,doy,street,street_no,postal_code,city,legal_form,verified_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE billing_type=VALUES(billing_type),vat=VALUES(vat),company_name=VALUES(company_name),trade_name=VALUES(trade_name),doy=VALUES(doy),street=VALUES(street),street_no=VALUES(street_no),postal_code=VALUES(postal_code),city=VALUES(city),legal_form=VALUES(legal_form),verified_at=VALUES(verified_at)')->execute([
 $uid,$type==='business'?'invoice':'receipt',$d['vat']?:null,$v('company_name'),$v('ip_trade_name'),$v('tax_office'),$v('billing_address'),$v('billing_number'),$v('billing_postcode'),$v('billing_city'),$v('legal_form'),$d['aade_verified']?date('Y-m-d H:i:s'):null]);
}
function wn26_load(PDO $pdo,int $uid):array {
 $s=$pdo->prepare('SELECT u.*,p.* FROM users u LEFT JOIN customer_profiles p ON p.user_id=u.id WHERE u.id=? AND u.role=\'client\' LIMIT 1');$s->execute([$uid]);$c=$s->fetch(PDO::FETCH_ASSOC);if(!$c)throw new RuntimeException('Ο λογαριασμός δεν βρέθηκε.');
 $s=$pdo->prepare('SELECT * FROM wn_customer_iphost_fields WHERE user_id=?');$s->execute([$uid]);foreach(($s->fetch(PDO::FETCH_ASSOC)?:[]) as $k=>$v)if($k!=='user_id')$c['ip_'.$k]=$v;
 $s=$pdo->prepare('SELECT region FROM wn_customer_regions WHERE user_id=?');$s->execute([$uid]);$c['billing_region']=$s->fetchColumn()?:'';
 $parts=preg_split('/\s+/u',trim((string)($c['name']??'')),-1,PREG_SPLIT_NO_EMPTY)?:[];
 $c['ip_contact_first']=$c['ip_contact_first']??array_shift($parts)??'';$c['ip_contact_last']=$c['ip_contact_last']??implode(' ',$parts);
 $c['customer_type']=$c['customer_type']??'individual';
 return $c;
}

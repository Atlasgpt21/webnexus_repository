<?php
declare(strict_types=1);
/** IPHOST Contact Contact update v21. Explicit admin POST only; no SQL writes. */
require __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/iphost-domain.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; base-uri 'none'; form-action 'self'");
function wnc4_h($v):string {return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function wnc19_latin(string $value):string {
 // Greek to Latin for the mandatory international fields; preserve Latin input.
 $map=['Α'=>'A','Β'=>'V','Γ'=>'G','Δ'=>'D','Ε'=>'E','Ζ'=>'Z','Η'=>'I','Θ'=>'TH','Ι'=>'I','Κ'=>'K','Λ'=>'L','Μ'=>'M','Ν'=>'N','Ξ'=>'X','Ο'=>'O','Π'=>'P','Ρ'=>'R','Σ'=>'S','Τ'=>'T','Υ'=>'Y','Φ'=>'F','Χ'=>'CH','Ψ'=>'PS','Ω'=>'O','Ά'=>'A','Έ'=>'E','Ή'=>'I','Ί'=>'I','Ϊ'=>'I','Ό'=>'O','Ύ'=>'Y','Ϋ'=>'Y','Ώ'=>'O','ς'=>'s'];
 foreach(['α'=>'a','β'=>'v','γ'=>'g','δ'=>'d','ε'=>'e','ζ'=>'z','η'=>'i','θ'=>'th','ι'=>'i','κ'=>'k','λ'=>'l','μ'=>'m','ν'=>'n','ξ'=>'x','ο'=>'o','π'=>'p','ρ'=>'r','σ'=>'s','τ'=>'t','υ'=>'y','φ'=>'f','χ'=>'ch','ψ'=>'ps','ω'=>'o','ά'=>'a','έ'=>'e','ή'=>'i','ί'=>'i','ϊ'=>'i','ΐ'=>'i','ό'=>'o','ύ'=>'y','ϋ'=>'y','ΰ'=>'y','ώ'=>'o'] as $a=>$b)$map[$a]=$b;
 $latin=strtr($value,$map);
 return trim(preg_replace('/\s+/u',' ',$latin)??$latin);
}
function wnc19_current(string $value,string $field,array $draft):string {
 $value=trim($value);
 $original=trim((string)($draft[$field]??''));
 $international=trim((string)($draft['int_'.$field]??''));
 // Keep a manually verified international spelling only while its source has not changed.
 return $value===$original && $international!=='' ? $international : wnc19_latin($value);
}

if(session_status()!==PHP_SESSION_ACTIVE){session_start();}
if(empty($_SESSION['wn_contact_v9_csrf']))$_SESSION['wn_contact_v9_csrf']=bin2hex(random_bytes(32));
$reveal=false;$requestUpdate=false;$updateResult=null;$verifyResult=null;
if($_SERVER['REQUEST_METHOD']==='POST'){
 $submitted=(string)($_POST['wn_v9_csrf']??'');
 if(!hash_equals((string)$_SESSION['wn_contact_v9_csrf'],$submitted)){http_response_code(403);exit('Invalid CSRF token');}
 $reveal=isset($_POST['reveal'])&&$_POST['reveal']==='1';
 $requestUpdate=($_POST['action']??'')==='update_contact' && ($_POST['confirm']??'')==='YES';
}
$id=filter_input(INPUT_GET,'id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
if(!$id){http_response_code(400);exit('Invalid customer ID');}
$errors=[];$customer='';$contactId=null;$draft=[];$status=null;$bodyLength=null;$shape=[];$diff=[];$note='';$summary=['same'=>0,'different'=>0,'review'=>0];$sensitiveReview=[];$putReadiness=[];$putPreview=[];$putBlockers=[];$v12Diagnostics=[];$finalPayload=[];$finalChecks=[];$finalReady=false;$payloadFingerprint="";$mappedRows=[];$mappedNote="";
try{
 $q=$pdo->prepare("SELECT name FROM users WHERE id=? AND role='client' LIMIT 1");$q->execute([$id]);$customer=$q->fetchColumn();
 if($customer===false){http_response_code(404);exit('Customer not found');}
 $q=$pdo->prepare("SELECT contact_id,state FROM wn_iphost_contact_live_attempts WHERE customer_id=? LIMIT 1");
 $q->execute([$id]);$record=$q->fetch(PDO::FETCH_ASSOC);
 $candidate=trim((string)($record['contact_id']??''));
 if(($record['state']??'')!=='created'||!preg_match('/^[1-9][0-9]{0,17}$/D',$candidate))$errors[]='Δεν βρέθηκε επαληθευμένο Contact ID από επιτυχημένη δημιουργία.';
 else $contactId=$candidate;
 // Read current customer phone, not the possibly stale contact draft.
 $q=$pdo->prepare('SELECT phone,country_code FROM customer_profiles WHERE user_id=? LIMIT 1');
 $q->execute([$id]);$profile=$q->fetch(PDO::FETCH_ASSOC)?:[];
 $customerPhone=trim((string)($profile['phone']??''));
 $customerCountry=strtoupper(trim((string)($profile['country_code']??'')));
 $q=$pdo->prepare('SELECT * FROM wn_customer_iphost_fields WHERE user_id=? LIMIT 1');
 $q->execute([$id]);$ipExtra=$q->fetch(PDO::FETCH_ASSOC)?:[];

 // All editable Customer 360 values are authoritative for mapped IPHOST fields.
 $q=$pdo->prepare("SELECT u.name,u.email,p.customer_type,p.company_name,p.tax_id,p.tax_office,p.billing_address,p.billing_number,p.billing_city,p.billing_postcode FROM users u JOIN customer_profiles p ON p.user_id=u.id WHERE u.id=? AND u.role='client' LIMIT 1");
 $q->execute([$id]);$current=$q->fetch(PDO::FETCH_ASSOC);
 if(!is_array($current))throw new RuntimeException('Customer 360 profile missing');
 $q=$pdo->prepare('SELECT region FROM wn_customer_regions WHERE user_id=? LIMIT 1');
 $q->execute([$id]);$currentRegion=trim((string)($q->fetchColumn()?:''));
 $countryRef=json_decode((string)@file_get_contents(__DIR__.'/../data/iphost-countries-reference.json'),true);
 if(!is_array($countryRef))$countryRef=[];

 $q=$pdo->prepare('SELECT draft_json FROM wn_iphost_customer_contact_drafts WHERE customer_id=? LIMIT 1');$q->execute([$id]);
 $d=$q->fetchColumn();$draft=$d!==false?json_decode((string)$d,true):[];
 if(!is_array($draft))$draft=[];
} catch(Throwable $e){$errors[]='Αδυναμία ανάγνωσης των τοπικών στοιχείων.';}
if(!$errors && $contactId!==null){
 try{
  $token=wn_iphost_token($pdo);
  if(!is_string($token)||$token==='')throw new RuntimeException('Δεν έχει ρυθμιστεί IPHOST API token.');
  if(!function_exists('curl_init'))throw new RuntimeException('Δεν υπάρχει PHP cURL.');
  $raw='';$overflow=false;
  $ch=curl_init('https://api.portal.iphost.net/contact/'.rawurlencode($contactId));
  curl_setopt_array($ch,[
   CURLOPT_HTTPGET=>true,CURLOPT_RETURNTRANSFER=>false,CURLOPT_CONNECTTIMEOUT=>7,CURLOPT_TIMEOUT=>22,
   CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
   CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Accept: application/json'],
   CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$raw,&$overflow):int{
    if(strlen($raw)+strlen($chunk)>131072){$overflow=true;return 0;}
    $raw.=$chunk;return strlen($chunk);
   }
  ]);
  $result=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
  $networkError=curl_error($ch);curl_close($ch);unset($token);
  $bodyLength=strlen($raw);
  if($overflow)throw new RuntimeException('Η απάντηση ξεπέρασε το επιτρεπτό όριο μεγέθους.');
  if($result===false)throw new RuntimeException('Αποτυχία σύνδεσης με IPHOST: '.$networkError);
  if($status===401||$status===403)throw new RuntimeException('Η IPHOST απέρριψε την εξουσιοδότηση (HTTP '.$status.').');
  if($status<200||$status>=300)throw new RuntimeException('Η IPHOST επέστρεψε HTTP '.$status.'.');
  if(trim($raw)==='')$note='Η IPHOST επέστρεψε κενό σώμα. Δεν μπορεί να γίνει ασφαλής σύγκριση ή PUT.';
  else {
   $json=json_decode($raw,true);
   if(!is_array($json))$note='Η IPHOST δεν επέστρεψε έγκυρο JSON. Το PUT παραμένει κλειδωμένο.';
   else {
    $shape=array_keys($json);
    // Recognize only documented structures. Never assume an unknown wrapper is the contact.
    $fields=['type','name','int_name','surname','int_surname','organization','int_organization','email','address','int_address','city','int_city','province','int_province','postcode','country_id','telephones','mobiles','tax_id','tax_office','occupation'];
    $contact=null;
    if(array_key_exists('name',$json)&&array_key_exists('email',$json))$contact=$json;
    foreach(['contact','data'] as $key){
     if($contact===null && isset($json[$key])&&is_array($json[$key])&&array_key_exists('name',$json[$key])&&array_key_exists('email',$json[$key]))$contact=$json[$key];
    }
    // v7: actual GET shape uses fullname/int_fullname instead of name/surname.
    if($contact===null && isset($json['contact']) && is_array($json['contact'])
       && !array_is_list($json['contact'])
       && array_key_exists('fullname',$json['contact'])
       && array_key_exists('organization',$json['contact'])) {
      $contact=$json['contact'];
      $mappedNote='Η IPHOST επιστρέφει fullname/int_fullname, όχι ξεχωριστά name/surname. Ο έλεγχος είναι μόνο ενδεικτικός.';
    }
    if($contact===null)$note='Το JSON δεν έχει αναγνωρίσιμη δομή επαφής. Δεν θα γίνει αυτόματη σύγκριση.';
    else{
     // Compare only grounded GET-to-draft mappings. Never compare unrelated field names.
     $pairs=[
       'fullname'=>['name','surname'],
       'int_fullname'=>['int_name','int_surname'],
       'organization'=>['organization'],
       'email'=>['email'],
       'address'=>['address'],
       'city'=>['city'],
       'province'=>['province'],
       'postcode'=>['postcode'],
       'tax_id'=>['tax_id'],
       'tax_office'=>['tax_office'],
       'occupation'=>['occupation'],
     ];
     // v8: conservative comparison. Only whitespace/case normalization for names;
     // never transliterate or strip accents; do not treat blank tax fields as verified.
     $normalText=static function(string $v):string {
       $v=trim($v);
       $v=preg_replace('/\s+/u',' ',$v)??$v;
       return $v;
     };
     $normalName=static function(string $v)use($normalText):string {
       $v=$normalText($v);
       return function_exists('mb_strtoupper')?mb_strtoupper($v,'UTF-8'):strtoupper($v);
     };
     $add=static function(string $label,string $result)use(&$mappedRows,&$summary):void {
       $mappedRows[$label]=$result;
       if(str_starts_with($result,'Ίδιο'))$summary['same']++;
       elseif(str_starts_with($result,'Διαφορετικό'))$summary['different']++;
       else $summary['review']++;
     };
     foreach($pairs as $remoteField=>$draftFields){
       $label=$remoteField.' ↔ '.implode(' + ',$draftFields);
       if(!array_key_exists($remoteField,$contact)){$add($label,'Χρειάζεται έλεγχος — λείπει από IPHOST');continue;}
       $parts=[];$missing=false;
       foreach($draftFields as $f){
         if(!array_key_exists($f,$draft)){$missing=true;break;}
         $parts[]=$draft[$f];
       }
       if($missing){$add($label,'Χρειάζεται έλεγχος — λείπει από προσχέδιο');continue;}
       $remote=$contact[$remoteField];
       if((!is_scalar($remote)&&$remote!==null)||count(array_filter($parts,static fn($v)=>!is_scalar($v)&&$v!==null))){
         $add($label,'Χρειάζεται έλεγχος — μη συγκρίσιμη μορφή');continue;
       }
       $local=$normalText(implode(' ',array_map(static fn($v)=>(string)$v,$parts)));
       $existing=$normalText((string)$remote);
       if(in_array($remoteField,['tax_id','tax_office'],true)){
         if($local===''||$existing===''){
           $sensitiveReview[$remoteField]=['iphost'=>$existing,'draft'=>$local];
           $add($label,($local===''&&$existing==='')?'Χρειάζεται έλεγχος — και τα δύο κενά':'Χρειάζεται έλεγχος — κενό στη μία πλευρά');
           continue;
         }
       }
       if(in_array($remoteField,['fullname','int_fullname','tax_id','tax_office'],true)
           && ($local===''||$existing===''||$normalName($local)!==$normalName($existing))){
         $sensitiveReview[$remoteField]=['iphost'=>$existing,'draft'=>$local];
       }
       if(in_array($remoteField,['fullname','int_fullname'],true)){
         $same=$normalName($local)===$normalName($existing);
         $add($label,$same?'Ίδιο — κανονικοποίηση κεφαλαίων/κενών':'Διαφορετικό — απαιτείται έλεγχος');
       }else{
         $add($label,$local===$existing?'Ίδιο — ακριβής σύγκριση':'Διαφορετικό — απαιτείται έλεγχος');
       }
     }
     foreach(['country','telephones','mobiles','faxes','classname','url_prefix'] as $field){
       if(!array_key_exists($field,$contact))continue;
       if(in_array($field,['telephones','mobiles'],true)){
         $remotePhones=$contact[$field];$localPhones=$draft[$field]??null;
         if(!is_array($remotePhones)||!is_array($localPhones)){
           $add($field,'Χρειάζεται έλεγχος — μη διαθέσιμη λίστα');continue;
         }
         $normPhone=static function($v):?string {
           if(!is_scalar($v))return null;
           $v=trim((string)$v);
           $v=preg_replace('/[\s.()\-]+/u','',$v)??$v;
           if(!preg_match('/^\+[1-9][0-9]{6,14}$/D',$v))return null;
           return $v;
         };
         $a=array_map($normPhone,$remotePhones);$b=array_map($normPhone,$localPhones);
         if(in_array(null,$a,true)||in_array(null,$b,true)){
           $add($field,'Χρειάζεται έλεγχος — μη τυποποιημένος αριθμός');continue;
         }
         sort($a);sort($b);
         $add($field,$a===$b?'Ίδιο — κανονικοποίηση μορφής τηλεφώνων':'Διαφορετικό — απαιτείται έλεγχος');
       }elseif($field==='country'){
         $add($field,'Χρειάζεται έλεγχος — GET country ≠ PUT country_id (χωρίς τεκμηριωμένη αντιστοίχιση)');
       }else{
         $add($field,'Χρειάζεται έλεγχος — πεδίο μόνο GET / ειδική αντιστοίχιση');
       }
     }
     // v11: diagnostics only; no raw personal values, no assumptions about API schema.
     $countryGet=$contact['country']??null;
     $countryDraft=$draft['country_id']??null;
     $v12Diagnostics['GET country — τύπος']=get_debug_type($countryGet);
     $v12Diagnostics['Draft country_id — τύπος']=get_debug_type($countryDraft);
     $v12Diagnostics['Draft country_id — κατάσταση']=(is_scalar($countryDraft)&&trim((string)$countryDraft)!=='')?'Συμπληρωμένο':'Μη διαθέσιμο';
     if(is_scalar($countryGet)&&is_scalar($countryDraft)&&preg_match('/^[0-9]+$/D',trim((string)$countryGet))&&preg_match('/^[0-9]+$/D',trim((string)$countryDraft))){
       $v12Diagnostics['Χώρα — σύγκριση ID']=((int)$countryGet===(int)$countryDraft)?'Τα αριθμητικά ID συμφωνούν (όχι ανεξάρτητη επιβεβαίωση κωδικού)':'Τα αριθμητικά ID διαφέρουν';
     }else{
       $v12Diagnostics['Χώρα — σύγκριση ID']='Δεν υπάρχει ασφαλής αριθμητική αντιστοίχιση στο GET';
     }
     foreach(['telephones','mobiles'] as $phoneKey){
       foreach(['GET'=>$contact,'Προσχέδιο'=>$draft] as $sourceLabel=>$source){
         $exists=array_key_exists($phoneKey,$source);
         $value=$exists?$source[$phoneKey]:null;
         $prefix=$sourceLabel.' '.$phoneKey;
         $v12Diagnostics[$prefix.' — τύπος']=$exists?get_debug_type($value):'Απουσιάζει';
         if(is_array($value)){
           $v12Diagnostics[$prefix.' — εγγραφές']=(string)count($value);
           $v12Diagnostics[$prefix.' — δομή']=array_is_list($value)?'Αριθμητική λίστα':'Συσχετιστικός πίνακας';
           $first=$value?reset($value):null;
           $v12Diagnostics[$prefix.' — τύπος πρώτης εγγραφής']=$value?get_debug_type($first):'Κενή λίστα';
           if(is_array($first)){
             $v12Diagnostics[$prefix.' — κλειδιά πρώτης εγγραφής']=implode(', ',array_slice(array_map('strval',array_keys($first)),0,12));
           }
         }elseif(is_string($value)){
           $v12Diagnostics[$prefix.' — κενό ή μη']='Μήκος '.strlen($value).' bytes (χωρίς εμφάνιση τιμής)';
         }
       }
     }
     // Presence of alternative phone fields; report keys, never their contents.
     $phoneRelated=[];
     foreach(array_keys($draft) as $key){if(preg_match('/phone|mobile|tel|cell|country/i',(string)$key))$phoneRelated[]=(string)$key;}
     $v12Diagnostics['Σχετικά κλειδιά προσχεδίου']=implode(', ',array_slice($phoneRelated,0,20))?:'Κανένα';
     // v12: verify country against documented /country mapping (GR => 86).
     // No network call to /country required; do not trust country name alone.
     $countryObj=$contact['country']??null;
     $countryKeys=is_array($countryObj)?array_keys($countryObj):[];
     $v12Diagnostics['GET country — διαθέσιμα κλειδιά']=implode(', ',array_map('strval',$countryKeys))?:'Δεν υπάρχουν';
     $getCountryId=is_array($countryObj)?($countryObj['id']??$countryObj['country_id']??null):null;
     $getCountryCode=is_array($countryObj)?($countryObj['code']??$countryObj['iso_code']??$countryObj['iso2']??null):null;
     $countryVerified=(is_scalar($getCountryId)&&ctype_digit((string)$getCountryId)&&(int)$getCountryId===86)
       ||(is_string($getCountryCode)&&strtoupper(trim($getCountryCode))==='GR');
     $countryConflict=(is_scalar($getCountryId)&&ctype_digit((string)$getCountryId)&&(int)$getCountryId!==86)
       ||(is_string($getCountryCode)&&trim($getCountryCode)!==''&&strtoupper(trim($getCountryCode))!=='GR');
     if($countryConflict)$countryVerified=false;
     $v12Diagnostics['GET country — επαλήθευση Ελλάδας']=$countryVerified?'Επιβεβαιώθηκε GR / 86':'Δεν επιβεβαιώθηκε (δεν γίνεται υπόθεση)';
     $v12Diagnostics['PUT country_id — προτεινόμενο']=$countryVerified?'86 (βάσει επίσημης λίστας /country)':'Μπλοκαρισμένο';
     // Read the current IPHOST phone arrays; preserve values, normalize only when unambiguous.
     $phoneCheck=[];$validExistingPhones=0;$badExistingPhones=0;
     foreach(['telephones','mobiles'] as $phoneKey){
       $list=$contact[$phoneKey]??null;
       if(!is_array($list)||!array_is_list($list)){
         $phoneCheck[$phoneKey]='Μη έγκυρη λίστα GET';$badExistingPhones++;continue;
       }
       $valid=0;$invalid=0;$formats=[];
       foreach($list as $number){
         if(!is_string($number)){$invalid++;continue;}
         $number=trim($number);
         // IPHOST PUT requires +CC.NNN...; accept this or +CCNNN... only for Greek +30.
         if(preg_match('/^\+30\.[0-9]{10}$/D',$number)){$valid++;$formats[]='PUT';}
         elseif(preg_match('/^\+30[0-9]{10}$/D',$number)){$valid++;$formats[]='GET +30 χωρίς τελεία';}
         else{$invalid++;}
       }
       $validExistingPhones+=$valid;$badExistingPhones+=$invalid;
       $phoneCheck[$phoneKey]=$valid.' έγκυρα / '.$invalid.' μη αναγνωρίσιμα'.($formats?' · μορφές: '.implode(', ',array_unique($formats)):'');
     }
     $v12Diagnostics['GET telephones — έλεγχος μορφής']=$phoneCheck['telephones'];
     $v12Diagnostics['GET mobiles — έλεγχος μορφής']=$phoneCheck['mobiles'];
     $v12Diagnostics['GET τηλέφωνα — σύνολο έγκυρων']=(string)$validExistingPhones;
     $v12Diagnostics['Προτεινόμενη πηγή τηλεφώνων']=($validExistingPhones>0&&$badExistingPhones===0)?'Έλεγχος υφιστάμενων αριθμών από GET (η τελική πηγή κινητού είναι το WebNexus)':'Μπλοκαρισμένο μέχρι επαλήθευση';
     // v13: compose the actual in-memory PUT payload, without ever sending or storing it.
     // The source of truth for already registered phone numbers and country is GET.
     // v21: never seed PUT fields from a potentially stale contact draft.
     // All editable fields are derived from the saved Customer 360 record below.
     $finalPayload=['type'=>2];
     if(!$countryVerified || $countryConflict)$putBlockers[]='Δεν επαληθεύθηκε η τρέχουσα χώρα GET.';
     // v17: customer_profiles.phone is authoritative for the customer's mobile.
     // Do not silently retain the old GET mobile when customer phone changed.
     $phoneCount=0;
     foreach(['telephones','mobiles'] as $key){
       $list=$contact[$key]??null;$normalized=[];
       if(!is_array($list)||!array_is_list($list)){$putBlockers[]='Η λίστα GET '.$key.' δεν είναι έγκυρη.';continue;}
       foreach($list as $number){
         if(!is_string($number)){$putBlockers[]='Μη αναγνωρίσιμη εγγραφή GET '.$key;continue;}
         $number=trim($number);
         if(preg_match('/^\+30\.[0-9]{10}$/D',$number))$normalized[]=$number;
         elseif(preg_match('/^\+30([0-9]{10})$/D',$number,$m))$normalized[]='+30.'.$m[1];
         else $putBlockers[]='Μη αναγνωρίσιμη μορφή τηλεφώνου GET '.$key;
       }
       $finalPayload[$key]=$normalized;
     }
     $hasExtendedPhones=false;
     foreach(['telephones','mobiles'] as $kind){$arr=json_decode((string)($ipExtra[$kind.'_json']??'[]'),true);if(is_array($arr)&&count($arr)>0)$hasExtendedPhones=true;}
     $phoneSource='WebNexus customer_profiles.phone';
     $phoneChanged=false;
     if($customerCountry!=='' && $customerCountry!=='GR')$putBlockers[]='Η χώρα πελάτη δεν είναι GR. Απαιτείται τεκμηριωμένη μορφοποίηση τηλεφώνου.';
     if($customerPhone==='' && !$hasExtendedPhones){
       $putBlockers[]='Το τηλέφωνο Customer 360 είναι κενό. Δεν θα αποσταλεί σιωπηρά ο παλιός αριθμός IPHOST.';
     }elseif($customerPhone!==''){
       $digits=preg_replace('/[\\s().-]+/u','',$customerPhone);
       if(!is_string($digits))$digits='';
       if(preg_match('/^(?:0030|\\+30|30)?(69[0-9]{8})$/D',$digits,$m)){
         $newPhone='+30.'.$m[1];$targetList='mobiles';
       }elseif(preg_match('/^(?:0030|\\+30|30)?(2[0-9]{9})$/D',$digits,$m)){
         $newPhone='+30.'.$m[1];$targetList='telephones';
       }else{$newPhone=null;$targetList=null;}
       if($newPhone===null)$putBlockers[]='Μη έγκυρο ελληνικό τηλέφωνο Customer 360. Απαιτείται σταθερό 2XXXXXXXXX ή κινητό 69XXXXXXXX.';
       else{
         // One contact phone in Customer 360: replace matching phone category;
         // preserve any separate existing IPHOST category.
         $phoneChanged=($finalPayload[$targetList]??[])!==[$newPhone];
         $finalPayload[$targetList]=[$newPhone];
         $phoneSource='Customer 360 / '.($targetList==='mobiles'?'κινητό':'σταθερό').($phoneChanged?' — αλλαγή':' — ίδιο με IPHOST');
       }
     }
     // Lists from Customer 360 override legacy single phone only when populated.
     foreach(['telephones','mobiles','faxes'] as $kind){
       $json=(string)($ipExtra[$kind.'_json']??'');
       $arr=json_decode($json,true);
       if(!is_array($arr)||!array_is_list($arr))continue;
       if($arr!==[])$hasExtendedPhones=true;
     }
     if($hasExtendedPhones){
       foreach(['telephones','mobiles','faxes'] as $kind){
         $arr=json_decode((string)($ipExtra[$kind.'_json']??'[]'),true);
         if(!is_array($arr)||!array_is_list($arr)){$putBlockers[]='Μη έγκυρη λίστα Portal: '.$kind;continue;}
         foreach($arr as $number)if(!is_string($number)||!preg_match('/^\+[1-9][0-9]{0,2}\.[0-9]{5,14}$/D',$number))$putBlockers[]='Μη έγκυρο τηλέφωνο Portal: '.$kind;
         $finalPayload[$kind]=$arr;
       }
       $phoneSource='Customer 360 — διακριτές λίστες τηλεφώνων';
     }
     $phoneCount=count($finalPayload['telephones']??[])+count($finalPayload['mobiles']??[]);
     if($phoneCount<1)$putBlockers[]='Απαιτείται τουλάχιστον ένα έγκυρο τηλέφωνο ή κινητό.';
     // v21: Synchronize every IPHOST-mappable Customer 360 field, not just phone.
     // Company legal name and trade name follow the verified manual form.
     $changedFields=[];
     $sourceFields=[
       'organization'=>trim((string)($ipExtra['trade_name']??'')),
       'email'=>trim((string)($current['email']??'')),
       'address'=>trim((string)($current['billing_address']??'').' '.(string)($current['billing_number']??'')),
       'city'=>trim((string)($current['billing_city']??'')),
       'province'=>$currentRegion,
       'postcode'=>trim((string)($current['billing_postcode']??'')),
       'tax_id'=>trim((string)($current['tax_id']??'')),
       'tax_office'=>trim((string)($current['tax_office']??'')),
     ];
     $extraText=static fn(string $key):string=>trim((string)($ipExtra[$key]??''));
     // Extra IPHOST fields are authoritative when explicitly saved.
     // If international spelling is absent, the legacy transliteration fallback remains.
     if(!filter_var($sourceFields['email'],FILTER_VALIDATE_EMAIL))$putBlockers[]='Μη έγκυρο email στο Customer 360.';
     foreach(['organization','address','city','province','postcode'] as $key){
       if($sourceFields[$key]==='')$putBlockers[]='Λείπει στο Customer 360: '.$key;
     }
     foreach($sourceFields as $key=>$value){
       $before=trim((string)($contact[$key]??''));
       if($before!==$value)$changedFields[]=$key;
       // Empty optional tax values are intentionally sent as empty strings to allow clearing.
       $finalPayload[$key]=$value;
     }
     $customerType=(string)($current['customer_type']??'');
     if($customerType!=='business')$putBlockers[]='Η υπάρχουσα επαφή είναι εταιρική (type=2), αλλά ο πελάτης δεν είναι πλέον εταιρεία. Απαιτείται ξεχωριστή μετατροπή τύπου.';
     $putBlockers[]='Η αλλαγή εταιρικής ταυτότητας απαιτεί ξεχωριστό έλεγχο και επιβεβαίωση του συμβολαίου PUT της IPHOST. Δεν επιτρέπεται αποστολή από αυτή τη σελίδα.';
     $full=trim((string)($current['company_name']??''));
     if($full==='')$putBlockers[]='Λείπει η νομική επωνυμία στο Customer 360.';
     $finalPayload['name']=$full;
     unset($finalPayload['surname'],$finalPayload['int_surname']);
     $finalPayload['int_name']=wnc19_latin($full);
     $finalPayload['int_organization']=wnc19_latin($sourceFields['organization']);
     $finalPayload['int_address']=$extraText('int_address')?:wnc19_latin($sourceFields['address']);
     $finalPayload['int_city']=$extraText('int_city')?:wnc19_latin($sourceFields['city']);
     $finalPayload['int_province']=$extraText('int_province')?:wnc19_latin($sourceFields['province']);
     foreach(['int_name','int_organization','int_address','int_city','int_province'] as $key){
       $value=trim((string)($finalPayload[$key]??''));
       if($value===''||preg_match('/[^\x20-\x7E]/',$value))$putBlockers[]='Απαιτείται έγκυρο διεθνές πεδίο: '.$key;
     }
     // Existing GET may legitimately return null for optional occupation.
     if($extraText('occupation')!==''){$finalPayload['occupation']=$extraText('occupation');}
     elseif(array_key_exists('occupation',$contact)&&is_string($contact['occupation'])&&trim($contact['occupation'])!==''){
       $finalPayload['occupation']=trim($contact['occupation']);
     }else unset($finalPayload['occupation']);
     // Country must be verified against the official IPHOST mapping, not hardcoded to Greece.
     $wantedCountryId=$countryRef[$customerCountry]['id']??null;
     if(!is_int($wantedCountryId)&&!(is_string($wantedCountryId)&&ctype_digit($wantedCountryId)))$putBlockers[]='Η χώρα Customer 360 δεν έχει επίσημη αντιστοίχιση IPHOST.';
     else {
       $finalPayload['country_id']=(int)$wantedCountryId;
       if((int)$getCountryId!==(int)$wantedCountryId)$changedFields[]='country_id';
     }
     // Keep existing landlines; use Customer 360 phone as the one authoritative mobile.
     // The current UI supports a Greek mobile number; block other formats rather than guessing.
     if($customerCountry!=='GR')$putBlockers[]='Για χώρα εκτός Ελλάδας απαιτείται ξεχωριστός έλεγχος διεθνούς τηλεφώνου.';
     if($phoneChanged)$changedFields[]=$targetList??'phone';
     if($full!==trim((string)($contact['fullname']??'')))$changedFields[]='fullname';
     foreach(['int_name','int_organization','int_address','int_city','int_province'] as $key){
       if((string)($draft[$key]??'')!==(string)($finalPayload[$key]??''))$changedFields[]=$key.' (έναντι προσχεδίου)';
     }
     $changedFields=array_values(array_unique($changedFields));
     $v12Diagnostics['v21 — πεδία που αλλάζουν']= $changedFields?implode(', ',$changedFields):'Καμία αλλαγή';
     // The old IPHOST draft is used only in legacy read-only diagnostics, never for PUT.
     if((string)($contact['id']??'')!==$contactId)$putBlockers[]='Το ID επαφής στο GET δεν συμφωνεί με το αποθηκευμένο ID.';
     $finalChecks=[
       'Επαφή στόχος'=>$contactId,
       'Χώρα'=>'Customer 360 / επίσημος πίνακας χωρών IPHOST',
       'Σταθερά'=>'Διατήρηση '.count($finalPayload['telephones']??[]).' από GET',
       'Κινητά'=>$phoneSource.' · '.count($finalPayload['mobiles']??[]).' αριθμός',
       'Αλλαγή κινητού'=>$phoneChanged?'ΝΑΙ — απαιτείται PUT':'ΟΧΙ',
       'Πηγή στοιχείων'=> 'Τα υποστηριζόμενα πεδία προέρχονται από το τρέχον Customer 360',
       'Ονοματεπώνυμο'=>'Από Customer 360 όταν έχει αλλάξει',
       'Φορολογικά στοιχεία'=>'Από Customer 360',
       'Διεθνή πεδία'=>'Πάντα μεταγραφή των τρεχόντων πεδίων Customer 360',
       'Υποστηριζόμενα πεδία'=>'Συγχρονισμός από Customer 360',
       'Αλλαγές'=> $changedFields ? implode(', ',$changedFields) : 'Καμία',
       'Πραγματική αποστολή'=>'ΜΟΝΟ ΜΕ ΡΗΤΗ ΕΠΙΒΕΒΑΙΩΣΗ',
     ];
     foreach($finalPayload as $key=>$value){
       $putPreview[$key]=is_array($value)?'Λίστα '.count($value).' εγγραφών':($key==='country_id'?(string)$finalPayload['country_id']:'Συμπληρωμένο');
     }
     foreach(['type','name','int_name','organization','int_organization','email','address','int_address','city','int_city','province','int_province','postcode','country_id','telephones','mobiles'] as $key){
       if(!array_key_exists($key,$finalPayload))$putBlockers[]='Απουσιάζει από το τελικό payload: '.$key;
     }
     if(!$changedFields)$putBlockers[]='Δεν υπάρχουν αλλαγές στα πεδία που επιστρέφει το GET. Δεν χρειάζεται PUT.';
     $putBlockers=array_values(array_unique($putBlockers));
     $finalReady=count($putBlockers)===0;
     if($finalReady){
       // Fingerprint for comparison without disclosing values; not a security signature.
       $payloadFingerprint=substr(hash('sha256',json_encode($finalPayload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)),0,16);
     }
     // v14: only a deliberate CSRF-protected admin POST can send the validated payload.
     // Re-fetch and rebuild the entire payload on POST before the PUT; never accept payload from browser.
     if($requestUpdate){
       if(!$finalReady){$updateResult='ΜΠΛΟΚΑΡΙΣΤΗΚΕ: υπάρχουν εκκρεμείς έλεγχοι.';}
       elseif((string)$contactId!=='141134'||$id!==7){$updateResult='ΜΠΛΟΚΑΡΙΣΤΗΚΕ: μη αναμενόμενη επαφή ή πελάτης.';}
       elseif(!hash_equals((string)$payloadFingerprint,(string)($_POST['fingerprint']??''))){$updateResult='ΜΠΛΟΚΑΡΙΣΤΗΚΕ: το payload άλλαξε μετά την προεπισκόπηση. Ανανεώστε τη σελίδα.';}
       else{
         $tokenPut=wn_iphost_token($pdo);
         if(!is_string($tokenPut)||$tokenPut==='')throw new RuntimeException('IPHOST token unavailable.');
         $payloadJson=json_encode($finalPayload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
         $putResponse='';$putOverflow=false;
         $putCurl=curl_init('https://api.portal.iphost.net/contact/'.rawurlencode($contactId));
         curl_setopt_array($putCurl,[CURLOPT_CUSTOMREQUEST=>'PUT',CURLOPT_POSTFIELDS=>$payloadJson,
           CURLOPT_RETURNTRANSFER=>false,CURLOPT_CONNECTTIMEOUT=>7,CURLOPT_TIMEOUT=>25,
           CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
           CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$tokenPut,'Accept: application/json','Content-Type: application/json'],
           CURLOPT_WRITEFUNCTION=>static function($h,string $chunk)use(&$putResponse,&$putOverflow):int{
             if(strlen($putResponse)+strlen($chunk)>65536){$putOverflow=true;return 0;}
             $putResponse.=$chunk;return strlen($chunk);
           }]);
         $putOk=curl_exec($putCurl);$putStatus=(int)curl_getinfo($putCurl,CURLINFO_RESPONSE_CODE);
         $putErr=curl_error($putCurl);curl_close($putCurl);unset($tokenPut,$payloadJson);
         $putDecoded=json_decode($putResponse,true);
         $apiSuccess=is_array($putDecoded)&&($putDecoded['success']??null)===true;
         if($putOverflow)$updateResult='ΑΒΕΒΑΙΟ: η απάντηση PUT ήταν υπερβολικά μεγάλη. Ελέγξτε την IPHOST πριν από επανάληψη.';
         elseif($putOk===false)$updateResult='ΑΒΕΒΑΙΟ: σφάλμα σύνδεσης κατά το PUT. Ελέγξτε την IPHOST πριν από επανάληψη.';
         elseif($putStatus<200||$putStatus>=300)$updateResult='ΑΠΟΤΥΧΙΑ PUT: HTTP '.$putStatus.' (χωρίς εμφάνιση απάντησης με προσωπικά στοιχεία).';
         elseif(!$apiSuccess)$updateResult='ΑΒΕΒΑΙΟ: HTTP '.$putStatus.' αλλά δεν επιβεβαιώθηκε success=true. Μην επαναλάβετε πριν ελέγξετε.';
         else{
           $updateResult='Η IPHOST επέστρεψε HTTP '.$putStatus.' και success=true. Εκτελείται επιβεβαίωση GET.';
           $verifyToken=wn_iphost_token($pdo);$verifyRaw='';
           $verifyCurl=curl_init('https://api.portal.iphost.net/contact/'.rawurlencode($contactId));
           curl_setopt_array($verifyCurl,[CURLOPT_HTTPGET=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>7,CURLOPT_TIMEOUT=>22,
             CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
             CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$verifyToken,'Accept: application/json']]);
           $verifyRaw=curl_exec($verifyCurl);$verifyStatus=(int)curl_getinfo($verifyCurl,CURLINFO_RESPONSE_CODE);curl_close($verifyCurl);unset($verifyToken);
           $verifyJson=is_string($verifyRaw)&&strlen($verifyRaw)<131072?json_decode($verifyRaw,true):null;
           $vc=is_array($verifyJson)?($verifyJson['contact']??null):null;
           if($verifyStatus!==200||!is_array($vc))$verifyResult='ΑΒΕΒΑΙΟ: το GET επιβεβαίωσης δεν ολοκληρώθηκε.';
           else{
             $expectedName=trim((string)$finalPayload['name'].' '.(string)($finalPayload['surname']??''));
             $expectedIntl=trim((string)$finalPayload['int_name'].' '.(string)($finalPayload['int_surname']??''));
             $checks=[
               'ID'=>(string)($vc['id']??'')===$contactId,
               'Ονοματεπώνυμο'=>trim((string)($vc['fullname']??''))===$expectedName,
               'Λατινικό ονοματεπώνυμο'=>trim((string)($vc['int_fullname']??''))===$expectedIntl,
               'ΑΦΜ'=>trim((string)($vc['tax_id']??''))===trim((string)($finalPayload['tax_id']??'')),
               'ΔΟΥ'=>trim((string)($vc['tax_office']??''))===trim((string)($finalPayload['tax_office']??'')),
               'Επωνυμία'=>trim((string)($vc['organization']??''))===(string)$finalPayload['organization'],
               'Email'=>trim((string)($vc['email']??''))===(string)$finalPayload['email'],
               'Διεύθυνση'=>trim((string)($vc['address']??''))===trim((string)$finalPayload['address']),
               'Πόλη'=>trim((string)($vc['city']??''))===trim((string)$finalPayload['city']),
               'Νομός'=>trim((string)($vc['province']??''))===trim((string)$finalPayload['province']),
               'ΤΚ'=>trim((string)($vc['postcode']??''))===trim((string)$finalPayload['postcode']),
               'Χώρα'=>is_array($vc['country']??null) && (int)($vc['country']['id']??0)===(int)$finalPayload['country_id'],
               'Κινητό'=>is_array($vc['mobiles']??null) && count($vc['mobiles'])===count($finalPayload['mobiles']) && (static function($a,$b){$norm=static function($v){return preg_replace('/[\s().-]+/','',(string)$v);};return array_map($norm,$a)===array_map($norm,$b);})($vc['mobiles'],$finalPayload['mobiles']),
             ];
             $verifyResult=array_reduce($checks,static fn($carry,$ok)=>$carry&&$ok,true)
               ?'ΕΠΙΤΥΧΙΑ: GET επιβεβαίωσε όλα τα πεδία που επιστρέφει η IPHOST, συμπεριλαμβανομένης της διεύθυνσης και του κινητού.'
               :'ΜΕΡΙΚΗ/ΑΒΕΒΑΙΗ ΕΠΙΒΕΒΑΙΩΣΗ: '.implode(', ',array_keys(array_filter($checks,static fn($ok)=>!$ok))).'. Μην επαναλάβετε το PUT πριν από έλεγχο.';
           }
         }
       }
     }
     $note='Προκαταρκτική σύγκριση χωρίς αποκάλυψη προσωπικών τιμών. PUT μόνο με ρητή επιβεβαίωση.';
    }
   }
  }
 }catch(Throwable $e){$errors[]=$e->getMessage();}
}
?>
<!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · IPHOST Contact GET</title><style>
*{box-sizing:border-box}body{margin:0;background:#f1f5fb;color:#172b49;font:15px system-ui,Arial}.wrap{max-width:980px;margin:28px auto;padding:0 18px}.hero{background:linear-gradient(110deg,#102a51,#2561b2);color:white;padding:27px;border-radius:17px}.hero small{letter-spacing:2px;color:#c5dcff}.hero h1{margin:9px 0}.tag{display:inline-block;padding:7px 12px;border-radius:8px;background:#ffe8d9;color:#843e09;font-weight:800}.panel{background:white;border:1px solid #dce5f1;border-radius:14px;padding:23px;margin-top:16px}.muted{color:#667991}a{color:#1758a8;font-weight:700}.err{color:#a32020}.ok{color:#116344}table{width:100%;border-collapse:collapse}td,th{padding:10px;text-align:left;border-bottom:1px solid #e6edf5}th{background:#f4f7fc}.nav{display:flex;gap:20px;flex-wrap:wrap;margin:18px 0}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap">
<header class="hero"><small>WEBNEXUS · IPHOST CONTACTS</small><h1>Ανάγνωση και σύγκριση επαφής — v21</h1><p><?=wnc4_h($customer)?> · Πελάτης #<?=$id?> · IPHOST Contact <?=wnc4_h($contactId??'—')?></p><span class="tag">GET + ADMIN-CONFIRMED PUT · CUSTOMER 360 FIELD SYNC · NO SQL WRITES</span></header>
<nav class="nav"><a href="iphost-customer-contact-update-preview.php?id=<?=$id?>">← Update Preview</a><a href="iphost-customer-contact.php?id=<?=$id?>">Επεξεργασία επαφής</a></nav>
<section class="panel"><h2>Αποτέλεσμα GET</h2><p>Endpoint: <code>/contact/<?=wnc4_h($contactId??'—')?></code></p><p>HTTP Status: <strong><?=wnc4_h($status??'Δεν εκτελέστηκε')?></strong></p><p>Μέγεθος απάντησης: <?=wnc4_h($bodyLength??'—')?> bytes</p>
<?php foreach($errors as $e):?><p class="err"><?=wnc4_h($e)?></p><?php endforeach;?>
<?php if($note!==''):?><p class="muted"><?=wnc4_h($note)?></p><?php endif;?>
<?php if($shape):?><p><strong>Κλειδιά JSON (όχι τιμές):</strong> <?=wnc4_h(implode(', ',$shape))?></p><?php endif;?>
</section>
<?php if($mappedRows):?><section class="panel"><h2>Ιστορική σύγκριση GET ↔ Προσχεδίου (ενδεικτική)</h2>
<p><strong>Ίδια:</strong> <?=wnc4_h($summary['same'])?> · <strong>Διαφορετικά:</strong> <?=wnc4_h($summary['different'])?> · <strong>Για έλεγχο:</strong> <?=wnc4_h($summary['review'])?></p>
<p class="muted"><?=wnc4_h($mappedNote)?> Δεν εμφανίζονται τιμές. Η σύγκριση ονομάτων αγνοεί μόνο πεζά/κεφαλαία και περιττά κενά. Τα κενά φορολογικά πεδία δεν θεωρούνται επαληθευμένα. Το αποτέλεσμα δεν πιστοποιεί ορθότητα. Καμία ενημέρωση δεν εκτελείται.</p>
<table><thead><tr><th>Αντιστοίχιση</th><th>Αποτέλεσμα</th></tr></thead><tbody>
<?php foreach($mappedRows as $field=>$state):?><tr><td><?=wnc4_h($field)?></td><td><?=wnc4_h($state)?></td></tr><?php endforeach;?>
</tbody></table></section><?php endif;?>
<?php if($v12Diagnostics):?><section class="panel"><h2>Διαγνωστικός έλεγχος χώρας & τηλεφώνων — v21</h2>
<p class="muted">Εμφανίζονται μόνο τύποι δεδομένων, πλήθη και ονόματα κλειδιών. Δεν εμφανίζονται αριθμοί τηλεφώνου, στοιχεία επικοινωνίας ή πλήρες JSON. Οι ενδείξεις δεν αποτελούν επιβεβαίωση συμβατότητας PUT.</p>
<table><thead><tr><th>Έλεγχος</th><th>Αποτέλεσμα</th></tr></thead><tbody>
<?php foreach($v12Diagnostics as $key=>$value):?><tr><td><?=wnc4_h($key)?></td><td><?=wnc4_h($value)?></td></tr><?php endforeach;?></tbody></table>
<p><strong>Δεν πραγματοποιείται αυτόματο PUT ή SQL write. Η ενημέρωση όλων των υποστηριζόμενων πεδίων απαιτεί ρητή επιβεβαίωση.</strong></p></section><?php endif;?>
<?php if($putPreview):?><section class="panel"><h2>Προετοιμασία PUT — v21 (χωρίς αποστολή)</h2>
<p class="muted">Το τελικό JSON κατασκευάζεται στη μνήμη, χωρίς εμφάνιση ευαίσθητων τιμών ή αποστολή. Τα υποστηριζόμενα πεδία προέρχονται από Customer 360· τα διεθνή πεδία επαληθεύονται ξεχωριστά.</p>
<table><thead><tr><th>Πεδίο PUT</th><th>Κατάσταση</th></tr></thead><tbody>
<?php foreach($putPreview as $key=>$state):?><tr><td><?=wnc4_h($key)?></td><td><?=wnc4_h($state)?></td></tr><?php endforeach;?></tbody></table>
<h3>Εκκρεμείς έλεγχοι (<?=count($putBlockers)?>)</h3>
<?php foreach($putBlockers as $blocker):?><p class="err">• <?=wnc4_h($blocker)?></p><?php endforeach;?>
<p><strong>LIVE PUT: ΜΟΝΟ ΜΕ ΕΠΙΒΕΒΑΙΩΣΗ.</strong> Ακόμη και όταν δεν υπάρχουν τοπικά σφάλματα, απαιτείται ξεχωριστή τελική επιβεβαίωση και έλεγχος διατήρησης πεδίων.</p>
</section><?php endif;?>
<?php if($finalChecks):?><section class="panel"><h2>Τελική προεπισκόπηση payload — v21</h2>
<p class="muted">Πλήρης σύνθεση payload στη μνήμη. Δεν εμφανίζονται ονόματα, ΑΦΜ, διευθύνσεις, email ή αριθμοί τηλεφώνων.</p>
<table><thead><tr><th>Έλεγχος</th><th>Κατάσταση / προέλευση</th></tr></thead><tbody>
<?php foreach($finalChecks as $key=>$value):?><tr><td><?=wnc4_h($key)?></td><td><?=wnc4_h($value)?></td></tr><?php endforeach;?></tbody></table>
<p><strong class="<?= $finalReady?'ok':'err' ?>"><?= $finalReady?'ΤΟΠΙΚΟΣ ΕΛΕΓΧΟΣ: ΕΠΙΤΥΧΗΣ':'ΤΟΠΙΚΟΣ ΕΛΕΓΧΟΣ: ΕΚΚΡΕΜΟΤΗΤΕΣ' ?></strong></p>
<?php if($payloadFingerprint!==''):?><p>Αποτύπωμα payload (SHA-256, 16 χαρακτήρες): <code><?=wnc4_h($payloadFingerprint)?></code></p><?php endif;?>
<p class="muted">Η επιτυχία τοπικού ελέγχου δεν εγγυάται ότι το IPHOST PUT θα γίνει δεκτό. Η αποστολή απαιτεί επιβεβαίωση διαχειριστή.</p>
</section><?php endif;?>
<?php if($updateResult!==null):?><section class="panel"><h2>Αποτέλεσμα ενημέρωσης — v21</h2><p><strong><?=wnc4_h($updateResult)?></strong></p><?php if($verifyResult!==null):?><p><?=wnc4_h($verifyResult)?></p><?php endif;?></section><?php endif;?>
<?php if($finalReady && $contactId==='141134' && $id===7 && $_SERVER['REQUEST_METHOD']!=='POST'):?>
<section class="panel"><h2>Πραγματική ενημέρωση IPHOST — v21</h2>
<p>Ενημέρωση της <strong>υπάρχουσας</strong> επαφής #141134 για τον πελάτη #7. Δεν δημιουργείται νέα επαφή. Η ενέργεια αλλάζει πραγματικά δεδομένα στην IPHOST και δεν ανακαλείται αυτόματα.</p>
<form method="post" action="?id=7" onsubmit="return confirm('Θέλετε να αποστείλετε πραγματικό PUT στην IPHOST για την επαφή 141134;');">
<input type="hidden" name="wn_v9_csrf" value="<?=wnc4_h($_SESSION['wn_contact_v9_csrf'])?>">
<input type="hidden" name="fingerprint" value="<?=wnc4_h($payloadFingerprint)?>">
<input type="hidden" name="action" value="update_contact"><label><input type="checkbox" name="confirm" value="YES" required> Επιβεβαιώνω την πραγματική ενημέρωση της επαφής 141134.</label>
<p><button type="submit" style="padding:12px 20px;background:#b42318;color:#fff;border:0;border-radius:8px;font-weight:bold;cursor:pointer">Ενημέρωση επαφής IPHOST (PUT)</button></p>
</form></section><?php endif;?>
<section class="panel"><h2>Ασφάλεια</h2><p class="muted">Δεν εμφανίζονται ευαίσθητες τιμές. Δεν πραγματοποιείται αυτόματο PUT ή SQL write. Η ενημέρωση όλων των υποστηριζόμενων πεδίων απαιτεί ρητή επιβεβαίωση.</p></section>
<?php if($diff):?><section class="panel"><h2>Σύγκριση πεδίων</h2><p class="muted">Οι πραγματικές τιμές δεν εμφανίζονται. Διαφορές σε αριθμούς, χώρα ή σύνθετα πεδία χρειάζονται επιβεβαίωση.</p><table><thead><tr><th>Πεδίο</th><th>Κατάσταση</th></tr></thead><tbody><?php foreach($diff as $field=>$state):?><tr><td><?=wnc4_h($field)?></td><td><?=wnc4_h($state)?></td></tr><?php endforeach;?></tbody></table></section><?php endif;?>
<section class="panel"><strong>Ασφάλεια:</strong> Η σελίδα δεν αποθηκεύει την απάντηση IPHOST. Η ενημέρωση επιτρέπεται μόνο με ρητό POST διαχειριστή. Το GET πραγματοποιείται μόνο όταν ανοίγει η σελίδα από διαχειριστή. Μη δημοσιεύσεις screenshots με προσωπικά στοιχεία.</section>
</main></body></html>

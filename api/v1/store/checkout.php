<?php
declare(strict_types=1);
require dirname(__DIR__,3).'/includes/bootstrap.php';
require_once dirname(__DIR__,3).'/includes/iphost-domain.php';
require_once dirname(__DIR__,3).'/includes/wn-iphost-retail-preview.php';
require_once dirname(__DIR__,3).'/includes/wn-legal-acceptance.php';
header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store, max-age=0'); header('X-Robots-Tag: noindex, nofollow');
$origin=(string)($_SERVER['HTTP_ORIGIN']??''); $allowed=['https://webnexus.gr','https://www.webnexus.gr'];
if($origin!==''&&in_array($origin,$allowed,true)){header('Access-Control-Allow-Origin: '.$origin);header('Access-Control-Allow-Credentials: true');header('Vary: Origin');header('Access-Control-Allow-Headers: Content-Type');header('Access-Control-Allow-Methods: POST, OPTIONS');}
if($_SERVER['REQUEST_METHOD']==='OPTIONS'){http_response_code(204);exit;}
function out(int $s,array $p):never{http_response_code($s);echo json_encode($p,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;}
function limited(PDO $pdo):bool{$h=hash('sha256',client_ip().'|webnexus-checkout');try{$pdo->beginTransaction();$s=$pdo->prepare('SELECT window_start,request_count FROM public_api_rate_limits WHERE ip_hash=? FOR UPDATE');$s->execute([$h]);$r=$s->fetch();if(!$r){$pdo->prepare('INSERT INTO public_api_rate_limits(ip_hash,window_start,request_count) VALUES(?,NOW(),1)')->execute([$h]);$pdo->commit();return false;}$age=time()-(strtotime((string)$r['window_start'])?:0);if($age>=60){$pdo->prepare('UPDATE public_api_rate_limits SET window_start=NOW(),request_count=1 WHERE ip_hash=?')->execute([$h]);$pdo->commit();return false;}if((int)$r['request_count']>=6){$pdo->rollBack();return true;}$pdo->prepare('UPDATE public_api_rate_limits SET request_count=request_count+1 WHERE ip_hash=?')->execute([$h]);$pdo->commit();return false;}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();return true;}}
function clean($v,int $max=190):string{return mb_substr(trim((string)$v),0,$max);} function col(PDO $pdo,string $t,string $n):bool{static $c=[];$k=$t.'.'.$n;if(isset($c[$k]))return $c[$k];$s=$pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?");$s->execute([$t,$n]);return $c[$k]=(bool)$s->fetchColumn();}
if($_SERVER['REQUEST_METHOD']!=='POST')out(405,['ok'=>false,'error'=>'method_not_allowed']); if($origin!==''&&!in_array($origin,$allowed,true))out(403,['ok'=>false,'error'=>'origin_not_allowed']); if(limited($pdo)){header('Retry-After: 60');out(429,['ok'=>false,'message'=>'Please wait before trying checkout again.']);}
$d=json_decode(file_get_contents('php://input')?:'',true);if(!is_array($d))out(400,['ok'=>false,'error'=>'invalid_json']);if(!empty($d['website']))out(400,['ok'=>false,'error'=>'invalid_request']);
$orderType=($d['order_type']??'domain')==='hosting'?'hosting':'domain';
if ($orderType==='domain') out(409,['ok'=>false,'error'=>'pointer_portal_checkout_required',
  'message'=>'Για παραγγελία domain συνέχισε στο ασφαλές κατάστημα του portal: https://portal.webnexus.gr/domain-store.php']);
$name=clean($d['name']??'',150);$email=strtolower(clean($d['email']??'',190));$phone=clean($d['phone']??'',50);$type=($d['customer_type']??'individual')==='business'?'business':'individual';$company=clean($d['company_name']??'',190);$tax=preg_replace('/\s+/','',clean($d['tax_id']??'',40));$taxOffice=clean($d['tax_office']??'',120);$address=clean($d['address']??'',190);$number=clean($d['number']??'',40);$city=clean($d['city']??'',120);$region=clean($d['region']??$d['state_province']??$d['province']??'',120);$postcode=clean($d['postcode']??'',30);$country=strtoupper(clean($d['country']??'GR',2));$document=($d['document_type']??'receipt')==='invoice'?'invoice':'receipt';$payment=in_array(($d['payment_method']??''),['card','paypal','bank_transfer'],true)?$d['payment_method']:'card';$aadeToken=clean($d['aade_verification']??'',4096);$aadeVerified=false;$aadeData=[];
if($name===''||!filter_var($email,FILTER_VALIDATE_EMAIL)||$phone===''||$address===''||$city===''||$region===''||$postcode===''||strlen($country)!==2)out(422,['ok'=>false,'message'=>'Complete all required customer and billing fields.']);if(empty($d['accept_terms'])||empty($d['accept_privacy']))out(422,['ok'=>false,'message'=>'Terms and Privacy Policy must be accepted.']);if($type==='business'&&($company===''||$tax===''))out(422,['ok'=>false,'message'=>'Company name and VAT/Tax ID are required for business customers.']);if($document==='invoice'&&$type!=='business')out(422,['ok'=>false,'message'=>'Invoice requires business billing details.']);
// Existing-account checkout requires a verified client session; email alone is never proof.
$authenticatedUid=0;
if (!empty($_SESSION['uid']) && ($_SESSION['role']??'')==='client' && empty($_SESSION['preauth_uid'])) {
  $candidateUid=(int)$_SESSION['uid'];
  $last=(int)($_SESSION['last_activity']??0);
  if($last>0 && time()-$last<=1800 && touch_session($pdo,$candidateUid)) {
    $check=$pdo->prepare("SELECT id,email FROM users WHERE id=? AND role='client' AND status='active' LIMIT 1");
    $check->execute([$candidateUid]); $account=$check->fetch();
    if($account && hash_equals(strtolower((string)$account['email']),$email)) {
      $authenticatedUid=$candidateUid; $_SESSION['last_activity']=time();
    }
  }
}
try {
  $accountCheck=$pdo->prepare('SELECT id FROM users WHERE email=? LIMIT 1');
  $accountCheck->execute([$email]); $existingUid=(int)($accountCheck->fetchColumn()?:0);
  if($existingUid && $existingUid!==$authenticatedUid)out(409,['ok'=>false,'error'=>'account_authentication_required','message'=>'Sign in to the WebNexus account associated with this email.']);
  if($authenticatedUid && !$existingUid)out(403,['ok'=>false,'error'=>'account_mismatch']);
} catch(Throwable $accountError) {
  out(503,['ok'=>false,'error'=>'account_check_unavailable']);
}
if($type==='business'&&$document==='invoice'&&wn_aade_configured($pdo)){[$aadeVerified,$aadeData]=wn_aade_verify_token($aadeToken,$tax);if(!$aadeVerified)out(422,['ok'=>false,'message'=>'Verify the VAT number with AADE before continuing.']);$company=clean($aadeData['name']??$company,190)?:$company;$taxOffice=clean($aadeData['doy']??$taxOffice,120)?:$taxOffice;$address=clean($aadeData['street']??$address,190)?:$address;$number=clean($aadeData['street_no']??$number,40)?:$number;$city=clean($aadeData['city']??$city,120)?:$city;$postcode=clean($aadeData['postal_code']??$postcode,30)?:$postcode;}
// Registrant information is validated on the server, independently of billing details.
// Hosting orders do not require registrant data.
$registrantSnapshot=null;
$registrantSource=null;
if ($orderType==='domain') {
  if (($d['registrant_confirmed']??null)!==true && ($d['registrant_confirmed']??null)!=='1' && ($d['registrant_confirmed']??null)!==1) {
    out(422,['ok'=>false,'message'=>'Confirm the domain registrant details before continuing.']);
  }
  $registrantSource=$d['registrant_source']??null;
  if (!in_array($registrantSource,['customer','other'],true)) out(422,['ok'=>false,'message'=>'Select the domain registrant.']);
  if ($registrantSource==='customer') {
    // Use the final billing details, including any verified AADE corrections.
    $registrantSnapshot=[
      'customer_type'=>$type,'full_name'=>$name,'organization'=>$type==='business'?$company:null,
      'email'=>$email,'phone'=>$phone,'address_line1'=>trim($address.' '.$number),
      'city'=>$city,'state_province'=>$region,'postal_code'=>$postcode,'country_code'=>$country
    ];
  } else {
    $registrantType=$d['registrant_type']??null;
    if (!in_array($registrantType,['individual','business'],true)) out(422,['ok'=>false,'message'=>'Select the registrant type.']);
    $registrantName=clean($d['registrant_name']??'',190);
    $registrantCompany=clean($d['registrant_company_name']??'',190);
    $registrantEmail=strtolower(clean($d['registrant_email']??'',190));
    $registrantPhone=clean($d['registrant_phone']??'',50);
    $registrantAddress=clean($d['registrant_address']??'',190);
    $registrantCity=clean($d['registrant_city']??'',120);
    $registrantRegion=clean($d['registrant_region']??'',120);
    $registrantPostcode=clean($d['registrant_postcode']??'',30);
    $registrantCountry=strtoupper(clean($d['registrant_country']??'',2));
    if ($registrantName==='' || !filter_var($registrantEmail,FILTER_VALIDATE_EMAIL)
        || $registrantPhone==='' || $registrantAddress==='' || $registrantCity===''
        || $registrantRegion==='' || $registrantPostcode===''
        || !preg_match('/^[A-Z]{2}$/D',$registrantCountry)
        || ($registrantType==='business' && $registrantCompany==='')) {
      out(422,['ok'=>false,'message'=>'Complete all required domain registrant fields.']);
    }
    $registrantSnapshot=[
      'customer_type'=>$registrantType,'full_name'=>$registrantName,
      'organization'=>$registrantType==='business'?$registrantCompany:null,
      'email'=>$registrantEmail,'phone'=>$registrantPhone,'address_line1'=>$registrantAddress,
      'city'=>$registrantCity,'state_province'=>$registrantRegion,
      'postal_code'=>$registrantPostcode,'country_code'=>$registrantCountry
    ];
  }
}
try{
 $gross=0.0;$net=0.0;$vat=0.0;$vatPct=24.0;$cost=0.0;$itemType='';$description='';$reference='';$responseRef='';$auditExtra=[];
 if($orderType==='hosting'){
   $slug=strtolower(clean($d['plan_slug']??'',80));$months=(int)($d['billing_months']??0);$primary=strtolower(clean($d['primary_domain']??'',253));
   if(!in_array($months,[1,12,24,48],true))throw new RuntimeException('Invalid hosting billing period.');if($primary===''||!preg_match('/^(?=.{3,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/',$primary))throw new RuntimeException('Enter a valid primary domain for the hosting account.');
   $s=$pdo->prepare("SELECT name,provider_package,price_monthly,price_yearly,price_24_months,price_48_months,provider_cost_monthly,vat_pct,currency FROM hosting_packages WHERE active=1 AND slug=? LIMIT 1");$s->execute([$slug]);$p=$s->fetch();if(!$p)throw new RuntimeException('The selected hosting plan is no longer available.');$field=[1=>'price_monthly',12=>'price_yearly',24=>'price_24_months',48=>'price_48_months'][$months];if($p[$field]===null)throw new RuntimeException('The selected hosting price is unavailable.');
   $gross=round((float)$p[$field],2);$vatPct=(float)($p['vat_pct']??24);$net=round($gross/(1+$vatPct/100),2);$vat=round($gross-$net,2);$cost=round((float)($p['provider_cost_monthly']??0)*$months,2);$itemType='hosting';$description='Hosting · '.$p['name'].' · '.$months.' month'.($months===1?'':'s').' · package '.($p['provider_package']?:$slug);$reference=$primary;$responseRef=$p['name'];$auditExtra=['plan_slug'=>$slug,'provider_package'=>$p['provider_package'],'billing_months'=>$months,'primary_domain'=>$primary];
 } else {
   // IPHOST only: price, period and cost come from the same read-only preview as public search.
   $domain=strtolower(rtrim(clean($d['domain']??'',253),'.'));
   if($domain==='' || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/D',$domain)) throw new RuntimeException('Invalid domain.');
   $ns1=strtolower(rtrim(provider_get($pdo,'domain_defaults','nameserver1',''),'.'));
   $ns2=strtolower(rtrim(provider_get($pdo,'domain_defaults','nameserver2',''),'.'));
   $nsRx='/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D';
   if(!preg_match($nsRx,$ns1)||!preg_match($nsRx,$ns2)||$ns1===$ns2) throw new RuntimeException('Domain registration is temporarily unavailable because WebNexus default nameservers are not configured.');
   $preview=wn_iphost_retail_preview($domain);
   if($preview===null) throw new RuntimeException('The domain is not available in the active IPHOST price list.');
   // Price consent lock: never create an order using a price/period the customer
   // did not explicitly accept on the WordPress checkout page.
   $acceptedRaw=$d['accepted_domain_gross']??null;
   $acceptedMonthsRaw=$d['accepted_domain_months']??null;
   if (!is_string($acceptedRaw) || !preg_match('/^(?:0|[1-9][0-9]{0,7})\.[0-9]{2}$/D', $acceptedRaw)
       || !is_int($acceptedMonthsRaw) || $acceptedMonthsRaw<12 || $acceptedMonthsRaw%12!==0) {
     out(422,['ok'=>false,'error'=>'domain_quote_required','message'=>'Η τιμή ή η διάρκεια του καλαθιού δεν επιβεβαιώθηκε. Επιστρέψτε στο καλάθι και ανανεώστε την επιλογή σας.']);
   }
   $acceptedCents=(int)str_replace('.','',$acceptedRaw);
   $currentCents=(int)round((float)$preview['gross']*100);
   if ($acceptedCents!==$currentCents || $acceptedMonthsRaw!==(int)$preview['months']) {
     out(409,['ok'=>false,'error'=>'domain_quote_changed',
       'message'=>'Η τιμή ή η διάρκεια κατοχύρωσης άλλαξε. Δεν δημιουργήθηκε παραγγελία. Επιστρέψτε στο καλάθι για να δείτε και να αποδεχτείτε τη νέα προσφορά.']);
   }
   $category=(string)($preview['category']??'');
   if(!preg_match('/^(\.[a-z0-9-]+)(?: (?:2 )?(?:latin|greek) chars)?$/D',$category,$categoryMatch)) throw new RuntimeException('Unsupported IPHOST domain category.');
   $tld=$categoryMatch[1];
   if(!str_ends_with($domain,$tld) || strlen($domain)<=strlen($tld)) throw new RuntimeException('Invalid domain suffix.');
   $base=substr($domain,0,-strlen($tld));
   [$ok,$av,$iphostError]=wn_iphost_check($pdo,$base,[$tld]);
   if(!$ok) throw new RuntimeException('IPHOST availability check is temporarily unavailable. No order was created.');
   $available=false;
   foreach($av as $candidate){
     if(strtolower((string)($candidate['domain']??''))===$domain && !empty($candidate['available'])){$available=true;break;}
   }
   if(!$available) throw new RuntimeException('The domain is no longer available. No order was created.');
   wn_db_ensure_alive($pdo);
   $gross=round((float)$preview['gross'],2);
   $net=round((float)$preview['net'],2);
   $vatPct=24.0;
   $vat=round($gross-$net,2);
   $cost=round((float)$preview['cost'],2);
   $registrationMonths=(int)$preview['months'];
   if($registrationMonths<12 || $registrationMonths%12!==0 || $gross<0 || $net<0) throw new RuntimeException('Invalid IPHOST pricing or registration period.');
   $registrationYears=intdiv($registrationMonths,12);
   $itemType='domain_registration';$description='Domain registration · '.$domain;$reference=$domain;$responseRef=$domain;
   $auditExtra=['domain'=>$domain,'registrar'=>'iphost','iphost_category'=>$category,'registration_months'=>$registrationMonths,'registration_years'=>$registrationYears,'nameservers'=>[$ns1,$ns2],'registrant_source'=>$registrantSource];
 }
 $s=$pdo->prepare('SELECT id FROM users WHERE email=? LIMIT 1');$s->execute([$email]);$uid=(int)($s->fetchColumn()?:0);if($uid && $uid!==$authenticatedUid)out(409,['ok'=>false,'error'=>'account_authentication_required','message'=>'Sign in to continue with this account.']);if($authenticatedUid && $uid!==$authenticatedUid)out(403,['ok'=>false,'error'=>'account_mismatch']);$pdo->beginTransaction();if(!$uid){$algo=defined('PASSWORD_ARGON2ID')?PASSWORD_ARGON2ID:PASSWORD_DEFAULT;$hash=password_hash(bin2hex(random_bytes(32)),$algo);$pdo->prepare("INSERT INTO users(name,email,password_hash,role,status,created_at) VALUES(?,?,?,'client','active',NOW())")->execute([$name,$email,$hash]);$uid=(int)$pdo->lastInsertId();}else{$pdo->prepare("UPDATE users SET name=? WHERE id=? AND role='client'")->execute([$name,$uid]);}
 $s=$pdo->prepare('SELECT user_id FROM customer_profiles WHERE user_id=?');$s->execute([$uid]);$has=(bool)$s->fetchColumn();$fields=['customer_type'=>$type,'company_name'=>$company?:null,'tax_id'=>$tax?:null,'phone'=>$phone,'country_code'=>$country,'tax_country'=>$country];foreach(['tax_office'=>$taxOffice?:null,'billing_address'=>$address,'billing_number'=>$number?:null,'billing_city'=>$city,'billing_postcode'=>$postcode,'address_line1'=>trim($address.' '.$number),'city'=>$city,'state_province'=>$region,'region'=>$region,'postal_code'=>$postcode] as $k=>$v)if(col($pdo,'customer_profiles',$k))$fields[$k]=$v;if($has){$sets=[];$vals=[];foreach($fields as $k=>$v)if(col($pdo,'customer_profiles',$k)){$sets[]="$k=?";$vals[]=$v;}$vals[]=$uid;$pdo->prepare('UPDATE customer_profiles SET '.implode(',',$sets).' WHERE user_id=?')->execute($vals);}else{$use=[];foreach($fields as $k=>$v)if(col($pdo,'customer_profiles',$k))$use[$k]=$v;$cols=array_merge(['user_id'],array_keys($use));$vals=array_merge([$uid],array_values($use));$pdo->prepare('INSERT INTO customer_profiles('.implode(',',$cols).') VALUES('.implode(',',array_fill(0,count($cols),'?')).')')->execute($vals);}
 $pdo->prepare("INSERT INTO orders(user_id,created_by,status,total,currency,payment_status,provisioning_status,order_source,created_at) VALUES(?,NULL,'pending_payment',?,'EUR','unpaid','not_started','wordpress_store_test',NOW())")->execute([$uid,$gross]);$oid=(int)$pdo->lastInsertId();$pdo->prepare("INSERT INTO order_items(order_id,item_type,description,reference,quantity,unit_gross,unit_net,vat_pct,vat_amount,provider_cost) VALUES(?,?,?,?,1,?,?,?,?,?)")->execute([$oid,$itemType,$description,$reference,$gross,$net,$vatPct,$vat,$cost]);$itemId=(int)$pdo->lastInsertId();if($itemType==='domain_registration'){$registrantJson=json_encode($registrantSnapshot,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);$pdo->prepare("INSERT INTO domain_registration_snapshots(order_id,order_item_id,domain,registration_months,registration_years,nameserver1,nameserver2,registrant_json,registrant_confirmed,created_at) VALUES(?,?,?,?,?,?,?,?,1,NOW())")->execute([$oid,$itemId,$domain,$registrationMonths,$registrationYears,$ns1,$ns2,$registrantJson]);}if($payment==='bank_transfer'){$pdo->prepare("INSERT INTO wn_bank_transfer_orders(order_id,payment_method,mail_state) VALUES(?,'bank_transfer','pending')")->execute([$oid]);}wn_legal_record($pdo,$oid,$uid,'wordpress_store_api');$pdo->commit();
 // R2A: bind the newly created order to this server-side browser session.
 // Never accept an order ID alone as authorization for payment creation.
 if (!isset($_SESSION['wn_checkout_order_grants']) || !is_array($_SESSION['wn_checkout_order_grants'])) $_SESSION['wn_checkout_order_grants']=[];
 $_SESSION['wn_checkout_order_grants'][(string)$oid]=['user_id'=>$uid,'expires'=>time()+1800];
 foreach ($_SESSION['wn_checkout_order_grants'] as $grantId=>$grant) { if (!is_array($grant) || (int)($grant['expires']??0)<time()) unset($_SESSION['wn_checkout_order_grants'][$grantId]); }
 audit($pdo,'store.wordpress.order.created',$uid,array_merge(['order_id'=>$oid,'order_type'=>$orderType,'total'=>$gross,'document_type'=>$document,'payment_method'=>$payment,'customer_type'=>$type,'aade_verified'=>$aadeVerified,'mode'=>'safe_test'],$auditExtra));out(201,['ok'=>true,'order_id'=>$oid,'order_type'=>$orderType,'reference'=>$responseRef,'domain'=>$reference,'total'=>$gross,'currency'=>'EUR','payment_status'=>'unpaid','payment_method'=>$payment,'mode'=>'safe_test','message'=>'Order created. No live provider action was executed.']);
}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();out(422,['ok'=>false,'message'=>$e instanceof RuntimeException?$e->getMessage():'Checkout could not be completed.']);}

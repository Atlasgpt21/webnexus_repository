<?php
declare(strict_types=1);

const WN_APP_VERSION = '0.4.0-beta-r20.19.0';
const WN_APP_RELEASE = 'HPF Hostinger Provider';

$configFile = __DIR__ . '/../config.php';
if (!file_exists($configFile)) {
    if (!str_contains($_SERVER['REQUEST_URI'] ?? '', '/install/')) {
        header('Location: /install/');
        exit;
    }
    return;
}
$config = require $configFile;
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/providers.php';
require_once __DIR__ . '/mail.php';

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');

$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
if (PHP_SAPI !== 'cli') {
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
    header("Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
    if ($isHttps) header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('WNSESSID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_start();
}

try {
    $pdo = new PDO(
        'mysql:host=' . $config['db']['host'] . ';dbname=' . $config['db']['name'] . ';charset=' . ($config['db']['charset'] ?? 'utf8mb4'),
        $config['db']['user'],
        $config['db']['pass'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
} catch (Throwable $e) {
    http_response_code(500);
    exit('Service temporarily unavailable.');
}

/** R18.0.1: create a fresh PDO connection using the existing production config. */
function wn_db_connect(): PDO {
    $cfg=$GLOBALS['config']['db']??null;
    if(!is_array($cfg)) throw new RuntimeException('Database configuration unavailable.');
    return new PDO(
        'mysql:host='.$cfg['host'].';dbname='.$cfg['name'].';charset='.($cfg['charset']??'utf8mb4'),
        $cfg['user'],
        $cfg['pass'],
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]
    );
}
function wn_db_connection_lost(Throwable $e): bool {
    $m=strtolower($e->getMessage());
    return str_contains($m,'server has gone away') || str_contains($m,'lost connection') || str_contains($m,'error: 2006') || str_contains($m,'error: 2013');
}
/**
 * Refresh a stale connection after a slow external provider call.
 * This never retries a business SQL statement; it only replaces a dead PDO handle.
 */
function wn_db_ensure_alive(PDO &$pdo): void {
    try{$pdo->query('SELECT 1');return;}catch(Throwable $e){if(!wn_db_connection_lost($e))throw $e;}
    $pdo=wn_db_connect();
    $GLOBALS['pdo']=$pdo;
}

function e(string $v): string { return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function app_version(): string { return WN_APP_VERSION; }
function app_release(): string { return WN_APP_RELEASE; }
function csrf(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function verify_csrf(): bool {
    return isset($_POST['csrf']) && is_string($_POST['csrf']) && hash_equals(csrf(), $_POST['csrf']);
}
function auth(): bool { return !empty($_SESSION['uid']) && ($_SESSION['role'] ?? '') === 'admin'; }
function admin(): bool { return ($_SESSION['role'] ?? '') === 'admin'; }
function client_ip(): string { return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45); }
function audit(PDO $pdo, string $event, ?int $userId = null, array $meta = []): void {
    try {
        $s = $pdo->prepare('INSERT INTO audit_log(user_id,event,ip,meta,created_at) VALUES(?,?,?,?,NOW())');
        $s->execute([$userId, substr($event,0,190), client_ip(), $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) : null]);
    } catch (Throwable $e) { /* Security logging must never expose internals to the visitor. */ }
}
function require_auth(): void {
    if (!auth() || !empty($_SESSION['preauth_uid'])) {
        header('Location: /login.php'); exit;
    }
    // Never rely on a session's cached role alone for administrator access.
    // A disabled or demoted account must lose access on its next request.
    try {
        $check = $GLOBALS['pdo']->prepare(
            "SELECT role, status FROM users WHERE id=? LIMIT 1"
        );
        $check->execute([(int)$_SESSION['uid']]);
        $account = $check->fetch(PDO::FETCH_ASSOC);
        if (!$account || $account['role'] !== 'admin' || $account['status'] !== 'active') {
            $_SESSION = [];
            session_regenerate_id(true);
            header('Location: /login.php?revoked=1'); exit;
        }
    } catch (Throwable $e) {
        // Fail closed if account status cannot be verified.
        http_response_code(503);
        exit('Administrator verification temporarily unavailable.');
    }
    $now = time();
    $idle = 1800;
    if (!empty($_SESSION['last_activity']) && $now - (int)$_SESSION['last_activity'] > $idle) {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time()-42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
        header('Location: /login.php?expired=1'); exit;
    }
    $_SESSION['last_activity'] = $now;
    if (!touch_session($GLOBALS['pdo'], (int)$_SESSION['uid'])) { $_SESSION=[]; session_destroy(); header('Location: /login.php?revoked=1'); exit; }
    wn_enforce_admin_mfa();
}
/** Optional: administrators are forced to enable TOTP only when WEBNEXUS_REQUIRE_ADMIN_MFA=1 is set. */
function wn_enforce_admin_mfa(): void {
    if (getenv('WEBNEXUS_REQUIRE_ADMIN_MFA') !== '1') return;
    $path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    if (str_starts_with($path, '/security/') || $path === '/logout.php') return;
    $enabled = false;
    try {
        $q = $GLOBALS['pdo']->prepare('SELECT totp_enabled FROM user_security WHERE user_id=?');
        $q->execute([(int)$_SESSION['uid']]);
        $enabled = (bool)$q->fetchColumn();
    } catch (Throwable $e) { /* treated as not enabled */ }
    if (!$enabled) { header('Location: /security/?mfa_required=1'); exit; }
}
function initials(string $name): string {
    $parts = preg_split('/\s+/u', trim($name)) ?: [];
    $out = '';
    foreach (array_slice($parts,0,2) as $p) $out .= mb_strtoupper(mb_substr($p,0,1));
    return $out ?: 'WN';
}
function db_count(PDO $pdo, string $table, ?int $userId = null, ?string $extra = null): int {
    $allowed = ['users','hosting_packages','services','domains','orders','invoices','tickets'];
    if (!in_array($table, $allowed, true)) return 0;
    $sql = "SELECT COUNT(*) FROM `$table`";
    $params = [];
    if ($userId !== null && $table !== 'hosting_packages') { $sql .= ' WHERE user_id=?'; $params[]=$userId; }
    if ($extra) $sql .= ($userId !== null && $table !== 'hosting_packages' ? ' AND ' : ' WHERE ') . $extra;
    try { $s=$pdo->prepare($sql); $s->execute($params); return (int)$s->fetchColumn(); } catch(Throwable $e){ return 0; }
}


/* R17 shared portal helpers */
function wn_status_label(string $v): string { return ucwords(str_replace('_',' ',trim($v))); }
function wn_domain_normalize(string $raw): string {
    $raw=strtolower(trim($raw)); $raw=preg_replace('#^https?://#','',$raw); $raw=explode('/',$raw,2)[0]??''; $raw=preg_replace('/^www\./i','',$raw); return rtrim(trim($raw),'.');
}
function wn_catalog_tld(PDO $pdo,string $domain): string {
    $domain=wn_domain_normalize($domain); if($domain==='')return '';
    try{$tlds=$pdo->query("SELECT tld FROM domain_pricing WHERE active=1 ORDER BY LENGTH(tld) DESC")->fetchAll(PDO::FETCH_COLUMN);foreach($tlds as $t){$t=strtolower((string)$t);if($t!==''&&str_ends_with($domain,$t))return $t;}}catch(Throwable $e){}
    $p=strrpos($domain,'.');return $p===false?'':substr($domain,$p);
}
function wn_domain_period_months(PDO $pdo,string $domain,int $fallback=12): int {
    $tld=wn_catalog_tld($pdo,$domain);
    if($tld==='')return max(1,$fallback);
    try{$q=$pdo->prepare('SELECT billing_period_months FROM domain_pricing WHERE tld=? AND active=1 LIMIT 1');$q->execute([$tld]);$m=(int)($q->fetchColumn()?:0);return $m>0?$m:max(1,$fallback);}catch(Throwable $e){return max(1,$fallback);}
}

function wn_domain_vat_pct(PDO $pdo): float { try{$v=$pdo->query("SELECT vat_pct FROM domain_pricing_rules WHERE id=1")->fetchColumn();return $v!==false?(float)$v:24.0;}catch(Throwable $e){return 24.0;} }
function wn_aade_configured(PDO $pdo): bool { return provider_has($pdo,'aade_registry','username')&&provider_has($pdo,'aade_registry','password')&&trim((string)provider_get($pdo,'aade_registry','wsdl',''))!==''; }


/* R19.2 public AADE verification helpers */
function wn_b64url_encode(string $raw): string { return rtrim(strtr(base64_encode($raw),'+/','-_'),'='); }
function wn_b64url_decode(string $raw): string { $pad=strlen($raw)%4; if($pad)$raw.=str_repeat('=',4-$pad); $v=base64_decode(strtr($raw,'-_','+/'),true); return $v===false?'':$v; }
function wn_aade_verification_token(array $data): string {
    $payload=['vat'=>(string)($data['vat']??''),'name'=>(string)($data['name']??''),'trade_name'=>(string)($data['trade_name']??''),'doy'=>(string)($data['doy']??''),'street'=>(string)($data['street']??''),'street_no'=>(string)($data['street_no']??''),'postal_code'=>(string)($data['postal_code']??''),'city'=>(string)($data['city']??''),'legal_form'=>(string)($data['legal_form']??''),'iat'=>time(),'exp'=>time()+900];
    $body=wn_b64url_encode(json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    $sig=wn_b64url_encode(hash_hmac('sha256',$body,security_key(),true));
    return $body.'.'.$sig;
}
function wn_aade_verify_token(string $token,string $vat): array {
    $parts=explode('.',$token,2); if(count($parts)!==2)return [false,[]];
    [$body,$sig]=$parts; $expected=wn_b64url_encode(hash_hmac('sha256',$body,security_key(),true));
    if(!hash_equals($expected,$sig))return [false,[]];
    $payload=json_decode(wn_b64url_decode($body),true); if(!is_array($payload))return [false,[]];
    $cleanVat=preg_replace('/\\D+/','',$vat); if((string)($payload['vat']??'')!==$cleanVat || (int)($payload['exp']??0)<time())return [false,[]];
    return [true,$payload];
}
/** R1.2: safe, non-sensitive AADE diagnostic reference. */
function wn_aade_diag(string $category, ?Throwable $error = null): string {
    $reference = strtoupper(bin2hex(random_bytes(4)));
    $allowed = ['AUTH','NETWORK','SOAP','RESPONSE','CONFIG','RUNTIME'];
    if (!in_array($category,$allowed,true)) $category='RUNTIME';
    // Never log exception text: SOAP faults can contain sensitive provider data.
    error_log('[WebNexus AADE] ref='.$reference.' category='.$category.' exception='.($error ? get_class($error) : 'none'));
    return 'AADE diagnostic '.$category.' (reference '.$reference.').';
}

function wn_aade_lookup(PDO $pdo,string $vat): array {
    $vat=preg_replace('/\D+/','',$vat);
    if(!preg_match('/^\d{9}$/',$vat))return [false,[],'Enter a valid 9-digit Greek VAT number.'];
    if(!wn_aade_configured($pdo))return [false,[],'AADE Registry is not configured.'];
    if(!class_exists('SoapClient') || !class_exists('SoapHeader'))return [false,[],'AADE server configuration: PHP SOAP extension is missing.'];
    $wsdl=trim((string)provider_get($pdo,'aade_registry','wsdl',''));
    $user=(string)provider_get($pdo,'aade_registry','username','');
    $pass=(string)provider_get($pdo,'aade_registry','password','');
    $operation=trim((string)provider_get($pdo,'aade_registry','operation','rgWsPublic2AfmMethod'));
    // Never allow arbitrary SOAP destinations or operations to be configured.
    if(!preg_match('~^https://www1\.gsis\.gr/wsaade/RgWsPublic2/RgWsPublic2\?wsdl$~i',$wsdl))
        return [false,[],'AADE configuration: WSDL must be the official RgWsPublic2 service URL.'];
    if($operation!=='rgWsPublic2AfmMethod')return [false,[],'AADE configuration: unsupported SOAP operation.'];
    try {
        // R1.5: build the WS-Security header with explicit namespaces. PHP's
        // generic stdClass -> SoapHeader serialization may produce an unexpected
        // UsernameToken namespace, which the AADE gateway cannot authenticate.
        // This class changes only the outgoing SOAP envelope; SoapClient still
        // handles WSDL-based body serialization, HTTPS and response parsing.
        $client=new class($wsdl,[
            'exceptions'=>true,'trace'=>false,'soap_version'=>SOAP_1_2,
            'cache_wsdl'=>WSDL_CACHE_NONE,'connection_timeout'=>12,
            'keep_alive'=>false,
        ],$user,$pass) extends SoapClient {
            private string $wnUsername;
            private string $wnPassword;
            public function __construct(string $wsdl,array $options,string $username,string $password) {
                $this->wnUsername=$username;
                $this->wnPassword=$password;
                parent::__construct($wsdl,$options);
            }
            public function __doRequest(string $request,string $location,string $action,int $version,bool $oneWay=false): ?string {
                $soapNs='http://www.w3.org/2003/05/soap-envelope';
                $wsseNs='http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-secext-1.0.xsd';
                $dom=new DOMDocument('1.0','UTF-8');
                $dom->resolveExternals=false;
                $dom->substituteEntities=false;
                if (!$dom->loadXML($request,LIBXML_NONET)) {
                    throw new RuntimeException('Unable to prepare AADE SOAP envelope.');
                }
                $envelope=$dom->documentElement;
                if (!$envelope || $envelope->localName!=='Envelope' || $envelope->namespaceURI!==$soapNs) {
                    throw new RuntimeException('Unexpected AADE SOAP envelope version.');
                }
                $header=null;
                $body=null;
                foreach ($envelope->childNodes as $child) {
                    if (!($child instanceof DOMElement) || $child->namespaceURI!==$soapNs) continue;
                    if ($child->localName==='Header') $header=$child;
                    if ($child->localName==='Body') $body=$child;
                }
                if (!$body) throw new RuntimeException('AADE SOAP body missing.');
                if (!$header) {
                    $header=$dom->createElementNS($soapNs,'env:Header');
                    $envelope->insertBefore($header,$body);
                }
                $security=$dom->createElementNS($wsseNs,'wsse:Security');
                $token=$dom->createElementNS($wsseNs,'wsse:UsernameToken');
                $username=$dom->createElementNS($wsseNs,'wsse:Username');
                $username->appendChild($dom->createTextNode($this->wnUsername));
                $password=$dom->createElementNS($wsseNs,'wsse:Password');
                $password->appendChild($dom->createTextNode($this->wnPassword));
                $token->appendChild($username);
                $token->appendChild($password);
                $security->appendChild($token);
                $header->appendChild($security);
                $xml=$dom->saveXML();
                if ($xml===false) throw new RuntimeException('AADE SOAP envelope serialization failed.');
                // Never log or expose $xml: it contains service credentials.
                return parent::__doRequest($xml,$location,$action,$version,$oneWay);
            }
        };
        $response=$client->__soapCall($operation,[['INPUT_REC'=>[
            'afm_called_by'=>'','afm_called_for'=>$vat
        ]]]);
        $tree=json_decode(json_encode($response,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE),true);
        if(!is_array($tree))return [false,[],wn_aade_diag('RESPONSE')];
        // R1.4: parse AADE error_rec case-insensitively, including nonnumeric codes.
        // Do not display raw descriptions, SOAP XML, taxpayer data or credentials.
        $errorRecord = null;
        $findError = static function ($node) use (&$findError, &$errorRecord): void {
            if (!is_array($node) || $errorRecord !== null) return;
            foreach ($node as $key => $value) {
                if (strcasecmp((string)$key, 'error_rec') === 0 && is_array($value)) {
                    $errorRecord = $value;
                    return;
                }
            }
            foreach ($node as $value) {
                if (is_array($value)) $findError($value);
                if ($errorRecord !== null) return;
            }
        };
        $findError($tree);
        if ($errorRecord !== null) {
            $normalized = [];
            foreach ($errorRecord as $key => $value) {
                if (is_scalar($value) || $value === null) {
                    $normalized[strtolower(trim((string)$key))] = trim((string)$value);
                }
            }
            $errCode = $normalized['error_code'] ?? $normalized['errorcode'] ?? '';
            $errDescription = $normalized['error_descr'] ?? $normalized['error_description'] ?? $normalized['error_message'] ?? '';
            // Registry error identifiers may contain letters, digits, underscores or hyphens.
            // Never echo arbitrary text: an unexpected field may contain private data.
            if ($errCode !== '' && !in_array(strtoupper($errCode), ['0','00','000','OK','SUCCESS'], true)) {
                $safeCode = preg_match('/^[A-Za-z0-9_-]{1,48}$/D', $errCode) ? $errCode : 'not-displayable';
                return [false,[],wn_aade_diag('RESPONSE').' AADE registry error code: '.$safeCode.'. Review service permissions and the requested VAT number.'];
            }
            if ($errDescription !== '' && $errCode === '') {
                return [false,[],wn_aade_diag('RESPONSE').' AADE returned an error description without a usable error code.'];
            }
        }
        // AADE returns basic_rec and an activity list; do not let list items overwrite basic fields.
        $basic=$tree;
        $findBasic=function($node)use(&$findBasic,&$basic){
            if(!is_array($node))return false;
            foreach($node as $k=>$v){
                if(strtolower((string)$k)==='basic_rec' && is_array($v)){$basic=$v;return true;}
            }
            foreach($node as $v){if(is_array($v)&&$findBasic($v))return true;}
            return false;
        };
        $findBasic($tree);
        $flat=[];
        $walk=function($node)use(&$walk,&$flat){
            if(!is_array($node))return;
            foreach($node as $k=>$v){
                if(is_array($v))$walk($v);
                elseif(is_scalar($v) && trim((string)$v)!=='')$flat[strtolower((string)$k)]=(string)$v;
            }
        };
        $walk($basic);
        $pick=function(array $keys)use($flat){foreach($keys as $k){$v=$flat[strtolower($k)]??null;if($v!==null)return trim($v);}return null;};
        $data=[
            'vat'=>$vat,'name'=>$pick(['onomasia','onomasia_epixeirisis','name']),
            'trade_name'=>$pick(['commer_title','commercial_title','trade_name']),
            'doy'=>$pick(['doy_descr','doy_description','doy_descrition']),
            'doy_code'=>$pick(['doy','doy_code']),
            'street'=>$pick(['postal_address','street','address']),
            'street_no'=>$pick(['postal_address_no','street_no']),
            'postal_code'=>$pick(['postal_zip_code','zip','postal_code']),
            'city'=>$pick(['postal_area_description','postal_area','city','area']),
            'legal_form'=>$pick(['legal_status_descr','legal_status','legal_form']),
            'active'=>$pick(['deactivation_flag','active']),
            'start_date'=>$pick(['regist_date','start_date']),
            'stop_date'=>$pick(['stop_date','deactivation_date']),
            'vat_regime'=>$pick(['normal_vat_system_flag','vat_regime'])
        ];
        if(!$data['name']&&!$data['street']&&!$data['doy'])
            return [false,[],wn_aade_diag('RESPONSE').' No usable business fields found. AADE may have returned an empty record or an unsupported response structure.'];
        return [true,$data,'AADE business registry details retrieved. Review them before saving.'];
    }catch(SoapFault $e){
        $code=strtolower((string)$e->faultcode);
        $fault=strtolower((string)$e->getMessage());
        if(str_contains($code,'security')||str_contains($fault,'authentication')||str_contains($fault,'security')||str_contains($fault,'unauthorized')||str_contains($fault,'username')||str_contains($fault,'password'))
            return [false,[],wn_aade_diag('AUTH',$e).' Check special credentials, account activation and WS-Security.'];
        if(str_contains($fault,'could not connect')||str_contains($fault,'failed to load')||str_contains($fault,'connection')||str_contains($fault,'timeout'))
            return [false,[],wn_aade_diag('NETWORK',$e).' Check outbound HTTPS and WSDL accessibility.'];
        return [false,[],wn_aade_diag('SOAP',$e).' SOAP request rejected or registry returned a SOAP fault.'];
    }catch(Throwable $e){
        return [false,[],wn_aade_diag('RUNTIME',$e).' Check PHP SOAP/TLS and server logs.'];
    }
}

require_once __DIR__.'/quotes.php';

<?php
require __DIR__.'/includes/bootstrap.php';
// Preserve Portal authentication while using the correct Portal login URL.
if (!auth()) {
    header('Location: /portal/login.php');
    exit;
}
$wnNow = time();
if (!empty($_SESSION['last_activity']) && $wnNow - (int)$_SESSION['last_activity'] > 1800) {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $wnCookie = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $wnCookie['path'], $wnCookie['domain'], $wnCookie['secure'], $wnCookie['httponly']);
    }
    session_destroy();
    header('Location: /portal/login.php?expired=1');
    exit;
}
$_SESSION['last_activity'] = $wnNow;
if (!touch_session($pdo, (int)$_SESSION['uid'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: /portal/login.php?revoked=1');
    exit;
}
$uid=(int)$_SESSION['uid'];$message='';$results=[];$searched='';$pricing=[];$catalogTlds=['.gr','.eu','.com','.net'];
try{
 $q=$pdo->query('SELECT tld,registration_price,billing_period_months,currency FROM domain_pricing WHERE active=1 ORDER BY tld');$catalog=$q->fetchAll();
 if($catalog){$catalogTlds=[];foreach($catalog as $r){$t=strtolower($r['tld']);$catalogTlds[]=$t;$pricing[$t]=$r;}}
}catch(Throwable $e){}
require_once __DIR__.'/includes/iphost-domain.php';
require_once __DIR__.'/includes/wn-iphost-retail-preview.php';
function wn_domain_provider_ready(PDO $pdo): bool {return wn_iphost_token($pdo)!=='';}
function wn_domain_input(string $raw): array{
 $raw=strtolower(trim($raw));$raw=preg_replace('#^https?://#','',$raw);$raw=preg_replace('#/.*$#','',$raw);$raw=rtrim($raw,'.');
 if($raw===''||strlen($raw)>253||!preg_match('/^[a-z0-9.-]+$/',$raw))return ['',[],'Enter a valid domain name using letters, numbers, hyphens and dots.'];
 $parts=explode('.',$raw);foreach($parts as $p){if($p===''||strlen($p)>63||$p[0]==='-'||substr($p,-1)==='-')return ['',[],'The domain name format is invalid.'];}
 if(count($parts)>1){$tld='.'.array_pop($parts);$base=implode('.',$parts);return [$base,[$tld],''];}return [$raw,[],''];
}
if($_SERVER['REQUEST_METHOD']==='POST'){
 if(!verify_csrf()){http_response_code(400);$message='Security validation failed. Refresh the page and try again.';}
 else{
  $searched=trim((string)($_POST['domain']??''));[$base,$explicit,$err]=wn_domain_input($searched);
  if($err==='' && str_contains(strtolower($searched),'.')){$clean=wn_domain_normalize($searched);foreach(array_values(array_unique($catalogTlds)) as $ct){if(str_ends_with($clean,$ct)){$explicit=[$ct];$base=substr($clean,0,-strlen($ct));$base=rtrim($base,'.');break;}}}
  if($err!=='')$message=$err;
  elseif(!wn_domain_provider_ready($pdo))$message='Domain search is temporarily unavailable because the registrar connection is not configured.';
  elseif(isset($_SESSION['domain_search_at'])&&microtime(true)-(float)$_SESSION['domain_search_at']<1.0)$message='Please wait a moment before running another search.';
  else{
   $_SESSION['domain_search_at']=microtime(true);$tlds=$explicit?:array_values(array_intersect(['.gr','.com','.eu','.net'],$catalogTlds));if(!$tlds && !$explicit)$tlds=['.gr','.com','.eu','.net'];[$ok,$data,$err]=wn_iphost_check($pdo,$base,$tlds);
   if(!$ok)$message=$err;else{$results=$data;audit($pdo,'domain.availability.search',$uid,['query'=>substr($searched,0,190),'count'=>count($results)]);}
  }
 }
}
function wn_tld_of(string $domain,array $pricing): string{foreach(array_keys($pricing) as $t){if(str_ends_with(strtolower($domain),strtolower($t)))return $t;}$p=strrpos($domain,'.');return $p===false?'':substr($domain,$p);}
function wn_money($value,string $currency): string{return number_format((float)$value,2,',','.').' '.($currency==='EUR'?'€':$currency);}
function wn_period(?string $months): string{if(!$months)return ''; $m=(int)$months;if($m===12)return '/ year';if($m===24)return '/ 2 years';return '/ '.$m.' months';}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Domain Search | WebNexus</title><link rel="stylesheet" href="/portal/assets/css/webnexus-v2.css?v=0.4.0-beta-r17"><link rel="stylesheet" href="/portal/assets/css/wn-unified-91.css?v=910"><link rel="stylesheet" href="/portal/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/portal/assets/css/wn-visual-fix-93.css?v=930"><style>
:root{color-scheme:dark}html,body{min-height:100%;margin:0}body.security-page{background:radial-gradient(ellipse at 8% 12%,#082a42 0%,transparent 40%),radial-gradient(ellipse at 92% 8%,#181342 0%,transparent 38%),#060e20;color:#edf7ff;font-family:Inter,system-ui,-apple-system,Segoe UI,sans-serif;font-size:15px}*{box-sizing:border-box}.security-top{max-width:1160px;margin:auto;padding:24px 24px;display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid #193049}.security-top img{width:175px;max-height:60px;object-fit:contain}.security-top a{color:#b4d9ed;text-decoration:none;font-size:13px}.security-content.domain-search-content{width:min(1100px,calc(100% - 36px));margin:60px auto 90px}.eyebrow{font-size:11px;letter-spacing:.2em;font-weight:800;color:#3dd6f1}.security-content h1{font-size:clamp(38px,5vw,60px);letter-spacing:-.045em;line-height:1.08;margin:14px 0 18px;color:#fff}.security-lead{max-width:750px;color:#acc4d8;font-size:16px;line-height:1.8}.panel.domain-search-hero{margin:30px 0 18px;padding:28px;border:1px solid #28445f;border-radius:20px;background:linear-gradient(130deg,#122840,#0c1931);box-shadow:0 20px 65px #0004}.domain-search-form{display:grid;gap:12px}.domain-search-form>label{font-size:11px;font-weight:800;letter-spacing:.13em;color:#a4d4e6}.domain-search-row{display:grid;grid-template-columns:1fr auto;gap:12px}.domain-search-row input{width:100%;min-width:0;background:#081629;border:1px solid #34526e;border-radius:12px;color:white;padding:17px;font-size:17px}.domain-search-row input:focus{outline:2px solid #11c6f1;outline-offset:1px}.domain-search-row button{border:0;border-radius:12px;background:linear-gradient(110deg,#02c7e6,#306dfb 65%,#8236fa);padding:16px 24px;color:#fff;font-size:14px;font-weight:800;cursor:pointer;white-space:nowrap}.domain-search-form>small{color:#94acc1;line-height:1.7;font-size:12px}.domain-alert{padding:16px;border:1px solid #9b6b35;background:#2a221b;border-radius:12px;color:#ffe1b5}.domain-results{margin:30px 0}.domain-results-head{display:flex;justify-content:space-between;align-items:center;gap:15px;margin-bottom:18px}.domain-results-head small{color:#66d8f2;letter-spacing:.12em}.domain-results-head h2{margin:6px 0;font-size:23px}.domain-results-head>span{font-size:12px;color:#7be7be}.domain-result-grid{display:grid;gap:12px}.domain-result{display:flex;gap:18px;align-items:center;padding:22px;border:1px solid #29435d;border-radius:16px;background:#101f35}.domain-state-dot{width:10px;height:10px;flex:none;border-radius:50%;background:#8193a9}.available .domain-state-dot{background:#3ce2ad;box-shadow:0 0 18px #3ce2ad77}.domain-result-name{display:grid;gap:6px;flex:1;min-width:0}.domain-result-name strong{font-size:18px;overflow-wrap:anywhere}.domain-result-name small{font-size:12px;color:#adc0d2}.domain-result-side{display:flex;align-items:center;gap:20px}.domain-price{display:grid;gap:3px;text-align:right}.domain-price strong{font-size:20px}.domain-price small{font-size:12px;color:#a9bfd0}.domain-status{font-size:10px;letter-spacing:.08em;font-weight:900;border-radius:8px;padding:9px 12px;background:#1d3449;color:#b6cadd}.available .domain-status{color:#74e8bf;background:#103d37}.security-note.domain-safe{display:flex;align-items:flex-start;gap:15px;border:1px solid #26445c;background:#0e2034;border-radius:16px;padding:22px;margin-top:26px}.security-note .shield{font-size:22px;color:#46d9e4}.security-note strong{display:block;margin-bottom:8px}.security-note small{display:block;color:#a9bed0;line-height:1.7;font-size:12px}@media(max-width:680px){.security-content.domain-search-content{margin-top:35px}.domain-search-row{grid-template-columns:1fr}.domain-result{flex-wrap:wrap}.domain-result-side{width:100%;justify-content:space-between}.domain-price{text-align:left}.domain-results-head{align-items:flex-start;flex-direction:column}.panel.domain-search-hero{padding:18px}}
</style></head><body class="security-page">
<header class="security-top"><img src="/portal/assets/img/webnexus-logo-official.png?v=0.4.0-beta-r17" alt="WebNexus"><a href="/">← Dashboard</a></header><main class="security-content domain-search-content"><div class="eyebrow"><span></span> DOMAIN SERVICES</div><h1>Find your domain</h1><p class="security-lead">Search live availability exclusively through IPHOST. Enter a full domain to check that exact extension, or a name to search your active WebNexus TLD catalog.</p>
<section class="domain-search-hero panel"><form method="post" class="domain-search-form" id="wn-domain-search-form"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><label for="domain">DOMAIN NAME</label><div class="domain-search-row"><input id="domain" name="domain" value="<?=e($searched)?>" placeholder="yourbrand.gr or yourbrand" autocomplete="off" spellcheck="false" required maxlength="253"><button class="primary-btn" type="submit"><span>Check availability</span><span>→</span></button></div><small>Full domain = exact TLD check. Name only = .gr, .com, .eu, .net. Available catalog includes: <?=e(implode(', ',array_slice($catalogTlds,0,8)))?>.</small></form></section>
<div id="wn-domain-search-live" aria-live="polite"><?php if($message):?><div class="alert domain-alert"><?=e($message)?></div><?php endif;?>
<?php if($results):?><section class="domain-results"><div class="domain-results-head"><div><small>LIVE REGISTRAR RESULTS</small><h2><?=count($results)?> domain<?=count($results)===1?'':'s'?> checked</h2></div><span>Registrar API · Live</span></div><div class="domain-result-grid"><?php foreach($results as $r):$tld=wn_tld_of($r['domain'],$pricing);$price=wn_iphost_retail_preview($r['domain']); ?><article class="domain-result <?=!empty($r['available'])?'available':'taken'?>"><div class="domain-state-dot"></div><div class="domain-result-name"><strong><?=e($r['domain'])?></strong><small><?=!empty($r['available'])?'Available for registration':'Already registered'?></small></div><div class="domain-result-side"><?php if(!empty($r['available'])&&$price!==null):?><div class="domain-price"><strong><?=e(wn_money($price['gross'],'EUR'))?></strong><small><?=e(wn_period((string)$price['months']))?></small></div><?php elseif(!empty($r['available'])):?><div class="domain-price unset"><small>IPHOST price unavailable</small></div><?php endif;?><span class="domain-status"><?=!empty($r['available'])?'AVAILABLE':'UNAVAILABLE'?></span></div></article><?php endforeach;?></div></section><?php endif;?></div>
<section class="security-note wide domain-safe"><span class="shield">✓</span><div><strong>IPHOST availability & pricing preview</strong><small>Displays IPHOST live availability and indicative prices from the IPHOST CSV (admin markup settings, 24% VAT) only. No registration, transfer, renewal, checkout or payment action is enabled by this update.</small></div></section></main><script src="/portal/assets/js/webnexus-v2.js?v=0.4.0-beta-r17"></script><script defer src="/portal/assets/js/wn-unified-91.js?v=910" data-wn-mode="customer"></script><script defer src="/portal/assets/js/wn-status-92.js?v=920"></script><script defer src="/portal/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>

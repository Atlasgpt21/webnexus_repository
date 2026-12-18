<?php
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if(!admin()){http_response_code(403);exit('Forbidden');}

function wn_table_exists(PDO $pdo,string $table): bool {
    try{
        $s=$pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $s->execute([$table]);
        return (int)$s->fetchColumn() > 0;
    }catch(Throwable $e){return false;}
}
function wn_table_columns(PDO $pdo,string $table): array {
    try{
        $s=$pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $s->execute([$table]);
        return array_map('strval',$s->fetchAll(PDO::FETCH_COLUMN));
    }catch(Throwable $e){return [];}
}
function wn_status(string $label,string $state,string $detail,string $kind='ok'): array{return compact('label','state','detail','kind');}

$checks=[];
$checks[]=wn_status('Portal version','v'.app_version(),app_release(),'info');
$checks[]=wn_status('PHP runtime',PHP_VERSION,version_compare(PHP_VERSION,'8.1.0','>=')?'Supported runtime detected.':'PHP 8.1+ is recommended.',version_compare(PHP_VERSION,'8.1.0','>=')?'ok':'warn');
try{$pdo->query('SELECT 1');$checks[]=wn_status('Database','Connected','PDO connection and query test passed.');}catch(Throwable $e){$checks[]=wn_status('Database','Unavailable','Database query test failed.','bad');}
$openssl=extension_loaded('openssl') && in_array('aes-256-gcm',openssl_get_cipher_methods(),true);
$checks[]=wn_status('Encryption',$openssl?'AES-256-GCM ready':'Unavailable',$openssl?'OpenSSL and AES-256-GCM are available.':'Required OpenSSL cipher support is missing.',$openssl?'ok':'bad');
try{$key=security_key();$checks[]=wn_status('Security key',strlen($key)===32?'Ready':'Invalid','Private encryption key is readable by the Portal only.',strlen($key)===32?'ok':'bad');}catch(Throwable $e){$checks[]=wn_status('Security key','Action required','The Portal could not initialize or read its encryption key.','bad');}
$providerTable=wn_table_exists($pdo,'provider_settings');
$providerCols=$providerTable?wn_table_columns($pdo,'provider_settings'):[];
$requiredProviderCols=['id','provider','setting_key','setting_value','is_secret','updated_by','updated_at'];
$missingProviderCols=array_values(array_diff($requiredProviderCols,$providerCols));
$providerReady=$providerTable && !$missingProviderCols;
if($providerReady){
    try{$pdo->query('SELECT provider,setting_key,is_secret FROM provider_settings LIMIT 1');}
    catch(Throwable $e){$providerReady=false;$missingProviderCols=['query access'];}
}
$providerDetail=$providerReady?'Encrypted provider configuration storage is available.':($providerTable?'Provider table exists but schema verification failed: '.implode(', ',$missingProviderCols).'.':'Provider settings table was not found. Run the v0.3.1 migration.');
$checks[]=wn_status('Provider storage',$providerReady?'Ready':($providerTable?'Schema issue':'Migration required'),$providerDetail,$providerReady?'ok':'warn');
$pointer=$providerReady && provider_has($pdo,'pointer','username') && provider_has($pdo,'pointer','password');
$checks[]=wn_status('Pointer API',$pointer?'Configured':'Not configured',$pointer?'Credentials are stored. Use Provider Integrations to run a live connection test.':'No Pointer credentials are stored yet.',$pointer?'ok':'pending');
$whm=$providerReady && provider_has($pdo,'whm','username') && provider_has($pdo,'whm','token') && provider_has($pdo,'whm','host');
$checks[]=wn_status('WHM API',$whm?'Configured':'Not configured',$whm?'Credentials are stored. Use Provider Integrations to run a live connection test.':'No complete WHM configuration is stored yet.',$whm?'ok':'pending');
$cronFile=__DIR__.'/../cron.php';
$checks[]=wn_status('Automation / Cron',is_file($cronFile)?'Foundation present':'Not configured',is_file($cronFile)?'Portal cron entry point exists.':'Scheduled automation has not been enabled in this release.',is_file($cronFile)?'ok':'pending');
$migrationFile=__DIR__.'/../migrate.php';
$checks[]=wn_status('Migration utility',is_file($migrationFile)?'Remove after use':'Removed',is_file($migrationFile)?'Migration completed; delete migrate.php from production to reduce exposed maintenance endpoints.':'Migration utility is not present in production.',is_file($migrationFile)?'warn':'ok');
$https=(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')||(($_SERVER['HTTP_X_FORWARDED_PROTO']??'')==='https');
$checks[]=wn_status('HTTPS',$https?'Active':'Not detected',$https?'Secure transport is active for this request.':'Use HTTPS before entering credentials.',$https?'ok':'bad');
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>System Health | WebNexus</title><link rel="stylesheet" href="/assets/css/webnexus-v2.css?v=0.4.0-beta-r18.2"><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-premium-r21.css?v=2101"><link rel="stylesheet" href="/assets/css/wn-premium-redesign-r21.css?v=2104"><link rel="stylesheet" href="/assets/css/wn-r21-final-contrast.css?v=2120"><link rel="stylesheet" href="/assets/css/w
n-r22-approved-sidebar.css?v=2301"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body class="wn-r21 security-page">
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="security-content"><div class="eyebrow"><span></span> SYSTEM HEALTH</div><section class="wn22-hero" aria-label="System Health"><div class="wn22-hero-copy"><div class="wn22-overline">WEBNEXUS / PLATFORM STATUS</div><h1>System Health</h1><div class="wn22-hero-sub">Διαγνωστικά και λειτουργική ετοιμότητα</div><div class="wn22-safe"><span class="wn22-dot"></span> SAFE TEST MODE <span class="wn22-safe-divider">·</span> ADMIN WORKSPACE</div></div><img class="wn22-hero-art" src="/assets/img/webnexus-hero-servers.webp" alt="" loading="lazy"></section><p class="security-lead wn22-intro">A read-only overview of the Portal runtime, security foundation and provider readiness. No provisioning action is performed here.</p><div class="health-summary"><div><small>PORTAL</small><strong>v<?=e(app_version())?></strong></div><div><small>ENVIRONMENT</small><strong><?=e(PHP_VERSION)?></strong></div><div><small>MODE</small><strong>Production</strong></div></div><section class="health-grid"><?php foreach($checks as $c):?><article class="health-card"><div class="health-icon <?=e($c['kind'])?>"></div><div><small><?=e(strtoupper($c['label']))?></small><strong><?=e($c['state'])?></strong><p><?=e($c['detail'])?></p></div></article><?php endforeach;?></section><div class="health-actions"><a class="primary-btn" href="/admin/providers.php"><span>Provider integrations</span><span>→</span></a><a class="secondary-health-btn" href="/admin/system-health.php">Refresh diagnostics</a></div><section class="security-note wide"><span class="shield">✓</span><div><strong>Safe diagnostics</strong><small>This page never displays API passwords, tokens, encryption keys or database credentials. Provider status means configured, not live-connected, until you explicitly run Test connection.</small></div></section></main><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>

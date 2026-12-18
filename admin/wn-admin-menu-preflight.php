<?php
declare(strict_types=1);
ini_set('display_errors', '0');
if (PHP_SAPI === 'cli') {
    if (!defined('WN_MENU_PREFLIGHT_TEST') || WN_MENU_PREFLIGHT_TEST !== true
        || !isset($testRoot) || !is_string($testRoot)) {
        throw new RuntimeException('An isolated fixture is required.');
    }
    $root = $testRoot;
} else {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        header('Allow: GET');
        http_response_code(405);
        exit('Method not allowed.');
    }
    if (strtolower((string)($_SERVER['HTTP_HOST'] ?? '')) !== 'portal.webnexus.gr'
        || empty($_SERVER['HTTPS']) || strtolower((string)$_SERVER['HTTPS']) === 'off') {
        http_response_code(404);
        exit('Not found.');
    }
    require __DIR__ . '/../includes/bootstrap.php';
    require_auth();
    if (!admin()) {
        http_response_code(403);
        exit('Forbidden.');
    }
    $root = dirname(__DIR__);
    header('Cache-Control: no-store, private');
    header('X-Robots-Tag: noindex, nofollow');
    header('Content-Type: text/plain; charset=UTF-8');
}

$files = [
    'Shared menu' => ['includes/admin-sidebar-r22.php', '626251f32b8002e80d119cf49ab787ebb060c1cce2b0420e13c90403e1a9cdfb'],
    'Website offers' => ['admin/website-guest-live.php', '854ec726b6d290b3944f0639eb327f3414dd97d83332b29ea74ae0e78c52d4c3'],
    'Subdomain page' => ['admin/website-subdomain.php', '4e308987fa1b1d283264590f32ad907be1f13f1c837a3464ddcb882d5a56ba8f'],
    'Audit diagnostic' => ['admin/r22-audit-switch-diagnostic.php', 'f9752d0c09d550785d6144cd0ac3064894d3ea8f21fa2aae23a5448bee13b83f'],
    'Webhook check' => ['admin/r22-production-webhook-secret-check.php', 'f4507af291346ce7670091a5ff7f5bad97b698c911ed969df0ef2ebada889864'],
    'Payment readiness' => ['admin/r22-production-readiness.php', '28b369dcfea2d56f4b6b29afaaf30473984645a5df6e548531b89e336c6afdb1'],
    'Refund status' => ['admin/r22-refund-sync.php', 'fe8aea06a27756956366fa3e3f8f658d2d5769eddde6848531dddbdf9a6c8921'],
    'Statement import' => ['admin/r22-statement-import.php', '7deff4787144e167ebf67f1b970758d67e773ecd3976089a9058c902a0895b7c'],
];
$problems = 0;
foreach ($files as $label => [$relative, $expected]) {
    $path = $root . '/' . $relative;
    $contents = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
    $ok = is_string($contents) && hash_equals($expected, hash('sha256', str_replace("\r\n", "\n", $contents)));
    if (!$ok) $problems++;
    echo $label, ': ', $ok ? 'MATCH' : 'REVIEW', "\n";
}
$newCss = $root . '/assets/css/wn-admin-navigation.css';
$cssAbsent = !file_exists($newCss) && !is_link($newCss);
if (!$cssAbsent) $problems++;
echo 'New menu stylesheet: ', $cssAbsent ? 'ABSENT' : 'REVIEW', "\n";
$enabled = getenv('WN_WEBSITE_SUBDOMAIN_ENABLED') === 'yes';
if (!$enabled) $problems++;
echo 'Subdomain switch: ', $enabled ? 'ENABLED' : 'REVIEW', "\n";
echo 'Problems: ', $problems, "\n";
echo "Read-only. No settings changed or provider contacted.\n";

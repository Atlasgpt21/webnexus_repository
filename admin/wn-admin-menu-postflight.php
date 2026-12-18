<?php
declare(strict_types=1);
ini_set('display_errors', '0');
if (PHP_SAPI === 'cli') {
    if (!defined('WN_MENU_POSTFLIGHT_TEST') || WN_MENU_POSTFLIGHT_TEST !== true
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
    'Shared menu' => ['includes/admin-sidebar-r22.php', '783950fa7d0f56be1ded8301c72d3dba655eb4333329911162c10a98538206cf'],
    'Menu stylesheet' => ['assets/css/wn-admin-navigation.css', '4e1da635c76a49656b8379388f377c593f699fda47c65fbf1a024c3e5fba25d5'],
    'Website offers' => ['admin/website-guest-live.php', '1e2c15318b8df567a323c8bfd575ea6779e7e2d682f41b09852d445953aac664'],
    'Subdomain page' => ['admin/website-subdomain.php', 'ac300c9f1aded089dc7e825e49214b0be0b22d24c45c3db99d7be06e4ad7330d'],
    'Audit diagnostic' => ['admin/r22-audit-switch-diagnostic.php', '27af7eaeb0fedede186e9760ee2ce4221c88cf95e637f4752494c1498c7de966'],
    'Webhook check' => ['admin/r22-production-webhook-secret-check.php', '24145ae9882f703042af221c4cd77ff7859bc11782c1d6781c9b153cc154081e'],
    'Payment readiness' => ['admin/r22-production-readiness.php', '38ef65a721dc0656dfa42e197ac83ceb69220bb73ac220f70a06c1f3bfb5d68e'],
    'Refund status' => ['admin/r22-refund-sync.php', '28d0641766321ae73431f0cff40312ba79c878189f9b7877d8bfa2055b97e3da'],
    'Statement import' => ['admin/r22-statement-import.php', '34f0a7a4348d53d6a263043fd39fd99164888b2ae87c92ca5c64b0ae6c2fffe0'],
];
$problems = 0;
foreach ($files as $label => [$relative, $expected]) {
    $path = $root . '/' . $relative;
    $contents = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
    $ok = is_string($contents) && hash_equals($expected, hash('sha256', str_replace("\r\n", "\n", $contents)));
    if (!$ok) $problems++;
    echo $label, ': ', $ok ? 'MATCH' : 'REVIEW', "\n";
}
$enabled = getenv('WN_WEBSITE_SUBDOMAIN_ENABLED') === 'yes';
if (!$enabled) $problems++;
echo 'Subdomain switch: ', $enabled ? 'ENABLED' : 'REVIEW', "\n";
echo 'Problems: ', $problems, "\n";
echo "Read-only. No settings changed or provider contacted.\n";

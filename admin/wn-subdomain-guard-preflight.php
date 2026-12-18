<?php
declare(strict_types=1);
ini_set('display_errors', '0');
if (PHP_SAPI === 'cli') {
    if (!defined('WN_GUARD_PREFLIGHT_TEST') || WN_GUARD_PREFLIGHT_TEST !== true
        || !isset($testRoot, $testParent) || !is_string($testRoot) || !is_string($testParent)) {
        throw new RuntimeException('An isolated fixture is required.');
    }
    $root = $testRoot;
    $parent = $testParent;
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
    $parent = getenv('WN_WEBSITE_SUBDOMAIN_ABSOLUTE_ROOT');
    header('Cache-Control: no-store, private');
    header('X-Robots-Tag: noindex, nofollow');
    header('Content-Type: text/plain; charset=UTF-8');
}

function wn_guard_preflight_hash(string $path, string $expected): string
{
    if (!is_file($path) || !is_readable($path)) return 'MISSING_OR_UNREADABLE';
    $contents = file_get_contents($path);
    if ($contents === false) {
        error_log('Subdomain guard preflight: file read failed.');
        return 'READ_FAILED';
    }
    return hash_equals($expected, hash('sha256', str_replace("\r\n", "\n", $contents))) ? 'MATCH' : 'DIFFERENT';
}

echo 'Subdomain module: ', wn_guard_preflight_hash($root . '/includes/website-subdomain-provisioning.php',
    '85f6f3dd0b577d5d26744dd9711e54da39f669fca1c1001394b0588c53b67332'), "\n";
echo 'Subdomain admin: ', wn_guard_preflight_hash($root . '/admin/website-subdomain.php',
    '49e0e012e7c0076c388af75f995077ee915dbf68948dc5157e50b8342409c9ab'), "\n";
$guardFile = $root . '/includes/website-subdomain-directory-guard.php';
echo 'New guard file: ', file_exists($guardFile) || is_link($guardFile) ? 'PRESENT_REVIEW' : 'ABSENT', "\n";
echo 'Subdomain switch: ', getenv('WN_WEBSITE_SUBDOMAIN_ENABLED') === 'yes' ? 'ENABLED_REVIEW' : 'DISABLED', "\n";
$relative = getenv('WN_WEBSITE_SUBDOMAIN_DIRECTORY');
$configOk = $relative === 'wn-customer-sites'
    && is_string($parent) && preg_match('~\A/(?:[a-zA-Z0-9._-]+/)*[a-zA-Z0-9._-]+\z~D', $parent) === 1
    && !in_array('.', explode('/', $parent), true) && !in_array('..', explode('/', $parent), true)
    && str_ends_with($parent, '/domains/webnexus.gr/public_html/wn-customer-sites');
if (PHP_SAPI === 'cli') $configOk = is_string($parent);
echo 'Directory configuration: ', $configOk ? 'FORMAT_OK' : 'REVIEW', "\n";
$parentOk = false;
if ($configOk) {
    clearstatcache(true, $parent);
    $resolved = realpath($parent);
    $permissions = $resolved === false ? false : fileperms($resolved);
    $parentOk = $resolved !== false && is_dir($resolved) && !is_link($parent)
        && rtrim($resolved, DIRECTORY_SEPARATOR) === rtrim($parent, DIRECTORY_SEPARATOR)
        && is_writable($resolved) && $permissions !== false
        && (DIRECTORY_SEPARATOR === '\\' || ($permissions & 0022) === 0);
}
echo 'Dedicated parent: ', $parentOk ? 'WRITABLE_PERMISSIONS_OK' : 'REVIEW', "\n";
echo "Read-only. No API requests, filesystem changes or proof of web-server protection.\n";

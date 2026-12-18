<?php
declare(strict_types=1);
ini_set('display_errors', '0');
if (PHP_SAPI === 'cli') {
    if (!defined('WN_GUARD_POSTFLIGHT_TEST') || WN_GUARD_POSTFLIGHT_TEST !== true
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

function wn_guard_postflight_hash(string $path, string $expected): string
{
    if (!is_file($path) || !is_readable($path)) return 'MISSING_OR_UNREADABLE';
    $contents = file_get_contents($path);
    if ($contents === false) {
        error_log('Subdomain guard postflight: file read failed.');
        return 'READ_FAILED';
    }
    return hash_equals($expected, hash('sha256', str_replace("\r\n", "\n", $contents))) ? 'MATCH' : 'DIFFERENT';
}

echo 'Directory guard: ', wn_guard_postflight_hash($root . '/includes/website-subdomain-directory-guard.php',
    '9d7971ad0be45f7e88d222ec75f71a5ec4f16efedc26877b56ba12f4b0f0c399'), "\n";
echo 'Subdomain module: ', wn_guard_postflight_hash($root . '/includes/website-subdomain-provisioning.php',
    '89fac7b8b7da3d912f23785acf1bb8802d04f9df6f7a8157b8cd19a37cdf65e5'), "\n";
echo 'Subdomain admin: ', wn_guard_postflight_hash($root . '/admin/website-subdomain.php',
    '4e308987fa1b1d283264590f32ad907be1f13f1c837a3464ddcb882d5a56ba8f'), "\n";
echo 'Subdomain switch: ', getenv('WN_WEBSITE_SUBDOMAIN_ENABLED') === 'yes' ? 'ENABLED_REVIEW' : 'DISABLED', "\n";
echo "Read-only. No API requests or proof of web-server protection.\n";

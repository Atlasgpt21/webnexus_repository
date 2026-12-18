<?php
declare(strict_types=1);
ini_set('display_errors', '0');
if (PHP_SAPI === 'cli') {
    if (!defined('WN_SUBDOMAIN_PREFLIGHT_TEST') || WN_SUBDOMAIN_PREFLIGHT_TEST !== true
        || !isset($pdo, $testRoot) || !($pdo instanceof PDO)
        || $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite' || !is_string($testRoot)) {
        throw new RuntimeException('An isolated local test fixture is required.');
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

function wn_subdomain_preflight_file(string $path, array $hashes): string
{
    if (!file_exists($path)) return 'ABSENT';
    if (!is_file($path) || !is_readable($path)) return 'UNREADABLE_REVIEW';
    $contents = file_get_contents($path);
    if ($contents === false) {
        error_log('Subdomain preflight: file read failed.');
        return 'UNREADABLE_REVIEW';
    }
    $digest = hash('sha256', str_replace("\r\n", "\n", $contents));
    foreach ($hashes as $status => $expected) {
        if (hash_equals($expected, $digest)) return $status;
    }
    return 'DIFFERENT';
}

echo 'Admin page: ', wn_subdomain_preflight_file($root . '/admin/website-guest-live.php', [
    'BASELINE_MATCH' => '387faaede64bdbd65aa60073670ee411ac7529243840749216a1c5c2f73f1f67',
    'CANDIDATE_MATCH' => '854ec726b6d290b3944f0639eb327f3414dd97d83332b29ea74ae0e78c52d4c3',
]), "\n";
echo 'Subdomain module: ', wn_subdomain_preflight_file($root . '/includes/website-subdomain-provisioning.php', [
    'RECONCILE_MATCH' => '85f6f3dd0b577d5d26744dd9711e54da39f669fca1c1001394b0588c53b67332',
    'ORIGINAL_MATCH' => '7f0731c1e0240cabc9b3b13d1653a3963cced88cd776c4dae450a240d78ee8e3',
]), "\n";
echo 'Subdomain admin page: ', wn_subdomain_preflight_file($root . '/admin/website-subdomain.php', [
    'RECONCILE_MATCH' => '49e0e012e7c0076c388af75f995077ee915dbf68948dc5157e50b8342409c9ab',
    'ORIGINAL_MATCH' => 'bf048491656aa4a9f3efd958a4b71863d0a820fa56b54322f603f53354375f4a',
]), "\n";
echo 'Subdomain switch: ', getenv('WN_WEBSITE_SUBDOMAIN_ENABLED') === 'yes' ? 'ENABLED_REVIEW' : 'DISABLED', "\n";
$username = getenv('WN_WEBSITE_HOSTINGER_USERNAME');
$token = getenv('WN_WEBSITE_HOSTINGER_API_TOKEN');
$hostingerReady = is_string($username) && preg_match('/\A[a-zA-Z0-9_-]{1,80}\z/D', $username) === 1
    && is_string($token) && $token !== '' && !preg_match('/[\x00-\x20\x7f]/', $token);
unset($username, $token);
echo 'Hostinger configuration format: ', $hostingerReady ? 'PRESENT' : 'NOT_READY', "\n";
$parent = getenv('WN_WEBSITE_SUBDOMAIN_DIRECTORY');
$absolute = getenv('WN_WEBSITE_SUBDOMAIN_ABSOLUTE_ROOT');
$directoriesReady = is_string($parent) && preg_match('~\A[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*\z~D', $parent) === 1
    && is_string($absolute) && preg_match('~\A/(?:[a-zA-Z0-9._-]+/)*[a-zA-Z0-9._-]+\z~D', $absolute) === 1
    && !in_array('.', explode('/', $absolute), true) && !in_array('..', explode('/', $absolute), true)
    && str_ends_with($absolute, '/' . $parent) && strlen($parent . '/' . str_repeat('a', 63)) <= 190
    && strlen($absolute . '/' . str_repeat('a', 63)) <= 500;
unset($parent, $absolute);
echo 'Directory configuration format: ', $directoriesReady ? 'PRESENT' : 'NOT_READY', "\n";
try {
    if (!isset($pdo) || !($pdo instanceof PDO)) throw new RuntimeException('PDO unavailable.');
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'mysql') {
        $query = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    } elseif (PHP_SAPI === 'cli' && $driver === 'sqlite') {
        $query = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
    } else {
        throw new RuntimeException('Unsupported database.');
    }
    $query->execute(['wn_website_subdomain_attempts']);
    echo 'Candidate table: ', (int)$query->fetchColumn() > 0 ? 'PRESENT_REVIEW' : 'ABSENT', "\n";
} catch (Throwable $e) {
    error_log('Subdomain preflight database check failed: ' . get_class($e));
    echo "Candidate table: CHECK_FAILED\n";
}
echo "Read-only check. No provider contacted. Configuration format does not prove access or directory safety.\n";

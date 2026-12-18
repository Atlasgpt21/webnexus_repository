<?php
declare(strict_types=1);
ini_set('display_errors', '0');
$cli = PHP_SAPI === 'cli';
if ($cli) {
    if (!defined('WN_HOSTINGER_READONLY_TEST') || WN_HOSTINGER_READONLY_TEST !== true
        || !isset($testTransport) || !is_callable($testTransport)) {
        throw new RuntimeException('An isolated test transport is required.');
    }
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
    header('Cache-Control: no-store, private');
    header('X-Robots-Tag: noindex, nofollow');
    header('Content-Type: text/plain; charset=UTF-8');
}
$username = getenv('WN_WEBSITE_HOSTINGER_USERNAME');
$token = getenv('WN_WEBSITE_HOSTINGER_API_TOKEN');
$root = getenv('WN_WEBSITE_SUBDOMAIN_ABSOLUTE_ROOT');
if (!is_string($username) || preg_match('/\A[a-zA-Z0-9_-]{1,80}\z/D', $username) !== 1
    || !is_string($token) || $token === '' || preg_match('/[\x00-\x20\x7f]/', $token)
    || !is_string($root) || preg_match('~\A/(?:[a-zA-Z0-9._-]+/)*[a-zA-Z0-9._-]+\z~D', $root) !== 1
    || in_array('.', explode('/', $root), true) || in_array('..', explode('/', $root), true)) {
    echo "RESULT: CONFIG_NOT_READY\n";
    exit;
}
$url = 'https://developers.hostinger.com/api/hosting/v1/accounts/' . rawurlencode($username)
    . '/websites/webnexus.gr/subdomains';
unset($username);
try {
    if ($cli) {
        $response = $testTransport($url, $token);
    } else {
        if (!function_exists('curl_init')) throw new RuntimeException('cURL unavailable.');
        $curl = curl_init($url);
        if ($curl === false) throw new RuntimeException('cURL initialization failed.');
        $body = '';
        try {
            $ok = curl_setopt_array($curl, [
                CURLOPT_HTTPGET => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 25,
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Accept: application/json'],
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                    if (strlen($body) + strlen($chunk) > 2097152) return 0;
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ]);
            if (!$ok || curl_exec($curl) === false) throw new RuntimeException('Provider request failed.');
            $response = ['status' => (int)curl_getinfo($curl, CURLINFO_HTTP_CODE), 'body' => $body];
        } finally {
            curl_close($curl);
            unset($body);
        }
    }
    unset($token);
    if (!is_array($response) || !isset($response['status'], $response['body'])
        || !is_int($response['status']) || !is_string($response['body'])) {
        throw new RuntimeException('Invalid transport response.');
    }
    if ($response['status'] !== 200) {
        echo "RESULT: PROVIDER_HTTP_ERROR\n";
        exit;
    }
    $entries = json_decode($response['body'], false, 512, JSON_THROW_ON_ERROR);
    unset($response);
    if (!is_array($entries)) throw new RuntimeException('Invalid provider list.');
    $overlap = false;
    $targetRoots = [];
    foreach ($entries as $entry) {
        if (!is_object($entry) || !is_string($entry->domain ?? null)
            || !is_string($entry->root_directory ?? null)
            || !str_starts_with($entry->root_directory, '/')
            || preg_match('/[\x00-\x1f\x7f]/', $entry->root_directory)) {
            throw new RuntimeException('Invalid provider entry.');
        }
        $existing = rtrim($entry->root_directory, '/');
        if ($existing === '' || in_array('.', explode('/', $existing), true)
            || in_array('..', explode('/', $existing), true) || str_contains($existing, '//')) {
            throw new RuntimeException('Unusable provider root.');
        }
        if ($existing === $root || str_starts_with($existing, $root . '/')
            || str_starts_with($root, $existing . '/')) $overlap = true;
        if (strcasecmp($entry->domain, 'test-domain.webnexus.gr') === 0) $targetRoots[] = $existing;
    }
    echo "RESULT: PROVIDER_LIST_OK\n";
    echo 'Existing listed root overlap: ', $overlap ? 'REVIEW' : 'NOT_FOUND', "\n";
    if (count($targetRoots) === 1) {
        echo 'Test subdomain root: ', $targetRoots[0], "\n";
        echo 'Expected test root: ', $targetRoots[0] === $root . '/test-domain' ? 'MATCH' : 'MISMATCH', "\n";
    } else {
        echo 'Test subdomain: ', count($targetRoots) === 0 ? 'NOT_FOUND' : 'MULTIPLE_REVIEW', "\n";
    }
    echo "Read-only GET only. Does not verify DNS, credentials scope, folder emptiness or isolation.\n";
} catch (Throwable $e) {
    error_log('Hostinger read-only diagnostic failed: ' . get_class($e));
    if (!$cli) http_response_code(503);
    echo "RESULT: CHECK_FAILED\n";
}

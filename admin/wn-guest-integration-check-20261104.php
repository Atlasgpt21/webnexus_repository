<?php
declare(strict_types=1);
$cli = PHP_SAPI === 'cli';
if (!$cli) {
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
$root = $cli ? ($argv[1] ?? '') : dirname(__DIR__);
if (!is_dir($root)) throw new RuntimeException('Root not found.');
$files = [
    'includes/bank-receipts.php' => ['524172c93800750e9e5b86b72ffc15bd8b645353dc53f6476b42b0b12a15eea5', '152ea2cdc64a02d5d04c5145b6e875f5830393c8f120f87e0ce62f725f20826b'],
    'includes/bank-transfer-confirmation.php' => ['5d53e7978d6109f884ca9c9dba4a8ae77c2a625cb4f4b443ae728f206372097a', '0dd0e5c2debf046f214f513c23a9823676fd9a3fbe702d0a5aa0875910a6b5eb'],
    'admin/order.php' => ['007a36972effe5872db8969fb34d0f93d67123395d7f0a36aa96e0522b96320d', 'c25405a6e3c017865394157d93b3845d5c1f1e47091f87a778243aa2997b37ed'],
    'admin/payment.php' => ['4cd187155453b42ba66e9795d21dd6a66f5da091055c162e1c48f53e9535b7c6', '727377dc1742f1bd5092e9c8e609601ad5bba0613ecb5ce9fef838e641531365'],
];
$counts = ['BASELINE' => 0, 'UPDATED' => 0, 'OTHER' => 0, 'MISSING' => 0, 'ERROR' => 0];
foreach ($files as $name => [$baseline, $updated]) {
    $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $name);
    if (!is_file($path) || is_link($path)) {
        $status = 'MISSING';
    } else {
        $hash = hash_file('sha256', $path);
        if ($hash === false) {
            error_log('Guest integration integrity cannot hash ' . $name);
            $status = 'ERROR';
        } elseif (hash_equals($updated, $hash)) {
            $status = 'UPDATED';
        } elseif (hash_equals($baseline, $hash)) {
            $status = 'BASELINE';
        } else {
            $status = 'OTHER';
        }
    }
    $counts[$status]++;
    echo $name, ': ', $status, "\n";
}
$result = $counts['UPDATED'] === count($files) ? 'ALL_UPDATED' :
    ($counts['BASELINE'] === count($files) ? 'ALL_BASELINE' : 'HOLD');
echo 'RESULT: ', $result, "\n";
if ($cli && $result === 'HOLD') exit(1);

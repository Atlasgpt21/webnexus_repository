<?php
declare(strict_types=1);
require dirname(__DIR__, 3) . '/includes/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
$allowed = ['https://webnexus.gr', 'https://www.webnexus.gr'];
if ($origin !== '') {
    if (!in_array($origin, $allowed, true)) {
        http_response_code(403);
        echo json_encode(['ok'=>false,'error'=>'origin_not_allowed']);
        exit;
    }
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Credentials: true');
    header('Vary: Origin');
}
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    echo json_encode(['ok'=>false,'error'=>'method_not_allowed']);
    exit;
}
$loggedIn = !empty($_SESSION['uid']) && empty($_SESSION['preauth_uid']);
$uid = $loggedIn ? (int)$_SESSION['uid'] : 0;
if ($uid > 0) {
    $last = (int)($_SESSION['last_activity'] ?? 0);
    if (($last > 0 && time() - $last > 1800) || !touch_session($pdo, $uid)) {
        $loggedIn = false;
        $uid = 0;
        $_SESSION = [];
        session_regenerate_id(true);
    }
}
if ($loggedIn) {
    $stmt = $pdo->prepare('SELECT id,name,email,role,status FROM users WHERE id=? LIMIT 1');
    $stmt->execute([$uid]);
    $user = $stmt->fetch();
    if (!$user || $user['status'] !== 'active' || $user['role'] !== 'client') {
        $loggedIn = false;
    } else {
        $_SESSION['last_activity'] = time();
        echo json_encode([
            'ok' => true,
            'authenticated' => true,
            'customer' => ['name' => $user['name'], 'email' => $user['email']],
            'csrf_token' => csrf(),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
}
echo json_encode(['ok'=>true,'authenticated'=>false]);

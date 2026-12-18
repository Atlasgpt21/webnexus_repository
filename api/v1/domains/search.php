<?php
declare(strict_types=1);
/** WebNexus public domain search — Pointer only, read-only. PHP 8.3. */
require dirname(__DIR__, 3) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 3) . '/includes/pointer-readonly.php';
require_once dirname(__DIR__, 3) . '/includes/pointer-domain-quotes.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
if (in_array($origin, ['https://webnexus.gr', 'https://www.webnexus.gr'], true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}
function wn_public_out(int $status, array $payload): never {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function wn_public_limit(PDO $pdo): bool {
    $hash = hash('sha256', client_ip() . '|webnexus-domain-store');
    try {
        $pdo->beginTransaction();
        $s = $pdo->prepare('SELECT window_start,request_count FROM public_api_rate_limits WHERE ip_hash=? FOR UPDATE');
        $s->execute([$hash]);
        $row = $s->fetch();
        if (!$row) {
            $pdo->prepare('INSERT INTO public_api_rate_limits(ip_hash,window_start,request_count) VALUES(?,NOW(),1)')->execute([$hash]);
            $pdo->commit();
            return true;
        }
        $start = strtotime((string)$row['window_start']) ?: 0;
        if (time() - $start >= 60) {
            $pdo->prepare('UPDATE public_api_rate_limits SET window_start=NOW(),request_count=1 WHERE ip_hash=?')->execute([$hash]);
            $pdo->commit();
            return true;
        }
        if ((int)$row['request_count'] >= 12) { $pdo->rollBack(); return false; }
        $pdo->prepare('UPDATE public_api_rate_limits SET request_count=request_count+1 WHERE ip_hash=?')->execute([$hash]);
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Pointer public search rate limit failed: '.get_class($e));
        return false;
    }
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') wn_public_out(405, ['ok'=>false,'message'=>'Method not allowed.']);
if (!wn_public_limit($pdo)) {
    header('Retry-After: 60');
    wn_public_out(429, ['ok'=>false,'message'=>'Πολλές αναζητήσεις. Δοκιμάστε ξανά σε λίγο.']);
}
$q = strtolower(trim((string)($_GET['q'] ?? '')));
$q = preg_replace('#^https?://#', '', $q);
$q = preg_replace('#/.*$#', '', $q);
$q = rtrim($q, '.');
if ($q === '' || strlen($q) > 253 || !preg_match('/^[a-z0-9.-]+$/D', $q)) {
    wn_public_out(422, ['ok'=>false,'message'=>'Εισάγετε έγκυρο όνομα domain.']);
}
foreach (explode('.', $q) as $part) {
    if ($part === '' || strlen($part) > 63 || $part[0] === '-' || str_ends_with($part, '-')) {
        wn_public_out(422, ['ok'=>false,'message'=>'Μη έγκυρο όνομα domain.']);
    }
}
if (str_contains($q, '.')) {
    $dot=strrpos($q, '.');
    $base=substr($q,0,$dot);
    $tlds=[substr($q,$dot)];
    if (str_contains($base,'.')) wn_public_out(422, ['ok'=>false,'message'=>'Οι σύνθετες καταλήξεις δεν υποστηρίζονται ακόμη. Επικοινωνήστε μαζί μας για έλεγχο.']);
} else {
    $base = $q;
    $tlds = ['.gr','.com','.eu','.net'];
}
if (!$tlds || $base === '') wn_public_out(422, ['ok'=>false,'message'=>'Δεν βρέθηκε υποστηριζόμενη κατάληξη.']);
try {
    $availability=wn_pointer_readonly_batch($pdo,$base,$tlds);
    $items = [];
    foreach ($tlds as $tld) {
        $domain=$base.$tld;
        $available=$availability[$domain];
        $preview=$available?wn_pointer_resolve_quote($pdo,$domain):null;
        $items[] = [
            'domain'=>$domain,
            'available'=>$available,
            'registration'=>$preview === null ? null : $preview['gross_minor']/100,
            'renewal'=>null,
            'transfer'=>null,
            'period_months'=>$preview === null ? null : (int)$preview['months'],
            'currency'=>'EUR',
            'vat_included'=>true,
            'indicative'=>$preview !== null && ($preview['source']??'saved')==='auto',
            'quote_required'=>$available && $preview===null
        ];
    }
    wn_public_out(200, ['ok'=>true,'query'=>$q,'items'=>$items,'pricing'=>'pointer_verified_domain_quote','registrar'=>'pointer']);
} catch (InvalidArgumentException $e) {
    wn_public_out(422, ['ok'=>false,'message'=>'Εισάγετε έγκυρο όνομα domain και κατάληξη.']);
} catch (Throwable $e) {
    error_log('Pointer public domain search failed: '.get_class($e));
    wn_public_out(503, ['ok'=>false,'message'=>'Η υπηρεσία αναζήτησης δεν είναι προσωρινά διαθέσιμη.']);
}

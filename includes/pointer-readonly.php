<?php
declare(strict_types=1);
require_once __DIR__.'/pointer-response-parser.php';

/**
 * Check one exact domain using Pointer only. Availability is not a reservation
 * and does not establish a domain-specific price.
 */
function wn_pointer_readonly_check(PDO $pdo, string $domain, string $tld): bool {
    $url=provider_get($pdo,'pointer','api_url','https://www.pointer.gr/api');
    $username=provider_get($pdo,'pointer','username');
    $password=provider_get($pdo,'pointer','password');
    return wn_pointer_readonly_check_with_transport(
        $username,$password,$domain,$tld,
        static fn(string $request): array => http_post_xml($url,$request,['testserver: 0'])
    );
}

function wn_pointer_readonly_batch(PDO $pdo, string $base, array $tlds): array {
    $url=provider_get($pdo,'pointer','api_url','https://www.pointer.gr/api');
    $username=provider_get($pdo,'pointer','username');
    $password=provider_get($pdo,'pointer','password');
    return wn_pointer_readonly_batch_with_transport(
        $username,$password,$base,$tlds,
        static fn(string $request): array => http_post_xml($url,$request,['testserver: 0'])
    );
}

function wn_pointer_readonly_check_with_transport(
    string $username, string $password, string $domain, string $tld, callable $transport
): bool {
    if (!str_ends_with($domain,$tld) || $tld==='' || strlen($domain)<=strlen($tld)) {
        throw new InvalidArgumentException('Invalid Pointer domain or suffix.');
    }
    $result=wn_pointer_readonly_batch_with_transport($username,$password,substr($domain,0,-strlen($tld)),[$tld],$transport);
    return $result[$domain];
}

function wn_pointer_readonly_batch_with_transport(
    string $username, string $password, string $base, array $tlds, callable $transport
): array {
    if ($username==='' || $password==='') throw new RuntimeException('Pointer credentials are not configured.');
    if (!$tlds || count($tlds)>4) {
        throw new InvalidArgumentException('Invalid Pointer suffix list.');
    }
    if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D',$base)) {
        throw new InvalidArgumentException('Compound suffixes are not supported by this Pointer lookup.');
    }
    $domains=[];
    $seen=[];
    foreach ($tlds as $tld) {
        if (!is_string($tld) || !preg_match('/^\.[a-z0-9][a-z0-9-]{0,61}[a-z0-9]$/D',$tld) ||
            isset($seen[$tld])) {
            throw new InvalidArgumentException('Invalid Pointer suffix.');
        }
        $seen[$tld]=true;
        $domains[]=$base.$tld;
    }
    foreach ($domains as $domain) {
        if (preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9][a-z0-9-]{0,61}[a-z0-9]$/D',$domain)) continue;
        throw new InvalidArgumentException('Invalid Pointer domain or suffix.');
    }
    $escape=static fn(string $value): string => htmlspecialchars($value,ENT_XML1|ENT_QUOTES,'UTF-8');
    $identity='<username>'.$escape($username).'</username>';
    $call=static function(string $request) use ($transport): SimpleXMLElement {
        [$ok,$body,$http]=$transport($request);
        if ($ok!==true || !is_string($body) || !is_int($http) || $http<200 || $http>=300) {
            throw new RuntimeException('Pointer request failed.');
        }
        return wn_pointer_parse_response($body);
    };
    $login='<pointer><login><password>'.md5($password).'</password></login>'.$identity.
        '<chksum>'.md5($username.$password.'login').'</chksum></pointer>';
    $auth=$call($login);
    if (count($auth->login)!==1 || count($auth->login->key)!==1) {
        throw new RuntimeException('Pointer session key missing or ambiguous.');
    }
    $key=trim((string)$auth->login->key);
    if ($key==='') throw new RuntimeException('Pointer session key missing.');
    try {
        $tldXml='';
        foreach ($tlds as $tld) $tldXml.='<tld>'.$escape($tld).'</tld>';
        $request='<pointer><domain-check><tlds>'.$tldXml.'</tlds>'.
            '<domains><domain>'.$escape($base).'</domain></domains></domain-check>'.$identity.
            '<chksum>'.md5($username.$password.'domainCheck'.$key).'</chksum></pointer>';
        return wn_pointer_exact_availability_batch($call($request),$domains);
    } finally {
        $logout='<pointer><logout></logout><key>'.$escape($key).'</key>'.$identity.
            '<chksum>'.md5($username.$password.'logout'.$key).'</chksum></pointer>';
        try {
            $call($logout);
        } catch (Throwable $e) {
            error_log('WN Pointer read-only logout failed: '.get_class($e));
        }
    }
}

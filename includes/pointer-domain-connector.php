<?php
declare(strict_types=1);
/** Pointer legacy XML v1: request construction only. NO network calls or credentials here.
 *  Intentionally NOT wired into the provisioning runner. LIVE remains locked.
 */
final class WnPointerDomainConnector
{
    private const OPS = ['register'=>'create','renew'=>'renew','transfer'=>'transfer','nameservers'=>'updatens'];

    public static function request(string $operation, array $input, string $username, string $password, string $sessionKey): string
    {
        if (!isset(self::OPS[$operation])) throw new InvalidArgumentException('Unsupported domain operation.');
        if ($username === '' || $password === '' || $sessionKey === '') throw new InvalidArgumentException('Authenticated Pointer session required.');
        $domain = strtolower(trim((string)($input['domain'] ?? '')));
        if (strlen($domain) > 253 || !preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $domain)) {
            throw new InvalidArgumentException('Invalid domain name.');
        }
        $fields = ['domain'=>$domain];
        if (in_array($operation, ['register','renew'], true)) {
            $years = filter_var($input['years'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>10]]);
            if ($years === false) throw new InvalidArgumentException('Invalid duration in years.');
            $fields['duration'] = (string)$years;
        }
        if (in_array($operation, ['register','nameservers'], true)) {
            foreach (['ns1','ns2'] as $name) {
                $ns = strtolower(trim((string)($input[$name] ?? '')));
                if (strlen($ns)>253 || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$ns)) throw new InvalidArgumentException('Invalid nameserver.');
                $fields[$name]=$ns;
            }
            if ($fields['ns1'] === $fields['ns2']) throw new InvalidArgumentException('Nameservers must differ.');
        }
        if ($operation === 'register') {
            $contact=trim((string)($input['registrant'] ?? ''));
            if ($contact==='' || strlen($contact)>128 || !preg_match('/^[a-zA-Z0-9_.:-]+$/D',$contact)) throw new InvalidArgumentException('Valid Pointer registrant contact code required.');
            $fields['registrant']=$contact;
        }
        if ($operation === 'transfer') {
            $code=(string)($input['auth_code'] ?? '');
            if ($code==='' || strlen($code)>256 || preg_match('/[\x00-\x1F\x7F]/',$code)) throw new InvalidArgumentException('Transfer authorization code required.');
            $fields['code']=$code;
        }
        $esc=static fn(string $v): string => htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $action=self::OPS[$operation];
        $payload='';foreach ($fields as $tag=>$value) $payload.='<'.$tag.'>'.$esc($value).'</'.$tag.'>';
        $checksum=md5($username.$password.'domain'.$sessionKey);
        return '<?xml version="1.0" encoding="UTF-8"?><pointer><domain><'.$action.'>'.$payload.'</'.$action.'></domain><key>'.$esc($sessionKey).'</key><username>'.$esc($username).'</username><chksum>'.$checksum.'</chksum></pointer>';
    }

    public static function parseResponse(string $xml): array
    {
        if (strlen($xml)>1048576 || $xml==='') throw new RuntimeException('Invalid Pointer response length.');
        $previous=libxml_use_internal_errors(true);
        try {
            $root=simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
            if (!$root || $root->getName()!=='pointer') throw new RuntimeException('Invalid Pointer XML response.');
            $code=(string)($root->code ?? '');
            if (!preg_match('/^[0-9]{3}$/D',$code)) throw new RuntimeException('Missing Pointer response code.');
            $message=mb_substr((string)($root->message ?? ''),0,300);
            return ['success'=>$code==='200','code'=>$code,'message'=>$message];
        } finally { libxml_clear_errors();libxml_use_internal_errors($previous); }
    }
}

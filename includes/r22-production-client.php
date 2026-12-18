<?php
declare(strict_types=1);
require_once __DIR__.'/r22-pilot17-activation.php';
require_once __DIR__.'/r22-production-secret.php';
require_once __DIR__.'/r22-production-checkout-policy.php';
/** R22 Production Merchant API adapter. No implicit writes. */
final class WnR22ProductionClient {
    private const BASE='https://merchant.revolut.com';
    private const VERSION='2026-03-12';
    public static function configured(): bool { return self::secret()!==null; }
    public static function enabled(): bool { return getenv('WN_R22_PRODUCTION_ENABLED')==='yes'; }
    public static function refundsEnabled(): bool { return self::enabled() && getenv('WN_R22_LIVE_REFUNDS_ENABLED')==='yes'; }
    private static function secret(): ?string {
        return WnR22ProductionSecret::read();
    }
    private static function request(string $method,string $path,?array $body=null,?string $idempotency=null): array {
        $key=self::secret();
        if ($key===null || !function_exists('curl_init')) return ['ok'=>false,'http'=>null,'uncertain'=>false,'error'=>'Production key or cURL missing'];
        if (!preg_match('~^/api/orders(?:/[a-f0-9-]{36}(?:/refund)?)?$~i',$path)) return ['ok'=>false,'http'=>null,'uncertain'=>false,'error'=>'Invalid fixed endpoint'];
        $headers=['Authorization: Bearer '.$key,'Revolut-Api-Version: '.self::VERSION,'Accept: application/json'];
        if ($body!==null) $headers[]='Content-Type: application/json';
        if ($idempotency!==null) $headers[]='Idempotency-Key: '.$idempotency;
        $ch=curl_init(self::BASE.$path);
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>20,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>$headers,CURLOPT_USERAGENT=>'WebNexus-R22/1.0']);
        if ($method==='POST') curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($body,JSON_THROW_ON_ERROR)]);
        $raw=curl_exec($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
        if ($raw===false) return ['ok'=>false,'http'=>null,'uncertain'=>true,'error'=>'Network timeout: provider outcome unknown'];
        $json=json_decode($raw,true);
        if ($http<200||$http>=300) return ['ok'=>false,'http'=>$http,'uncertain'=>($http===0||$http>=500),'error'=>'Provider response not successful'];
        // A successful create may already have committed, even if its response is unreadable.
        if (!is_array($json)) return ['ok'=>false,'http'=>$http,'uncertain'=>($method==='POST' && $path==='/api/orders'),'error'=>'Provider response not readable'];
        return ['ok'=>true,'http'=>$http,'data'=>$json,'uncertain'=>false];
    }
    /** Read-only authentication check; does not require enabling production payments. */
    public static function checkConnection(): array {
        if (!self::configured()) return ['ok'=>false,'http'=>null,'error'=>'Production key missing'];
        // GET the fixed Merchant orders endpoint, with no customer/order payload.
        // A 2xx response confirms the credential is accepted; no orders are exposed.
        $r=self::request('GET','/api/orders');
        if (!($r['ok']??false)) return ['ok'=>false,'http'=>$r['http']??null,'error'=>($r['http']??null)===401||($r['http']??null)===403 ? 'Revolut rejected the credential or access' : ($r['error']??'Connection failed')];
        return ['ok'=>true,'http'=>$r['http']??200];
    }
    /** Read-only verification of a UUID from the signed production audit log.
     * This method never changes payment or order state, even with the production gate closed.
     */
    public static function inspectOrderReadOnly(string $id): array {
        if (!preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/iD', $id)) return ['ok'=>false,'error'=>'Invalid provider UUID'];
        $r=self::request('GET','/api/orders/'.$id);
        if (!($r['ok']??false)) return $r;
        $d=$r['data'];
        if (!is_string($d['id']??null) || !hash_equals(strtolower($id),strtolower($d['id']))) return ['ok'=>false,'error'=>'Provider identity mismatch'];
        if (!is_int($d['amount']??null) || $d['amount']<1 || !is_string($d['currency']??null) || !is_string($d['state']??null)) return ['ok'=>false,'error'=>'Incomplete provider evidence'];
        $ref=is_array($d['metadata']??null)?($d['metadata']['webnexus_reference']??null):null;
        return ['ok'=>true,'http'=>$r['http'],'id'=>$d['id'],'state'=>$d['state'],'amount_minor'=>$d['amount'],'currency'=>$d['currency'],'merchant_reference'=>is_string($ref)?$ref:null,'verified_at'=>gmdate('c')];
    }
    /** Create a hosted Revolut order only after an explicit production enablement.
     * The caller must persist and reuse its idempotency key for retries.
     * This method never marks a WebNexus order paid.
     */
    public static function createCheckoutOrder(int $amountMinor, string $currency, string $merchantReference, string $idempotencyKey): array {
        require_once __DIR__.'/revolut-r2h5-settlement-coordinator.php';
        if (!WnR2H54SettlementCoordinator::checkoutSettlementEnabled())
            return ['ok'=>false,'uncertain'=>false,'error'=>'Production settlement gate is closed'];
        // General checkout is explicitly gated; the legacy EUR 1 pilot remains isolated.
        $general = self::enabled() && getenv('WN_R22_GENERAL_CHECKOUT_ENABLED') === 'yes'
            && !WnR22Pilot17Activation::requested();
        $pilot = WnR22Pilot17Activation::enabled() && !self::enabled()
            && $currency === 'EUR' && $merchantReference === 'WN-'.WnR22Pilot17Activation::orderId()
            && WnR22Pilot17Activation::allows((int)WnR22Pilot17Activation::orderId(),$amountMinor);
        if (!$general && !$pilot) return ['ok'=>false,'uncertain'=>false,'error'=>'Production gate is closed'];
        if ($amountMinor<1 || $amountMinor>100000000 || $currency!=='EUR' ||
            !preg_match('/^WN-[0-9]{1,15}$/D',$merchantReference) ||
            !preg_match('/^[a-f0-9]{64}$/D',$idempotencyKey)) {
            return ['ok'=>false,'uncertain'=>false,'error'=>'Invalid checkout input'];
        }
        $result=self::request('POST','/api/orders',[
            'amount'=>$amountMinor,
            'currency'=>$currency,
            'merchant_order_ext_ref'=>$merchantReference,
            // Return to the existing order. The Portal independently verifies payment.
            'redirect_url'=>'https://portal.webnexus.gr/customer-pay-order.php?order_id='.substr($merchantReference,3).'&revolut_return=1',
            'metadata'=>['webnexus_reference'=>$merchantReference],
        ],$idempotencyKey);
        if (!($result['ok']??false)) return $result;
        $data=$result['data'];
        $id=$data['id']??null;
        $url=$data['checkout_url']??null;
        if (!is_string($id) || !preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/iD',$id) ||
            !WnR22ProductionCheckoutPolicy::validCheckoutUrl($url)) {
            return ['ok'=>false,'uncertain'=>true,'error'=>'Provider checkout response requires manual reconciliation'];
        }
        return ['ok'=>true,'http'=>$result['http'],'id'=>$id,'checkout_url'=>$url,'uncertain'=>false];
    }
    public static function getOrder(string $id): array {
        if (!self::enabled()) return ['ok'=>false,'error'=>'Production gate is closed'];
        if (!preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/i',$id)) return ['ok'=>false,'error'=>'Invalid provider UUID'];
        $r=self::request('GET','/api/orders/'.$id);
        if (!($r['ok']??false)) return $r;
        if (strtolower((string)($r['data']['id']??''))!==strtolower($id)) return ['ok'=>false,'error'=>'Provider identity mismatch'];
        return $r;
    }
    public static function refund(string $orderId,int $amount,string $currency,string $key): array {
        if (!self::refundsEnabled()) return ['ok'=>false,'uncertain'=>false,'error'=>'Live refunds gate is closed'];
        if (!preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/i',$orderId)||$amount<=0||$amount>100000000||!preg_match('/^[A-Z]{3}$/',$currency)||!preg_match('/^[a-f0-9]{64}$/',$key)) return ['ok'=>false,'uncertain'=>false,'error'=>'Invalid refund input'];
        return self::request('POST','/api/orders/'.$orderId.'/refund',['amount'=>$amount,'currency'=>$currency],$key);
    }
}

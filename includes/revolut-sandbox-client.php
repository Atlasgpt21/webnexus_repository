<?php
declare(strict_types=1);
/** Sandbox-only, read-only connectivity diagnostic. Never accepts a caller-supplied URL. */
final class WnRevolutSandboxClient {
    private const BASE = 'https://sandbox-merchant.revolut.com';
    private const VERSION = '2026-08-17';
    /** Read from server environment first, then a private PHP file outside document root. */
    private static function secret(): ?string {
        $env = getenv('WN_REVOLUT_SANDBOX_SECRET_KEY');
        if (is_string($env) && strlen(trim($env)) >= 16) return trim($env);
        // Expected hosting layout: /<account>/public_html/portal/includes/this-file.php
        // The parent of the portal directory is public_html (not its grandparent).
        $portalRoot = realpath(dirname(__DIR__));
        if ($portalRoot === false) return null;
        $publicHtml = dirname($portalRoot);
        if (basename($publicHtml) !== 'public_html') return null;
        $privateDir = dirname($publicHtml).'/webnexus_private/revolut';
        $file = $privateDir.'/sandbox-secret.php';
        $resolved = realpath($file);
        $resolvedDir = realpath($privateDir);
        if ($resolved === false || $resolvedDir === false || dirname($resolved) !== $resolvedDir || !is_file($resolved)) return null;
        $settings = require $resolved;
        if (!is_array($settings)) return null;
        $key = $settings['sandbox_secret_key'] ?? null;
        return is_string($key) && strlen(trim($key)) >= 16 ? trim($key) : null;
    }

    /** A single server-side Sandbox order create. Caller must reserve a unique DB attempt first. */
    public static function createSandboxOrder(int $minor, string $reference, ?int $webnexusOrderId = null): array {
        $key = self::secret();
        if ($key === null || !function_exists('curl_init') || $minor < 1 || $minor > 100000000 || !preg_match('/^wn-sbx-[0-9]+-[a-f0-9]{24}$/', $reference))
            return ['ok'=>false,'status'=>null,'id'=>null,'state'=>null,'uncertain'=>false,'message'=>'Local Sandbox request validation failed.'];
        // Provider-controlled hosted checkout redirect; payment state is always verified server-side.
        $payload=['amount'=>$minor,'currency'=>'EUR','description'=>'WebNexus sandbox order '.$reference,'metadata'=>['webnexus_reference'=>$reference]];
        if ($webnexusOrderId !== null && $webnexusOrderId > 0) {
            $payload['redirect_url']='https://portal.webnexus.gr/revolut-sandbox-status.php?order_id='.$webnexusOrderId;
        }
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $ch = curl_init(self::BASE.'/api/orders');
        curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>20,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$key,'Revolut-Api-Version: '.self::VERSION,'Content-Type: application/json','Accept: application/json'],CURLOPT_USERAGENT=>'WebNexus-Revolut-Sandbox-Create/1.0']);
        $raw=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
        if ($raw === false) return ['ok'=>false,'status'=>null,'id'=>null,'state'=>null,'uncertain'=>true,'message'=>'Transport failure; remote outcome unknown. Reconcile manually.'];
        $decoded=json_decode($raw,true);
        if ($status>=200 && $status<300 && is_array($decoded) && is_string($decoded['id']??null) && preg_match('/^[a-f0-9-]{30,40}$/i',$decoded['id']))
            return ['ok'=>true,'status'=>$status,'id'=>$decoded['id'],'state'=>is_string($decoded['state']??null)?substr($decoded['state'],0,60):'pending','uncertain'=>false,'message'=>'Sandbox order created; no payment was taken.'];
        return ['ok'=>false,'status'=>$status?:null,'id'=>null,'state'=>null,'uncertain'=>($status===0 || $status>=500 || ($status>=200 && $status<300)),'message'=>'Provider did not return a verified order ID. Review status before any retry.'];
    }

    /** Stage 3E: read-only GET for one locally persisted Sandbox provider order UUID. */
    public static function retrieveSandboxOrder(string $providerId): array {
        if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', $providerId))
            return ['ok'=>false,'http'=>null,'message'=>'Invalid saved provider order ID.'];
        $key = self::secret();
        if ($key === null || !function_exists('curl_init'))
            return ['ok'=>false,'http'=>null,'message'=>'Sandbox key or PHP cURL unavailable.'];
        $ch = curl_init(self::BASE.'/api/orders/'.$providerId);
        curl_setopt_array($ch, [CURLOPT_HTTPGET=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$key,'Revolut-Api-Version: '.self::VERSION,'Accept: application/json'],CURLOPT_USERAGENT=>'WebNexus-Revolut-Sandbox-Reconcile/1.0']);
        $raw=curl_exec($ch); $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
        if ($raw===false) return ['ok'=>false,'http'=>null,'message'=>'Transport failure. No state changed.'];
        if ($http!==200) return ['ok'=>false,'http'=>$http,'message'=>'Provider returned a non-success response. No state changed.'];
        $data=json_decode($raw,true);
        if (!is_array($data) || !is_string($data['id']??null) || !hash_equals(strtolower($providerId),strtolower($data['id'])) || !is_int($data['amount']??null) || !is_string($data['currency']??null) || !is_string($data['state']??null))
            return ['ok'=>false,'http'=>$http,'message'=>'Invalid or incomplete provider response. No state changed.'];
        $metadata=$data['metadata']??null;
        return ['ok'=>true,'http'=>$http,'id'=>$data['id'],'amount'=>$data['amount'],'currency'=>$data['currency'],'state'=>substr($data['state'],0,60),'reference'=>is_array($metadata)&&is_string($metadata['webnexus_reference']??null)?$metadata['webnexus_reference']:null,'message'=>'Read-only provider order retrieval succeeded.'];
    }

    /** R2G.6: Retrieve existing Sandbox order checkout link; never creates or mutates orders. */
    public static function retrieveSandboxCheckout(string $providerId): array {
        if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', $providerId))
            return ['ok'=>false,'http'=>null,'message'=>'Invalid saved order ID.'];
        $key=self::secret();
        if ($key===null || !function_exists('curl_init')) return ['ok'=>false,'http'=>null,'message'=>'Sandbox key or cURL unavailable.'];
        $ch=curl_init(self::BASE.'/api/orders/'.$providerId);
        curl_setopt_array($ch,[CURLOPT_HTTPGET=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$key,'Revolut-Api-Version: '.self::VERSION,'Accept: application/json'],CURLOPT_USERAGENT=>'WebNexus-R2G6-Sandbox-Checkout-ReadOnly/1.0']);
        $raw=curl_exec($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
        if ($raw===false) return ['ok'=>false,'http'=>null,'message'=>'Transport failure.'];
        if ($http!==200) return ['ok'=>false,'http'=>$http,'message'=>'Provider returned non-200 status.'];
        $d=json_decode($raw,true);
        if (!is_array($d) || !is_string($d['id']??null) || !hash_equals(strtolower($providerId),strtolower($d['id'])) || !is_int($d['amount']??null) || !is_string($d['currency']??null) || !is_string($d['state']??null))
            return ['ok'=>false,'http'=>$http,'message'=>'Provider response failed identity or required-field checks.'];
        $url=$d['checkout_url']??null;
        if (is_string($url) && strlen($url)<=2048) {
            $parts=parse_url($url);
            $host=is_array($parts)?strtolower((string)($parts['host']??'')):'';
            // Exact provider-controlled checkout hosts only; never allow arbitrary redirects.
            $valid=is_array($parts) && ($parts['scheme']??'')==='https' && in_array($host,['checkout.revolut.com','sandbox-checkout.revolut.com'],true) && !isset($parts['user'],$parts['pass']) && !isset($parts['port']) && str_starts_with((string)($parts['path']??''),'/payment-link/');
            if (!$valid) $url=null;
        } else $url=null;
        return ['ok'=>true,'http'=>200,'amount'=>$d['amount'],'currency'=>$d['currency'],'state'=>$d['state'],'checkout_url'=>$url,'message'=>'Existing Sandbox order retrieved without mutation.'];
    }


    /** Read-only list of child payments. Do not expose raw provider payloads or PII. */
    public static function retrieveSandboxPaymentSummaries(string $providerId): array {
        if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', $providerId))
            return ['ok'=>false,'http'=>null,'message'=>'Invalid saved provider order ID.'];
        $key=self::secret();
        if ($key===null || !function_exists('curl_init')) return ['ok'=>false,'http'=>null,'message'=>'Sandbox credentials or cURL unavailable.'];
        $ch=curl_init(self::BASE.'/api/orders/'.$providerId.'/payments');
        curl_setopt_array($ch,[CURLOPT_HTTPGET=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$key,'Revolut-Api-Version: '.self::VERSION,'Accept: application/json'],CURLOPT_USERAGENT=>'WebNexus-Sandbox-Payment-Details-ReadOnly/1.0']);
        $raw=curl_exec($ch); $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
        if ($raw===false) return ['ok'=>false,'http'=>null,'message'=>'Transport failure; no data changed.'];
        if ($http!==200) return ['ok'=>false,'http'=>$http,'message'=>'Payment-list endpoint returned a non-200 status; no data changed.'];
        $data=json_decode($raw,true);
        // The documented endpoint returns a JSON array, not an object.
        if (!is_array($data) || !array_is_list($data) || count($data)>100) return ['ok'=>false,'http'=>200,'message'=>'Unexpected payment-list response shape.'];
        $items=[];
        foreach ($data as $entry) {
            if (!is_array($entry) || !is_string($entry['state']??null)) return ['ok'=>false,'http'=>200,'message'=>'Invalid payment entry.'];
            if (isset($entry['order_id']) && (!is_string($entry['order_id']) || !hash_equals(strtolower($providerId),strtolower($entry['order_id'])))) return ['ok'=>false,'http'=>200,'message'=>'Payment order ID mismatch.'];
            $state=substr($entry['state'],0,64);
            $reason=is_string($entry['decline_reason']??null)?substr($entry['decline_reason'],0,100):null;
            $amount=is_int($entry['amount']??null)?$entry['amount']:null;
            $currency=is_string($entry['currency']??null)?substr($entry['currency'],0,8):null;
            $items[]=['state'=>$state,'decline_reason'=>$reason,'amount_minor'=>$amount,'currency'=>$currency,
              'created_at'=>is_string($entry['created_at']??null)?substr($entry['created_at'],0,35):null,
              'updated_at'=>is_string($entry['updated_at']??null)?substr($entry['updated_at'],0,35):null];
        }
        return ['ok'=>true,'http'=>200,'payments'=>$items,'message'=>'Payment details retrieved read-only; no local data changed.'];
    }

    public static function keyConfigured(): bool {
        return self::secret() !== null;
    }
    public static function probe(): array {
        $key = self::secret();
        if ($key === null) return ['ok'=>false,'status'=>null,'message'=>'Sandbox key not configured in server environment or private storage.'];
        if (!function_exists('curl_init')) return ['ok'=>false,'status'=>null,'message'=>'PHP cURL extension unavailable.'];
        $url = self::BASE.'/api/orders?limit=1';
        $ch = curl_init($url);
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPGET=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>12,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.trim($key),'Revolut-Api-Version: '.self::VERSION,'Accept: application/json'],CURLOPT_USERAGENT=>'WebNexus-Revolut-Sandbox-Diagnostic/1.0']);
        $body = curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$err=curl_error($ch);curl_close($ch);
        // Never expose response body: it may contain customer/order data.
        if ($body === false) return ['ok'=>false,'status'=>null,'message'=>'Transport error; check outbound HTTPS and server TLS.'];
        if ($code >= 200 && $code < 300) return ['ok'=>true,'status'=>$code,'message'=>'Sandbox Merchant API authenticated read-only request succeeded.'];
        $message = match($code){401=>'Sandbox authentication rejected.',403=>'Sandbox permissions denied.',404=>'Endpoint unavailable for this API configuration.',429=>'Rate limited by provider.',default=>'Provider returned a non-success HTTP status.'};
        return ['ok'=>false,'status'=>$code,'message'=>$message];
    }
    /** Candidate credential is isolated from the active Merchant API credential. */
    private static function candidateSecret(): ?string {
        $portalRoot = realpath(dirname(__DIR__));
        if ($portalRoot === false) return null;
        $publicHtml = dirname($portalRoot);
        if (basename($publicHtml) !== 'public_html') return null;
        $privateDir = dirname($publicHtml).'/webnexus_private/revolut';
        $resolvedDir = realpath($privateDir);
        $resolved = realpath($privateDir.'/sandbox-candidate-secret.php');
        if ($resolvedDir === false || $resolved === false || dirname($resolved) !== $resolvedDir || !is_file($resolved)) return null;
        $config = require $resolved;
        $key = is_array($config) ? ($config['sandbox_secret_key'] ?? null) : null;
        return is_string($key) && strlen(trim($key)) >= 16 ? trim($key) : null;
    }

    public static function candidateConfigured(): bool { return self::candidateSecret() !== null; }

    /** Stage 3F.2B: candidate-only authentication probe. Never returns provider payload. */
    public static function probeCandidate(): array {
        $key = self::candidateSecret();
        if ($key === null) return ['ok'=>false,'status'=>null,'message'=>'Candidate key unavailable.'];
        if (!function_exists('curl_init')) return ['ok'=>false,'status'=>null,'message'=>'PHP cURL unavailable.'];
        $ch = curl_init(self::BASE.'/api/orders?limit=1');
        curl_setopt_array($ch, [
            CURLOPT_HTTPGET=>true, CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>12,
            CURLOPT_FOLLOWLOCATION=>false, CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$key,'Revolut-Api-Version: '.self::VERSION,'Accept: application/json'],
            CURLOPT_USERAGENT=>'WebNexus-Revolut-Candidate-Probe/1.0',
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($body === false) return ['ok'=>false,'status'=>null,'message'=>'Transport failure; no changes made.'];
        if ($status === 200) return ['ok'=>true,'status'=>200,'message'=>'Candidate Sandbox Merchant API authentication succeeded. This does not establish an account match.'];
        $message = match($status) {
            401 => 'Candidate authentication rejected.',
            403 => 'Candidate permissions denied.',
            404 => 'Candidate endpoint unavailable.',
            429 => 'Candidate request rate-limited.',
            default => 'Candidate probe returned a non-success HTTP status.',
        };
        return ['ok'=>false,'status'=>$status?:null,'message'=>$message];
    }



    /** Read-only access test against an existing provider order; never reveals response bodies. */
    public static function compareCandidateAccess(string $providerId): array {
        if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', $providerId))
            return ['status'=>null,'result'=>'HOLD','message'=>'Invalid stored provider order ID.'];
        $key = self::candidateSecret();
        if ($key === null || !function_exists('curl_init'))
            return ['status'=>null,'result'=>'HOLD','message'=>'Candidate credential or cURL unavailable.'];
        $ch = curl_init(self::BASE.'/api/orders/'.$providerId);
        curl_setopt_array($ch,[CURLOPT_HTTPGET=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$key,'Revolut-Api-Version: '.self::VERSION,'Accept: application/json'],CURLOPT_USERAGENT=>'WebNexus-Revolut-Sandbox-Candidate-ReadOnly/1.0']);
        $raw = curl_exec($ch); $status = (int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
        if ($raw === false) return ['status'=>null,'result'=>'HOLD','message'=>'Transport failure. No changes made.'];
        if ($status !== 200) return ['status'=>$status,'result'=>'NOT VERIFIED','message'=>'Candidate key did not retrieve the saved order. This alone does not establish account identity.'];
        $data = json_decode($raw,true);
        if (!is_array($data) || !is_string($data['id']??null) || !hash_equals(strtolower($providerId),strtolower($data['id'])))
            return ['status'=>$status,'result'=>'HOLD','message'=>'Unexpected provider response. No account match inferred.'];
        return ['status'=>200,'result'=>'ORDER ACCESS VERIFIED','message'=>'Candidate key can read the existing Sandbox order. Account ownership is not independently certified.'];
    }

    /** Stage 3F.2C: candidate-only webhook discovery, GET only; no webhook creation. */
    public static function listCandidateWebhooks(): array {
        $key = self::candidateSecret();
        if ($key === null || !function_exists('curl_init')) return ['ok'=>false,'status'=>null,'count'=>null,'message'=>'Candidate key or PHP cURL unavailable.'];
        $ch = curl_init(self::BASE.'/api/webhooks');
        curl_setopt_array($ch, [
            CURLOPT_HTTPGET=>true, CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>15,
            CURLOPT_FOLLOWLOCATION=>false, CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$key,'Revolut-Api-Version: '.self::VERSION,'Accept: application/json'],
            CURLOPT_USERAGENT=>'WebNexus-Revolut-Candidate-Webhook-Discovery/1.0',
        ]);
        $body=curl_exec($ch);
        $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($body===false) return ['ok'=>false,'status'=>null,'count'=>null,'message'=>'Transport failure. No changes made.'];
        if ($status!==200) {
            $message=match($status) {
                401=>'Candidate authentication rejected.',
                403=>'Webhook read permission denied.',
                404=>'Webhook endpoint not available for this API configuration.',
                429=>'Rate limited by Revolut.',
                default=>'Webhook discovery returned a non-success status.',
            };
            return ['ok'=>false,'status'=>$status?:null,'count'=>null,'message'=>$message];
        }
        $decoded=json_decode($body,true);
        // Provider list formats may vary. Only a recognized list can be counted.
        $list=null;
        if (is_array($decoded) && array_is_list($decoded)) $list=$decoded;
        elseif (is_array($decoded) && isset($decoded['webhooks']) && is_array($decoded['webhooks']) && array_is_list($decoded['webhooks'])) $list=$decoded['webhooks'];
        if ($list===null) return ['ok'=>false,'status'=>200,'count'=>null,'message'=>'Authenticated, but response format is not recognized. No account or webhook configuration inferred.'];
        foreach ($list as $entry) if (!is_array($entry)) return ['ok'=>false,'status'=>200,'count'=>null,'message'=>'Unexpected webhook list item. No details displayed.'];
        return ['ok'=>true,'status'=>200,'count'=>count($list),'message'=>'Candidate webhook list retrieved. URLs, signing secrets and response payloads are not displayed or stored.'];
    }

    /** R2E: Active Sandbox webhook inventory, read-only. No provider details returned. */
    public static function listActiveWebhooks(): array {
        $key = self::secret();
        if ($key === null || !function_exists('curl_init'))
            return ['ok'=>false,'status'=>null,'count'=>null,'message'=>'Active Sandbox key or PHP cURL unavailable.'];
        $ch = curl_init(self::BASE.'/api/webhooks');
        curl_setopt_array($ch, [
            CURLOPT_HTTPGET=>true, CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>15,
            CURLOPT_FOLLOWLOCATION=>false, CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$key,'Revolut-Api-Version: '.self::VERSION,'Accept: application/json'],
            CURLOPT_USERAGENT=>'WebNexus-R2E-Active-Sandbox-Webhook-Inventory/1.0',
        ]);
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false) return ['ok'=>false,'status'=>null,'count'=>null,'message'=>'Transport failure; no changes made.'];
        if ($status !== 200) {
            $message = match($status) {
                401=>'Active Sandbox authentication rejected.',
                403=>'Webhook read permission denied.',
                404=>'Webhook inventory endpoint unavailable.',
                429=>'Rate limited by provider.',
                default=>'Webhook inventory returned a non-success HTTP status.',
            };
            return ['ok'=>false,'status'=>$status?:null,'count'=>null,'message'=>$message];
        }
        $decoded = json_decode($raw, true);
        $list = null;
        if (is_array($decoded) && array_is_list($decoded)) $list=$decoded;
        elseif (is_array($decoded) && isset($decoded['webhooks']) && is_array($decoded['webhooks']) && array_is_list($decoded['webhooks'])) $list=$decoded['webhooks'];
        if ($list === null) return ['ok'=>false,'status'=>200,'count'=>null,'message'=>'Authenticated, but inventory response format unrecognized.'];
        foreach ($list as $item) if (!is_array($item)) return ['ok'=>false,'status'=>200,'count'=>null,'message'=>'Unexpected inventory response item.'];
        return ['ok'=>true,'status'=>200,'count'=>count($list),'message'=>'Active Sandbox webhook inventory retrieved. Read access verified; write permissions NOT tested.'];
    }

}

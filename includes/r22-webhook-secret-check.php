<?php
declare(strict_types=1);

final class WnR22WebhookSecretCheck
{
    public const URL = 'https://portal.webnexus.gr/api/v1/revolut/production-webhook.php';

    /** Returns only fixed status codes, never provider data or credential fingerprints. */
    public static function compare(array $response, ?string $localSecret, ?callable $retrieve = null): string
    {
        if ($localSecret === null || strlen($localSecret) < 16) return 'local_secret_missing';
        if (($response['ok'] ?? false) !== true || ($response['http'] ?? null) !== 200) return 'provider_read_failed';
        $data = $response['data'] ?? null;
        if (!is_array($data)) return 'inventory_invalid';
        $hooks = array_is_list($data) ? $data : ($data['webhooks'] ?? null);
        if (!is_array($hooks) || !array_is_list($hooks)) return 'inventory_invalid';
        $matches = [];
        foreach ($hooks as $hook) {
            if (!is_array($hook) || !is_string($hook['url'] ?? null)) return 'inventory_invalid';
            if ($hook['url'] === self::URL) $matches[] = $hook;
        }
        if (count($matches) === 0) return 'endpoint_missing';
        if (count($matches) !== 1) return 'endpoint_ambiguous';
        $hook = $matches[0];
        $events = $hook['events'] ?? null;
        if (!is_array($events) || !array_is_list($events) || !in_array('ORDER_COMPLETED', $events, true)) return 'completion_event_missing';
        $remoteSecret = $hook['signing_secret'] ?? null;
        if ((!is_string($remoteSecret) || strlen($remoteSecret) < 16) && $retrieve !== null) {
            $id = $hook['id'] ?? null;
            if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{1,190}$/D', $id)) return 'webhook_id_invalid';
            $detail = $retrieve($id);
            if (!is_array($detail) || ($detail['ok'] ?? false) !== true || ($detail['http'] ?? null) !== 200) return 'provider_detail_failed';
            $hook = $detail['data'] ?? null;
            if (!is_array($hook) || ($hook['id'] ?? null) !== $id || ($hook['url'] ?? null) !== self::URL) return 'provider_detail_mismatch';
            $events = $hook['events'] ?? null;
            if (!is_array($events) || !array_is_list($events) || !in_array('ORDER_COMPLETED', $events, true)) return 'completion_event_missing';
            $remoteSecret = $hook['signing_secret'] ?? null;
        }
        if (!is_string($remoteSecret) || strlen($remoteSecret) < 16) return 'provider_secret_unavailable';
        return hash_equals($remoteSecret, $localSecret) ? 'match' : 'mismatch';
    }
}

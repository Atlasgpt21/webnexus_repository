<?php
declare(strict_types=1);
/** Pure, fail-closed checks for a future Revolut Production checkout. No provider writes. */
final class WnR22ProductionCheckoutPolicy {
    public static function validCheckoutUrl(mixed $url): bool {
        return is_string($url) && strlen($url)<=2048 && filter_var($url,FILTER_VALIDATE_URL)!==false
            && strtolower((string)parse_url($url,PHP_URL_SCHEME))==='https'
            && in_array(strtolower((string)parse_url($url,PHP_URL_HOST)),['checkout.revolut.com','merchant.revolut.com'],true);
    }
    public static function amountMinor(string $value): ?int {
        if (!preg_match('/^(0|[1-9][0-9]{0,7})\.[0-9]{2}$/D', $value)) return null;
        [$whole,$fraction] = explode('.', $value, 2);
        $minor = ((int)$whole * 100) + (int)$fraction;
        return $minor > 0 && $minor <= 999999999 ? $minor : null;
    }
    public static function validate(array $order, int $ownerId): array {
        if ($ownerId < 1 || !isset($order['id'], $order['user_id'], $order['total'], $order['currency'], $order['payment_status'])) return ['ok'=>false,'reason'=>'incomplete_order'];
        if ((int)$order['id'] < 1 || (int)$order['user_id'] !== $ownerId) return ['ok'=>false,'reason'=>'wrong_owner'];
        if (strtoupper((string)$order['currency']) !== 'EUR') return ['ok'=>false,'reason'=>'unsupported_currency'];
        if ((string)$order['payment_status'] === 'paid') return ['ok'=>false,'reason'=>'already_paid'];
        if ((string)$order['payment_status'] !== 'unpaid' && (string)$order['payment_status'] !== 'pending') return ['ok'=>false,'reason'=>'payment_state_not_eligible'];
        $amount=self::amountMinor((string)$order['total']);
        if ($amount === null) return ['ok'=>false,'reason'=>'invalid_amount'];
        return ['ok'=>true,'amount_minor'=>$amount,'currency'=>'EUR','order_id'=>(int)$order['id']];
    }
    public static function productionEnabled(): bool {
        return getenv('WN_R22_PRODUCTION_ENABLED') === 'yes';
    }
}

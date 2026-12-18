<?php
declare(strict_types=1);
require_once __DIR__.'/r22-shared-runtime.php';
/** Explicitly authorised single-order live card checkout pilot (EUR 1.00). */
final class WnR22Pilot17Activation {
    public static function orderId(): ?int {
        $value=getenv('WN_R22_PILOT_ORDER_ID');
        if (!is_string($value) || !preg_match('/^[1-9][0-9]{0,14}$/D',$value)) return null;
        $id=(int)$value;
        // Existing orders 1-5 predate the pilot; order 5 is not yet due.
        return $id <= 5 ? null : $id;
    }
    public static function requested(): bool {
        return getenv('WN_R22_PILOT_APPROVED') === 'yes';
    }
    public static function enabled(): bool {
        return self::requested() && self::orderId() !== null
            && getenv('WN_R22_PRODUCTION_ENABLED') !== 'yes'
            && getenv('WN_R22_GENERAL_CHECKOUT_ENABLED') !== 'yes'
            && getenv('WN_R22_LIVE_REFUNDS_ENABLED') !== 'yes';
    }
    public static function allows(int $orderId,int $amountMinor): bool {
        return self::enabled() && $orderId === self::orderId() && $amountMinor === 100;
    }
}

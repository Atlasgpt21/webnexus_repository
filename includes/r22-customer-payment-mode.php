<?php
declare(strict_types=1);

final class WnR22CustomerPaymentMode
{
    public static function resolve(string $host): string
    {
        return match (strtolower($host)) {
            'portal.webnexus.gr' => 'production',
            'staging-portal.webnexus.gr' => 'sandbox',
            default => 'unavailable',
        };
    }
}

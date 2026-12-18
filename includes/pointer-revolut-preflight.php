<?php
declare(strict_types=1);
require_once __DIR__.'/pointer-store.php';
require_once __DIR__.'/pointer-checkout-settings.php';
require_once __DIR__.'/r22-revolut-checkout.php';

final class WnPointerRevolutPreflight {
    public static function inspect(PDO $pdo): array {
        $checks=[];
        $run=static function(string $label,callable $check) use (&$checks): void {
            try {
                $checks[]=['label'=>$label,'ok'=>$check()===true];
            } catch (Throwable $e) {
                error_log('Pointer/Revolut preflight '.$label.': '.get_class($e));
                $checks[]=['label'=>$label,'ok'=>false];
            }
        };
        $run('Pointer order and notification storage',static function() use ($pdo): bool {
            wn_pointer_store_assert_storage($pdo); return true;
        });
        $run('Seller details configured',static function() use ($pdo): bool {
            WnPointerCheckoutSettings::seller($pdo); return true;
        });
        $run('Bank instructions configured',static function() use ($pdo): bool {
            WnPointerCheckoutSettings::bank($pdo); return true;
        });
        $run('Domain nameservers configured',static function() use ($pdo): bool {
            WnPointerCheckoutSettings::nameservers($pdo); return true;
        });
        $run('Pointer credentials configured',static fn(): bool =>
            provider_get($pdo,'pointer','username')!=='' && provider_get($pdo,'pointer','password')!=='');
        $run('Revolut production credential configured',static fn(): bool => WnR22ProductionClient::configured());
        $run('Revolut storage and live gateway',static fn(): bool => WnR22ProductionStorage::inspect($pdo)['ok']);
        $run('Revolut checkout gate',static fn(): bool => WnR22RevolutCheckout::gate($pdo));
        $run('Revolut reconciliation flags',static fn(): bool => WnR2H54SettlementCoordinator::reconciliationExecutionEnabled());
        $run('SMTP info mailbox configured',static function() use ($pdo): bool {
            $cfg=wn_mail_cfg($pdo,'info');
            return filter_var((string)($cfg['username']??''),FILTER_VALIDATE_EMAIL)!==false
                && !empty($cfg['smtp_host']) && !empty($cfg['password']);
        });
        return $checks;
    }
}

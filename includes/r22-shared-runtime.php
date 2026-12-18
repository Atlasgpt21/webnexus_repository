<?php
declare(strict_types=1);

final class WnR22SharedRuntime {
    public const VERSION = 'database-v2';
    private static bool $storageHealthy = false;
    private static bool $enabled = false;
    private const FLAGS = [
        'WN_R22_PRODUCTION_ENABLED',
        'WN_R22_GENERAL_CHECKOUT_ENABLED',
        'WN_REVOLUT_CHECKOUT_SETTLEMENT_ENABLED',
        'WN_REVOLUT_SETTLEMENT_APPROVED',
        'WN_REVOLUT_RECONCILIATION_ENABLED',
    ];
    public static function initialize(): void {
        $pdo=$GLOBALS['pdo']??null;
        try {
            if (!$pdo instanceof PDO) throw new RuntimeException('Runtime database unavailable.');
            $q=$pdo->prepare("SELECT setting_value,is_secret FROM provider_settings WHERE provider=? AND setting_key=? LIMIT 2");
            $q->execute(['revolut_runtime','checkout_activation']);
            $rows=$q->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows)>1) throw new RuntimeException('Duplicate runtime setting.');
            if ($rows!==[] && ((int)$rows[0]['is_secret']!==0 || !in_array($rows[0]['setting_value'],['enabled','disabled'],true))) {
                throw new RuntimeException('Invalid runtime setting.');
            }
            self::$enabled=$rows!==[] && $rows[0]['setting_value']==='enabled';
            self::$storageHealthy=true;
        } catch (Throwable $e) {
            self::$enabled=false;
            self::$storageHealthy=false;
            error_log('WN Revolut runtime configuration unavailable: '.get_class($e));
        }
        foreach (self::FLAGS as $flag) {
            if (!putenv($flag.'='.(self::$enabled?'yes':'no'))) {
                throw new RuntimeException('Unable to configure Revolut runtime.');
            }
        }
        foreach (['WN_R22_PILOT_APPROVED','WN_R22_LIVE_REFUNDS_ENABLED'] as $flag) {
            if (!putenv($flag.'=no')) throw new RuntimeException('Unable to configure Revolut runtime.');
        }
    }
    public static function storageHealthy(): bool { return self::$storageHealthy; }
    public static function enabled(): bool { return self::$storageHealthy && self::$enabled; }
    public static function fingerprint(): string {
        $values=['runtime='.self::VERSION,'storage='.(self::$storageHealthy?'ok':'error')];
        foreach (array_merge(self::FLAGS,['WN_R22_PILOT_APPROVED','WN_R22_LIVE_REFUNDS_ENABLED']) as $flag) {
            $values[]=$flag.'='.(getenv($flag)==='yes'?'yes':'no');
        }
        return hash('sha256',implode('|',$values));
    }
}
WnR22SharedRuntime::initialize();

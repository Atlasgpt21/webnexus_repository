<?php
declare(strict_types=1);

/** Read-only prerequisites shared by checkout and atomic checkout settlement. */
final class WnR22ProductionStorage
{
    private const COLUMNS = [
        'orders' => ['id','user_id','total','currency','status','payment_status','provisioning_status','order_source'],
        'order_items' => ['id','order_id','item_type','description','reference','quantity','unit_gross','unit_net','vat_pct','vat_amount','hosting_package_id','billing_type','billing_interval_months'],
        'wn_live_order_authorizations' => ['order_id','order_hash','authorization_type','authorized_by','reason','authorized_at'],
        'payments' => ['id','order_id','user_id','gateway','gateway_reference','amount','fee_amount','currency','status','mode','paid_at'],
        'payment_gateways' => ['gateway','enabled','mode'],
        'wn_revolut_checkout_attempts' => ['id','order_id','user_id','attempt_key','amount_minor','currency','provider_order_id','checkout_url','status','created_at','updated_at'],
        'wn_revolut_production_transactions' => ['id','provider','environment','provider_order_id','webnexus_order_id','amount_minor','currency','merchant_reference','state'],
        'wn_revolut_production_settlement_audit' => ['id','transaction_id','event_type','reason_code','evidence_sha256'],
    ];
    private const UNIQUE_KEYS = [
        'orders' => [['id']],
        'order_items' => [['id']],
        'wn_live_order_authorizations' => [['order_id']],
        'payments' => [['id'],['gateway','gateway_reference']],
        'payment_gateways' => [['gateway']],
        'wn_revolut_checkout_attempts' => [['id'],['attempt_key'],['provider_order_id']],
        'wn_revolut_production_transactions' => [['id'],['provider','environment','provider_order_id']],
        'wn_revolut_production_settlement_audit' => [['id']],
    ];

    public static function hasUniqueIndex(array $rows, array $columns): bool
    {
        $groups = [];
        foreach ($rows as $row) {
            $name = (string)$row['INDEX_NAME'];
            if ((int)$row['NON_UNIQUE'] !== 0 || !array_key_exists('SUB_PART', $row) ||
                $row['SUB_PART'] !== null || !is_string($row['COLUMN_NAME'] ?? null)) {
                $groups[$name]['invalid'] = true;
                continue;
            }
            $groups[$name]['columns'][(int)$row['SEQ_IN_INDEX']] = $row['COLUMN_NAME'];
        }
        foreach ($groups as $group) {
            if (!empty($group['invalid'])) continue;
            $parts = $group['columns'] ?? [];
            ksort($parts);
            if (array_values($parts) === $columns) return true;
        }
        return false;
    }

    public static function inspect(PDO $pdo): array
    {
        $checks = [];
        try {
            $tables = array_keys(self::COLUMNS);
            $placeholders = implode(',', array_fill(0, count($tables), '?'));
            $q = $pdo->prepare('SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('.$placeholders.')');
            $q->execute($tables);
            $engines = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) $engines[$row['TABLE_NAME']] = $row['ENGINE'];

            $q = $pdo->prepare('SELECT TABLE_NAME,COLUMN_NAME,DATA_TYPE,CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('.$placeholders.')');
            $q->execute($tables);
            $columns = [];
            $columnMetadata = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $columns[$row['TABLE_NAME']][] = $row['COLUMN_NAME'];
                $columnMetadata[$row['TABLE_NAME']][$row['COLUMN_NAME']] = $row;
            }

            $q = $pdo->prepare('SELECT TABLE_NAME,INDEX_NAME,SEQ_IN_INDEX,COLUMN_NAME,NON_UNIQUE,SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('.$placeholders.') ORDER BY TABLE_NAME,INDEX_NAME,SEQ_IN_INDEX');
            $q->execute($tables);
            $indexes = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) $indexes[$row['TABLE_NAME']][] = $row;

            foreach (self::COLUMNS as $table => $required) {
                $checks[] = ['label'=>$table.' / InnoDB', 'ok'=>strcasecmp((string)($engines[$table] ?? ''), 'InnoDB') === 0];
                $checks[] = ['label'=>$table.' / required columns', 'ok'=>array_diff($required, $columns[$table] ?? []) === []];
                foreach (self::UNIQUE_KEYS[$table] as $key) {
                    $checks[] = ['label'=>$table.' / UNIQUE ('.implode(', ', $key).')',
                        'ok'=>self::hasUniqueIndex($indexes[$table] ?? [], $key)];
                }
            }
            $checkoutUrl = $columnMetadata['wn_revolut_checkout_attempts']['checkout_url'] ?? [];
            $checks[] = ['label'=>'Checkout URL / storage capacity', 'ok'=>strtolower((string)($checkoutUrl['DATA_TYPE'] ?? '')) === 'varchar'
                && (int)($checkoutUrl['CHARACTER_MAXIMUM_LENGTH'] ?? 0) >= 2048];
            $q = $pdo->prepare('SELECT enabled,mode FROM payment_gateways WHERE gateway=?');
            $q->execute(['revolut']);
            $gateways = $q->fetchAll(PDO::FETCH_ASSOC);
            $checks[] = ['label'=>'Revolut gateway / enabled + live', 'ok'=>count($gateways) === 1 &&
                (int)$gateways[0]['enabled'] === 1 && $gateways[0]['mode'] === 'live'];
        } catch (Throwable $e) {
            error_log('WN production storage preflight failed: '.get_class($e));
            $checks[] = ['label'=>'Storage metadata readable', 'ok'=>false];
        }
        return ['ok'=>$checks !== [] && !in_array(false, array_column($checks, 'ok'), true), 'checks'=>$checks];
    }
}

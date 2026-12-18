<?php
declare(strict_types=1);

final class WnTestCleanup {
    public const CLEAR_TABLES = [
        'customer_auth_tokens','customer_profiles','domains','domain_registration_snapshots','domain_watchlist',
        'financial_transactions','hpf_provisioning_events','invoices','invoice_items',
        'iphost_contact_attempt_ledger','iphost_contact_drafts','iphost_contact_dry_runs',
        'iphost_contact_engine_events','iphost_contact_engine_jobs','iphost_contact_queue_locked',
        'iphost_contact_review_audit','iphost_contact_worker_attempts','iphost_mock_events','iphost_mock_jobs',
        'iphost_order_binding_audit','iphost_order_check_history','iphost_order_tracking','notifications',
        'orders','order_items','payments','pointer_contact_executions','provisioning_jobs',
        'quotes','quote_events','quote_items','recovery_codes','services','tickets',
        'user_security','user_sessions','wn_bank_transfer_orders','wn_customer_billing_preferences',
        'wn_customer_iphost_fields','wn_customer_regions','wn_domain_execution_registry',
        'wn_domain_reconciliation_events','wn_iphost_auto_contacts','wn_iphost_contact_live_attempts',
        'wn_iphost_contact_live_attempts_archive','wn_iphost_customer_contact_drafts',
        'wn_iphost_domain_create_outcomes','wn_manual_invoicing','wn_order_legal_acceptances',
        'wn_paypal_webhook_events','wn_provisioning_authorizations','wn_r22_reconciliation_audit',
        'wn_r22_refund_requests','wn_r22_statement_batches','wn_r22_statement_rows',
        'wn_reset_archived_live_payments','wn_revolut_checkout_attempts','wn_revolut_payment_intents',
        'wn_revolut_production_settlement_audit','wn_revolut_production_transactions',
        'wn_revolut_sandbox_payment_attempts','wn_revolut_sandbox_settlement_ledger',
        'wn_revolut_webhook_events','wn_store_checkout_details',
    ];
    public const PRESERVE_TABLES = [
        'audit_log','automation_runs','domain_pricing','domain_pricing_core_overrides','domain_pricing_rules',
        'hosting_packages','hpf_clubs','hpf_club_modules','hpf_club_sports','hpf_club_sport_media',
        'hpf_engine_jobs','hpf_site_content','hpf_site_news','hpf_site_settings','hpf_site_sponsors',
        'hpf_sports_catalog','mail_accounts','payment_gateways','portal_notifications',
        'provider_price_changes','provider_settings','provider_sync_state','public_api_rate_limits',
        'wn_monitored_domains',
    ];
    private const CLIENT_TABLES = [
        'customer_auth_tokens','customer_profiles','recovery_codes','user_security','user_sessions',
        'wn_customer_billing_preferences','wn_customer_iphost_fields','wn_customer_regions',
    ];
    public static function identifier(string $name): string {
        return '`'.str_replace('`','``',$name).'`';
    }
    public static function fingerprint(array $rows): string {
        $hashes=[];
        foreach ($rows as $row) {
            ksort($row);
            $hashes[]=hash('sha256',serialize($row));
        }
        sort($hashes,SORT_STRING);
        return hash('sha256',serialize($hashes));
    }
    public static function deletionOrder(array $tables, array $foreignKeys): array {
        $remaining=array_fill_keys($tables,true); $order=[];
        while ($remaining) {
            $progress=false;
            foreach (array_keys($remaining) as $table) {
                $hasChild=false;
                foreach ($foreignKeys as $fk) {
                    if ($fk['REFERENCED_TABLE_NAME']===$table && isset($remaining[$fk['TABLE_NAME']])) {
                        $hasChild=true; break;
                    }
                }
                if ($hasChild) continue;
                $order[]=$table; unset($remaining[$table]); $progress=true;
            }
            if (!$progress) throw new RuntimeException('HOLD: cyclic foreign keys require individual review.');
        }
        return $order;
    }
    public static function inspect(PDO $db, int $adminId, bool $lock=false): array {
        if ($db->query('SELECT DATABASE()')->fetchColumn()!=='u186672242_webnexusportal') {
            throw new RuntimeException('HOLD: unexpected database.');
        }
        if ($lock && !$db->inTransaction()) throw new RuntimeException('HOLD: transaction required.');
        $tables=$db->query("SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_ASSOC);
        $columns=$db->query('SELECT TABLE_NAME,COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME,ORDINAL_POSITION')->fetchAll(PDO::FETCH_ASSOC);
        $foreignKeys=$db->query('SELECT TABLE_SCHEMA,TABLE_NAME,COLUMN_NAME,REFERENCED_TABLE_SCHEMA,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE (TABLE_SCHEMA=DATABASE() OR REFERENCED_TABLE_SCHEMA=DATABASE()) AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_SCHEMA,TABLE_NAME,CONSTRAINT_NAME,ORDINAL_POSITION')->fetchAll(PDO::FETCH_ASSOC);
        $triggers=$db->query('SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()')->fetchAll(PDO::FETCH_ASSOC);
        if ($triggers) throw new RuntimeException('HOLD: database triggers require review before cleanup.');
        $expected=array_merge(self::CLEAR_TABLES,self::PRESERVE_TABLES,['users']);
        $actual=array_column($tables,'TABLE_NAME');
        if (array_diff($expected,$actual) || array_diff($actual,$expected)) {
            throw new RuntimeException('HOLD: table list differs from the reviewed 89-table inventory.');
        }
        $fieldMap=[];
        foreach ($columns as $column) $fieldMap[$column['TABLE_NAME']][]=$column['COLUMN_NAME'];
        $contents=[]; $hashes=[];
        foreach ($tables as $table) {
            $name=$table['TABLE_NAME'];
            if (strtoupper((string)$table['ENGINE'])!=='INNODB') {
                throw new RuntimeException('HOLD: non-InnoDB table '.$name);
            }
            $rows=$db->query('SELECT * FROM '.self::identifier($name).' LIMIT 5001'.($lock?' FOR UPDATE':''))->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows)>5000) throw new RuntimeException('HOLD: table exceeds reviewed size limit: '.$name);
            $contents[$name]=$rows;
            $hashes[$name]=self::fingerprint($rows);
        }
        $clients=[]; $adminFound=false;
        foreach ($contents['users'] as $user) {
            if ($user['role']==='client') $clients[(string)$user['id']]=true;
            if ((int)$user['id']===$adminId && $user['role']==='admin' && $user['status']==='active') $adminFound=true;
        }
        if (!$adminFound) throw new RuntimeException('HOLD: active administrator missing.');
        $counts=[]; $preserved=[];
        foreach ($contents as $name=>$rows) {
            if ($name==='users') {
                $counts[$name]=count($clients);
                $preserved[$name]=self::fingerprint(array_values(array_filter($rows,static fn($r)=>$r['role']!=='client')));
            } elseif (in_array($name,self::CLIENT_TABLES,true)) {
                if (!in_array('user_id',$fieldMap[$name],true)) throw new RuntimeException('HOLD: missing user ownership column.');
                $selected=array_values(array_filter($rows,static fn($r)=>isset($clients[(string)$r['user_id']])));
                $counts[$name]=count($selected);
                $preserved[$name]=self::fingerprint(array_values(array_filter($rows,static fn($r)=>!isset($clients[(string)$r['user_id']]))));
            } elseif (in_array($name,self::CLEAR_TABLES,true)) {
                $counts[$name]=count($rows);
            } else {
                $preserved[$name]=$hashes[$name];
            }
        }
        foreach ($foreignKeys as $fk) {
            if ($fk['TABLE_SCHEMA']!=='u186672242_webnexusportal' || $fk['REFERENCED_TABLE_SCHEMA']!=='u186672242_webnexusportal') {
                throw new RuntimeException('HOLD: cross-schema foreign key.');
            }
            if (isset($counts[$fk['REFERENCED_TABLE_NAME']]) && !isset($counts[$fk['TABLE_NAME']]) && count($contents[$fk['TABLE_NAME']])>0) {
                throw new RuntimeException('HOLD: preserved foreign-key child '.$fk['TABLE_NAME']);
            }
        }
        $order=self::deletionOrder(array_keys($counts),$foreignKeys);
        // Client-scoped deletes must run before users, even without declared foreign keys.
        $order=array_values(array_diff($order,['users'])); $order[]='users';
        foreach ($foreignKeys as $fk) {
            if ($fk['TABLE_NAME']==='users' && isset($counts[$fk['REFERENCED_TABLE_NAME']])) {
                throw new RuntimeException('HOLD: users has a foreign key into cleanup targets.');
            }
        }
        $previewHashes=$hashes;
        // Authentication updates the current admin session before each request.
        $sessionRows=$contents['user_sessions'];
        foreach ($sessionRows as &$sessionRow) {
            if ((int)$sessionRow['user_id']===$adminId) unset($sessionRow['last_seen_at']);
        }
        unset($sessionRow);
        $previewHashes['user_sessions']=self::fingerprint($sessionRows);
        return [
            'digest'=>hash('sha256',serialize([$columns,$foreignKeys,$previewHashes])),
            'counts'=>$counts,'preserved'=>$preserved,'order'=>$order,
        ];
    }
    public static function execute(PDO $db,int $adminId,string $expectedDigest,bool $rehearsal=false): array {
        if ($db->inTransaction()) throw new RuntimeException('HOLD: unexpected existing transaction.');
        $db->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
        $db->beginTransaction();
        try {
            $before=self::inspect($db,$adminId,true);
            if (!hash_equals($expectedDigest,$before['digest'])) throw new RuntimeException('HOLD: data changed; create a new preview.');
            foreach ($before['order'] as $table) {
                if ($table==='users') {
                    $sql="DELETE FROM `users` WHERE role='client'";
                } elseif (in_array($table,self::CLIENT_TABLES,true)) {
                    $sql='DELETE t FROM '.self::identifier($table)." t JOIN users u ON u.id=t.user_id WHERE u.role='client'";
                } else {
                    $sql='DELETE FROM '.self::identifier($table);
                }
                if ($db->exec($sql)!==$before['counts'][$table]) throw new RuntimeException('HOLD: unexpected deletion count for '.$table);
            }
            $after=self::inspect($db,$adminId,true);
            if (array_sum($after['counts'])!==0 || $before['preserved']!==$after['preserved']) {
                throw new RuntimeException('HOLD: post-cleanup invariants failed.');
            }
            // The shared audit helper intentionally swallows failures; this operation must not.
            $audit=$db->prepare('INSERT INTO audit_log(user_id,event,ip,meta,created_at) VALUES(?,?,?,?,NOW())');
            $audit->execute([$adminId,'test_data.scoped_cleanup',client_ip(),json_encode(['preview'=>$expectedDigest,'deleted'=>$before['counts']],JSON_THROW_ON_ERROR)]);
            if ($audit->rowCount()!==1) throw new RuntimeException('HOLD: mandatory audit failed.');
            if ($rehearsal) {
                $db->rollBack();
                $restored=self::inspect($db,$adminId);
                if (!hash_equals($expectedDigest,$restored['digest'])) {
                    throw new RuntimeException('HOLD: data changed after rollback; create a new preview.');
                }
            } else {
                $db->commit();
            }
            return $before['counts'];
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }
}

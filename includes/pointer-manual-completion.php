<?php
declare(strict_types=1);
require_once __DIR__.'/pointer-manual-paid.php';

final class WnPointerManualCompletion {
    public static function confirm(PDO $pdo,int $adminId,int $itemId,array $input): bool {
        if ($adminId<1 || $itemId<1 || $pdo->inTransaction()) throw new InvalidArgumentException('Invalid confirmation context.');
        foreach (['domain','registered_at','expires_at','evidence'] as $key) {
            if (!is_string($input[$key]??null)) throw new InvalidArgumentException('Λείπουν στοιχεία επιβεβαίωσης.');
        }
        $domain=trim($input['domain']);
        $registered=trim($input['registered_at']);
        $expires=trim($input['expires_at']);
        $evidence=trim($input['evidence']);
        if (!preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/D',$domain)) {
            throw new InvalidArgumentException('Γράψε ακριβώς το domain με πεζά λατινικά.');
        }
        foreach ([$registered,$expires] as $date) {
            $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
            if (!$parsed || $parsed->format('Y-m-d')!==$date) throw new InvalidArgumentException('Μη έγκυρη ημερομηνία.');
        }
        if ($registered>date('Y-m-d') || $expires<=date('Y-m-d') || $expires<=$registered ||
            mb_strlen($evidence,'UTF-8')<20 || mb_strlen($evidence,'UTF-8')>2000 ||
            ($input['checked_pointer']??null)!=='1' || ($input['checked_owner']??null)!=='1') {
            throw new InvalidArgumentException('Έλεγξε τις ημερομηνίες, την τεκμηρίωση και τις επιβεβαιώσεις.');
        }
        foreach (['orders','order_items','domain_registration_snapshots','payments','wn_bank_transfer_credits',
            'wn_revolut_production_transactions','wn_revolut_production_settlement_audit',
            'wn_pointer_manual_orders','wn_iphost_registration_queue','wn_iphost_domain_create_outcomes',
            'domains','provisioning_jobs','notifications','audit_log','users'] as $table) {
            $q=$pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
            $q->execute([$table]);
            if (strcasecmp((string)$q->fetchColumn(),'InnoDB')!==0) throw new RuntimeException('Η αποθήκευση δεν είναι έτοιμη.');
        }
        $q=$pdo->prepare('SELECT INDEX_NAME,SEQ_IN_INDEX,COLUMN_NAME,NON_UNIQUE,SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
        $q->execute(['domains']);
        if (!WnR22ProductionStorage::hasUniqueIndex($q->fetchAll(PDO::FETCH_ASSOC),['domain'])) {
            throw new RuntimeException('Απαιτείται μοναδικό ευρετήριο domain.');
        }
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
        $pdo->beginTransaction();
        try {
            $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND status='active' FOR UPDATE");
            $q->execute([$adminId]);
            if (!$q->fetchColumn()) throw new RuntimeException('Απαιτείται ενεργός διαχειριστής.');
            $q=$pdo->prepare('SELECT order_id FROM wn_pointer_manual_orders WHERE order_item_id=?');
            $q->execute([$itemId]);
            $orderId=(int)$q->fetchColumn();
            if (!$orderId) throw new RuntimeException('Η εγγραφή Pointer δεν βρέθηκε.');
            $q=$pdo->prepare('SELECT id,user_id,order_source,status,payment_status,provisioning_status,total,currency FROM orders WHERE id=? FOR UPDATE');
            $q->execute([$orderId]);
            $order=$q->fetch(PDO::FETCH_ASSOC);
            if (!$order) throw new RuntimeException('Η παραγγελία δεν βρέθηκε.');
            $q=$pdo->prepare('SELECT * FROM wn_pointer_manual_orders WHERE order_item_id=? AND order_id=? FOR UPDATE');
            $q->execute([$itemId,$orderId]);
            $queue=$q->fetch(PDO::FETCH_ASSOC);
            if (!$queue || $queue['domain']!==$domain) throw new RuntimeException('Το domain δεν συμφωνεί με την παραγγελία.');
            if ($queue['state']==='completed') {
                $q=$pdo->prepare('SELECT registered_at,expires_at FROM domains WHERE domain=? AND source_order_item_id=?');
                $q->execute([$domain,$itemId]);
                $existing=$q->fetch(PDO::FETCH_ASSOC);
                if (!$existing || $existing['registered_at']!==$registered || $existing['expires_at']!==$expires ||
                    $queue['evidence']!==$evidence) throw new RuntimeException('Η υπάρχουσα επιβεβαίωση διαφέρει. Απαιτείται έλεγχος.');
                $pdo->commit();
                return false;
            }
            if ($queue['state']!=='awaiting_purchase') throw new RuntimeException('Η εγγραφή δεν αναμένει αγορά.');
            WnPointerManualPaid::assertPaymentEvidence($pdo,$order);
            $q=$pdo->prepare("SELECT oi.reference,oi.quantity,s.domain,s.registrar_provider,s.registrant_confirmed
                FROM order_items oi JOIN domain_registration_snapshots s ON s.order_item_id=oi.id AND s.order_id=oi.order_id
                WHERE oi.id=? AND oi.order_id=? AND oi.item_type='domain_registration' FOR UPDATE");
            $q->execute([$itemId,$orderId]);
            $snapshot=$q->fetch(PDO::FETCH_ASSOC);
            if (!$snapshot || $snapshot['reference']!==$domain || $snapshot['domain']!==$domain ||
                $snapshot['registrar_provider']!=='pointer' || (int)$snapshot['quantity']!==1 ||
                (int)$snapshot['registrant_confirmed']!==1) throw new RuntimeException('Το snapshot της παραγγελίας δεν συμφωνεί.');
            $q=$pdo->prepare('SELECT id FROM wn_iphost_registration_queue WHERE order_item_id=? OR domain=? LIMIT 1 FOR UPDATE');
            $q->execute([$itemId,$domain]);
            if ($q->fetchColumn()) throw new RuntimeException('Υπάρχει εγγραφή στην ουρά IPHOST. Απαιτείται χωριστός έλεγχος.');
            $q=$pdo->prepare('SELECT id FROM wn_iphost_domain_create_outcomes WHERE order_item_id=? OR domain=? LIMIT 1 FOR UPDATE');
            $q->execute([$itemId,$domain]);
            if ($q->fetchColumn()) throw new RuntimeException('Υπάρχει απόπειρα IPHOST. Απαιτείται χωριστός έλεγχος.');
            $q=$pdo->prepare("SELECT id FROM provisioning_jobs WHERE item_id=? AND mode='live' AND status IN ('queued','running') FOR UPDATE");
            $q->execute([$itemId]);
            if ($q->fetchColumn()) throw new RuntimeException('Υπάρχει ενεργή εργασία παρόχου.');
            $q=$pdo->prepare('SELECT id FROM domains WHERE domain=? OR source_order_item_id=? FOR UPDATE');
            $q->execute([$domain,$itemId]);
            if ($q->fetchColumn()) throw new RuntimeException('Το domain έχει ήδη καταχωριστεί στο portal.');
            $q=$pdo->prepare("INSERT INTO domains(user_id,domain,status,registered_at,expires_at,provider_ref,source_order_item_id) VALUES(?,?,'active',?,?,NULL,?)");
            $q->execute([$order['user_id'],$domain,$registered,$expires,$itemId]);
            $q=$pdo->prepare("UPDATE wn_pointer_manual_orders SET state='completed',completed_at=NOW(),completed_by=?,evidence=? WHERE id=? AND state='awaiting_purchase'");
            $q->execute([$adminId,$evidence,$queue['id']]);
            if ($q->rowCount()!==1) throw new RuntimeException('Η εγγραφή άλλαξε.');
            $q=$pdo->prepare("SELECT COUNT(*) FROM wn_pointer_manual_orders WHERE order_id=? AND state<>'completed'");
            $q->execute([$orderId]);
            if ((int)$q->fetchColumn()===0) {
                $q=$pdo->prepare("UPDATE orders SET status='completed',provisioning_status='provisioned' WHERE id=? AND status='processing' AND payment_status='paid' AND provisioning_status='not_started'");
                $q->execute([$orderId]);
                if ($q->rowCount()!==1) throw new RuntimeException('Η παραγγελία άλλαξε.');
            }
            $q=$pdo->prepare('INSERT INTO notifications(user_id,title,body) VALUES(?,?,?)');
            $q->execute([$order['user_id'],'Επιβεβαίωση κατοχύρωσης domain','Η χειροκίνητη κατοχύρωση του '.$domain.' επιβεβαιώθηκε από διαχειριστή. Λήξη: '.$expires.'.']);
            $q=$pdo->prepare('INSERT INTO audit_log(user_id,event,ip,meta,created_at) VALUES(?,?,?,?,NOW())');
            $q->execute([$adminId,'pointer.registration.manually_confirmed',client_ip(),json_encode(
                ['order_id'=>$orderId,'item_id'=>$itemId,'domain'=>$domain,'source'=>'human_attestation'],
                JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
            $pdo->commit();
            return true;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
}

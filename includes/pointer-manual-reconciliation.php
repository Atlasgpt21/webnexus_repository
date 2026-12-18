<?php
declare(strict_types=1);
require_once __DIR__.'/bank-transfer-confirmation.php';
require_once __DIR__.'/iphost-create-outcome-guard.php';

/**
 * Manual reconciliation for an already registered domain with an uncertain
 * legacy IPHOST attempt. Never contacts a registrar or changes payment records.
 */
final class WnPointerManualReconciliation {
    public static function validate(array $input): array {
        foreach (['domain','registered_at','expires_at','pointer_evidence','iphost_evidence'] as $key) {
            if (!is_string($input[$key] ?? null)) throw new InvalidArgumentException('Λείπουν στοιχεία επιβεβαίωσης.');
        }
        $data = array_map(static fn(string $key): string => trim($input[$key]),
            ['domain','registered_at','expires_at','pointer_evidence','iphost_evidence']);
        [$domain,$registered,$expires,$pointerEvidence,$iphostEvidence] = $data;
        if (!preg_match('/^(?=.{3,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $domain)) {
            throw new InvalidArgumentException('Γράψε ακριβώς το domain με πεζά λατινικά.');
        }
        foreach ([$registered,$expires] as $date) {
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if (!$parsed || $parsed->format('Y-m-d') !== $date) throw new InvalidArgumentException('Μη έγκυρη ημερομηνία.');
        }
        if ($registered > date('Y-m-d') || $expires <= date('Y-m-d') || $expires <= $registered) {
            throw new InvalidArgumentException('Έλεγξε τις πραγματικές ημερομηνίες κατοχύρωσης και λήξης.');
        }
        foreach ([$pointerEvidence,$iphostEvidence] as $evidence) {
            if (mb_strlen($evidence,'UTF-8') < 20 || mb_strlen($evidence,'UTF-8') > 2000) {
                throw new InvalidArgumentException('Κάθε τεκμηρίωση πρέπει να έχει 20–2000 χαρακτήρες.');
            }
        }
        foreach (['checked_pointer','checked_owner','checked_iphost'] as $key) {
            if (($input[$key] ?? null) !== '1') throw new InvalidArgumentException('Απαιτούνται όλες οι επιβεβαιώσεις.');
        }
        return ['domain'=>$domain,'registered_at'=>$registered,'expires_at'=>$expires,
            'pointer_evidence'=>$pointerEvidence,'iphost_evidence'=>$iphostEvidence];
    }

    public static function storageChecks(PDO $pdo): array {
        $checks = array_merge(WnBankTransferConfirmation::storageChecks($pdo), WnIphostCreateOutcomeGuard::storageChecks($pdo));
        foreach (['wn_pointer_manual_reconciliations','wn_iphost_registration_queue','domains','provisioning_jobs','provider_settings'] as $table) {
            $q = $pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
            $q->execute([$table]);
            $checks[] = ['label'=>$table.' / InnoDB','ok'=>strcasecmp((string)$q->fetchColumn(),'InnoDB')===0];
        }
        foreach (['wn_pointer_manual_reconciliations'=>[['order_item_id'],['domain']],
                  'wn_iphost_registration_queue'=>[['order_item_id'],['domain']],
                  'domains'=>[['domain']],
                  'provider_settings'=>[['provider','setting_key']]] as $table=>$keys) {
            $q = $pdo->prepare('SELECT INDEX_NAME,SEQ_IN_INDEX,COLUMN_NAME,NON_UNIQUE,SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
            $q->execute([$table]);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
            foreach ($keys as $key) $checks[] = ['label'=>$table.' / UNIQUE ('.implode(', ', $key).')',
                'ok'=>WnR22ProductionStorage::hasUniqueIndex($rows,$key)];
        }
        return $checks;
    }

    public static function confirm(PDO $pdo, int $adminId, int $orderId, int $itemId, array $input): array {
        $data = self::validate($input);
        if ($adminId < 1 || $orderId < 1 || $itemId < 1 || $pdo->inTransaction()) throw new InvalidArgumentException('Μη έγκυρη παραγγελία.');
        if (in_array(false,array_column(self::storageChecks($pdo),'ok'),true)) throw new RuntimeException('Η αποθήκευση δεν είναι έτοιμη. Δεν έγινε καμία αλλαγή.');
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
        $pdo->beginTransaction();
        try {
            $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND status='active' FOR UPDATE");
            $q->execute([$adminId]);
            if (!$q->fetchColumn()) throw new RuntimeException('Απαιτείται ενεργός διαχειριστής.');
            $q=$pdo->prepare("SELECT setting_value FROM provider_settings WHERE provider='iphost' AND setting_key='registration_automation' FOR UPDATE");
            $q->execute();
            if ($q->fetchColumn() === 'enabled') throw new RuntimeException('Η αυτόματη αγορά IPHOST πρέπει να είναι ανενεργή.');
            $q=$pdo->prepare('SELECT id,user_id,status,payment_status,provisioning_status FROM orders WHERE id=? FOR UPDATE');
            $q->execute([$orderId]); $order=$q->fetch(PDO::FETCH_ASSOC);
            if (!$order) throw new RuntimeException('Η παραγγελία δεν βρέθηκε.');
            $q=$pdo->prepare('SELECT id,item_type,reference,quantity FROM order_items WHERE order_id=? FOR UPDATE');
            $q->execute([$orderId]); $items=$q->fetchAll(PDO::FETCH_ASSOC);
            if (count($items)!==1 || (int)$items[0]['id']!==$itemId || $items[0]['item_type']!=='domain_registration' ||
                (int)$items[0]['quantity']!==1 || strtolower(trim((string)$items[0]['reference']))!==$data['domain']) {
                throw new RuntimeException('Απαιτείται μία ακριβώς αντίστοιχη εγγραφή domain στην παραγγελία.');
            }
            $q=$pdo->prepare('SELECT * FROM wn_pointer_manual_reconciliations WHERE order_item_id=? FOR UPDATE');
            $q->execute([$itemId]); $existing=$q->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                foreach ($data as $key=>$value) if ((string)$existing[$key]!==$value) throw new RuntimeException('Υπάρχει διαφορετική επιβεβαίωση. Απαιτείται έλεγχος.');
                $pdo->commit();
                return ['already_confirmed'=>true];
            }
            if ($order['status']!=='processing' || $order['payment_status']!=='paid' || $order['provisioning_status']!=='not_started') {
                throw new RuntimeException('Η κατάσταση της παραγγελίας δεν επιτρέπει την επιβεβαίωση.');
            }
            $q=$pdo->prepare("SELECT id FROM payments WHERE order_id=? AND status='paid' FOR UPDATE");
            $q->execute([$orderId]);
            if (count($q->fetchAll(PDO::FETCH_ASSOC))!==1 || !WnBankTransferConfirmation::hasFullEvidence($pdo,$orderId)) {
                throw new RuntimeException('Απαιτείται μία πλήρως τεκμηριωμένη πραγματική τραπεζική πληρωμή.');
            }
            $q=$pdo->prepare('SELECT domain,registration_months FROM domain_registration_snapshots WHERE order_id=? AND order_item_id=? FOR UPDATE');
            $q->execute([$orderId,$itemId]); $snapshot=$q->fetch(PDO::FETCH_ASSOC);
            if (!$snapshot || strtolower((string)$snapshot['domain'])!==$data['domain'] || (int)$snapshot['registration_months']!==24) {
                throw new RuntimeException('Το snapshot domain ή η διάρκεια δεν συμφωνεί με τη διαδικασία.');
            }
            $q=$pdo->prepare('SELECT order_id,order_item_id,domain,state FROM wn_iphost_registration_queue WHERE order_item_id=? OR domain=? FOR UPDATE');
            $q->execute([$itemId,$data['domain']]); $queue=$q->fetchAll(PDO::FETCH_ASSOC);
            if (count($queue)!==1 || (int)$queue[0]['order_id']!==$orderId || (int)$queue[0]['order_item_id']!==$itemId ||
                strtolower((string)$queue[0]['domain'])!==$data['domain'] || $queue[0]['state']!=='uncertain') {
                throw new RuntimeException('Η ουρά IPHOST δεν είναι στην αναμενόμενη αβέβαιη κατάσταση. Απαιτείται έλεγχος.');
            }
            $q=$pdo->prepare('SELECT order_id,domain,state,provider_order_id FROM wn_iphost_domain_create_outcomes WHERE order_item_id=? FOR UPDATE');
            $q->execute([$itemId]); $attempt=$q->fetch(PDO::FETCH_ASSOC);
            if (!$attempt || (int)$attempt['order_id']!==$orderId || strtolower((string)$attempt['domain'])!==$data['domain'] ||
                $attempt['state']!=='uncertain' || $attempt['provider_order_id']!==null) {
                throw new RuntimeException('Η παλιά απόπειρα IPHOST απαιτεί χωριστή διερεύνηση.');
            }
            $q=$pdo->prepare("SELECT id FROM provisioning_jobs WHERE item_id=? AND mode='live' AND status IN ('queued','running') FOR UPDATE");
            $q->execute([$itemId]);
            if ($q->fetchColumn()) throw new RuntimeException('Υπάρχει ενεργή εργασία παρόχου. Απαιτείται έλεγχος.');
            $q=$pdo->prepare('SELECT id FROM domains WHERE domain=? OR source_order_item_id=? FOR UPDATE');
            $q->execute([$data['domain'],$itemId]);
            if ($q->fetchColumn()) throw new RuntimeException('Υπάρχει ήδη υπηρεσία domain. Δεν γίνεται αντικατάσταση.');
            $q=$pdo->prepare('INSERT INTO wn_pointer_manual_reconciliations(order_id,order_item_id,customer_id,domain,registered_at,expires_at,pointer_evidence,iphost_evidence,confirmed_by) VALUES(?,?,?,?,?,?,?,?,?)');
            $q->execute([$orderId,$itemId,$order['user_id'],$data['domain'],$data['registered_at'],$data['expires_at'],$data['pointer_evidence'],$data['iphost_evidence'],$adminId]);
            $q=$pdo->prepare("INSERT INTO domains(user_id,domain,status,registered_at,expires_at,provider_ref,source_order_item_id) VALUES(?,?,'active',?,?,NULL,?)");
            $q->execute([$order['user_id'],$data['domain'],$data['registered_at'],$data['expires_at'],$itemId]);
            $q=$pdo->prepare("UPDATE orders SET status='completed',provisioning_status='provisioned' WHERE id=? AND status='processing' AND payment_status='paid' AND provisioning_status='not_started'");
            $q->execute([$orderId]);
            if ($q->rowCount()!==1) throw new RuntimeException('Η κατάσταση της παραγγελίας άλλαξε.');
            $q=$pdo->prepare('INSERT INTO notifications(user_id,title,body) VALUES(?,?,?)');
            $q->execute([$order['user_id'],'Επιβεβαίωση κατοχύρωσης domain','Η χειροκίνητη κατοχύρωση του '.$data['domain'].' επιβεβαιώθηκε από διαχειριστή. Λήξη: '.$data['expires_at'].'.']);
            $q=$pdo->prepare('INSERT INTO audit_log(user_id,event,ip,meta,created_at) VALUES(?,?,?,?,NOW())');
            $q->execute([$adminId,'pointer.registration.manually_reconciled',client_ip(),json_encode(['order_id'=>$orderId,'item_id'=>$itemId,'domain'=>$data['domain'],'source'=>'human_attestation'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
            $pdo->commit();
            return ['already_confirmed'=>false];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
}

<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }

$pdo=null;
$lockHeld=false;
$lockName='wn_pointer_manual_notice';
try {
    require __DIR__.'/../includes/bootstrap.php';
    require_once __DIR__.'/../includes/mail.php';
    require_once __DIR__.'/../includes/pointer-notice-content.php';
    require_once __DIR__.'/../includes/r22-pilot17-activation.php';
    if (!isset($pdo) || !($pdo instanceof PDO)) throw new RuntimeException('Database unavailable.');
    $q=$pdo->prepare('SELECT GET_LOCK(?,0)');
    $q->execute([$lockName]);
    $lockHeld=(int)$q->fetchColumn()===1;
    if (!$lockHeld) { echo "Another notice worker is running.\n"; exit(0); }

    $pdo->beginTransaction();
    $q=$pdo->query("SELECT id,order_id FROM wn_pointer_notice_outbox WHERE state='sending' FOR UPDATE");
    $interrupted=$q->fetchAll(PDO::FETCH_ASSOC);
    foreach ($interrupted as $item) {
        $u=$pdo->prepare("UPDATE wn_pointer_notice_outbox SET state='uncertain',finished_at=NOW(),error_code='worker_interrupted' WHERE id=? AND state='sending'");
        $u->execute([$item['id']]);
        $n=$pdo->prepare("INSERT INTO portal_notifications(notification_type,severity,title,message,link_url,dedupe_key)
            VALUES('pointer_manual','danger','Έλεγχος ειδοποίησης Pointer',?,'/admin/pointer-manual-orders.php',?)");
        $n->execute(['Η αποστολή email για την παραγγελία #'.(int)$item['order_id'].' διακόπηκε. Έλεγξε αν παραδόθηκε πριν από νέα αποστολή.',
            'pointer-notice-uncertain-'.(int)$item['order_id']]);
    }
    $pdo->commit();

    for ($i=0;$i<20;$i++) {
        $pdo->beginTransaction();
        $q=$pdo->query("SELECT id,order_id FROM wn_pointer_notice_outbox WHERE state='pending' ORDER BY id LIMIT 1 FOR UPDATE");
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if (!$row) { $pdo->commit(); break; }
        $q=$pdo->prepare("UPDATE wn_pointer_notice_outbox SET state='sending',claimed_at=NOW() WHERE id=? AND state='pending'");
        $q->execute([$row['id']]);
        if ($q->rowCount()!==1) throw new RuntimeException('Notice claim failed.');
        $pdo->commit();

        try {
            $q=$pdo->prepare("SELECT id FROM orders WHERE id=? AND order_source='pointer_manual' AND status IN ('processing','completed') AND payment_status='paid'");
            $q->execute([$row['order_id']]);
            if (!$q->fetchColumn()) throw new RuntimeException('Order is no longer eligible.');
            $q=$pdo->prepare("SELECT domain,state FROM wn_pointer_manual_orders WHERE order_id=? ORDER BY id");
            $q->execute([$row['order_id']]);
            $items=$q->fetchAll(PDO::FETCH_ASSOC);
            $cfg=wn_mail_cfg($pdo,'info');
            $from=(string)$cfg['username'];
            if (!filter_var($from,FILTER_VALIDATE_EMAIL) || $cfg['smtp_host']==='' || $cfg['password']==='') {
                throw new RuntimeException('SMTP configuration unavailable.');
            }
            $body=wn_pointer_notice_content((int)$row['order_id'],$items);
            wn_smtp_send($cfg,$from,'WebNexus',['info@webnexus.gr'],[],
                'WebNexus | Πληρωμένη παραγγελία domain #'.(int)$row['order_id'],$body);
            $q=$pdo->prepare("UPDATE wn_pointer_notice_outbox SET state='smtp_accepted',finished_at=NOW() WHERE id=? AND state='sending'");
            $q->execute([$row['id']]);
            if ($q->rowCount()!==1) throw new RuntimeException('Notice state changed after SMTP.');
            echo 'SMTP accepted notice for order #'.(int)$row['order_id'].".\n";
        } catch (Throwable $e) {
            error_log('Pointer notice failed for order #'.(int)$row['order_id'].': '.get_class($e));
            $pdo->beginTransaction();
            $q=$pdo->prepare("UPDATE wn_pointer_notice_outbox SET state='uncertain',finished_at=NOW(),error_code='send_unconfirmed' WHERE id=? AND state='sending'");
            $q->execute([$row['id']]);
            if ($q->rowCount()!==1) throw new RuntimeException('Unable to record notice failure.');
            $q=$pdo->prepare("INSERT INTO portal_notifications(notification_type,severity,title,message,link_url,dedupe_key)
                VALUES('pointer_manual','danger','Έλεγχος ειδοποίησης Pointer',?,'/admin/pointer-manual-orders.php',?)");
            $q->execute(['Το email για την παραγγελία #'.(int)$row['order_id'].' δεν επιβεβαιώθηκε. Έλεγξε την αποστολή πριν δοκιμάσεις ξανά.',
                'pointer-notice-uncertain-'.(int)$row['order_id']]);
            $pdo->commit();
            echo 'Notice requires review for order #'.(int)$row['order_id'].".\n";
        }
    }
    $q=$pdo->prepare("INSERT INTO provider_settings(provider,setting_key,setting_value,is_secret,updated_by,updated_at)
        VALUES('pointer_monitor','notice_worker','completed',0,NULL,NOW())
        ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value),is_secret=0,updated_by=NULL,updated_at=NOW()");
    $q->execute();
    $q=$pdo->prepare("INSERT INTO provider_settings(provider,setting_key,setting_value,is_secret,updated_by,updated_at)
        VALUES('pointer_monitor','notice_runtime',?,0,NULL,NOW())
        ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value),is_secret=0,updated_by=NULL,updated_at=NOW()");
    $q->execute([WnR22SharedRuntime::fingerprint()]);
} catch (Throwable $e) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('Pointer notice worker failed: '.get_class($e));
    fwrite(STDERR,"Pointer notice worker failed; check server logs.\n");
    exit(1);
} finally {
    if ($lockHeld && $pdo instanceof PDO) {
        try {
            $q=$pdo->prepare('SELECT RELEASE_LOCK(?)');
            $q->execute([$lockName]);
        } catch (Throwable $e) {
            error_log('Pointer notice lock release failed: '.get_class($e));
        }
    }
}

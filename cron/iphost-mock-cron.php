<?php
declare(strict_types=1);
/**
 * WebNexus IPHOST MOCK cron worker v3.
 * CLI only; no HTTP requests, no registrar writes, no payment checks.
 * Only iphost_mock_jobs and iphost_mock_events are modified.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
umask(0077);
$mode = $argv[1] ?? 'flaky';
if (!in_array($mode, ['success','failure','flaky'], true)) {
    fwrite(STDERR, "Usage: php iphost-mock-cron.php [success|failure|flaky]\n");
    exit(2);
}
$lockPath = sys_get_temp_dir().'/webnexus-iphost-mock-cron-'.substr(hash('sha256', __DIR__),0,16).'.lock';
$lock = fopen($lockPath, 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    echo "MOCK worker already running; skipped.\n";
    exit(0);
}
require __DIR__.'/../includes/bootstrap.php';
const MOCK_BATCH_LIMIT = 10;
const MOCK_MAX_ATTEMPTS = 3;
$processed=0;
$failed=0;
try {
    $ids=$pdo->query("SELECT id FROM iphost_mock_jobs WHERE status='queued' ORDER BY id LIMIT ".MOCK_BATCH_LIMIT)->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $rawId) {
        try {
            $pdo->beginTransaction();
            $s=$pdo->prepare('SELECT id,status,attempts FROM iphost_mock_jobs WHERE id=? FOR UPDATE');
            $s->execute([(int)$rawId]);
            $job=$s->fetch(PDO::FETCH_ASSOC);
            if (!$job || $job['status']!=='queued') {
                $pdo->rollBack();
                continue;
            }
            $id=(int)$job['id'];
            $attempts=(int)$job['attempts'];
            if ($attempts >= MOCK_MAX_ATTEMPTS) {
                $s=$pdo->prepare("UPDATE iphost_mock_jobs SET status='failed',last_result='MOCK_MAX_ATTEMPTS' WHERE id=? AND status='queued'");
                $s->execute([$id]);
                $s=$pdo->prepare("INSERT INTO iphost_mock_events(job_id,event_type,old_status,new_status,actor_id) VALUES(?,'max_attempts','queued','failed',NULL)");
                $s->execute([$id]);
                $failed++;
            } else {
                $next=$attempts+1;
                $success=($mode==='success') || ($mode==='flaky' && $next>=2);
                $status=$success?'succeeded':'failed';
                $result=$success?'MOCK_SUCCESS':'MOCK_FAILURE';
                $s=$pdo->prepare('UPDATE iphost_mock_jobs SET status=?,last_result=?,attempts=attempts+1 WHERE id=? AND status=\'queued\'');
                $s->execute([$status,$result,$id]);
                if ($s->rowCount()!==1) throw new RuntimeException('Concurrent update');
                $s=$pdo->prepare("INSERT INTO iphost_mock_events(job_id,event_type,old_status,new_status,actor_id) VALUES(?,'cron_worker','queued',?,NULL)");
                $s->execute([$id,$status]);
                if (!$success) {
                    $failed++;
                    if ($next < MOCK_MAX_ATTEMPTS) {
                        $s=$pdo->prepare("UPDATE iphost_mock_jobs SET status='queued' WHERE id=? AND status='failed'");
                        $s->execute([$id]);
                        $s=$pdo->prepare("INSERT INTO iphost_mock_events(job_id,event_type,old_status,new_status,actor_id) VALUES(?,'auto_retry','failed','queued',NULL)");
                        $s->execute([$id]);
                    }
                }
            }
            $pdo->commit();
            $processed++;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('IPHOST MOCK cron worker: job failed (no sensitive data logged)');
            fwrite(STDERR, "A mock job failed; see server logs.\n");
            exit(1);
        }
    }
    echo "MOCK cron completed: {$processed} jobs, {$failed} failed attempts. No IPHOST calls.\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, "MOCK cron failed: verify mock queue v1 SQL and DB connection.\n");
    exit(1);
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}

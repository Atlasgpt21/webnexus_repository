<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
if (empty($_SESSION['wn_concurrency_csrf'])) $_SESSION['wn_concurrency_csrf']=bin2hex(random_bytes(32));
$ran=false;
$passed=false;
if (($_SERVER['REQUEST_METHOD']??'')==='POST') {
    if (!hash_equals((string)$_SESSION['wn_concurrency_csrf'],(string)($_POST['csrf']??'')) ||
        ($_POST['confirm_test_reset']??'')!=='yes') { http_response_code(403); exit('CSRF or test reset confirmation missing'); }
    $ran=true;
    $process=null;
    $pipes=[];
    try {
        if (!function_exists('proc_open')) throw new RuntimeException('proc_open_unavailable');
        $binary=PHP_BINDIR.DIRECTORY_SEPARATOR.'php';
        if (!is_file($binary) || !is_executable($binary)) throw new RuntimeException('php_cli_binary_unavailable');
        $script=dirname(__DIR__).'/cli/revolut-coordinator-concurrency-test.php';
        if (!is_file($script)) throw new RuntimeException('concurrency_cli_script_missing');
        $process=proc_open([$binary,$script,'--reset-test-fixtures'],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if (!is_resource($process)) throw new RuntimeException('test_process_start_failed');
        fclose($pipes[0]); unset($pipes[0]);
        stream_set_blocking($pipes[1],false);
        stream_set_blocking($pipes[2],false);
        $stdout=''; $stderr=''; $started=microtime(true);
        do {
            $stdout.=stream_get_contents($pipes[1]);
            $stderr.=stream_get_contents($pipes[2]);
            if (strlen($stdout)>32768 || strlen($stderr)>32768) throw new RuntimeException('unexpected_test_output_size');
            $status=proc_get_status($process);
            if (!$status['running']) break;
            if (microtime(true)-$started>20) throw new RuntimeException('test_process_timeout');
            usleep(10000);
        } while (true);
        $stdout.=stream_get_contents($pipes[1]);
        $stderr.=stream_get_contents($pipes[2]);
        $lines=explode("\n",trim($stdout));
        $summary=json_decode((string)end($lines),true);
        $passed=$status['exitcode']===0 && is_array($summary) && ($summary['status']??'')==='PASS' &&
            ($summary['passed']??null)===4 && ($summary['provider_calls']??null)===0 &&
            ($summary['production_activated']??null)===false;
        if (!$passed) {
            error_log('WN concurrency runner failed: '.substr($stderr,0,4000));
        }
    } catch (Throwable $e) {
        error_log('WN concurrency runner setup failed: '.get_class($e).' / '.$e->getMessage());
    } finally {
        if (is_resource($process)) {
            $status=proc_get_status($process);
            if ($status['running']) proc_terminate($process);
            foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
            proc_close($process);
        }
    }
}
?>
<!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Coordinator Concurrency Tests | WebNexus</title><link rel="stylesheet" href="/assets/css/r22-control.css?v=2">
<link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main><header><h1>Coordinator — MySQL concurrency</h1></header><section class="panel">
<p>Τέσσερις δοκιμές στην αποκλειστική βάση u186672242_wn_rev_test. Πραγματικές ξεχωριστές PHP διεργασίες και MySQL συνδέσεις, με fixture evidence. Χωρίς Revolut API, χρεώσεις ή production writes.</p>
<ul><li>Αναμονή πραγματικού row lock, timeout και rollback.</li>
<li>Τρεις γύροι παράλληλων workers για την ίδια πληρωμή: ένα commit, μία ασφαλής επανάληψη, μία μόνο πληρωμή και audit.</li></ul>
<p>Απαιτείται το προηγούμενο fixture schema. Καθαρίζονται ΜΟΝΟ οι έξι test πίνακες orders, payment_gateways, wn_revolut_checkout_attempts, payments, wn_revolut_production_transactions, wn_revolut_production_settlement_audit. Μην τρέχεις άλλο test runner παράλληλα.</p>
<?php if($ran): ?><h2><?= $passed?'4 / 4 PASS':'HOLD — test failed or unavailable' ?></h2>
<p><?= $passed?'Ο πραγματικός transaction coordinator πέρασε τις ελεγχόμενες δοκιμές. Δεν αποτελεί LIVE E2E ή άδεια ενεργοποίησης.':'Δεν αποδείχθηκε concurrency. Έλεγξε το server error log ιδιωτικά· μη στείλεις κωδικούς. Δεν γίνεται παράκαμψη ή αυτόματη ενεργοποίηση.' ?></p><?php endif; ?>
<form method="post"><input type="hidden" name="csrf" value="<?=e($_SESSION['wn_concurrency_csrf'])?>">
<p><label><input type="checkbox" name="confirm_test_reset" value="yes" required> Επιβεβαιώνω καθαρισμό των έξι πινάκων ΜΟΝΟ στην αποκλειστική test βάση.</label></p>
<button type="submit">Εκτέλεση concurrency tests</button></form>
<p>Αφαίρεσε αυτή την προσωρινή σελίδα και το CLI test script μετά τη δοκιμή. Μην τα εγκαταστήσεις ως περιοδικό cron.</p>
</section></main></body></html>

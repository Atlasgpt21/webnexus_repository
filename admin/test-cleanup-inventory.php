<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
if (($_SERVER['REQUEST_METHOD']??'')!=='GET') {
    header('Allow: GET'); http_response_code(405); exit('Read-only inventory');
}
$rows=[]; $dependencies=[]; $error=false; $completed=false;
$archiveReview=[]; $archiveLinks=[]; $archiveColumns=[];
$preserve=['users','payment_gateways','providers','provider_settings','settings','config',
    'audit_logs','audit_log','security_audit'];
$referenceColumns=['user_id','customer_id','client_id','order_id','order_item_id','item_id',
    'payment_id','invoice_id','quote_id','ticket_id','domain_id','service_id','transaction_id',
    'job_id','ledger_id','queue_id','original_attempt_id'];
$quote=static function(string $name):string { return '`'.str_replace('`','``',$name).'`'; };
try {
    if ($pdo->query('SELECT DATABASE()')->fetchColumn()!=='u186672242_webnexusportal') {
        throw new RuntimeException('unexpected_database');
    }
    $q=$pdo->query("SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME");
    $tables=$q->fetchAll(PDO::FETCH_ASSOC);
    $columns=[];
    foreach ($pdo->query('SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()') as $column) {
        $columns[$column['TABLE_NAME']][]=$column['COLUMN_NAME'];
    }
    $archive='wn_reset_archived_live_payments';
    if (!isset($columns[$archive])) {
        throw new RuntimeException('required_payment_archive_missing');
    }
    $archiveColumns=$columns[$archive];
    $archiveReview['archive rows']=(int)$pdo->query('SELECT COUNT(*) FROM '.$quote($archive))->fetchColumn();
    foreach (['status','mode'] as $field) {
        if (!in_array($field,$archiveColumns,true)) continue;
        $allowed=$field==='status'?['paid','pending','failed','cancelled','refunded','completed']:['live','production','test','sandbox'];
        $sum=0;
        foreach ($allowed as $value) {
            $q=$pdo->prepare('SELECT COUNT(*) FROM '.$quote($archive).' WHERE LOWER(TRIM(CAST('.$quote($field).' AS CHAR)))=?');
            $q->execute([$value]);
            $count=(int)$q->fetchColumn();
            $archiveReview[$field.' = '.$value]=$count;
            $sum+=$count;
        }
        $archiveReview[$field.' other/blank/null']=$archiveReview['archive rows']-$sum;
    }
    // These are preservation leads, not proof of ownership or payment settlement.
    $rootReferences=['users'=>'user_id','orders'=>'order_id','invoices'=>'invoice_id'];
    foreach ($tables as $table) {
        $name=(string)$table['TABLE_NAME'];
        if ($name===$archive) continue;
        $fields=$columns[$name]??[];
        $conditions=[];
        foreach (['user_id','order_id','invoice_id'] as $field) {
            if (!in_array($field,$archiveColumns,true)) continue;
            $source='a.'.$quote($field);
            if (in_array($field,$fields,true)) {
                $conditions[]='(t.'.$quote($field).'='.$source.' AND '.$source.'>0)';
            }
            if (($rootReferences[$name]??null)===$field && in_array('id',$fields,true)) {
                $conditions[]='(t.`id`='.$source.' AND '.$source.'>0)';
            }
        }
        if (in_array('user_id',$archiveColumns,true) && in_array('customer_id',$fields,true)) {
            $conditions[]='(t.`customer_id`=a.`user_id` AND a.`user_id`>0)';
        }
        if (in_array('gateway_reference',$archiveColumns,true) && in_array('gateway_reference',$fields,true)) {
            $conditions[]="(t.`gateway_reference`=a.`gateway_reference` AND TRIM(COALESCE(a.`gateway_reference`,''))<>'')";
        }
        if ($conditions===[]) continue;
        $sql='SELECT COUNT(*) FROM '.$quote($name).' t WHERE EXISTS (SELECT 1 FROM '.$quote($archive).
            ' a WHERE '.implode(' OR ',$conditions).')';
        $archiveLinks[$name]=(int)$pdo->query($sql)->fetchColumn();
    }
    $dependencies=$pdo->query('SELECT TABLE_NAME,COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_NAME,ORDINAL_POSITION')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($tables as $table) {
        $name=(string)$table['TABLE_NAME'];
        $fields=$columns[$name]??[];
        $references=array_values(array_intersect($fields,$referenceColumns));
        $protected=in_array($name,$preserve,true) ||
            preg_match('/audit|config|setting|pricing|catalog|provider|gateway|country|countries|tld|migration/i',$name)===1;
        $candidate=$references!==[] ||
            preg_match('/customer|contact|revolut|payment|order|invoice|domain|service|ticket|quote|provision|refund|notification|session|recovery/i',$name)===1;
        $count=(int)$pdo->query('SELECT COUNT(*) FROM '.$quote($name))->fetchColumn();
        $signals=[];
        foreach (['provider_order_id','gateway_reference','provider_ref','contact_id','external_id'] as $field) {
            if (!in_array($field,$fields,true)) continue;
            $signals[$field]=(int)$pdo->query('SELECT COUNT(*) FROM '.$quote($name).' WHERE '.$quote($field).
                ' IS NOT NULL AND TRIM(CAST('.$quote($field)." AS CHAR))<>''")->fetchColumn();
        }
        foreach (['mode','environment'] as $field) {
            if (!in_array($field,$fields,true)) continue;
            // Report counts only; unknown/blank environments are never certified test data.
            $signals[$field.' live/production']=(int)$pdo->query('SELECT COUNT(*) FROM '.$quote($name).
                ' WHERE LOWER(TRIM(CAST('.$quote($field)." AS CHAR))) IN ('live','production')")->fetchColumn();
            $signals[$field.' not explicitly test/sandbox']=(int)$pdo->query('SELECT COUNT(*) FROM '.$quote($name).
                ' WHERE LOWER(TRIM(COALESCE(CAST('.$quote($field)." AS CHAR),''))) NOT IN ('test','sandbox')")->fetchColumn();
        }
        if ($name==='users' && in_array('role',$fields,true)) {
            $signals['client accounts']=(int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='client'")->fetchColumn();
            $signals['all other roles (preserve)']=(int)$pdo->query("SELECT COUNT(*) FROM users WHERE role IS NULL OR role<>'client'")->fetchColumn();
        }
        $rows[]=['table'=>$name,'engine'=>(string)$table['ENGINE'],'count'=>$count,
            'classification'=>$protected?'PRESERVE / MIXED — REVIEW':
                ($candidate?'DEPENDENCY REVIEW — NOT APPROVED FOR DELETE':'UNCLASSIFIED — PRESERVE PENDING REVIEW'),
            'references'=>$references,'signals'=>$signals];
    }
    $completed=true;
} catch (Throwable $e) {
    error_log('WN cleanup inventory failed: '.get_class($e));
    http_response_code(503); $error=true;
}
?>
<!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Test Cleanup Inventory | WebNexus</title><link rel="stylesheet" href="/assets/css/r22-control.css?v=2">
<link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main><header><h1>Καθαρισμός δοκιμαστικών δεδομένων — απογραφή</h1>
<p>READ ONLY · NO DELETE · NO PROVIDER CALLS</p></header>
<section class="panel"><p>Μόνο συγκεντρωτικά πλήθη και metadata στην production βάση. Δεν εμφανίζονται ονόματα πελατών, domains, προσωπικά στοιχεία ή αναγνωριστικά παρόχων.</p>
<p>Οι ταξινομήσεις είναι ενδείξεις για χειροκίνητο έλεγχο, όχι λίστα διαγραφής. Οι πίνακες μπορεί να περιέχουν μαζί ρυθμίσεις, δοκιμές και πραγματικά δεδομένα. Απουσία foreign keys δεν σημαίνει απουσία εξάρτησης.</p>
<p>Η διαγραφή τοπικών στοιχείων δεν ακυρώνει εξωτερικές εντολές και δεν διαγράφει επαφές στην IPHOST. Απαιτείται έλεγχος παρόχων, backup/restore και ξεχωριστή έγκριση συγκεκριμένου σχεδίου. Δεν υπάρχει κουμπί reset.</p>
<p>Η απογραφή δεν είναι ατομικό snapshot· εγγραφές από cron ή άλλους χρήστες μπορεί να αλλάζουν όσο εκτελείται. Πριν από εκτέλεση καθαρισμού απαιτείται ελεγχόμενο πάγωμα των σχετικών writers.</p>
<?php if($error): ?><p role="alert"><strong>HOLD: incomplete inventory. Inspect server logs privately. No cleanup is permitted.</strong></p><?php endif; ?>
<?php if($completed): ?><p><strong>Inventory completed: <?=count($rows)?> tables. Cleanup remains LOCKED.</strong></p><?php endif; ?>
</section>
<?php if($completed): ?><section class="panel"><h2>Πραγματική πληρωμή — τοπικές συνδέσεις προς διατήρηση</h2>
<p>READ ONLY · Δεν γίνεται επικοινωνία με Revolut. Οι τοπικές καταστάσεις δεν επιβεβαιώνουν χρέωση, επιστροφή ή ακύρωση στον πάροχο.</p>
<p>Archive columns (schema only): <?=e(implode(', ',$archiveColumns))?></p>
<table><tr><th>Archive signal</th><th>Rows</th></tr>
<?php foreach($archiveReview as $label=>$count): ?><tr><td><?=e($label)?></td><td><?=(int)$count?></td></tr><?php endforeach; ?>
</table>
<p>Τα παρακάτω πλήθη αφορούν εγγραφές που μοιράζονται user/customer, order, invoice ή gateway reference με το αρχείο πληρωμών.
Η αντιστοίχιση user/customer περιλαμβάνει πιθανώς άσχετες δοκιμές του ίδιου πελάτη· η αντιστοίχιση reference δεν πιστοποιεί ίδιο πάροχο.
Είναι συντηρητικές ενδείξεις διατήρησης, όχι τελικό σχέδιο ή πλήρης αναδρομικός έλεγχος. Μηδέν δεν αποτελεί άδεια διαγραφής.
Συνδέσεις μέσα σε JSON, εναλλακτικά πεδία και έμμεσες εξαρτήσεις χρειάζονται ξεχωριστό έλεγχο.
Δεν αντιστοιχίζουμε το archive.id σε payments.id χωρίς επιβεβαίωση του σχήματος αρχειοθέτησης.</p>
<table><tr><th>Table</th><th>Potentially linked rows</th></tr>
<?php foreach($archiveLinks as $name=>$count): ?><tr><td><?=e($name)?></td><td><?=(int)$count?></td></tr><?php endforeach; ?>
</table></section><?php endif; ?>
<?php foreach($rows as $row): ?><section class="panel"><h2><?=e($row['table'])?></h2>
<p><?=e($row['classification'])?> · <?=e($row['engine'])?> · Rows: <?=(int)$row['count']?></p>
<p>Reference columns: <?=e(implode(', ',$row['references'])?:'none detected by heuristic')?></p>
<?php if($row['signals']): ?><table><tr><th>Signal (count only)</th><th>Rows</th></tr><?php foreach($row['signals'] as $label=>$count): ?><tr><td><?=e($label)?></td><td><?=(int)$count?></td></tr><?php endforeach; ?></table><?php endif; ?>
</section><?php endforeach; ?>
<section class="panel"><h2>Declared foreign keys</h2><table><tr><th>Source</th><th>Target</th></tr>
<?php foreach($dependencies as $fk): ?><tr><td><?=e($fk['TABLE_NAME'].'.'.$fk['COLUMN_NAME'])?></td><td><?=e($fk['REFERENCED_TABLE_NAME'].'.'.$fk['REFERENCED_COLUMN_NAME'])?></td></tr><?php endforeach; ?>
</table></section></main></body></html>

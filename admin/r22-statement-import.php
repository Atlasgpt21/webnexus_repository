<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';require_auth();if(!admin()){http_response_code(403);exit('Forbidden');}
require_once __DIR__.'/../includes/r22-money.php';
$message='';$ok=false;
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(!verify_csrf())throw new RuntimeException('Invalid CSRF');
  if(($_POST['confirm']??'')!=='IMPORT')throw new RuntimeException('Type IMPORT to confirm permanent storage');
  $environment=(string)($_POST['environment']??'');if(!in_array($environment,['sandbox','production'],true))throw new RuntimeException('Select environment');
  $file=$_FILES['statement']??null;
  if(!$file||$file['error']!==UPLOAD_ERR_OK||$file['size']<1||$file['size']>2097152||!is_uploaded_file($file['tmp_name']))throw new RuntimeException('Invalid CSV (max 2 MB)');
  $hash=hash_file('sha256',$file['tmp_name']);$fh=fopen($file['tmp_name'],'rb');if(!$fh)throw new RuntimeException('Unreadable CSV');
  $header=fgetcsv($fh,0,',','"','');if(!$header)throw new RuntimeException('Empty CSV');
  $header=array_map(static fn($s)=>strtolower(trim(preg_replace('/^\xEF\xBB\xBF/','',(string)$s))),$header);$idx=array_flip($header);
  foreach(['gateway_reference','gross','fee','currency'] as $name)if(!isset($idx[$name]))throw new RuntimeException('Missing column: '.$name);
  $lookup=$pdo->prepare('SELECT id,amount,fee_amount,currency,mode FROM payments WHERE gateway_reference=? LIMIT 3');
  $rows=[];$line=1;$matched=0;$mismatched=0;
  while(($cells=fgetcsv($fh,0,',','"',''))!==false){
   $line++;if($line>501)throw new RuntimeException('Maximum 500 rows');
   if(count($cells)===1&&trim((string)$cells[0])==='')continue;
   $ref=trim((string)($cells[$idx['gateway_reference']]??''));$cur=strtoupper(trim((string)($cells[$idx['currency']]??'')));
   if($ref===''||strlen($ref)>190||!preg_match('/^[A-Z]{3}$/',$cur))throw new RuntimeException('Invalid reference/currency on line '.$line);
   $gross=WnR22Money::minor(trim((string)($cells[$idx['gross']]??'')));$fee=WnR22Money::minor(trim((string)($cells[$idx['fee']]??'')));
   if($gross<0||$fee<0||$fee>$gross)throw new RuntimeException('Invalid amounts on line '.$line);
   $lookup->execute([$ref]);$found=$lookup->fetchAll(PDO::FETCH_ASSOC);$paymentId=null;$state='not_found';$detail='No matching payment';
   if(count($found)>1){$state='ambiguous';$detail='Duplicate gateway reference';}
   elseif(count($found)===1){
    $p=$found[0];$paymentId=(int)$p['id'];$isTest=in_array(strtolower((string)$p['mode']),['test','sandbox'],true);
    if(($environment==='sandbox')!==$isTest)throw new RuntimeException('Environment mismatch on line '.$line);
    $same=WnR22Money::minor((string)$p['amount'])===$gross&&WnR22Money::minor((string)($p['fee_amount']??'0'))===$fee&&strtoupper((string)$p['currency'])===$cur;
    $state=$same?'matched':'mismatch';$detail=$same?'Local amount match only; payout not verified':'Local amount/fee/currency mismatch';
   }
   if($state==='matched')$matched++;else $mismatched++;
   $rows[]=[$line,$ref,$paymentId,$gross,$fee,$cur,$state,$detail];
  }
  fclose($fh);if(!$rows)throw new RuntimeException('No statement rows');
  $pdo->beginTransaction();
  $q=$pdo->prepare('INSERT INTO wn_r22_statement_batches(file_sha256,filename,environment,row_count,matched_count,mismatch_count,imported_by) VALUES(?,?,?,?,?,?,?)');
  $q->execute([$hash,substr(basename((string)$file['name']),0,160),$environment,count($rows),$matched,$mismatched,(int)$_SESSION['uid']]);$batch=(int)$pdo->lastInsertId();
  $q=$pdo->prepare('INSERT INTO wn_r22_statement_rows(batch_id,line_number,gateway_reference,payment_id,gross_minor,fee_minor,currency,state,detail) VALUES(?,?,?,?,?,?,?,?,?)');
  $audit=$pdo->prepare("INSERT INTO wn_r22_reconciliation_audit(payment_id,source,external_reference,gross_minor,fee_minor,refund_minor,net_minor,currency,state,recorded_by) VALUES(?,'provider_csv',?,?,?,0,?,?,'review',?)");
  foreach($rows as $r){$q->execute([$batch,...$r]);if($r[2]!==null&&$r[6]==='matched')$audit->execute([$r[2],$r[1],$r[3],$r[4],$r[3]-$r[4],$r[5],(int)$_SESSION['uid']]);}
  $pdo->commit();audit($pdo,'r22.statement.imported',(int)$_SESSION['uid'],['batch_id'=>$batch,'environment'=>$environment,'rows'=>count($rows)]);
  $message='Batch #'.$batch.' imported: '.$matched.' local matches; '.$mismatched.' exceptions. Audit state REVIEW only.';$ok=true;
 }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();$message=$e instanceof PDOException?'Database error or duplicate statement: check migration and import history':$e->getMessage();}
}
$batches=[];try{$batches=$pdo->query('SELECT id,filename,environment,row_count,matched_count,mismatch_count,imported_at FROM wn_r22_statement_batches ORDER BY id DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);}catch(Throwable $e){if(!$message)$message='Run R22_FINAL.sql migration first';}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>R22 · Statement Import</title><link rel="stylesheet" href="/assets/css/r22-control.css"><style>input,select{padding:10px;margin:6px;border:1px solid #cbd7e7;border-radius:8px}button{padding:11px 18px;background:#1558c5;border:0;border-radius:8px;color:white}th,td{padding:11px;color:#173456!important;border-bottom:1px solid #e1e9f3}.scroll{overflow:auto}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php';?><main><header><small>WEBNEXUS / R22</small><h1>Provider Statement Import</h1><p>Ιστορικό εκκαθαρίσεων και μη καταστροφική συμφωνία CSV.</p><strong class="pill">REVIEW ONLY · NO PAYOUT CONFIRMATION</strong></header><section class="panel"><p>Αποθηκεύονται μόνο οι απαραίτητες στήλες, όχι το αρχικό αρχείο. Μην ανεβάζεις προσωπικά δεδομένα. Το MATCHED δεν πιστοποιεί πίστωση τραπεζικού λογαριασμού.</p><?php if($message):?><p><?=e($message)?></p><?php endif;?><form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><select name="environment" required><option value="sandbox">Sandbox</option><option value="production">Production</option></select><input type="file" name="statement" accept=".csv,text/csv" required><input name="confirm" placeholder="Πληκτρολόγησε IMPORT" required><button>Καταχώριση CSV</button></form><p>Απαιτούμενες στήλες: <code>gateway_reference,gross,fee,currency</code> (EUR με τελεία).</p></section><section class="panel"><h2>Ιστορικό εισαγωγών</h2><div class="scroll"><table><thead><tr><th>ID</th><th>Αρχείο</th><th>Περιβάλλον</th><th>Rows</th><th>Local matches</th><th>Exceptions</th><th>Ημερομηνία</th></tr></thead><tbody><?php foreach($batches as $b):?><tr><?php foreach(['id','filename','environment','row_count','matched_count','mismatch_count','imported_at'] as $key):?><td><?=e((string)$b[$key])?></td><?php endforeach;?></tr><?php endforeach;?></tbody></table></div></section><section class="panel"><a href="/admin/r22-reconciliation.php">← Reconciliation</a></section></main></body></html>

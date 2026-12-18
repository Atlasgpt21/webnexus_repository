<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/r22-money.php';
function h227($v): string { return htmlspecialchars((string)$v, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
$results=[]; $error=''; $counts=['matched'=>0,'mismatch'=>0,'not_found'=>0,'ambiguous'=>0,'invalid'=>0];
// CSV is processed only in memory and is never persisted or forwarded to a provider.
if ($_SERVER['REQUEST_METHOD']==='POST') {
 try {
  if (!verify_csrf()) throw new RuntimeException('Μη έγκυρο CSRF token.');
  $file=$_FILES['statement']??null;
  if (!$file || $file['error']!==UPLOAD_ERR_OK || $file['size']>2097152 || $file['size']<1 || !is_uploaded_file($file['tmp_name'])) throw new RuntimeException('Ανέβασε CSV έως 2 MB.');
  $fh=fopen($file['tmp_name'],'rb'); if (!$fh) throw new RuntimeException('Δεν διαβάζεται το CSV.');
  $header=fgetcsv($fh,0,',','"','');
  if (!is_array($header)) throw new RuntimeException('Κενό CSV.');
  $header=array_map(static fn($s)=>strtolower(trim(preg_replace('/^\xEF\xBB\xBF/','',(string)$s))),$header);
  $required=['gateway_reference','gross','fee','currency'];
  foreach ($required as $col) if (!in_array($col,$header,true)) throw new RuntimeException('Απαιτούνται στήλες: gateway_reference,gross,fee,currency');
  $idx=array_flip($header);
  $lookup=$pdo->prepare('SELECT id,order_id,amount,fee_amount,currency,mode,status FROM payments WHERE gateway_reference = ? LIMIT 3');
  $line=1;
  while (($cells=fgetcsv($fh,0,',','"',''))!==false) {
   ++$line; if ($line>501) throw new RuntimeException('Μέγιστο 500 εγγραφές ανά αρχείο.');
   if (count($cells)===1 && trim((string)$cells[0])==='') continue;
   $ref=trim((string)($cells[$idx['gateway_reference']]??'')); $currency=strtoupper(trim((string)($cells[$idx['currency']]??'')));
   $grossText=trim((string)($cells[$idx['gross']]??'')); $feeText=trim((string)($cells[$idx['fee']]??''));
   $state='invalid';$detail='Μη έγκυρα στοιχεία CSV';$payment='—';
   if ($ref!=='' && strlen($ref)<=190 && preg_match('/^[A-Z]{3}$/',$currency)) {
    try {
     $gross=WnR22Money::minor($grossText);$fee=WnR22Money::minor($feeText);
     if ($fee>$gross) throw new InvalidArgumentException('Fee exceeds gross');
     $lookup->execute([$ref]);$matches=$lookup->fetchAll(PDO::FETCH_ASSOC);
     if (!$matches) {$state='not_found';$detail='Δεν βρέθηκε τοπική πληρωμή';}
     elseif (count($matches)>1) {$state='ambiguous';$detail='Πολλαπλές πληρωμές με ίδιο reference';}
     else {
      $p=$matches[0];$payment='#'.(int)$p['id'];
      // Provider statement preview never promotes a sandbox payment to real revenue.
      $localGross=WnR22Money::minor((string)$p['amount']);
      $localFee=WnR22Money::minor((string)($p['fee_amount']??'0'));
      if ($localGross===$gross && $localFee===$fee && strtoupper((string)$p['currency'])===$currency) {$state='matched';$detail='Τα ποσά συμφωνούν τοπικά · όχι επιβεβαίωση payout';}
      else {$state='mismatch';$detail='Απόκλιση ποσού, προμήθειας ή νομίσματος';}
     }
    } catch (Throwable $e) {$state='invalid';$detail='Μη έγκυρο ποσό ή τοπικό δεδομένο';}
   }
   $counts[$state]++;
   $results[]=['line'=>$line,'ref'=>$ref,'gross'=>$grossText,'fee'=>$feeText,'currency'=>$currency,'payment'=>$payment,'state'=>$state,'detail'=>$detail];
  }
  fclose($fh);
 } catch (Throwable $e) {$error=$e->getMessage();$results=[];}
}
$token=csrf();
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>R22 · Statement Preview</title><link rel="stylesheet" href="/assets/css/r22-control.css?v=2"><link rel="stylesheet" href="/assets/css/wn-r22-shared-sidebar.css?v=2202"><style>main{min-width:0}.r227-panel{background:#fff;border:1px solid #dbe5f1;border-radius:16px;padding:22px;margin:20px 0;color:#193454}.r227-panel p{color:#45617d}.r227-panel input{padding:10px;border:1px solid #c8d7e8;border-radius:8px;max-width:100%}.r227-panel button{background:#1558c2;color:white;border:0;padding:12px 20px;border-radius:9px;font-weight:700;cursor:pointer}.r227-scroll{overflow-x:auto}table{width:100%;border-collapse:collapse}th,td{padding:12px;text-align:left;border-bottom:1px solid #e3eaf4;color:#173454!important;font-size:13px!important}th{background:#f0f5fc}.r227-error{color:#9d2929;font-weight:700}.r227-counts{display:flex;gap:12px;flex-wrap:wrap}.r227-counts span{background:#edf4ff;padding:9px 12px;border-radius:9px;font-weight:700}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main><header><small>WEBNEXUS / R22</small><h1>Provider Statement · CSV Preview</h1><p>Ασφαλής, προσωρινή σύγκριση εξωτερικού CSV με τις τοπικές πληρωμές.</p><strong class="pill">READ ONLY · NO UPLOAD STORAGE · NO REFUNDS</strong></header><section class="r227-panel"><h2>Έλεγχος CSV</h2><p>Απαιτούμενες κεφαλίδες: <code>gateway_reference,gross,fee,currency</code>. Ποσά με τελεία, π.χ. <code>10.50</code>. Μέγιστο 500 γραμμές / 2 MB. Μην ανεβάζεις αρχεία με προσωπικά δεδομένα πελατών.</p><form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="<?=h227($token)?>"><input type="file" name="statement" accept=".csv,text/csv" required> <button type="submit">Προεπισκόπηση συμφωνίας</button></form><?php if($error): ?><p class="r227-error"><?=h227($error)?></p><?php endif; ?></section><?php if($results): ?><section class="r227-panel"><h2>Αποτέλεσμα (<?=count($results)?> γραμμές)</h2><div class="r227-counts"><?php foreach($counts as $state=>$count): ?><span><?=h227(strtoupper($state))?>: <?= $count ?></span><?php endforeach; ?></div><p>Το «MATCHED» επιβεβαιώνει μόνο σύμπτωση τοπικών πεδίων. Δεν επαληθεύει την προέλευση του CSV, την εκκαθάριση ή την πίστωση στον τραπεζικό λογαριασμό. Καμία εγγραφή στη βάση.</p><div class="r227-scroll"><table><thead><tr><th>Γραμμή</th><th>Reference</th><th>Gross</th><th>Fee</th><th>Currency</th><th>Payment</th><th>Έλεγχος</th></tr></thead><tbody><?php foreach($results as $r): ?><tr><td><?= (int)$r['line'] ?></td><td><?=h227($r['ref'])?></td><td><?=h227($r['gross'])?></td><td><?=h227($r['fee'])?></td><td><?=h227($r['currency'])?></td><td><?=h227($r['payment'])?></td><td><strong><?=h227(strtoupper($r['state']))?></strong><div><?=h227($r['detail'])?></div></td></tr><?php endforeach; ?></tbody></table></div></section><?php endif; ?><section class="r227-panel"><a href="/admin/r22-reconciliation.php">← Επιστροφή στο Reconciliation Review</a></section></main></body></html>

<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';require_auth();if(!admin()){http_response_code(403);exit('Forbidden');}
require_once __DIR__.'/../includes/quotes.php';
header('Cache-Control: no-store, private');

$id=(int)($_GET['id']??0);
$sample = $id <= 0;
$q=null;$items=[];
if(!$sample){
  try{$q=wn_quote_load($pdo,$id);}catch(Throwable $e){$sample=true;$q=null;}
}

if($sample){
  $q=[
    'quote_number'=>'WN-Q-'.date('Y').'-00128',
    'customer_name'=>'Εταιρεία ΙΚΕ Α.Ε.',
    'customer_email'=>'client@example.com',
    'created_at'=>date('Y-m-d'),
    'valid_until'=>date('Y-m-d',strtotime('+15 days')),
    'payment_method'=>'online',
  ];
  $items=[
    ['description'=>'WEBNEXUS ΙΚΕ · Πακέτο SaaS (πλατφόρμα διαχείρισης)', 'sub'=>'One-off · ΦΠΑ 24%', 'quantity'=>1, 'unit_gross'=>500.0, 'line'=>500.0, 'unit_net'=>403.23, 'vat'=>96.77],
    ['description'=>'Συνδρομή ClubPilot', 'sub'=>'Μηνιαία συνδρομή · 1 μήνας · ΦΠΑ 24%', 'quantity'=>1, 'unit_gross'=>10.0, 'line'=>10.0, 'unit_net'=>8.06, 'vat'=>1.94],
  ];
  $subtotal=array_sum(array_column($items,'line'))/1.24;
  $vatTotal=array_sum(array_column($items,'line'))-$subtotal;
  $total=array_sum(array_column($items,'line'));
}else{
  $subtotal=(float)$q['subtotal_net'];$vatTotal=(float)$q['vat_total'];$total=(float)$q['total_gross'];
  foreach($q['items'] as $i){
    $qty=(float)$i['quantity'];$ug=(float)$i['unit_gross'];
    $sub='';
    $bt=($i['billing_type']??'')==='recurring'?'Recurring · '.(int)($i['billing_interval_months']??0).' μήνες':'One-off';
    $sub=$bt;
    $items[]=['description'=>$i['description'],'sub'=>$sub,'quantity'=>$qty,'unit_gross'=>$ug,'line'=>$qty*$ug,'unit_net'=>(float)$i['unit_net'],'vat'=>(float)$i['vat_amount']];
  }
}
$isCash=($q['payment_method']??'online')==='cash';
$publicUrl=$sample?('https://portal.webnexus.gr/quote.php?t='.bin2hex(random_bytes(32))):wn_quote_public_url($q);
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Mockup Email · <?=e($q['quote_number'])?></title><link rel="stylesheet" href="/assets/css/wn-quote-email.css?v=1"></head><body class="wnmail-page">
<div class="wnmail">
<div class="accent"></div>
<div class="inner">
  <div class="top"><div class="brand">WEB<span style="color:#0b4fd0">NEXUS</span><small>BUILD · CONNECT · GROW</small></div><div style="text-align:right;color:#6b7a93;font-size:12px">webnexus.gr<br>sales@webnexus.gr</div></div>
  <div class="kicker">ΕΜΠΟΡΙΚΗ ΠΡΟΣΦΟΡΑ</div>
  <h1><?=e($q['quote_number'])?></h1>
  <div class="meta"><div><small>Ημερομηνία</small><b><?=e(date('d/m/Y',strtotime((string)$q['created_at'])))?></b></div><div><small>Ισχύει έως</small><b><?=e($q['valid_until']?date('d/m/Y',strtotime((string)$q['valid_until'])):'—')?></b></div></div>
  <p class="hello">Καλησπέρα σας <?=e($q['customer_name'])?>,</p>
  <p style="color:#43567a;font-size:14px;margin:0">Σας αποστέλλουμε την προσφορά <b><?=e($q['quote_number'])?></b> της WebNexus με τα παρακάτω προϊόντα/υπηρεσίες.</p>
  <table class="items"><thead><tr><th>Προϊόν / Υπηρεσία</th><th>Ποσ.</th><th>Τιμή</th><th>Αξία</th></tr></thead><tbody>
  <?php foreach($items as $it):?><tr><td><b><?=e($it['description'])?></b><?php if(!empty($it['sub'])):?><span class="sub"><?=e($it['sub'])?></span><?php endif;?></td><td><?=number_format((float)$it['quantity'],0,',','.')?></td><td><?=number_format((float)$it['unit_gross'],2,',','.')?> €</td><td><b><?=number_format((float)$it['line'],2,',','.')?> €</b></td></tr><?php endforeach;?>
  </tbody></table>
  <div class="totals"><div class="sum"><div class="sumrow"><span>Καθαρή αξία</span><b><?=number_format($subtotal,2,',','.')?> €</b></div><div class="sumrow"><span>ΦΠΑ</span><b><?=number_format($vatTotal,2,',','.')?> €</b></div><div class="sumrow total"><span>Σύνολο</span><span><?=number_format($total,2,',','.')?> €</span></div></div></div>
  <div class="pay"><?php if($isCash):?><b>Τρόπος πληρωμής:</b> μετρητά. Ο σύνδεσμος ζητά αποδοχή της χρέωσης και έναρξης υλοποίησης, χωρίς online πληρωμή. Η είσπραξη καταγράφεται χωριστά.<?php else:?><b>Τρόπος πληρωμής:</b> κάρτα (Revolut) ή τραπεζική κατάθεση κατά την αποδοχή. Δεν αποθηκεύουμε στοιχεία κάρτας.<?php endif;?></div>
  <div class="cta"><a href="<?=e($publicUrl)?>">Προβολή &amp; Αποδοχή προσφοράς →</a></div>
</div>
<div class="foot"><b>WebNexus</b> · Build · Connect · Grow<br>Η προσφορά ισχύει έως την ημερομηνία λήξης. Οι τιμές περιλαμβάνουν ΦΠΑ.</div>
</div>
<p class="wnmail-note"><?php if($sample):?>MOCKUP — ενδεικτικά δεδομένα (δεν είναι πραγματική προσφορά). Χρησιμοποίησε <b>?id=ΑΡΙΘΜΟΣ</b> για προεπισκόπηση πραγματικής προσφοράς.<?php else:?>#προεπισκόπηση Email για την προσφορά #<?=(int)$id?>.<?php endif;?></p>
</body></html>
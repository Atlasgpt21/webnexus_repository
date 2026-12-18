<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; frame-ancestors 'none'");

$required=[
 'orders'=>['id','user_id','total','currency','status','payment_status','provisioning_status','order_source'],
 'order_items'=>['id','order_id','item_type','description','reference','quantity','unit_gross','unit_net','vat_pct','vat_amount','hosting_package_id','billing_type','billing_interval_months'],
 'domain_registration_snapshots'=>['order_id','order_item_id','domain','registration_months','registration_years','nameserver1','nameserver2','registrant_json','registrant_confirmed','registrar_provider'],
 'domains'=>['id','domain'],
 'users'=>['id','name','email','role','status'],
 'wn_pointer_domain_quotes'=>['domain','registration_months','cost_minor','gross_minor','vat_basis_points','revision','expires_at'],
 'wn_live_order_authorizations'=>['order_id','order_hash','authorization_type','authorized_by','reason','authorized_at'],
 'wn_store_checkout_details'=>['order_id','user_id','billing_type','billing_name','billing_email','company_name','tax_id','tax_office','billing_address','billing_city','billing_postcode','payment_method','live_payment_enabled','live_provisioning_enabled','created_at'],
 'wn_bank_transfer_orders'=>['order_id','payment_method','mail_state','attempted_at','sent_at','last_error'],
 'wn_order_legal_acceptances'=>['order_id','user_id','checkout_channel','terms_version','terms_url','privacy_version','privacy_url','accepted_terms','privacy_notice_acknowledged','accepted_at'],
 'wn_bank_transfer_credits'=>['order_id','payment_id','customer_id','amount_minor'],
 'payments'=>['id','order_id','user_id','gateway','gateway_reference','amount','fee_amount','currency','status','mode','paid_at'],
 'payment_gateways'=>['gateway','enabled','mode'],
 'wn_revolut_checkout_attempts'=>['id','order_id','user_id','attempt_key','amount_minor','currency','provider_order_id','checkout_url','status','created_at','updated_at'],
 'wn_revolut_production_transactions'=>['id','provider','environment','provider_order_id','webnexus_order_id','amount_minor','currency','merchant_reference','state'],
 'wn_revolut_production_settlement_audit'=>['id','transaction_id','event_type','reason_code','evidence_sha256'],
 'portal_notifications'=>['notification_type','severity','title','message','link_url','dedupe_key'],
 'wn_pointer_manual_orders'=>['order_id','order_item_id','domain','state'],
 'wn_pointer_notice_outbox'=>['id','order_id','state','claimed_at','finished_at','error_code'],
 'audit_log'=>['user_id','event','ip','meta','created_at'],
];
$unique=[
 'orders'=>[['id']], 'order_items'=>[['id']], 'domain_registration_snapshots'=>[['order_item_id']],
 'domains'=>[['domain']], 'wn_pointer_domain_quotes'=>[['domain']], 'wn_live_order_authorizations'=>[['order_id']],
 'payments'=>[['id'],['gateway','gateway_reference']], 'payment_gateways'=>[['gateway']],
 'wn_revolut_checkout_attempts'=>[['id'],['attempt_key'],['provider_order_id']],
 'wn_revolut_production_transactions'=>[['id'],['provider','environment','provider_order_id']],
 'wn_revolut_production_settlement_audit'=>[['id']], 'portal_notifications'=>[['dedupe_key']],
 'wn_pointer_manual_orders'=>[['order_item_id']], 'wn_pointer_notice_outbox'=>[['order_id']],
];
$checks=[];
try {
 foreach ($required as $table=>$columns) {
  $s=$pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
  $s->execute([$table]); $engine=$s->fetchColumn();
  $s=$pdo->prepare('SELECT COLUMN_NAME,DATA_TYPE,CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
  $s->execute([$table]); $rows=$s->fetchAll(PDO::FETCH_ASSOC); $byName=[];
  foreach ($rows as $row) $byName[$row['COLUMN_NAME']]=$row;
  $missing=array_values(array_diff($columns,array_keys($byName)));
  $detail=$engine===false ? ' (table missing)' : ((strcasecmp((string)$engine,'InnoDB')!==0 ? ' (not InnoDB)' : '').($missing ? ' (missing: '.implode(', ', $missing).')' : ''));
  $checks[]=['label'=>$table.' / InnoDB + columns'.$detail,'ok'=>strcasecmp((string)$engine,'InnoDB')===0 && $missing===[]];
  if ($table==='wn_revolut_checkout_attempts') {
   $url=$byName['checkout_url']??[];
   $checks[]=['label'=>'Revolut checkout URL capacity >= 2048','ok'=>strtolower((string)($url['DATA_TYPE']??''))==='varchar' && (int)($url['CHARACTER_MAXIMUM_LENGTH']??0)>=2048];
  }
  if (!isset($unique[$table])) continue;
  $s=$pdo->prepare('SELECT INDEX_NAME,SEQ_IN_INDEX,COLUMN_NAME,NON_UNIQUE,SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
  $s->execute([$table]); $groups=[];
  foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $row) {
   $key=(string)$row['INDEX_NAME'];
   if ((int)$row['NON_UNIQUE']!==0 || $row['SUB_PART']!==null || !is_string($row['COLUMN_NAME'])) { $groups[$key]['invalid']=true; continue; }
   $groups[$key]['columns'][(int)$row['SEQ_IN_INDEX']]=$row['COLUMN_NAME'];
  }
  foreach ($unique[$table] as $expected) {
   $found=false;
   foreach ($groups as $group) {
    if (!empty($group['invalid'])) continue;
    $parts=$group['columns']??[]; ksort($parts);
    if (array_values($parts)===$expected) { $found=true; break; }
   }
   $checks[]=['label'=>$table.' / UNIQUE '.implode(',',$expected),'ok'=>$found];
  }
 }
} catch (Throwable $e) {
 error_log('Pointer/Revolut deployment check: '.get_class($e));
 $checks[]=['label'=>'Database metadata inspection','ok'=>false];
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Έλεγχος εγκατάστασης Pointer και Revolut</title></head><body>
<main><h1>Έλεγχος βάσης πριν την εγκατάσταση</h1>
<p>Μόνο ανάγνωση της δομής. Δεν προβάλλονται εγγραφές, κλειδιά ή προσωπικά στοιχεία. Δεν γίνεται χρέωση ή αλλαγή ρυθμίσεων.</p>
<p>Τα HOLD για νέους πίνακες μπορεί να είναι αναμενόμενα πριν εγκατασταθούν οι αντίστοιχες migrations.</p>
<ul><?php foreach ($checks as $check): ?><li><?=htmlspecialchars($check['label'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')?>: <strong><?=$check['ok']?'PASS':'HOLD'?></strong></li><?php endforeach; ?></ul>
<p>Ο έλεγχος δεν αποδεικνύει λειτουργία πληρωμής, αποστολή email ή εκτέλεση cron.</p></main></body></html>

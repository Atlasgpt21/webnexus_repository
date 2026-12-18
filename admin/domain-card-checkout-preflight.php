<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
$checks=[];
function check_item(string $name, bool $ok, string $detail): void { global $checks; $checks[]=[$name,$ok,$detail]; }
function has_table(PDO $pdo,string $name):bool { $s=$pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');$s->execute([$name]);return (int)$s->fetchColumn()===1; }
function has_cols(PDO $pdo,string $table,array $cols):bool {if(!has_table($pdo,$table))return false;$s=$pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');$s->execute([$table]);$existing=$s->fetchAll(PDO::FETCH_COLUMN);return count(array_diff($cols,$existing))===0;}
$tables=[
 'orders'=>['id','user_id','total','currency','payment_status','provisioning_status'],
 'order_items'=>['order_id','item_type','reference','unit_gross'],
 'payments'=>['order_id','gateway','gateway_reference','status','mode'],
 'domain_registration_snapshots'=>['order_id','order_item_id','domain','registrant_json'],
 'domain_pricing'=>['tld','registration_price','active'],
 'wn_revolut_webhook_events'=>['environment','event_fingerprint','processing_status','lease_token'],
];
try {foreach($tables as $t=>$cols)check_item('Schema: '.$t,has_cols($pdo,$t,$cols),'Required columns present (read-only check)');
 $root=dirname(__DIR__);
 foreach(['api/v1/store/checkout.php','api/v1/payments/create.php','includes/revolut-sandbox-client.php','includes/revolut-webhook-intake-coordinator.php','includes/pointer-domain-connector.php'] as $p)check_item('Code: '.$p,is_file($root.'/'.$p),'File present');
 $client=$root.'/includes/revolut-sandbox-client.php';
 if(is_file($client)){require_once $client;check_item('Revolut Sandbox credential',WnRevolutSandboxClient::keyConfigured(),'Configured server-side; key never displayed');}
 else check_item('Revolut Sandbox credential',false,'Client file unavailable');
} catch(Throwable $e) {check_item('Database inspection',false,'Inspection failed; no database writes attempted');}
$pass=count(array_filter($checks,fn($c)=>$c[1]));$total=count($checks);
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>WebNexus | Domain Card Checkout Preflight</title><style>body{font:15px system-ui,Arial;background:#0b1220;color:#e7edf7;margin:0;padding:36px 16px}.wrap{max-width:880px;margin:auto}.card{background:#152139;border:1px solid #2c3c56;border-radius:16px;padding:24px}h1{margin:0 0 8px;font-size:25px}p{color:#b9c7dc}table{width:100%;border-collapse:collapse;margin-top:20px}td{padding:12px 8px;border-bottom:1px solid #304059}.ok{color:#65dfab;font-weight:700}.bad{color:#ffb0ad;font-weight:700}.note{font-size:13px}code{color:#d3e6ff}</style><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><div class="card"><h1>Domain + Revolut Card Checkout</h1><p>Admin-only, read-only preflight • No provider calls, orders, payments, registration or provisioning.</p><h2><?= $pass ?>/<?= $total ?> checks PASS</h2><table><tbody><?php foreach($checks as [$name,$ok,$detail]): ?><tr><td><?=e($name)?><div class="note"><?=e($detail)?></div></td><td class="<?= $ok?'ok':'bad' ?>"><?= $ok?'PASS':'FAIL' ?></td></tr><?php endforeach; ?></tbody></table><p class="note">This is a compatibility preflight, not a payment or registration test. Remove this temporary file after sharing the results.</p></div></main><script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>

<?php
require __DIR__.'/../includes/bootstrap.php';
require_auth();if(!admin()){http_response_code(403);exit('Forbidden');}
require_once __DIR__.'/../includes/iphost-registrar-read.php';
$resource=(string)($_GET['view']??'domains');
if(!in_array($resource,['domains','orders','contacts','accounts','countries'],true))$resource='domains';
$domain=strtolower(trim((string)($_GET['domain']??'')));
$requested=isset($_GET['load']);$ok=false;$data=[];$error='';
if($requested){[$ok,$data,$error]=wn_iphost_registrar_read($pdo,$resource,$domain!==''?$domain:null);}
function wn_iphost_safe_field(string $resource,string $key,$value): bool {
 // Strict allowlist: never display unexpected scalar API fields, even if renamed.
 $allowed=[
  'domains'=>['id','name','status','started_at','expires_at','hasAutorenewEnabled'],
  'orders'=>['id','order_id','status','created_at','updated_at'],
  'contacts'=>['id'],
  'accounts'=>['id','status'],
  'countries'=>['id','code','name']
 ];
 return in_array($key,$allowed[$resource]??[],true) && (is_scalar($value)||$value===null);
}
function wn_iphost_structure(array $data): array {
 // Inspect container shapes only, never return keys, values or identifiers.
 $out=[];
 $walk=function($node,string $path,int $depth) use (&$walk,&$out): void {
  if(count($out)>=35)return;
  if(is_array($node)){
   $kind=array_is_list($node)?'list':'object';
   $out[]=['field'=>$path,'type'=>$kind,'count'=>count($node)];
   if($depth>=3)return;
   $i=0;
   foreach($node as $value){
    if($i>=8||count($out)>=35)break;
    $i++;
    $walk($value,$path.' / Field '.$i,$depth+1);
   }
  } else {
   $kind=is_bool($node)?'boolean':(is_null($node)?'null':(is_int($node)||is_float($node)?'number':'text'));
   $out[]=['field'=>$path,'type'=>$kind,'count'=>null];
  }
 };
 $i=0;
 foreach($data as $value){
  if($i>=8||count($out)>=35)break;
  $i++;
  $walk($value,'Field '.$i,1);
 }
 return $out;
}
function wn_iphost_rows(array $data,string $resource): array {
 $key=['domains'=>'domains','orders'=>'orders','contacts'=>'contacts','accounts'=>'accounts','countries'=>'countries'][$resource];
 $container=$data[$key]??null;
 if($resource==='domains' && isset($data['domain']) && is_array($data['domain']))return [$data['domain']];
 if(!is_array($container))return [];
 $rows=$container['data']??$container;
 if(!is_array($rows)||!array_is_list($rows))return [];
 return array_slice(array_values(array_filter($rows,'is_array')),0,100);
}
function wn_iphost_count(array $data,string $resource): ?int {
 $key=['domains'=>'domains','orders'=>'orders','contacts'=>'contacts','accounts'=>'accounts','countries'=>'countries'][$resource];
 if(!isset($data[$key])||!is_array($data[$key]))return null;
 $container=$data[$key];
 $rows=$container['data']??$container;
 if(!is_array($rows)||!array_is_list($rows))return null;
 return count($rows);
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>IPHOST Registrar | WebNexus</title><link rel="stylesheet" href="/assets/css/webnexus-v2.css?v=0.4.0-beta-r18.2"><link rel="stylesheet" href="/assets/css/wn-premium-r21.css?v=2101"><link rel="stylesheet" href="/assets/css/wn-r21-final-contrast.css?v=2120"><style>.ipwrap{max-width:1180px;margin:24px auto;padding:0 18px}.ipcard{background:#fff;border:1px solid #dbe5f1;border-radius:16px;padding:24px;margin:16px 0;color:#10274a}.ipnav{display:flex;gap:10px;flex-wrap:wrap}.ipnav a,.ipbtn{display:inline-block;background:#155bd6;color:#fff;padding:10px 16px;border:0;border-radius:8px;text-decoration:none;cursor:pointer}.ipnav a.active{background:#0b2649}.iptable{width:100%;border-collapse:collapse}.iptable th,.iptable td{padding:10px;text-align:left;border-bottom:1px solid #e6edf6;overflow-wrap:anywhere}.iptable th{color:#355374}.ipalert{background:#fff3e8;padding:15px;border-radius:8px;color:#93420c}.ipmuted{color:#5b718c}.ipcard input{padding:10px;border:1px solid #cbd8e9;border-radius:8px;max-width:100%;width:320px}.iptablewrap{overflow-x:auto} .iphero{background:linear-gradient(110deg,#10274a,#1e5ab0);border-radius:18px;padding:32px 36px;color:#fff!important;min-height:150px}.iphero h1,.iphero .wn22-overline,.iphero .wn22-hero-sub{color:#fff!important}.iphero h1{margin:12px 0;font-size:30px}.ipdiag{margin-top:18px;border:1px solid #dbe5f1;background:#f7faff;border-radius:10px;padding:14px}.ipdiag summary{cursor:pointer;font-weight:700}.ipdiag table{margin-top:12px;width:100%;border-collapse:collapse}.ipdiag th,.ipdiag td{text-align:left;padding:7px;border-bottom:1px solid #dbe5f1}</style><link rel="stylesheet" href="/assets/css/w
n-r22-approved-sidebar.css?v=2301"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body class="wn-r21 security-page">
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="security-content"><div class="ipwrap"><section class="iphero"><div class="wn22-hero-copy"><div class="wn22-overline">WEBNEXUS / REGISTRAR</div><h1>IPHOST Registrar</h1><div class="wn22-hero-sub">Προβολή στοιχείων παρόχου — μόνο ανάγνωση</div></div></section><div class="ipcard"><strong>SAFE MODE — NO REGISTRATIONS / RENEWALS / TRANSFERS</strong><p class="ipmuted">Αυτή η σελίδα πραγματοποιεί μόνο GET προς το API της IPHOST. Δεν δημιουργεί παραγγελίες, δεν αλλάζει DNS και δεν προκαλεί χρεώσεις. Η προβολή δεδομένων εξαρτάται από τα δικαιώματα του API Token.</p><div class="ipnav"><?php foreach(['domains'=>'Domains','orders'=>'Orders','contacts'=>'Contacts','accounts'=>'Accounts','countries'=>'Countries'] as $key=>$label):?><a class="<?=$resource===$key?'active':''?>" href="?view=<?=e($key)?>"><?=e($label)?></a><?php endforeach;?></div></div><section class="ipcard"><h2><?=e(ucfirst($resource))?></h2><form method="get"><input type="hidden" name="view" value="<?=e($resource)?>"><input type="hidden" name="load" value="1"><?php if($resource==='domains'):?><label>Συγκεκριμένο domain (προαιρετικά): <input type="text" name="domain" placeholder="example.gr" value="<?=e($domain)?>"></label><?php endif;?><button class="ipbtn" type="submit">Ανάκτηση από IPHOST (GET)</button></form><?php if($requested):?><?php if(!$ok):?><p class="ipalert"><?=e($error)?></p><?php else:?><?php $rows=wn_iphost_rows($data,$resource);?><p class="ipmuted">Επιτυχής απάντηση IPHOST. Εμφανίζονται έως 100 εγγραφές και μόνο μη ευαίσθητα πεδία.</p><?php if(!$rows):?><p><?=wn_iphost_count($data,$resource)===0?'Η IPHOST επέστρεψε κενή λίστα για αυτή την ενότητα.':'Δεν αναγνωρίστηκε λίστα εγγραφών στη συγκεκριμένη απάντηση.'?></p><details class="ipdiag"><summary>Διαγνωστικά δομής απάντησης (χωρίς δεδομένα)</summary><p class="ipmuted">Εμφανίζονται μόνο τύποι, θέσεις και πλήθος στοιχείων έως 3 επίπεδα, ποτέ ονόματα πεδίων ή τιμές. Μπορείς να στείλεις screenshot αυτής της ενότητας.</p><table><thead><tr><th>Θέση</th><th>Τύπος</th><th>Πλήθος</th></tr></thead><tbody><?php foreach(wn_iphost_structure($data) as $part):?><tr><td><?=e($part['field'])?></td><td><?=e($part['type'])?></td><td><?=e($part['count']===null?'—':(string)$part['count'])?></td></tr><?php endforeach;?></tbody></table></details><?php else:?><?php $keys=[];foreach($rows as $row){foreach($row as $k=>$v){if(wn_iphost_safe_field($resource,(string)$k,$v))$keys[(string)$k]=true;}}$keys=array_slice(array_keys($keys),0,15);?><div class="iptablewrap"><table class="iptable"><thead><tr><?php foreach($keys as $key):?><th><?=e($key)?></th><?php endforeach;?></tr></thead><tbody><?php foreach($rows as $row):?><tr><?php foreach($keys as $key):?><td><?=e(isset($row[$key])&&is_scalar($row[$key])?(string)$row[$key]:'—')?></td><?php endforeach;?></tr><?php endforeach;?></tbody></table></div><?php endif;?><?php endif;?><?php endif;?></section><p class="ipmuted">Επιστροφή: <a href="/admin/providers.php">Provider Integrations</a> · <a href="/domain-search.php">Έλεγχος διαθεσιμότητας</a></p></div></main></body></html>

<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/providers.php';

$expected = [
    'WN_START' => ['disk'=>750,'bandwidth'=>15360,'email'=>3,'database'=>1],
    'WN_BUSINESS' => ['disk'=>2048,'bandwidth'=>40960,'email'=>10,'database'=>5],
    'WN_PRO' => ['disk'=>10240,'bandwidth'=>204800,'email'=>0,'database'=>0],
];
$result = null;
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) { $error='Security token expired. Refresh and retry.'; }
    else {
        try {
            [$ok,$data,$message] = whm_api_read($pdo,'listpkgs');
            if (!$ok) { $error='WHM listpkgs failed: '.$message; }
            else {
                $raw=$data['pkg']??null;
                if (!is_array($raw)) { $error='WHM response does not contain a valid package list.'; }
                else {
                    $packages=[];
                    foreach ($raw as $pkg) {
                        if (!is_array($pkg)) continue;
                        $name=(string)($pkg['name']??'');
                        if ($name!=='') $packages[$name]=$pkg;
                    }
                    $result=[];
                    foreach ($expected as $short=>$limits) {
                        $matches=[];
                        foreach ($packages as $name=>$pkg) {
                            if ($name===$short || str_ends_with($name,'_'.$short)) $matches[$name]=$pkg;
                        }
                        if (count($matches)!==1) {
                            $result[]=['short'=>$short,'name'=>count($matches)===0?'Not found':'Ambiguous match','status'=>'FAIL','checks'=>[]];
                            continue;
                        }
                        $name=array_key_first($matches); $pkg=$matches[$name]; $checks=[];
                        $fields=['disk'=>'QUOTA','bandwidth'=>'BWLIMIT','email'=>'MAXPOP','database'=>'MAXSQL'];
                        foreach ($fields as $key=>$field) {
                            $value=$pkg[$field]??$pkg[strtolower($field)]??null;
                            $want=$limits[$key];
                            $actual=($value===null)?'Missing':(string)$value;
                            $unlimited=$value!==null && (in_array(strtolower(trim((string)$value)),['unlimited','∞'],true) || (is_numeric($value) && (int)$value===0));
                            $pass=$value!==null && ($want===0 ? $unlimited : is_numeric($value) && (int)$value===$want);
                            $checks[]=['label'=>$key,'expected'=>$want===0?'Unlimited':(string)$want,'actual'=>$actual,'pass'=>$pass];
                        }
                        $all=true; foreach($checks as $check) if(!$check['pass'])$all=false;
                        $result[]=['short'=>$short,'name'=>$name,'status'=>$all?'PASS':'CHECK','checks'=>$checks];
                    }
                }
            }
        } catch (Throwable $e) { $error='Unable to complete the read-only verification. Check server error logs.'; }
    }
}
function wn_vh(string $s): string {return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WHM Package Verification | WebNexus</title><link rel="stylesheet" href="/assets/css/webnexus-v2.css"><style>body{background:#06111e;color:#eaf4ff;font-family:system-ui,sans-serif}.wrap{max-width:1100px;margin:55px auto;padding:20px}.panel{padding:26px;margin-top:18px}.grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:16px}.tag{font-weight:700}.pass{color:#51e6b2}.fail{color:#ff9a9a}table{width:100%;border-collapse:collapse;margin-top:14px}td,th{text-align:left;padding:9px;border-bottom:1px solid #243b50;font-size:13px}.muted{color:#a8bacd}.action{background:linear-gradient(90deg,#20c8df,#3b9bf4);border:0;border-radius:10px;padding:14px 22px;font-weight:700;cursor:pointer}a{color:#76d9ff}@media(max-width:850px){.grid{grid-template-columns:1fr}}</style><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><p class="muted">WEBNEXUS · SAFE TEST · READ ONLY</p><h1>Verify WHM Packages</h1><p class="muted">Calls WHM listpkgs only. No accounts, packages or settings are created or changed.</p><p><a href="/admin/hosting-packages.php">← Hosting Catalog</a></p><section class="panel"><form method="post"><input type="hidden" name="csrf" value="<?=wn_vh(csrf())?>"><button class="action" type="submit">Verify WHM Packages</button></form><?php if($error!==''):?><p class="fail" role="alert"><?=wn_vh($error)?></p><?php endif;?></section><?php if($result!==null):?><div class="grid"><?php foreach($result as $row):?><section class="panel"><h2><?=wn_vh($row['short'])?></h2><p class="muted"><?=wn_vh($row['name'])?></p><p class="tag <?=$row['status']==='PASS'?'pass':'fail'?>"><?=wn_vh($row['status'])?></p><?php if($row['checks']):?><table><thead><tr><th>Resource</th><th>Expected</th><th>WHM</th><th></th></tr></thead><tbody><?php foreach($row['checks'] as $c):?><tr><td><?=wn_vh($c['label'])?></td><td><?=wn_vh($c['expected'])?></td><td><?=wn_vh($c['actual'])?></td><td class="<?=$c['pass']?'pass':'fail'?>"><?=$c['pass']?'✓':'✕'?></td></tr><?php endforeach;?></tbody></table><?php endif;?></section><?php endforeach;?></div><p class="muted">A PASS verifies only these four WHM limits and the package name. It does not verify reseller capacity, DNS authority, billing, or provisioning.</p><?php endif;?></main><script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>

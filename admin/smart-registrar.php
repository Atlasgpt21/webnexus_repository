<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
// Read-only planning utility. No database writes, no external API requests, no registration.
$tlds=['.gr','.com','.eu','.net'];
$rows=[];$error='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!verify_csrf()) { http_response_code(400); $error='Invalid CSRF token.'; }
    else {
        foreach ($tlds as $tld) {
            $key=substr($tld,1);
            $costs=[];
            foreach (['pointer','hostinger'] as $provider) {
                $raw=trim((string)($_POST[$provider.'_'.$key]??''));
                if ($raw==='') continue;
                $raw=str_replace(',','.',$raw);
                if (!preg_match('/^\d{1,7}(?:\.\d{1,2})?$/D',$raw)) { $error='Invalid cost for '.$tld.'.'; break 2; }
                $costs[$provider]=(float)$raw;
            }
            $saleRaw=trim((string)($_POST['sale_'.$key]??''));
            $sale=null;
            if ($saleRaw!=='') {
                $saleRaw=str_replace(',','.',$saleRaw);
                if (!preg_match('/^\d{1,7}(?:\.\d{1,2})?$/D',$saleRaw)) { $error='Invalid sale price for '.$tld.'.'; break; }
                $sale=(float)$saleRaw;
            }
            $best=count($costs)===2?array_keys($costs,min($costs))[0]:null;
            $rows[$tld]=['costs'=>$costs,'sale'=>$sale,'best'=>$best];
        }
    }
}
function wn_sr_h(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Smart Registrar Preview | WebNexus</title><style>body{margin:0;background:#f4f7fc;color:#142443;font:15px system-ui,Arial}.wrap{max-width:1100px;margin:42px auto;padding:0 18px}.head{display:flex;justify-content:space-between;align-items:center;gap:15px}a{color:#2156ad}.panel{background:white;border:1px solid #dce4f1;border-radius:16px;padding:25px;margin:20px 0;box-shadow:0 7px 30px #1223440b}h1{margin:0;font-size:29px}p{line-height:1.6}.notice{border-left:4px solid #c28c25;background:#fff8e9;padding:12px 16px;border-radius:8px}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:12px;border-bottom:1px solid #e5eaf2}input{width:120px;max-width:100%;box-sizing:border-box;padding:10px;border:1px solid #c8d2e3;border-radius:8px}button{background:#214caa;color:white;border:0;border-radius:9px;padding:12px 19px;font-weight:650;cursor:pointer}.good{color:#14794c;font-weight:700}.muted{color:#64748b;font-size:13px}.scroll{overflow-x:auto}@media(max-width:700px){.wrap{margin:20px auto}table{min-width:680px}}</style><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><div class="head"><h1>WebNexus Smart Registrar</h1><a href="/admin/">← Admin</a></div><p>Pointer + Hostinger · Χειροκίνητη σύγκριση κόστους (προεπισκόπηση)</p><div class="notice"><strong>SAFE MODE:</strong> Καμία κλήση API, χρέωση, κατοχύρωση, ανανέωση, αλλαγή DNS ή αποθήκευση τιμών. Όλα τα ποσά εισάγονται χειροκίνητα για δοκιμή της λογικής επιλογής.</div><?php if($error):?><p role="alert" class="notice"><?=wn_sr_h($error)?></p><?php endif;?><section class="panel"><h2>Σύγκριση ανά κατάληξη</h2><p class="muted">Εισάγετε συγκρίσιμα τελικά κόστη στην ίδια νομισματική μονάδα και με ίδια φορολογική βάση. Κενό πεδίο σημαίνει άγνωστο κόστος, όχι μηδέν. Δεν διατηρούνται μετά την έξοδο.</p><form method="post"><input type="hidden" name="csrf" value="<?=wn_sr_h(csrf())?>"><div class="scroll"><table><thead><tr><th>TLD</th><th>Pointer κόστος (€)</th><th>Hostinger κόστος (€)</th><th>WebNexus πώληση (€)</th></tr></thead><tbody><?php foreach($tlds as $tld):$k=substr($tld,1);?><tr><th><?=wn_sr_h($tld)?></th><?php foreach(['pointer','hostinger','sale'] as $field):$name=$field.'_'.$k;?><td><input inputmode="decimal" name="<?=wn_sr_h($name)?>" aria-label="<?=wn_sr_h($name)?>" placeholder="—" value="<?=wn_sr_h((string)($_POST[$name]??''))?>"></td><?php endforeach;?></tr><?php endforeach;?></tbody></table></div><p><button type="submit">Σύγκριση κόστους</button></p></form></section><?php if($rows && !$error):?><section class="panel"><h2>Αποτέλεσμα προεπισκόπησης</h2><div class="scroll"><table><thead><tr><th>Κατάληξη</th><th>Επιλογή</th><th>Κόστος (€)</th><th>Μικτό περιθώριο (€)</th></tr></thead><tbody><?php foreach($rows as $tld=>$r):$best=$r['best'];$cost=$best!==null?$r['costs'][$best]:null;$margin=$cost!==null&&$r['sale']!==null?$r['sale']-$cost:null;?><tr><th><?=wn_sr_h($tld)?></th><td class="<?=$best!==null?'good':''?>"><?=wn_sr_h($best===null?'Ανεπαρκή στοιχεία':ucfirst($best))?></td><td><?=$cost===null?'—':number_format($cost,2,',','.')?></td><td><?=$margin===null?'—':number_format($margin,2,',','.')?></td></tr><?php endforeach;?></tbody></table></div><p class="muted">Η επιλογή γίνεται μόνο όταν έχουν εισαχθεί κόστη και για τους δύο παρόχους. Σε ισοπαλία προτιμάται η Pointer. Το περιθώριο δεν αποτελεί καθαρό κέρδος.</p></section><?php endif;?></main><script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>

<?php
/** WebNexus Dynamic Pricing Engine v1 — READ ONLY preview; no live price publication. */
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
function wne($v): string { return htmlspecialchars((string)$v, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
function wnm($v): string { return $v===null?'—':number_format((float)$v,2,',','.').' €'; }
function wnc($v): ?float { $v=trim((string)$v); return $v!==''&&is_numeric($v)&&is_finite((float)$v)&&(float)$v>=0 ? (float)$v:null; }
$csv=__DIR__.'/../data/iphost-reseller-pricelist.csv';
$settingsFile=__DIR__.'/../config/iphost-pricing-settings.json';
if (!is_readable($csv) || !is_readable($settingsFile)) { http_response_code(503); exit('Pricing sources unavailable.'); }
$settings=json_decode((string)file_get_contents($settingsFile),true);
if (!is_array($settings)) { http_response_code(503); exit('Invalid pricing settings.'); }
$default=$settings['default_markup']??null;
if (!is_numeric($default)||(float)$default<0||(float)$default>300) { http_response_code(503); exit('Invalid default markup.'); }
$overrides=is_array($settings['overrides']??null)?$settings['overrides']:[];
$f=fopen($csv,'rb');if(!$f){http_response_code(503);exit('Cannot read pricing CSV.');}
$header=fgetcsv($f);if($header&&isset($header[0]))$header[0]=preg_replace('/^\xEF\xBB\xBF/','',$header[0]);
if($header!==['Product','Charge Period','create','renew','transfer','reregister','change_owner']){fclose($f);http_response_code(503);exit('Unexpected pricing CSV format.');}
$rows=[];$seen=[];$issues=[];
while(($r=fgetcsv($f))!==false){
 if($r===[null])continue;
 if(count($r)!==7){$issues[]='Malformed row';continue;}
 $product=mb_strtolower(trim((string)$r[0]),'UTF-8');$period=trim((string)$r[1]);
 if(!preg_match('/^\.[^\s,]+(?:\s+(?:2\s+)?(?:latin|greek)\s+chars)?$/u',$product))continue;
 if(!preg_match('/^(\d+)\s+years?$/i',$period,$m)){if(strcasecmp($period,'year')!==0){$issues[]='Unknown period';continue;}$years=1;}else $years=(int)$m[1];
 if($years<1||$years>20){$issues[]='Out of range period';continue;}
 $key=$product.'|'.$years;if(isset($seen[$key])){$issues[]='Duplicate product and period';continue;}$seen[$key]=true;
 $costs=[];foreach(['create','renew','transfer','reregister','change_owner'] as $i=>$action){$costs[$action]=wnc($r[$i+2]);if(trim((string)$r[$i+2])!==''&&$costs[$action]===null)$issues[]='Invalid cost';}
 $ov=is_array($overrides[$product]??null)?$overrides[$product]:[];
 $active=($ov['active']??true)===true;
 $markup=$ov['markup']??null;if($markup===null)$markup=$default;
 if(!is_numeric($markup)||(float)$markup<0||(float)$markup>300){$issues[]='Invalid category markup';continue;}
 $prices=[];foreach($costs as $action=>$cost){$prices[$action]=$cost===null?null:round($cost*(1+(float)$markup/100)*1.24,2);}
 $rows[]=['product'=>$product,'years'=>$years,'active'=>$active,'markup'=>(float)$markup,'costs'=>$costs,'prices'=>$prices];
 if(count($rows)>20000){$issues[]='Too many rows';break;}
}
fclose($f);
usort($rows,static fn($a,$b)=>[$a['product'],$a['years']]<=>[$b['product'],$b['years']]);
$q=mb_strtolower(trim((string)($_GET['q']??'')),'UTF-8');$q=mb_substr($q,0,80,'UTF-8');
$visible=array_values(array_filter($rows,static fn($r)=>$q===''||str_contains($r['product'],$q)));
$page=max(1,min(100000,(int)($_GET['page']??1)));$size=40;$pages=max(1,(int)ceil(count($visible)/$size));$page=min($page,$pages);$slice=array_slice($visible,($page-1)*$size,$size);
$missing=count(array_filter($rows,static fn($r)=>$r['costs']['create']===null));
$inactive=count(array_filter($rows,static fn($r)=>!$r['active']));
$mtime=filemtime($csv);
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Dynamic Domain Pricing · WebNexus</title><style>
*{box-sizing:border-box}body{margin:0;background:#f1f5fc;color:#14294a;font:15px/1.5 system-ui,Arial,sans-serif}.wrap{max-width:1280px;margin:28px auto;padding:0 20px}.hero{background:linear-gradient(115deg,#11294d,#2860a8);color:#fff;padding:28px;border-radius:17px}h1{margin:5px 0;font-size:27px}.panel{background:#fff;border:1px solid #dce5f2;border-radius:15px;padding:22px;margin-top:16px}.muted{color:#63758f}.hero .muted{color:#d5e6ff}.flag{font-size:12px;font-weight:700;letter-spacing:.06em}.stats{display:flex;gap:12px;flex-wrap:wrap}.stat{flex:1;min-width:150px;padding:15px;border-radius:10px;background:#f3f7fd}.stat b{display:block;font-size:24px}input{padding:10px 12px;border:1px solid #b9c9dd;border-radius:8px;font:inherit}button,a.btn{padding:10px 14px;background:#225da4;color:#fff;border:0;border-radius:8px;text-decoration:none;font:inherit;cursor:pointer}.tablewrap{overflow:auto}table{border-collapse:collapse;width:100%;min-width:850px}th,td{padding:11px 9px;border-bottom:1px solid #e1e9f3;text-align:left;white-space:nowrap}th{font-size:13px;background:#f5f8fd}.no{color:#a22d2d;font-weight:700}.yes{color:#08724e;font-weight:700}.warn{background:#fff7e6;border:1px solid #f0d9a5;padding:13px;border-radius:10px}a{color:#225da4}.pager{display:flex;gap:15px;align-items:center;margin-top:15px}
</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><div class="flag">WEBNEXUS · DYNAMIC PRICING ENGINE · PREVIEW ONLY</div><h1>Δυναμική τιμολόγηση domain</h1><p class="muted">Όλες οι κατηγορίες και διάρκειες IPHOST · καθαρό κόστος + προσαύξηση + ΦΠΑ 24%</p><strong>ΚΑΜΙΑ ΕΝΗΜΕΡΩΣΗ LIVE ΤΙΜΩΝ / CHECKOUT / ΠΑΡΑΓΓΕΛΙΩΝ</strong></header>
<section class="panel"><div class="stats"><div class="stat">Κατηγορίες / διάρκειες<b><?=count($rows)?></b></div><div class="stat">Γενική προσαύξηση<b><?=wne($default)?>%</b></div><div class="stat">Χωρίς κόστος create<b><?= $missing ?></b></div><div class="stat">Ανενεργές<b><?= $inactive ?></b></div></div><p class="muted">Τελευταία τοπική ενημέρωση CSV: <?=wne($mtime?date('d/m/Y H:i:s',$mtime):'άγνωστη')?>. Δεν πραγματοποιείται αυτόματος συγχρονισμός IPHOST σε αυτή την έκδοση.</p></section>
<?php if($issues):?><section class="panel warn"><strong>Προσοχή:</strong> <?=count($issues)?> προβλήματα ποιότητας στον κατάλογο. Μη δημοσιεύσετε τιμές χωρίς έλεγχο.</section><?php endif;?>
<section class="panel"><h2>Προεπισκόπηση λιανικών τιμών</h2><p class="muted">Εφαρμόζεται η προσαύξηση ανά κατηγορία, όπου υπάρχει, διαφορετικά η γενική. Οι τιμές υπολογίζονται από το τρέχον CSV κάθε φορά που ανοίγει η σελίδα. Κενό κόστος = μη διαθέσιμη τιμή.</p><form method="get"><input name="q" value="<?=wne($q)?>" placeholder="Αναζήτηση .gr, .com, .eu..."><button>Αναζήτηση</button></form><div class="tablewrap"><table><thead><tr><th>Κατηγορία</th><th>Διάρκεια</th><th>Ενεργή</th><th>Markup</th><th>IPHOST create</th><th>Λιανική create</th><th>IPHOST renew</th><th>Λιανική renew</th><th>Λιανική transfer</th></tr></thead><tbody><?php foreach($slice as $r):?><tr><td><b><?=wne($r['product'])?></b></td><td><?=$r['years']?> έτη</td><td class="<?=$r['active']?'yes':'no'?>"><?=$r['active']?'Ναι':'Όχι'?></td><td><?=wne($r['markup'])?>%</td><td><?=wnm($r['costs']['create'])?></td><td><b><?=wnm($r['prices']['create'])?></b></td><td><?=wnm($r['costs']['renew'])?></td><td><b><?=wnm($r['prices']['renew'])?></b></td><td><?=wnm($r['prices']['transfer'])?></td></tr><?php endforeach;?></tbody></table></div><div class="pager"><?php if($page>1):?><a href="?<?=wne(http_build_query(['q'=>$q,'page'=>$page-1]))?>">← Προηγούμενη</a><?php endif;?><span>Σελίδα <?=$page?> / <?=$pages?> · <?=count($visible)?> αποτελέσματα</span><?php if($page<$pages):?><a href="?<?=wne(http_build_query(['q'=>$q,'page'=>$page+1]))?>">Επόμενη →</a><?php endif;?></div></section>
<section class="panel warn"><strong>Απαραίτητο πριν το LIVE:</strong> Αυτό το στάδιο είναι ασφαλής δυναμική προεπισκόπηση. Οι πραγματικές τιμές του <code>domain_pricing</code>, η αναζήτηση και το checkout δεν αλλάζουν. Για πλήρη αυτοματοποίηση απαιτείται επιβεβαιωμένος μηχανισμός λήψης νέου τιμοκαταλόγου IPHOST, έλεγχος αλλαγών/ελαχίστου κέρδους και κοινή πηγή τιμών για search → checkout, με snapshot τιμής ανά παραγγελία.</section><p><a href="/admin/domain-pricing.php">← Διαχείριση τιμοκαταλόγου IPHOST</a></p></main></body></html>

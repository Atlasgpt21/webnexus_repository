<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
$h=static fn(string $value):string=>htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$nav=[
 ['⌂','Επισκόπηση','/admin/'],
 ['▣','Παραγγελίες','/admin/orders.php'],
 ['◉','Πληρωμές','/admin/payments.php'],
 ['♙','Πελάτες','/admin/customers.php'],
 ['◎','Domains','/admin/domain-pricing.php'],
 ['◷','Ανανεώσεις','/admin/renewals.php'],
 ['▤','Τιμολόγηση & οικονομικά','/admin/financial-overview.php'],
 ['♧','Υπηρεσίες','/admin/hosting-packages.php'],
 ['♧','Πάροχοι','/admin/providers.php'],
 ['⚙','Ρυθμίσεις πληρωμών','/admin/payment-settings.php'],
 ['✚','Υγεία συστήματος','/admin/system-health.php'],
 ['⚑','Beta Control','/admin/beta-control.php'],
];
?><!doctype html>
<html lang="el">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Admin mockup | WebNexus</title>
<style>
:root{color-scheme:light;--ink:#17243b;--muted:#758198;--line:#e6eaf0;--paper:#fff;--canvas:#f6f7f9;--nav:#121c2d;--blue:#356df3;--green:#16836b;--amber:#9a5c14;--red:#b84545}
*{box-sizing:border-box}
body{margin:0;background:var(--canvas);color:var(--ink);font:15px/1.55 Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif}
a{color:inherit;text-decoration:none}
.sidebar{position:fixed;inset:0 auto 0 0;width:250px;padding:24px 16px;background:var(--nav);color:#e8eef9;display:flex;flex-direction:column;z-index:5;overflow:auto}
.brand{display:block;padding:2px 12px 29px;font-size:24px;font-weight:850;letter-spacing:-1px}
.brand span{color:#8eafff}
.brand small{display:block;margin-top:3px;color:#8e9bb0;font-size:10px;letter-spacing:1.6px;font-weight:700}
.nav-label{padding:10px 12px;color:#8490a4;font-size:10px;font-weight:800;letter-spacing:1.2px}
.menu{display:grid;gap:4px}
.menu a{display:flex;align-items:center;gap:12px;padding:10px 12px;border:1px solid transparent;border-radius:8px;color:#c0cada;font-size:13px;font-weight:600;transition:background .15s,color .15s}
.menu a:hover{background:#ffffff0b;color:#fff}
.menu a.active{background:#263957;color:#fff;border-color:#334d76}
.symbol{width:20px;text-align:center;color:#a6bbec;font-size:16px}
.side-foot{margin-top:auto;padding:17px 12px 3px;border-top:1px solid #ffffff19;color:#aab5c8;font-size:12px}
.side-foot strong{color:#fff}
.main{min-height:100vh;margin-left:250px}
.topbar{height:66px;padding:0 36px;display:flex;justify-content:space-between;align-items:center;border-bottom:1px solid var(--line);background:#fff}
.crumb{color:var(--muted);font-size:13px}
.crumb strong{color:var(--ink);font-weight:650}
.user{display:flex;align-items:center;gap:11px;font-size:13px;font-weight:650}
.avatar{width:34px;height:34px;border-radius:50%;background:#e8efff;color:#285dd5;display:grid;place-items:center;font-size:12px;font-weight:800}
.content{max-width:1450px;margin:auto;padding:30px 36px 52px}
.demo{display:flex;align-items:center;gap:11px;padding:12px 15px;border:1px solid #f0dfbb;border-radius:9px;background:#fffaf0;color:#74521b;font-size:12px}
.demo .dot{width:8px;height:8px;border-radius:50%;background:#d39a34;flex:none}
.demo b{font-size:11px;letter-spacing:.04em}
.heading{display:flex;justify-content:space-between;align-items:center;gap:20px;margin:29px 0 23px}
.kicker{color:#7283a0;font-size:11px;font-weight:800;letter-spacing:1.1px}
.heading h1{margin:5px 0 5px;font-size:30px;line-height:1.25;letter-spacing:-.7px}
.heading p{margin:0;color:var(--muted);font-size:14px}
.actions{display:flex;gap:9px}
.btn{display:inline-flex;align-items:center;justify-content:center;min-height:40px;padding:0 15px;border:1px solid #dfe4ec;border-radius:8px;background:#fff;color:#34435d;font-size:12px;font-weight:700}
.btn.primary{border-color:var(--blue);background:var(--blue);color:#fff}
.btn:hover{filter:brightness(.97)}
.metrics{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px}
.card,.panel{border:1px solid var(--line);border-radius:11px;background:var(--paper);box-shadow:0 2px 7px #17243b05}
.metric{padding:18px 19px}
.metric-top{display:flex;justify-content:space-between;align-items:center;gap:8px;color:#626f83;font-size:12px;font-weight:600}
.metric-icon{width:32px;height:32px;border-radius:8px;background:#eef2f8;color:#526b97;display:grid;place-items:center;font-size:16px}
.metric strong{display:block;margin:12px 0 3px;font-size:29px;line-height:1.15;letter-spacing:-.6px}
.metric small{color:var(--muted);font-size:11px}
.sample{display:inline-block;margin-left:5px;padding:2px 6px;border-radius:4px;background:#edf0f4;color:#69758a;font-size:9px;font-weight:800;letter-spacing:.3px;vertical-align:middle}
.grid{display:grid;grid-template-columns:minmax(0,1.35fr) minmax(300px,.85fr);gap:15px;margin-top:15px}
.panel{padding:20px}
.panel-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:17px}
.panel-head h2{margin:0;font-size:16px;letter-spacing:-.2px}
.panel-head p{margin:4px 0 0;color:var(--muted);font-size:12px}
.text-link{color:#3265dc;font-size:11px;font-weight:750;white-space:nowrap}
.status-list{display:grid;gap:9px}
.status-row{display:flex;align-items:center;gap:12px;padding:12px;border:1px solid var(--line);border-radius:8px}
.status-icon{width:30px;height:30px;display:grid;place-items:center;border-radius:8px;background:#fff5e6;color:var(--amber);font-size:14px;flex:none}
.status-row.good .status-icon{background:#eaf6f2;color:var(--green)}
.status-copy{min-width:0;flex:1}
.status-copy strong{display:block;font-size:12px}
.status-copy small{display:block;margin-top:3px;color:var(--muted);font-size:11px;line-height:1.45}
.tag{padding:4px 7px;border-radius:5px;background:#fff3df;color:var(--amber);font-size:9px;font-weight:800;white-space:nowrap}
.tag.good{background:#eaf6f2;color:var(--green)}
.tag.locked{background:#fceeee;color:var(--red)}
.quick-grid{display:grid;grid-template-columns:1fr 1fr;gap:9px}
.quick{display:flex;align-items:center;gap:10px;min-height:62px;padding:11px;border:1px solid var(--line);border-radius:8px;font-size:11px;font-weight:700}
.quick:hover{border-color:#c8d6f7;background:#f9faff}
.quick i{width:31px;height:31px;border-radius:8px;background:#eef2f8;color:#526b97;display:grid;place-items:center;font-style:normal;font-size:15px;flex:none}
.quick small{display:block;margin-top:2px;color:var(--muted);font-size:10px;font-weight:500}
.table-wrap{overflow:auto}
table{width:100%;border-collapse:collapse;min-width:550px}
th{padding:10px 12px;text-align:left;border-bottom:1px solid var(--line);color:#818c9d;font-size:10px;font-weight:800;letter-spacing:.5px;text-transform:uppercase}
td{padding:13px 12px;border-bottom:1px solid #eef0f4;font-size:12px}
tbody tr:last-child td{border-bottom:0}
.order-ref{color:#3265dc;font-weight:800}
.subline{display:block;margin-top:2px;color:var(--muted);font-size:10px}
.state{display:inline-flex;padding:5px 8px;border-radius:5px;background:#fff3df;color:var(--amber);font-size:10px;font-weight:750;white-space:nowrap}
.state.done{background:#eaf6f2;color:var(--green)}
.footnote{margin:12px 0 0;color:#8791a0;font-size:10px}
@media(max-width:1100px){.metrics{grid-template-columns:repeat(2,minmax(0,1fr))}.grid{grid-template-columns:1fr}.sidebar{width:225px}.main{margin-left:225px}}
@media(max-width:700px){.sidebar{position:static;width:auto;padding:14px;max-height:none}.brand{padding:2px 8px 13px}.nav-label{display:none}.menu{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:4px;padding-bottom:3px}.menu a{min-width:0;padding:9px 10px}.menu a .symbol{width:auto;flex:none}.side-foot{display:none}.main{margin-left:0}.topbar{height:55px;padding:0 15px}.content{padding:18px 14px 30px}.heading{align-items:flex-start;flex-direction:column;margin:20px 0}.heading h1{font-size:25px}.actions{width:100%}.actions .btn{flex:1}.metrics{gap:9px}.metric{padding:14px}.metric strong{font-size:25px}.panel{padding:15px}.status-row{align-items:flex-start;flex-wrap:wrap}.tag{margin-left:42px}.demo{align-items:flex-start}.user span:last-child{display:none}}
@media(max-width:390px){.metrics{grid-template-columns:1fr}.quick-grid{grid-template-columns:1fr}}
</style>
</head>
<body>
<aside class="sidebar" aria-label="Μενού διαχείρισης">
 <a class="brand" href="/admin/">Web<span>Nexus</span><small>ADMINISTRATION PORTAL</small></a>
 <div class="nav-label">ΚΥΡΙΟ ΜΕΝΟΥ</div>
 <nav class="menu">
 <?php foreach($nav as [$icon,$label,$url]): ?>
 <a class="<?= $url==='/admin/'?'active':'' ?>" href="<?= $h($url) ?>"><span class="symbol" aria-hidden="true"><?= $h($icon) ?></span><?= $h($label) ?></a>
 <?php endforeach; ?>
 </nav>
 <div class="side-foot">Συνδεδεμένος ως<br><strong>Διαχειριστής</strong></div>
</aside>
<div class="main">
 <header class="topbar"><div class="crumb">Διαχείριση <span aria-hidden="true">/</span> <strong>Επισκόπηση</strong></div><div class="user"><span>Διαχειριστής</span><span class="avatar" aria-hidden="true">WN</span></div></header>
 <main class="content">
  <div class="demo"><span class="dot" aria-hidden="true"></span><div><b>MOCKUP · ΔΕΙΓΜΑ ΣΧΕΔΙΑΣΜΟΥ</b> &nbsp; Τα στοιχεία είναι ενδεικτικά, όχι πραγματικά δεδομένα πελατών ή συναλλαγών.</div></div>
  <section class="heading"><div><div class="kicker">ΕΠΙΣΚΟΠΗΣΗ</div><h1>Πίνακας διαχείρισης</h1><p>Μια καθαρή εικόνα των βασικών λειτουργιών και των εκκρεμοτήτων σου.</p></div><div class="actions"><a class="btn" href="/admin/orders.php">Προβολή παραγγελιών</a><a class="btn primary" href="/admin/customers.php">Πελάτες</a></div></section>
  <section class="metrics" aria-label="Ενδεικτικές μετρήσεις">
   <article class="card metric"><div class="metric-top"><span>Νέες παραγγελίες</span><span class="metric-icon" aria-hidden="true">▣</span></div><strong>12 <span class="sample">DEMO</span></strong><small>Απαιτούν έλεγχο</small></article>
   <article class="card metric"><div class="metric-top"><span>Πληρωμές σε εκκρεμότητα</span><span class="metric-icon" aria-hidden="true">◉</span></div><strong>4 <span class="sample">DEMO</span></strong><small>Χωρίς επιβεβαιωμένη εξόφληση</small></article>
   <article class="card metric"><div class="metric-top"><span>Ανανεώσεις 30 ημερών</span><span class="metric-icon" aria-hidden="true">◷</span></div><strong>8 <span class="sample">DEMO</span></strong><small>Domains και υπηρεσίες</small></article>
   <article class="card metric"><div class="metric-top"><span>Ειδοποιήσεις</span><span class="metric-icon" aria-hidden="true">♢</span></div><strong>3 <span class="sample">DEMO</span></strong><small>Χρειάζονται την προσοχή σου</small></article>
  </section>
  <div class="grid">
   <section class="panel"><div class="panel-head"><div><h2>Εκκρεμότητες</h2><p>Σημεία που χρειάζονται ενέργεια πριν την παραγωγική λειτουργία.</p></div><a class="text-link" href="/admin/system-health.php">Υγεία συστήματος →</a></div>
    <div class="status-list">
     <a class="status-row" href="/admin/wn-domain-pricing-live-readiness.php"><span class="status-icon" aria-hidden="true">!</span><span class="status-copy"><strong>Έγκριση τιμοκαταλόγου domains</strong><small>Επιβεβαίωση κόστους, περιθωρίου και φορολογικού χειρισμού.</small></span><span class="tag">ΕΚΚΡΕΜΕΙ</span></a>
     <a class="status-row" href="/admin/r22-production-readiness.php"><span class="status-icon" aria-hidden="true">◉</span><span class="status-copy"><strong>Production πληρωμές</strong><small>Checkout και settlement παραμένουν κλειδωμένα μέχρι την ολοκλήρωση δοκιμών.</small></span><span class="tag locked">ΚΛΕΙΔΩΜΕΝΟ</span></a>
     <a class="status-row" href="/admin/iphost-live-readiness.php"><span class="status-icon" aria-hidden="true">◎</span><span class="status-copy"><strong>Κατοχύρωση IPHOST</strong><small>Απαιτείται end-to-end έλεγχος πριν από πραγματικές καταχωρίσεις.</small></span><span class="tag locked">ΚΛΕΙΔΩΜΕΝΟ</span></a>
     <a class="status-row good" href="/admin/providers.php"><span class="status-icon" aria-hidden="true">✓</span><span class="status-copy"><strong>Ρυθμίσεις παρόχων</strong><small>Προβολή συνδέσεων και διαθέσιμων διαγνωστικών ελέγχων.</small></span><span class="tag good">ΠΡΟΒΟΛΗ</span></a>
    </div>
   </section>
   <section class="panel"><div class="panel-head"><div><h2>Γρήγορη πρόσβαση</h2><p>Συχνές λειτουργίες διαχείρισης</p></div></div>
    <div class="quick-grid">
     <a class="quick" href="/admin/orders.php"><i aria-hidden="true">▣</i><span>Παραγγελίες<small>Προβολή και έλεγχος</small></span></a>
     <a class="quick" href="/admin/customers.php"><i aria-hidden="true">♙</i><span>Πελάτες<small>Λογαριασμοί πελατών</small></span></a>
     <a class="quick" href="/admin/payments.php"><i aria-hidden="true">◉</i><span>Πληρωμές<small>Ιστορικό και κατάσταση</small></span></a>
     <a class="quick" href="/admin/invoicing.php"><i aria-hidden="true">▤</i><span>Παραστατικά<small>Εκκρεμής τιμολόγηση</small></span></a>
     <a class="quick" href="/admin/renewals.php"><i aria-hidden="true">◷</i><span>Ανανεώσεις<small>Προσεχείς λήξεις</small></span></a>
     <a class="quick" href="/admin/providers.php"><i aria-hidden="true">♧</i><span>Πάροχοι<small>Σύνδεση και ρυθμίσεις</small></span></a>
    </div>
   </section>
  </div>
  <section class="panel" style="margin-top:15px"><div class="panel-head"><div><h2>Πρόσφατες παραγγελίες</h2><p>Δείγμα παρουσίασης του πίνακα παραγγελιών</p></div><a class="text-link" href="/admin/orders.php">Όλες οι παραγγελίες →</a></div>
   <div class="table-wrap"><table><thead><tr><th>Παραγγελία</th><th>Πελάτης</th><th>Ημερομηνία</th><th>Σύνολο</th><th>Κατάσταση</th></tr></thead><tbody>
    <tr><td><span class="order-ref">DEMO-1042</span><span class="subline">Κατοχύρωση domain</span></td><td>Παράδειγμα πελάτη</td><td>Σήμερα</td><td>—</td><td><span class="state">Προς έλεγχο</span></td></tr>
    <tr><td><span class="order-ref">DEMO-1041</span><span class="subline">Υπηρεσία hosting</span></td><td>Δοκιμαστικός λογαριασμός</td><td>Χθες</td><td>—</td><td><span class="state done">Ολοκληρώθηκε</span></td></tr>
   </tbody></table></div><p class="footnote">Τα παραδείγματα είναι μόνο για την προεπισκόπηση. Το mockup δεν διαβάζει, τροποποιεί ή δημιουργεί δεδομένα στη βάση.</p>
  </section>
 </main>
</div>
</body>
</html>

<?php
declare(strict_types=1);
/** WebNexus read-only safety diagnostic. Temporary file: /portal/admin/webnexus-safe-test-diagnostic.php */
require dirname(__DIR__) . '/includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, private, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header('Content-Security-Policy: default-src \'none\'; style-src \'unsafe-inline\'; base-uri \'none\'; form-action \'none\'; frame-ancestors \'none\'');
function esc_diag(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
$checks = [];
$prod = getenv('WN_R22_PRODUCTION_ENABLED') === 'yes';
$pilot = getenv('WN_R22_PILOT_ORDER_ID') === '17';
$refund = getenv('WN_R22_LIVE_REFUNDS_ENABLED') === 'yes';
$checks[] = ['General Revolut Production', !$prod, $prod ? 'ENABLED — stop' : 'Disabled'];
$checks[] = ['Revolut pilot order #17', !$pilot, $pilot ? 'CONFIGURED — live pilot may be possible' : 'Not configured'];
$checks[] = ['Live refunds', !$refund, $refund ? 'ENABLED — stop' : 'Disabled'];
try {
    $mode = function_exists('paypal_mode') ? strtolower((string)paypal_mode($pdo)) : 'unknown';
    $checks[] = ['PayPal mode', $mode === 'sandbox', $mode === 'sandbox' ? 'Sandbox' : ($mode === 'unknown' ? 'Cannot determine' : 'NOT sandbox')];
} catch (Throwable $e) { $checks[] = ['PayPal mode', false, 'Cannot determine']; }
$checkout = dirname(__DIR__) . '/api/v1/store/checkout.php';
$source = is_readable($checkout) ? (string)file_get_contents($checkout) : '';
$iphost = $source !== '' && str_contains($source, 'wn_iphost_check(') && str_contains($source, 'wn_iphost_retail_preview(') && !str_contains($source, 'pointer_domain_check(');
$checks[] = ['Checkout IPHOST implementation', $iphost, $iphost ? 'IPHOST functions present; Pointer domain check absent' : 'Not confirmed — inspect checkout.php'];
$checks[] = ['IPHOST helper files', is_readable(dirname(__DIR__).'/includes/iphost-domain.php') && is_readable(dirname(__DIR__).'/includes/wn-iphost-retail-preview.php'), 'Presence only (not a live API test)'];
$all = !in_array(false, array_column($checks, 1), true);
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>WebNexus · Safe Test Diagnostic</title><style>body{background:#07111f;color:#eef6ff;font:16px system-ui,sans-serif;margin:0;padding:35px 16px}.wrap{max-width:860px;margin:auto}.card{background:#102033;border:1px solid #2b425a;border-radius:16px;padding:25px}h1{font-size:28px;margin:0 0 8px}p{color:#b3c5d9;line-height:1.6}table{width:100%;border-collapse:collapse;margin:22px 0}td,th{text-align:left;padding:14px 10px;border-bottom:1px solid #294057}th{color:#a8c3d9}.pass{color:#6fe3b1}.fail{color:#ffad9e}.notice{padding:15px;border-radius:10px;background:#182c42}.small{font-size:13px}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><section class="card"><h1>WebNexus · Safe Test Diagnostic</h1><p>Read-only έλεγχος ρυθμίσεων. Δεν δημιουργεί παραγγελίες, πληρωμές ή κατοχυρώσεις. Δεν εμφανίζει API keys.</p><table><thead><tr><th>Έλεγχος</th><th>Κατάσταση</th><th>Λεπτομέρεια</th></tr></thead><tbody><?php foreach ($checks as $c): ?><tr><td><?=esc_diag($c[0])?></td><td class="<?=$c[1]?'pass':'fail'?>"><?=$c[1]?'PASS':'CHECK'?></td><td><?=esc_diag($c[2])?></td></tr><?php endforeach; ?></tbody></table><p class="notice"><?= $all ? 'Οι συγκεκριμένοι στατικοί έλεγχοι πέρασαν. Δεν αποτελεί απόδειξη ότι όλες οι πληρωμές ή αυτοματισμοί είναι ασφαλείς.' : 'Απαιτείται έλεγχος πριν από οποιαδήποτε δοκιμαστική πληρωμή.' ?></p><p class="small">Στείλε μόνο screenshot του πίνακα. Μετά τον έλεγχο, διέγραψε αυτό το προσωρινό αρχείο από τον server.</p></section></main></body></html>

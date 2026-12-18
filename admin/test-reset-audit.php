<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
// READ-ONLY inventory. Does not modify any database row or configuration.
$keywords = '/(?:user|customer|order|quote|invoice|payment|transaction|ledger|domain|service|ticket|notification|provision|revolut|paypal|webhook|session|recovery|activation|token|profile|subscription|refund|credit|receipt|watchlist)/i';
$rows = [];
$fk = [];
$errors = [];
try {
    $tables = $pdo->query("SELECT TABLE_NAME, TABLE_ROWS FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($tables as $t) {
        $name = (string)$t['TABLE_NAME'];
        if (!preg_match($keywords, $name)) continue;
        // Table names come exclusively from information_schema; escape identifier delimiters.
        $identifier = '`' . str_replace('`', '``', $name) . '`';
        try {
            $n = (int)$pdo->query('SELECT COUNT(*) FROM '.$identifier)->fetchColumn();
            $rows[] = ['table'=>$name, 'count'=>$n, 'note'=>($name==='users'?'Contains privileged accounts: never delete all users':(preg_match('/invoice|payment|transaction|refund|credit|receipt/i',$name)?'Financial records: manual confirmation required':''))];
        } catch (Throwable $e) {
            $errors[] = 'Could not count '.$name;
        }
    }
    $stmt = $pdo->query("SELECT TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_NAME, COLUMN_NAME");
    $fk = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $errors[] = 'Unable to read schema metadata. Check database permissions.';
}
function out($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus — Reset Audit (Read Only)</title><style>body{font-family:system-ui,sans-serif;background:#0b1524;color:#edf4ff;margin:0;padding:32px}main{max-width:1100px;margin:auto}h1{font-size:28px}p{color:#b6c5d8;line-height:1.6}.warn{padding:16px;border:1px solid #ae7a32;border-radius:12px;background:#322819;color:#ffe1ad}table{border-collapse:collapse;width:100%;margin:20px 0 34px;background:#13233a}th,td{padding:11px;text-align:left;border-bottom:1px solid #2b415b;font-size:13px}th{color:#91d9ff}td:nth-child(2){font-variant-numeric:tabular-nums}code{color:#b9e6ff}a{color:#9ad8ff}</style><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main><p><a href="/admin/test-data-reset.php">← Back to existing reset page (do not execute)</a></p><h1>Reset audit — READ ONLY</h1><div class="warn"><strong>No deletion is possible from this page.</strong> This is a schema inventory, not approval to reset. Before deleting, confirm that there are no live charges, tax documents, active services or real customer data, and take a verified backup.</div><p>Build: <?=out(app_version())?> · Scope: table names, counts, and foreign-key relations only. No personal information or credentials are displayed. The tables below are candidates for review, <strong>not</strong> an approved deletion list.</p><h2>Relevant tables (<?=count($rows)?>)</h2><table><thead><tr><th>Table</th><th>Rows</th><th>Warning</th></tr></thead><tbody><?php foreach($rows as $r):?><tr><td><code><?=out($r['table'])?></code></td><td><?=out($r['count'])?></td><td><?=out($r['note'])?></td></tr><?php endforeach;?></tbody></table><h2>Foreign-key dependencies (<?=count($fk)?>)</h2><table><thead><tr><th>Child table / column</th><th>Parent table / column</th></tr></thead><tbody><?php foreach($fk as $r):?><tr><td><code><?=out($r['TABLE_NAME'])?>.<?=out($r['COLUMN_NAME'])?></code></td><td><code><?=out($r['REFERENCED_TABLE_NAME'])?>.<?=out($r['REFERENCED_COLUMN_NAME'])?></code></td></tr><?php endforeach;?></tbody></table><?php if($errors):?><h2>Warnings</h2><?php foreach($errors as $error):?><p><?=out($error)?></p><?php endforeach; endif; ?><p>After review, remove <code>portal/admin/test-reset-audit.php</code> from the server.</p></main><script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>

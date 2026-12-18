<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/clubpilot-calendar.php';
require_once __DIR__ . '/../includes/wn-ike-subscriptions.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');

$notice = '';
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        http_response_code(419);
        exit('Invalid CSRF token');
    }
    $action = (string)($_POST['calendar_action'] ?? '');
    $id = filter_var($_POST['entry_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    try {
        clubpilot_calendar_ensure_schema($pdo);
        if ($action === 'mark_paid' && $id) {
            $paidOn = trim((string)($_POST['paid_on'] ?? ''));
            if (!clubpilot_calendar_valid_date($paidOn)) $paidOn = gmdate('Y-m-d');
            clubpilot_calendar_mark_paid($pdo, (int)$id, $paidOn);
            $notice = 'Η πληρωμή καταχωρίστηκε στο οικονομικό ημερολόγιο.';
        } elseif ($action === 'revert_paid' && $id) {
            clubpilot_calendar_revert_paid($pdo, (int)$id);
            $notice = 'Η καταχώριση πληρωμής αναιρέθηκε. Η περίοδος επέστρεψε σε εκκρεμή.';
        } elseif ($action === 'ike_mark_paid' && $id) {
            wn_ike_renewal_mark_paid(
                $pdo,
                (int)($_SESSION['uid'] ?? 0),
                (int)$id,
                trim((string)($_POST['paid_on'] ?? '')),
                trim((string)($_POST['payment_reference'] ?? '')),
                ($_POST['payment_confirmed'] ?? '') === '1'
            );
            $notice = 'Η πληρωμή ανανέωσης IKE καταχωρίστηκε και υπολογίστηκε η επόμενη επέτειος.';
        } else {
            throw new RuntimeException('Μη έγκυρη ενέργεια.');
        }
    } catch (InvalidArgumentException | RuntimeException $e) {
        $error = $e->getMessage();
    } catch (PDOException $e) {
        error_log('ClubPilot calendar admin action failed: ' . get_class($e) . ': ' . $e->getMessage());
        http_response_code(503);
        $error = 'Η ενέργεια δεν ολοκληρώθηκε. Έλεγξε την αποθήκευση.';
    }
}

try {
    clubpilot_calendar_ensure_schema($pdo);
} catch (PDOException $e) {
    error_log('ClubPilot calendar schema failed: ' . get_class($e) . ': ' . $e->getMessage());
    http_response_code(503);
    exit('Η αποθήκευση του οικονομικού ημερολογίου δεν είναι διαθέσιμη.');
}

$today = new DateTimeImmutable('now', new DateTimeZone('Europe/Athens'));
$year = filter_var($_GET['y'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
$month = filter_var($_GET['m'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]);
$clubFilter = filter_var($_GET['club'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$year) $year = (int)$today->format('Y');
if (!$month) $month = (int)$today->format('n');
$monthStart = sprintf('%04d-%02d-01', $year, $month);
$monthEnd = (new DateTimeImmutable($monthStart))->modify('last day of this month')->format('Y-m-d');
$todayIso = $today->format('Y-m-d');
$ikeAvailable = wn_ike_schema_ready($pdo);
$ikeRows = [];
$ikeYearRows = [];

try {
    $rows = clubpilot_calendar_month_rows($pdo, $monthStart, $monthEnd);
    $months = clubpilot_calendar_year_summary($pdo, $year);
    $clubs = clubpilot_calendar_clubs($pdo);
    $clubEntries = $clubFilter ? clubpilot_calendar_club_entries($pdo, (int)$clubFilter) : [];
    if ($ikeAvailable) {
        $ikeRows = wn_ike_renewal_month_rows($pdo, $monthStart, $monthEnd);
        $ikeYearRows = wn_ike_renewal_month_rows(
            $pdo,
            sprintf('%04d-01-01', $year),
            sprintf('%04d-12-31', $year)
        );
    }
} catch (PDOException $e) {
    error_log('ClubPilot calendar read failed: ' . get_class($e) . ': ' . $e->getMessage());
    http_response_code(503);
    exit('Η ανάγνωση του οικονομικού ημερολογίου απέτυχε.');
}

$monthPaid = 0;
$monthExpected = 0;
$monthOverdue = 0;
foreach ($rows as $row) {
    if ($row['status'] === 'PAID') $monthPaid += (int)$row['amount_cents'];
    elseif ($row['status'] === 'EXPECTED') {
        $monthExpected += (int)$row['amount_cents'];
        if ((string)$row['ends_on'] < $todayIso) $monthOverdue++;
    }
}
$ikeMonths = array_fill(1, 12, ['expected_cents' => 0, 'paid_cents' => 0, 'overdue_count' => 0]);
$ikeMonthPaidCount = 0;
foreach ($ikeYearRows as $ikeRow) {
    $ikeMonth = (int)substr((string)$ikeRow['due_on'], 5, 2);
    $ikeAmount = (int)$ikeRow['amount_gross_cents'];
    if ($ikeRow['status'] === 'paid') {
        $ikeMonths[$ikeMonth]['paid_cents'] += $ikeAmount;
    } elseif ($ikeRow['status'] === 'expected') {
        $ikeMonths[$ikeMonth]['expected_cents'] += $ikeAmount;
        if ((string)$ikeRow['due_on'] < $todayIso) $ikeMonths[$ikeMonth]['overdue_count']++;
    }
}
foreach ($ikeRows as $ikeRow) {
    if ($ikeRow['status'] === 'paid') $ikeMonthPaidCount++;
}
$monthPaid += $ikeMonths[$month]['paid_cents'];
$monthExpected += $ikeMonths[$month]['expected_cents'];
$monthOverdue += $ikeMonths[$month]['overdue_count'];
$yearRevenue = 0;
foreach ($months as $monthNumber => $monthSummary) {
    $yearRevenue += $monthSummary['expected_cents'] + $monthSummary['paid_cents']
        + $ikeMonths[(int)$monthNumber]['expected_cents'] + $ikeMonths[(int)$monthNumber]['paid_cents'];
}
$monthLabels = [1 => 'Ιανουάριος', 'Φεβρουάριος', 'Μάρτιος', 'Απρίλιος', 'Μάιος', 'Ιούνιος', 'Ιούλιος', 'Αύγουστος', 'Σεπτέμβριος', 'Οκτώβριος', 'Νοέμβριος', 'Δεκέμβριος'];

$eventLabels = [
    'subscription_activated' => 'Ενεργοποίηση / συγχρονισμός συλλόγου',
    'payment_recorded' => 'Καταχώριση πληρωμής από ClubPilot',
    'subscription_deactivated' => 'Απενεργοποίηση / διαγραφή συλλόγου',
    'manual_mark_paid' => 'Χειροκίνητη καταχώριση πληρωμής (portal)',
    'manual_revert_paid' => 'Χειροκίνητη αναίρεση πληρωμής (portal)',
];
$requests24 = null;
$requestsTotal = null;
$entriesTotal = null;
$lastEvent = null;
try {
    $q = $pdo->query("SELECT COUNT(*) FROM clubpilot_calendar_nonces WHERE received_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)");
    $requests24 = (int)$q->fetchColumn();
    $q = $pdo->query("SELECT COUNT(*) FROM clubpilot_calendar_nonces");
    $requestsTotal = (int)$q->fetchColumn();
    $q = $pdo->query("SELECT COUNT(*) FROM clubpilot_calendar_entries");
    $entriesTotal = (int)$q->fetchColumn();
    $q = $pdo->query("SELECT last_synced_at, last_event FROM clubpilot_calendar_entries WHERE last_synced_at IS NOT NULL ORDER BY last_synced_at DESC LIMIT 1");
    $lastEvent = $q->fetch() ?: null;
} catch (PDOException $e) {
    error_log('ClubPilot calendar status read failed: ' . get_class($e) . ': ' . $e->getMessage());
}
$athens = static function (?string $utc): ?string {
    if (!$utc) return null;
    try { return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Athens'))->format('d/m/Y H:i'); }
    catch (Throwable) { return $utc; }
};
$cpcalBadge = static function (string $status, bool $overdue = false): string {
    return match ($overdue ? 'overdue' : strtolower($status)) {
        'paid' => 'cpcal-b-paid', 'free' => 'cpcal-b-free', 'cancelled' => 'cpcal-b-cancelled',
        'overdue' => 'cpcal-b-overdue', default => 'cpcal-b-expected',
    };
};
$selectedClubName = '';
foreach ($clubs as $c) {
    if ((int)$c['club_id'] === (int)$clubFilter) { $selectedClubName = (string)$c['club_name']; break; }
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title>Οικονομικό Ημερολόγιο | WebNexus</title>
<link rel="stylesheet" href="/assets/css/webnexus-v2.css?v=0.4.0-beta-r20.11.1">
<link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242">
<link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920">
<link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930">
<link rel="stylesheet" href="/assets/css/wn-premium-r21.css?v=2101">
<link rel="stylesheet" href="/assets/css/wn-premium-redesign-r21.css?v=2104">
<link rel="stylesheet" href="/assets/css/wn-r21-final-contrast.css?v=2120">
<link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301">
<style>
.cpcal-year{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:12px}
@media(max-width:1150px){.cpcal-year{grid-template-columns:repeat(3,minmax(0,1fr))}}
@media(max-width:700px){.cpcal-year{grid-template-columns:repeat(2,minmax(0,1fr))}}
.cpcal-year a{display:block;text-decoration:none;color:inherit;border:1px solid var(--wn22-line,#dbe4f3)!important;border-radius:13px;padding:12px 14px;background:#fff!important;transition:box-shadow .2s,transform .2s,border-color .2s}
.cpcal-year a:hover{transform:translateY(-2px);box-shadow:0 10px 26px #153d7e1a!important;border-color:#bad3fa!important}
.cpcal-year a.active{outline:2px solid #1769cc;outline-offset:1px}
.cpcal-year small{display:block;font-size:10px;letter-spacing:.1em;font-weight:800;color:#6b85ac;text-transform:uppercase}
.cpcal-year strong{display:block;font-size:17px;letter-spacing:-.03em;color:#102c59;margin:4px 0}
.cpcal-year .cpcal-sub{display:block;font-size:11px;color:#71899e}
.cpcal-overdue{color:#c2334d!important;font-weight:700}
.cpcal-badge{display:inline-block;padding:3px 10px;border-radius:7px;font-size:11px;font-weight:800}
.cpcal-b-paid{background:rgba(56,211,159,.14);color:#14855f;border:1px solid rgba(56,211,159,.35)}
.cpcal-b-expected{background:rgba(240,173,78,.14);color:#8a5a10;border:1px solid rgba(240,173,78,.4)}
.cpcal-b-overdue{background:rgba(226,74,92,.12);color:#b02a43;border:1px solid rgba(226,74,92,.4)}
.cpcal-b-free{background:rgba(23,105,204,.1);color:#155a9e;border:1px solid rgba(23,105,204,.3)}
.cpcal-b-cancelled{background:rgba(108,117,125,.12);color:#5a656e;border:1px solid rgba(108,117,125,.35)}
.cpcal-actions{white-space:nowrap}
.cpcal-btn{border:1px solid #183149;background:#fff;color:#183152;border-radius:8px;padding:6px 12px;font-size:11px;font-weight:800;cursor:pointer}
.cpcal-btn:hover{border-color:#1769cc;color:#155a9e}
.cpcal-muted{color:#71899e}
.cpcal-note{color:#71899e;font-size:12px;line-height:1.65;margin:10px 2px 0}
.cpcal-status{line-height:1.9;margin:0;padding-left:18px}
.ike-renewal-payment-form{display:grid;gap:8px;min-width:220px}
.ike-renewal-payment-form label{display:grid;gap:3px;font-size:11px;font-weight:700}
.ike-renewal-payment-form input{min-width:0;max-width:230px;padding:7px;border:1px solid #d5dfec;border-radius:6px}
</style></head><body class="wn-r21 security-page">
<?php require __DIR__ . '/../includes/admin-sidebar-r22.php'; ?>
<main class="security-content finance-content">
<section class="wn22-hero" aria-label="Οικονομικό Ημερολόγιο WebNexus">
<div class="wn22-hero-copy">
<div class="wn22-overline">WEBNEXUS / FINANCIAL CALENDAR</div>
<h1>Οικονομικό Ημερολόγιο</h1>
<div class="wn22-hero-sub">Συνδρομές ClubPilot και ετήσιες ανανεώσεις WebNexus IKE</div>
<div class="wn22-safe"><span class="wn22-dot"></span> CLUBPILOT + IKE <span class="wn22-safe-divider">·</span> ADMIN WORKSPACE</div>
</div>
<img class="wn22-hero-art" src="/assets/img/webnexus-hero-servers.webp" alt="" loading="lazy">
</section>
<p class="security-lead wn22-intro">Οι συνδρομές ClubPilot συγχρονίζονται αυτόματα. Οι ανανεώσεις IKE υπολογίζονται από την πραγματική ενεργοποίηση και καταχωρίζονται εδώ μετά από επιβεβαίωση πληρωμής.</p>
<?php if ($notice !== ''): ?><p class="notice" role="alert"><?=e($notice)?></p><?php endif; ?>
<?php if ($error !== ''): ?><p class="alert" role="alert"><?=e($error)?></p><?php endif; ?>

<section class="finance-kpis">
<article><small>ΕΙΣΠΡΑΓΜΕΝΑ — <?=e(mb_substr($monthLabels[$month], 0, 3))?> <?= (int)$year ?></small><strong><?=e(clubpilot_calendar_money($monthPaid))?></strong><span><?=count(array_filter($rows, static fn($r) => $r['status'] === 'PAID')) + $ikeMonthPaidCount?> πληρωμένες περίοδοι ClubPilot + IKE</span></article>
<article><small>ΕΚΚΡΕΜΟΥΝ — <?=e(mb_substr($monthLabels[$month], 0, 3))?> <?= (int)$year ?></small><strong><?=e(clubpilot_calendar_money($monthExpected))?></strong><span><?= $monthOverdue ?> ληξιπρόθεσμες ανανεώσεις / περίοδοι</span></article>
<article class="margin"><small>ΑΝΑΜΕΝΟΜΕΝΟ ΕΤΗΣΙΟ ΕΣΟΔΟ</small><strong><?=e(clubpilot_calendar_money($yearRevenue))?></strong><span>Σύνολο συνδρομών με ενεργούς συλλόγους για το <?= (int)$year ?></span></article>
</section>

<form class="finance-filter" method="get">
<div class="finance-range">
<a class="<?=$year === (int)$today->format('Y') ? 'active' : ''?>" href="?y=<?= (int)$today->format('Y') ?>&m=<?= (int)$month ?>">ΣΗΜΕΡΑ</a>
<a href="?y=<?= (int)($year - 1) ?>&m=<?= (int)$month ?>">← <?= (int)($year - 1) ?></a>
<a class="active" href="#"><?= (int)$year ?></a>
<a href="?y=<?= (int)($year + 1) ?>&m=<?= (int)$month ?>"><?= (int)($year + 1) ?> →</a>
</div>
<div class="finance-custom">
<label>Μήνας<select name="m" onchange="this.form.submit()"><?php foreach ($monthLabels as $m => $label): ?><option value="<?= $m ?>" <?=$m === $month ? 'selected' : ''?>><?=e($label)?></option><?php endforeach; ?></select></label>
<label>Έτος<input type="number" name="y" min="2000" max="2100" value="<?= (int)$year ?>"></label>
<label>Σύλλογος (όλες οι περίοδοι)<select name="club" onchange="this.form.submit()"><option value="">— Όλοι οι σύλλογοι —</option><?php foreach ($clubs as $c): ?><option value="<?= (int)$c['club_id'] ?>" <?=$clubFilter === (int)$c['club_id'] ? 'selected' : ''?>><?=e((string)$c['club_name'] ?: ('Σύλλογος #' . (int)$c['club_id']))?></option><?php endforeach; ?></select></label>
<button type="submit">Εφαρμογή</button>
</div>
</form>

<section class="panel finance-section">
<div class="c360-section-head"><div><small>YEAR OVERVIEW</small><h2>Έτος <?= (int)$year ?></h2></div><span>Εισπραγμένα / Εκκρεμή ανά μήνα — πάτα μήνα για λεπτομέρεια</span></div>
<?php if ($entriesTotal === 0 && $requestsTotal === 0 && !$ikeYearRows): ?><div class="finance-empty"><strong>Δεν έχουν καταχωρηθεί συνδρομές ακόμη.</strong><p>Οι εγγραφές δημιουργούνται αυτόματα όταν ενεργοποιηθεί σύλλογος στο ClubPilot ή όταν ολοκληρωθεί η παράδοση μιας πληρωμένης ιστοσελίδας IKE.</p></div>
<?php else: ?>
<div class="cpcal-year">
<?php foreach ($monthLabels as $m => $label): $data = $months[$m]; ?>
  <a class="<?=$m === $month ? 'active' : ''?>" href="?y=<?= (int)$year ?>&m=<?= (int)$m ?>">
    <small><?=e(mb_substr($label, 0, 3))?> <?= (int)$year ?></small>
    <strong><?=e(clubpilot_calendar_money($data['paid_cents']))?></strong>
    <span class="cpcal-sub">ClubPilot εκκρεμή: <?=e(clubpilot_calendar_money($data['expected_cents']))?></span>
    <span class="cpcal-sub">IKE εισπραγμένα: <?=e(clubpilot_calendar_money($ikeMonths[$m]['paid_cents']))?></span>
    <span class="cpcal-sub">IKE αναμενόμενα: <?=e(clubpilot_calendar_money($ikeMonths[$m]['expected_cents']))?></span>
    <?php if ($data['overdue_count'] || $ikeMonths[$m]['overdue_count']): ?><span class="cpcal-sub cpcal-overdue">Ληξιπρόθεσμα: <?= (int)$data['overdue_count'] + (int)$ikeMonths[$m]['overdue_count'] ?></span><?php endif; ?>
    <?php if ($data['free_count']): ?><span class="cpcal-sub">Δωρεάν: <?= (int)$data['free_count'] ?></span><?php endif; ?>
  </a>
<?php endforeach; ?>
</div>
<?php endif; ?>
</section>

<section class="panel finance-section">
<div class="c360-section-head"><div><small>MONTH DETAIL</small><h2><?=e($monthLabels[$month]) . ' ' . (int)$year ?> — μηνιαίες συνδρομές</h2></div><span>Κάθε σύλλογος έχει μία εγγραφή ανά μήνα, με ημερομηνία έναρξης μέσα στον μήνα</span></div>
<?php if (!$rows): ?><div class="finance-empty"><strong>Καμία εγγραφή για <?=e($monthLabels[$month]) . ' ' . (int)$year ?>.</strong><p>Στην προβολή μήνα εμφανίζονται οι περίοδοι που ξεκινούν μέσα στον μήνα. Για να δεις όλες τις περιόδους ενός συλλόγου (ιστορικό και επόμενους μήνες), επίλεξέ τον από το φίλτρο «Σύλλογος» παραπάνω.</p></div>
<?php else: ?>
<div class="finance-table-wrap"><table class="finance-table"><thead><tr><th>Σύλλογος</th><th>Περίοδος</th><th>Ποσό</th><th>Κατάσταση</th><th>Πληρώθηκε στις</th><th>Ενέργεια</th></tr></thead><tbody>
<?php foreach ($rows as $row): $id = (int)$row['id']; $status = (string)$row['status']; $overdue = $status === 'EXPECTED' && (string)$row['ends_on'] < $todayIso; ?>
<tr>
  <td><strong><?=e((string)$row['club_name'] ?: ('Σύλλογος #' . (int)$row['club_id']))?></strong><small>#<?= (int)$row['club_id'] ?></small></td>
  <td><strong><?=e((string)$row['starts_on'])?> – <?=e((string)$row['ends_on'])?></strong><small>Περίοδος #<?= (int)$row['period_number'] ?></small></td>
  <td><strong><?=e(clubpilot_calendar_money((int)$row['amount_cents']))?></strong><small><?=e((string)$row['currency'])?></small></td>
  <td><span class="cpcal-badge <?=$cpcalBadge($status, $overdue)?>"><?=e(clubpilot_calendar_status_label($status, $overdue ? 1 : 0))?></span></td>
  <td><?= $row['paid_on'] ? e((string)$row['paid_on']) : '<span class="cpcal-muted">—</span>' ?></td>
  <td class="cpcal-actions">
<?php if ($status === 'EXPECTED'): ?>
    <form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="calendar_action" value="mark_paid"><input type="hidden" name="entry_id" value="<?= $id ?>"><input type="hidden" name="paid_on" value="<?=e($todayIso)?>"><button class="cpcal-btn" type="submit">Καταχώριση πληρωμής</button></form>
<?php elseif ($status === 'PAID'): ?>
    <form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="calendar_action" value="revert_paid"><input type="hidden" name="entry_id" value="<?= $id ?>"><button class="cpcal-btn" type="submit">Αναίρεση πληρωμής</button></form>
<?php else: ?><span class="cpcal-muted">—</span><?php endif; ?>
  </td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</section>

<?php if ($clubFilter): ?>
<section class="panel finance-section">
<div class="c360-section-head"><div><small>CLUB TIMELINE</small><h2><?=e($selectedClubName ?: ('Σύλλογο #' . (int)$clubFilter))?> — όλες οι περίοδοι</h2></div><span>Ιστορικό και επόμενοι 120 μήνες από την ενεργοποίηση</span></div>
<div class="finance-table-wrap"><table class="finance-table"><thead><tr><th>Περίοδος</th><th>Διάρκεια</th><th>Ποσό</th><th>Κατάσταση</th><th>Πληρώθηκε στις</th><th>Ενέργεια</th></tr></thead><tbody>
<?php foreach ($clubEntries as $row): $id = (int)$row['id']; $status = (string)$row['status']; $overdue = $status === 'EXPECTED' && (string)$row['ends_on'] < $todayIso; ?>
<tr>
  <td><strong>#<?= (int)$row['period_number'] ?></strong></td>
  <td><strong><?=e((string)$row['starts_on'])?> – <?=e((string)$row['ends_on'])?></strong></td>
  <td><strong><?=e(clubpilot_calendar_money((int)$row['amount_cents']))?></strong></td>
  <td><span class="cpcal-badge <?=$cpcalBadge($status, $overdue)?>"><?=e(clubpilot_calendar_status_label($status, $overdue ? 1 : 0))?></span></td>
  <td><?= $row['paid_on'] ? e((string)$row['paid_on']) : '<span class="cpcal-muted">—</span>' ?></td>
  <td class="cpcal-actions">
<?php if ($status === 'EXPECTED'): ?>
    <form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="calendar_action" value="mark_paid"><input type="hidden" name="entry_id" value="<?= $id ?>"><input type="hidden" name="paid_on" value="<?=e($todayIso)?>"><button class="cpcal-btn" type="submit">Καταχώριση πληρωμής</button></form>
<?php elseif ($status === 'PAID'): ?>
    <form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="calendar_action" value="revert_paid"><input type="hidden" name="entry_id" value="<?= $id ?>"><button class="cpcal-btn" type="submit">Αναίρεση πληρωμής</button></form>
<?php else: ?><span class="cpcal-muted">—</span><?php endif; ?>
  </td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
</section>
<?php endif; ?>

<section class="panel finance-section">
<div class="c360-section-head"><div><small>WEBNEXUS IKE</small><h2><?=e($monthLabels[$month]) . ' ' . (int)$year ?> — ετήσιες ανανεώσεις</h2></div><span>Η επέτειος υπολογίζεται από την πραγματική ημερομηνία ενεργοποίησης</span></div>
<?php if (!$ikeAvailable): ?>
<div class="finance-empty"><strong>Η λειτουργία ανανεώσεων IKE δεν είναι ακόμη διαθέσιμη.</strong><p>Εφαρμόστε πρώτα τη migration <code>20261127-ike-orders.sql</code>.</p></div>
<?php elseif (!$ikeRows): ?>
<div class="finance-empty"><strong>Δεν υπάρχουν ανανεώσεις IKE με ημερομηνία μέσα στον <?=e($monthLabels[$month])?>.</strong><p>Η πρώτη εγγραφή εμφανίζεται αφού επιβεβαιωθεί η πληρωμή, παραδοθεί η ιστοσελίδα και καταχωριστεί η πραγματική ημερομηνία ενεργοποίησης.</p></div>
<?php else: ?>
<div class="finance-table-wrap"><table class="finance-table"><thead><tr><th>Πελάτης / Subdomain</th><th>Επέτειος</th><th>Καθαρή αξία / ΦΠΑ / Σύνολο</th><th>Κατάσταση</th><th>Πληρώθηκε στις</th><th>Καταχώριση πληρωμής</th></tr></thead><tbody>
<?php foreach ($ikeRows as $row): $id = (int)$row['id']; $status = (string)$row['status']; $overdue = $status === 'expected' && (string)$row['due_on'] < $todayIso; ?>
<tr>
  <td><strong><?=e((string)$row['customer_name'])?></strong><small><?=e((string)$row['email'])?></small><small><?=e((string)$row['subdomain'])?>.webnexus.gr</small></td>
  <td><strong><?=e((string)$row['due_on'])?></strong><small>Έτος συνδρομής #<?= (int)$row['period_number'] ?></small></td>
  <td><strong><?=e(clubpilot_calendar_money((int)$row['amount_gross_cents']))?></strong><small>Καθαρά <?=e(clubpilot_calendar_money((int)$row['amount_net_cents']))?> · ΦΠΑ <?=e(clubpilot_calendar_money((int)$row['vat_cents']))?></small></td>
  <td><span class="cpcal-badge <?=$cpcalBadge($status, $overdue)?>"><?= $status === 'paid' ? 'Πληρώθηκε' : ($overdue ? 'Ληξιπρόθεσμη' : 'Αναμενόμενη') ?></span></td>
  <td><?= $row['paid_on'] ? e((string)$row['paid_on']) . '<br><small>' . e((string)$row['payment_reference']) . '</small>' : '<span class="cpcal-muted">—</span>' ?></td>
  <td class="cpcal-actions">
<?php if ($status === 'expected'): ?>
    <form method="post" class="ike-renewal-payment-form"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="calendar_action" value="ike_mark_paid"><input type="hidden" name="entry_id" value="<?=$id?>"><label>Ημερομηνία<input type="date" name="paid_on" value="<?=e($todayIso)?>" max="<?=e($todayIso)?>" required></label><label>Αναφορά πληρωμής<input type="text" name="payment_reference" minlength="6" maxlength="100" required placeholder="Κωδικός κατάθεσης / συναλλαγής"></label><label><input type="checkbox" name="payment_confirmed" value="1" required> Επιβεβαιώνω ότι η πληρωμή έχει πράγματι εισπραχθεί.</label><button class="cpcal-btn" type="submit">Επιβεβαίωση</button></form>
<?php else: ?><span class="cpcal-muted">—</span><?php endif; ?>
  </td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<p class="cpcal-note">Η χειροκίνητη καταχώριση προϋποθέτει ότι η πληρωμή έχει επιβεβαιωθεί εκτός Portal. Με την καταχώριση ενημερώνεται η λήξη της υπηρεσίας και δημιουργείται η επόμενη ετήσια επέτειος.</p>
<?php endif; ?>
</section>

<section class="panel finance-section">
<div class="c360-section-head"><div><small>INTEGRATION STATUS</small><h2>Σύνδεση με ClubPilot</h2></div><span>Μονόδρομη ροή: ClubPilot → portal</span></div>
<?php if ($requests24 === null): ?><div class="finance-empty"><strong>Η κατάσταση της σύνδεσης δεν μπορεί να διαβαστεί αυτή τη στιγμή.</strong></div>
<?php elseif ($requestsTotal === 0 && $entriesTotal === 0): ?><div class="finance-empty"><strong>Δεν έχει γίνει καμία επικοινωνία με το ClubPilot ακόμη.</strong><p>Ενεργοποίησε έναν σύλλογο στο ClubPilot και ανανέωσε τη σελίδα — κάθε επιτυχημένο αίτημα καταγράφεται εδώ.</p></div>
<?php else: ?><div style="padding:20px 24px"><ul class="cpcal-status">
<li><strong><?= $requests24 === 1 ? '1 αίτημα' : $requests24 . ' αιτήματα' ?></strong> από το ClubPilot έγιναν δεκτά τις τελευταίες 24 ώρες.</li>
<li>Συνολικά επιβεβαιωμένα αιτήματα: <strong><?= $requestsTotal ?></strong>.</li>
<?php if ($lastEvent): ?><li>Τελευταίο συμβάν: <strong><?=e($eventLabels[$lastEvent['last_event']] ?? $lastEvent['last_event'])?></strong> στις <strong><?=e($athens($lastEvent['last_synced_at']) ?? '')?></strong> (ώρα Ελλάδας).</li><?php endif; ?>
<li>Εγγραφές στο ημερολόγιο: <strong><?= $entriesTotal ?></strong>.</li>
</ul></div><?php endif; ?>
</section>

<p class="cpcal-note">Η συγχρόνιση γίνεται από το ClubPilot μόνο κατά την ενεργοποίηση/απενεργοποίηση συλλόγου και την καταχώριση πληρωμής. Σε απενεργοποίηση ή διαγραφή συλλόγου, οι εκκρεμείς μελλοντικές εγγραφές διαγράφονται από το ημερολόγιο και οι ήδη πληρωμένες διατηρούνται ως ιστορικό. Οι αλλαγές πληρωμής εδώ δεν μεταφέρονται πίσω στο ClubPilot. Το ημερολόγιο καλύπτει τους επόμενους 120 μήνες από την ημερομηνία ενεργοποίησης κάθε συλλόγου.</p>
</main>
<script defer src="/assets/js/wn-status-92.js?v=920"></script>
<script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script>
</body></html>

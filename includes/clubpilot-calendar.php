<?php
declare(strict_types=1);

/**
 * Οικονομικό Ημερολόγιο ClubPilot (portal.webnexus.gr).
 *
 * Το ClubPilot στέλνει μηνιαίες συνδρομές (10 EUR ανά σύλλογο) στο portal
 * μέσω υπογεγραμμένων (HMAC-SHA256) αιτημάτων στο api/v1/clubpilot/calendar.php.
 * Το portal παρακολουθεί και ενημερώνει την κατάσταση πληρωμής από το admin
 * σχεδιαστικό /admin/clubpilot-calendar.php.
 */

const CLUBPILOT_CALENDAR_TIMESTAMP_TOLERANCE = 300;
const CLUBPILOT_CALENDAR_HORIZON_MONTHS = 120;
const CLUBPILOT_CALENDAR_DEFAULT_AMOUNT_CENTS = 1000;

function clubpilot_calendar_config(): array
{
    $config = $GLOBALS['config'] ?? [];
    $section = is_array($config) ? ($config['clubpilot_calendar'] ?? []) : [];
    $section = is_array($section) ? $section : [];

    $client = (string)($section['client'] ?? (getenv('WN_CLUBPILOT_CALENDAR_CLIENT') ?: ''));
    $secret = (string)($section['secret'] ?? (getenv('WN_CLUBPILOT_CALENDAR_SECRET') ?: ''));
    $horizon = (int)($section['horizon_months'] ?? CLUBPILOT_CALENDAR_HORIZON_MONTHS);
    $amount = (int)($section['default_amount_cents'] ?? CLUBPILOT_CALENDAR_DEFAULT_AMOUNT_CENTS);

    return [
        'client' => $client,
        'secret' => $secret,
        'horizon_months' => ($horizon >= 1 && $horizon <= 1200) ? $horizon : CLUBPILOT_CALENDAR_HORIZON_MONTHS,
        'default_amount_cents' => ($amount >= 0 && $amount <= 1000000) ? $amount : CLUBPILOT_CALENDAR_DEFAULT_AMOUNT_CENTS,
    ];
}

function clubpilot_calendar_ensure_schema(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS clubpilot_calendar_entries(
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        club_id INT UNSIGNED NOT NULL,
        club_name VARCHAR(200) NOT NULL DEFAULT '',
        period_number INT UNSIGNED NOT NULL,
        starts_on DATE NOT NULL,
        ends_on DATE NOT NULL,
        amount_cents INT NOT NULL DEFAULT " . CLUBPILOT_CALENDAR_DEFAULT_AMOUNT_CENTS . ",
        currency CHAR(3) NOT NULL DEFAULT 'EUR',
        status VARCHAR(16) NOT NULL DEFAULT 'EXPECTED',
        paid_on DATE NULL,
        last_event VARCHAR(40) NOT NULL DEFAULT '',
        last_synced_at DATETIME NULL,
        UNIQUE KEY uq_clubpilot_period(club_id, period_number),
        KEY idx_clubpilot_starts(starts_on),
        KEY idx_clubpilot_status(status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS clubpilot_calendar_nonces(
        client VARCHAR(64) NOT NULL,
        nonce CHAR(32) NOT NULL,
        received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY(client, nonce)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/** Αντίγραφο του υπολογισμού περιόδων του ClubPilot (SubscriptionPeriods::period). */
function clubpilot_calendar_period(DateTimeImmutable $activation, int $index): array
{
    $startMonth = $activation->modify('first day of this month')->modify("+{$index} months");
    $day = min((int) $activation->format('j'), (int) $startMonth->format('t'));
    $start = $startMonth->setDate((int) $startMonth->format('Y'), (int) $startMonth->format('n'), $day);
    $nextMonth = $activation->modify('first day of this month')->modify('+' . ($index + 1) . ' months');
    $nextDay = min((int) $activation->format('j'), (int) $nextMonth->format('t'));
    $endExclusive = $nextMonth->setDate((int) $nextMonth->format('Y'), (int) $nextMonth->format('n'), $nextDay);
    return [
        'number' => $index + 1,
        'starts_on' => $start->format('Y-m-d'),
        'ends_on' => $endExclusive->modify('-1 day')->format('Y-m-d'),
    ];
}

/**
 * Επαληθεύει την υπογραφή HMAC του ClubPilot και επιστρέφει το σώμα του αιτήματος.
 * Πρωτόκολλο: X-ClubPilot-Client, X-ClubPilot-Timestamp, X-ClubPilot-Nonce,
 * X-ClubPilot-Signature = hash_hmac('sha256', time|nonce|body, secret).
 */
function clubpilot_calendar_verify_request(PDO $pdo, array $config): array
{
    if ($config['client'] === '' || strlen($config['secret']) < 32) {
        throw new RuntimeException('calendar_not_configured');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        throw new RuntimeException('method_not_allowed');
    }
    $client = (string)($_SERVER['HTTP_X_CLUBPILOT_CLIENT'] ?? '');
    $time = (string)($_SERVER['HTTP_X_CLUBPILOT_TIMESTAMP'] ?? '');
    $nonce = (string)($_SERVER['HTTP_X_CLUBPILOT_NONCE'] ?? '');
    $signature = (string)($_SERVER['HTTP_X_CLUBPILOT_SIGNATURE'] ?? '');
    if (!hash_equals($config['client'], $client)) {
        throw new RuntimeException('unknown_client');
    }
    if (!preg_match('/^\d{1,13}$/D', $time) || abs(time() - (int)$time) > CLUBPILOT_CALENDAR_TIMESTAMP_TOLERANCE) {
        throw new RuntimeException('request_expired');
    }
    if (!preg_match('/^[0-9a-f]{32}$/D', $nonce)) {
        throw new RuntimeException('invalid_nonce');
    }
    $body = file_get_contents('php://input') ?: '';
    if ($body === '' || strlen($body) > 131072) {
        throw new RuntimeException('invalid_body');
    }
    $expected = hash_hmac('sha256', $time . '|' . $nonce . '|' . $body, $config['secret']);
    if (!hash_equals($expected, $signature)) {
        throw new RuntimeException('invalid_signature');
    }
    $purge = $pdo->prepare("DELETE FROM clubpilot_calendar_nonces WHERE received_at < DATE_SUB(NOW(), INTERVAL 2 DAY)");
    $purge->execute();
    $q = $pdo->prepare("INSERT INTO clubpilot_calendar_nonces(client, nonce) VALUES(?, ?)");
    try {
        $q->execute([$client, $nonce]);
    } catch (PDOException $e) {
        throw new RuntimeException('replayed_nonce');
    }
    $data = json_decode($body, true);
    if (!is_array($data)) {
        throw new RuntimeException('invalid_json');
    }
    return $data;
}

function clubpilot_calendar_valid_date(string $value): bool
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
    $errors = DateTimeImmutable::getLastErrors();
    return $date !== false
        && !($errors !== false && ($errors['warning_count'] || $errors['error_count']))
        && $date->format('Y-m-d') === $value
        && (int)$date->format('Y') >= 1000 && (int)$date->format('Y') <= 9999;
}

function clubpilot_calendar_valid_amount(int $cents): bool
{
    return $cents >= 0 && $cents <= 1000000;
}

/** Εφαρμόζει ένα συμβάν του ClubPilot στο οικονομικό ημερολόγιο. */
function clubpilot_calendar_apply_event(PDO $pdo, array $event, array $config): array
{
    $operation = (string)($event['operation'] ?? '');
    $clubId = filter_var($event['club_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
    if (!$clubId) {
        throw new RuntimeException('invalid_club_id');
    }
    if ($operation === 'subscription_activated') {
        return clubpilot_calendar_apply_activated($pdo, $event, $config, (int)$clubId);
    }
    if ($operation === 'subscription_deactivated') {
        return clubpilot_calendar_apply_deactivated($pdo, (int)$clubId, $event);
    }
    if ($operation === 'payment_recorded') {
        return clubpilot_calendar_apply_payment($pdo, $event, $config, (int)$clubId);
    }
    throw new RuntimeException('invalid_operation');
}

function clubpilot_calendar_apply_activated(PDO $pdo, array $event, array $config, int $clubId): array
{
    $activatedOn = trim((string)($event['activated_on'] ?? ''));
    if (!clubpilot_calendar_valid_date($activatedOn)) {
        throw new RuntimeException('invalid_activated_on');
    }
    $name = mb_substr(trim((string)($event['club_name'] ?? '')), 0, 200);
    $freeFirst = !empty($event['first_month_free']);
    $amount = filter_var($event['monthly_amount_cents'] ?? null, FILTER_VALIDATE_INT);
    $amount = is_int($amount) ? $amount : $config['default_amount_cents'];
    if (!clubpilot_calendar_valid_amount($amount)) {
        throw new RuntimeException('invalid_amount');
    }
    $activation = new DateTimeImmutable($activatedOn, new DateTimeZone('UTC'));
    $horizon = (int)$config['horizon_months'];

    $pdo->beginTransaction();
    try {
        $upsert = $pdo->prepare(
            "INSERT INTO clubpilot_calendar_entries(club_id, club_name, period_number, starts_on, ends_on, amount_cents, currency, status, last_event, last_synced_at)
             VALUES(?, ?, ?, ?, ?, ?, 'EUR', ?, 'subscription_activated', NOW())
             ON DUPLICATE KEY UPDATE club_name = VALUES(club_name), starts_on = VALUES(starts_on), ends_on = VALUES(ends_on),
               amount_cents = CASE WHEN status = 'FREE' THEN 0 ELSE amount_cents END,
               last_event = VALUES(last_event), last_synced_at = NOW()"
        );
        // Επαναφορά μελλοντικών ακυρωμένων περιόδων σε εκκρεμείς (επανενεργοποίηση συλλόγου).
        $reactivate = $pdo->prepare(
            "UPDATE clubpilot_calendar_entries SET status = 'EXPECTED', last_event = 'subscription_activated', last_synced_at = NOW()
             WHERE club_id = ? AND status = 'CANCELLED' AND starts_on >= CURDATE()"
        );
        $reactivate->execute([$clubId]);

        $inserted = 0;
        foreach (range(0, $horizon - 1) as $index) {
            $period = clubpilot_calendar_period($activation, $index);
            $isFree = $freeFirst && $index === 0;
            $status = $isFree ? 'FREE' : 'EXPECTED';
            $upsert->execute([$clubId, $name, $period['number'], $period['starts_on'], $period['ends_on'], $isFree ? 0 : $amount, $status]);
            $inserted += (int)$upsert->rowCount();
        }

        // Περίοδοι ήδη πληρωμένες στο ClubPilot τη στιγμή του συγχρονισμού.
        $markPaid = $pdo->prepare(
            "UPDATE clubpilot_calendar_entries SET status = 'PAID', paid_on = COALESCE(?, paid_on, CURDATE()), last_event = 'payment_recorded', last_synced_at = NOW()
             WHERE club_id = ? AND period_number = ? AND status <> 'FREE'"
        );
        $paidMarked = 0;
        foreach ((array)($event['paid_periods'] ?? []) as $paid) {
            if (!is_array($paid)) {
                continue;
            }
            $number = filter_var($paid['number'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1200]]);
            if (!$number) {
                continue;
            }
            $paidOn = trim((string)($paid['paid_on'] ?? ''));
            $paidOn = clubpilot_calendar_valid_date($paidOn) ? $paidOn : null;
            $markPaid->execute([$paidOn, $clubId, $number]);
            $paidMarked += (int)$markPaid->rowCount();
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return ['operation' => 'subscription_activated', 'paid_marked' => $paidMarked];
}

function clubpilot_calendar_apply_deactivated(PDO $pdo, int $clubId, array $event): array
{
    // Ο σύλλογος απενεργοποιήθηκε/διαγράφηκε στο ClubPilot: όλες οι μη πληρωμένες
    // εγγραφές του (εκκρεμείς και δωρεάν) διαγράφονται από το ημερολόγιο.
    // Οι ήδη πληρωμένες περίοδοι διατηρούνται ως ιστορικό εισπράξεων.
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare(
            "DELETE FROM clubpilot_calendar_entries
             WHERE club_id = ? AND status <> 'PAID'"
        );
        $q->execute([$clubId]);
        $deleted = (int)$q->rowCount();
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return ['operation' => 'subscription_deactivated', 'deleted' => $deleted];
}

function clubpilot_calendar_apply_payment(PDO $pdo, array $event, array $config, int $clubId): array
{
    $number = filter_var($event['period_number'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1200]]);
    if (!$number) {
        throw new RuntimeException('invalid_period');
    }
    $startsOn = trim((string)($event['starts_on'] ?? ''));
    $endsOn = trim((string)($event['ends_on'] ?? ''));
    if (!clubpilot_calendar_valid_date($startsOn) || !clubpilot_calendar_valid_date($endsOn) || $endsOn < $startsOn) {
        throw new RuntimeException('invalid_period_dates');
    }
    $paidOn = trim((string)($event['paid_on'] ?? ''));
    $paidOn = clubpilot_calendar_valid_date($paidOn) ? $paidOn : gmdate('Y-m-d');
    $amount = filter_var($event['monthly_amount_cents'] ?? null, FILTER_VALIDATE_INT);
    $amount = is_int($amount) ? $amount : $config['default_amount_cents'];
    if (!clubpilot_calendar_valid_amount($amount)) {
        throw new RuntimeException('invalid_amount');
    }
    $name = mb_substr(trim((string)($event['club_name'] ?? '')), 0, 200);

    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare(
            "INSERT INTO clubpilot_calendar_entries(club_id, club_name, period_number, starts_on, ends_on, amount_cents, currency, status, paid_on, last_event, last_synced_at)
             VALUES(?, ?, ?, ?, ?, ?, 'EUR', 'PAID', ?, 'payment_recorded', NOW())
             ON DUPLICATE KEY UPDATE status = 'PAID', paid_on = VALUES(paid_on), starts_on = VALUES(starts_on), ends_on = VALUES(ends_on),
               club_name = IF(VALUES(club_name) = '', club_name, VALUES(club_name)), last_event = VALUES(last_event), last_synced_at = NOW()"
        );
        $q->execute([$clubId, $name, $number, $startsOn, $endsOn, $amount, $paidOn]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return ['operation' => 'payment_recorded', 'period' => $number];
}

/** Χειροκίνητη καταχώριση πληρωμής από τον διαχειριστή του portal. */
function clubpilot_calendar_mark_paid(PDO $pdo, int $id, string $paidOn): void
{
    if (!clubpilot_calendar_valid_date($paidOn)) {
        throw new InvalidArgumentException('Μη έγκυρη ημερομηνία πληρωμής.');
    }
    $q = $pdo->prepare("UPDATE clubpilot_calendar_entries SET status = 'PAID', paid_on = ?, last_event = 'manual_mark_paid', last_synced_at = NOW()
                        WHERE id = ? AND status IN ('EXPECTED','PAID')");
    $q->execute([$paidOn, $id]);
    if ($q->rowCount() === 0) {
        throw new RuntimeException('Η εγγραφή δεν είναι διαθέσιμη για καταχώριση πληρωμής.');
    }
}

/** Αναίρεση χειροκίνητης καταχώρισης πληρωμής. */
function clubpilot_calendar_revert_paid(PDO $pdo, int $id): void
{
    $q = $pdo->prepare("UPDATE clubpilot_calendar_entries SET status = 'EXPECTED', paid_on = NULL, last_event = 'manual_revert_paid', last_synced_at = NOW()
                        WHERE id = ? AND status = 'PAID'");
    $q->execute([$id]);
    if ($q->rowCount() === 0) {
        throw new RuntimeException('Η εγγραφή δεν είναι διαθέσιμη για αναίρεση.');
    }
}

function clubpilot_calendar_month_rows(PDO $pdo, string $from, string $to): array
{
    $q = $pdo->prepare("SELECT id, club_id, club_name, period_number, starts_on, ends_on, amount_cents, currency, status, paid_on
                        FROM clubpilot_calendar_entries
                        WHERE starts_on >= ? AND starts_on <= ?
                        ORDER BY starts_on ASC, club_name ASC, period_number ASC");
    $q->execute([$from, $to]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/** Μηνιαία σύνοψη για το επιλεγμένο έτος: αναμενόμενα, εισπραγμένα, ληξιπρόθεσμα. */
function clubpilot_calendar_year_summary(PDO $pdo, int $year): array
{
    $today = gmdate('Y-m-d');
    $q = $pdo->prepare(
        "SELECT MONTH(starts_on) AS m, status, SUM(amount_cents) AS total, COUNT(*) AS c,
                SUM(CASE WHEN status = 'EXPECTED' AND ends_on < ? THEN 1 ELSE 0 END) AS overdue
         FROM clubpilot_calendar_entries
         WHERE YEAR(starts_on) = ?
         GROUP BY MONTH(starts_on), status"
    );
    $q->execute([$today, $year]);
    $months = [];
    foreach (range(1, 12) as $m) {
        $months[$m] = ['expected_cents' => 0, 'paid_cents' => 0, 'expected_count' => 0, 'paid_count' => 0, 'free_count' => 0, 'cancelled_count' => 0, 'overdue_count' => 0];
    }
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $m = (int)$row['m'];
        if (!isset($months[$m])) {
            continue;
        }
        $total = (int)$row['total'];
        $count = (int)$row['c'];
        $months[$m]['overdue_count'] += (int)$row['overdue'];
        if ($row['status'] === 'EXPECTED') {
            $months[$m]['expected_cents'] += $total;
            $months[$m]['expected_count'] += $count;
        } elseif ($row['status'] === 'PAID') {
            $months[$m]['paid_cents'] += $total;
            $months[$m]['paid_count'] += $count;
        } elseif ($row['status'] === 'FREE') {
            $months[$m]['free_count'] += $count;
        } elseif ($row['status'] === 'CANCELLED') {
            $months[$m]['cancelled_count'] += $count;
        }
    }
    return $months;
}

function clubpilot_calendar_clubs(PDO $pdo): array
{
    return $pdo->query("SELECT club_id, MAX(club_name) AS club_name, COUNT(*) AS periods, SUM(status = 'PAID') AS paid, SUM(status = 'EXPECTED') AS expected
                        FROM clubpilot_calendar_entries GROUP BY club_id ORDER BY club_name ASC, club_id ASC")->fetchAll(PDO::FETCH_ASSOC);
}

/** Όλες οι περίοδοι ενός συλλόγου (ιστορικό + επόμενοι μήνες). */
function clubpilot_calendar_club_entries(PDO $pdo, int $clubId): array
{
    $q = $pdo->prepare("SELECT id, period_number, starts_on, ends_on, amount_cents, currency, status, paid_on
                        FROM clubpilot_calendar_entries WHERE club_id = ? ORDER BY period_number ASC");
    $q->execute([$clubId]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

function clubpilot_calendar_money(int $cents): string
{
    return number_format($cents / 100, 2, ',', '.') . ' €';
}

function clubpilot_calendar_status_label(string $status, int $overdue = 0): string
{
    return match ($status) {
        'PAID' => 'Πληρώθηκε',
        'FREE' => 'Δωρεάν',
        'CANCELLED' => 'Ακυρώθηκε',
        'EXPECTED' => $overdue ? 'Ληξιπρόθεσμη' : 'Εκκρεμεί',
        default => $status,
    };
}

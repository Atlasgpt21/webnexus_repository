<?php
declare(strict_types=1);

function wn_ike_schema_ready(PDO $pdo): bool
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') return false;
    $query = $pdo->prepare(
        'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
    );
    foreach (['orders', 'order_items', 'users', 'services', 'audit_log', 'wn_ike_order_details',
        'wn_ike_subscriptions', 'wn_ike_renewal_entries', 'wn_website_subdomain_attempts'] as $table) {
        $query->execute([$table]);
        if (strcasecmp((string)$query->fetchColumn(), 'InnoDB') !== 0) return false;
    }
    return true;
}

function wn_ike_valid_date(string $value): bool
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
    $errors = DateTimeImmutable::getLastErrors();
    return $date !== false
        && !($errors !== false && ($errors['warning_count'] || $errors['error_count']))
        && $date->format('Y-m-d') === $value;
}

function wn_ike_anniversary(string $activationDate, int $yearOffset): string
{
    if (!wn_ike_valid_date($activationDate) || $yearOffset < 1 || $yearOffset > 100) {
        throw new InvalidArgumentException('Μη έγκυρη ημερομηνία ενεργοποίησης ή περίοδος.');
    }
    $activation = new DateTimeImmutable($activationDate, new DateTimeZone('UTC'));
    $year = (int)$activation->format('Y') + $yearOffset;
    $month = (int)$activation->format('n');
    $first = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month), new DateTimeZone('UTC'));
    $day = min((int)$activation->format('j'), (int)$first->format('t'));
    return $first->setDate($year, $month, $day)->format('Y-m-d');
}

function wn_ike_activate_order(PDO $pdo, int $actor, int $orderId, array $input): void
{
    $date = is_string($input['activated_on'] ?? null) ? trim($input['activated_on']) : '';
    $evidence = $input['delivery_evidence'] ?? '';
    if ($pdo->inTransaction() || $actor < 1 || $orderId < 1 || !wn_ike_schema_ready($pdo)) {
        throw new RuntimeException('Η ενεργοποίηση IKE δεν είναι διαθέσιμη.');
    }
    $today = (new DateTimeImmutable('now', new DateTimeZone('Europe/Athens')))->format('Y-m-d');
    if (!wn_ike_valid_date($date) || $date > $today
        || !is_string($evidence) || !mb_check_encoding($evidence, 'UTF-8')
        || mb_strlen(trim($evidence), 'UTF-8') < 20 || mb_strlen($evidence, 'UTF-8') > 1000
        || preg_match('/[\x00-\x1f\x7f]/', $evidence) || ($input['delivery_checked'] ?? '') !== '1') {
        throw new InvalidArgumentException('Επιβεβαιώστε την πραγματική παράδοση, ημερομηνία ενεργοποίησης και τεκμηρίωση 20–1000 χαρακτήρων.');
    }

    $pdo->beginTransaction();
    try {
        $admin = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'admin' AND status = 'active' FOR UPDATE");
        $admin->execute([$actor]);
        if (!$admin->fetchColumn()) throw new RuntimeException('Απαιτείται ενεργός λογαριασμός διαχειριστή.');

        $orderQuery = $pdo->prepare(
            'SELECT id, user_id, status, payment_status, provisioning_status, order_source, created_at
             FROM orders WHERE id = ? FOR UPDATE'
        );
        $orderQuery->execute([$orderId]);
        $order = $orderQuery->fetch(PDO::FETCH_ASSOC);
        if (!$order || $order['order_source'] !== 'wordpress_ike_store'
            || $order['payment_status'] !== 'paid') {
            throw new RuntimeException('Η παραγγελία IKE πρέπει να έχει εξοφληθεί πριν από την ενεργοποίηση.');
        }
        if (substr((string)$order['created_at'], 0, 10) > $date) {
            throw new InvalidArgumentException('Η ημερομηνία ενεργοποίησης δεν μπορεί να προηγείται της παραγγελίας.');
        }

        $subscriptionQuery = $pdo->prepare('SELECT * FROM wn_ike_subscriptions WHERE order_id = ? FOR UPDATE');
        $subscriptionQuery->execute([$orderId]);
        $saved = $subscriptionQuery->fetch(PDO::FETCH_ASSOC);
        if ($saved) {
            if ($saved['activated_on'] === $date && $saved['delivery_evidence'] === trim($evidence)
                && $order['status'] === 'completed' && $order['provisioning_status'] === 'provisioned') {
                $pdo->commit();
                return;
            }
            throw new RuntimeException('Υπάρχει ήδη ενεργοποίηση με διαφορετικά στοιχεία.');
        }
        if ($order['status'] !== 'processing' || $order['provisioning_status'] !== 'not_started') {
            throw new RuntimeException('Η παραγγελία IKE δεν είναι πλέον διαθέσιμη για ενεργοποίηση.');
        }

        $itemQuery = $pdo->prepare(
            "SELECT i.id, i.reference, i.unit_gross, d.subdomain
             FROM order_items i JOIN wn_ike_order_details d ON d.order_id = i.order_id
             WHERE i.order_id = ? AND i.item_type = 'hosting' ORDER BY i.id FOR UPDATE"
        );
        $itemQuery->execute([$orderId]);
        $items = $itemQuery->fetchAll(PDO::FETCH_ASSOC);
        if (count($items) !== 1 || $items[0]['reference'] !== $items[0]['subdomain'] . '.webnexus.gr'
            || $items[0]['unit_gross'] !== '60.76') {
            throw new RuntimeException('Τα στοιχεία προϊόντος ή subdomain της παραγγελίας δεν συμφωνούν.');
        }
        $subdomain = (string)$items[0]['subdomain'];
        $nextDue = wn_ike_anniversary($date, 1);
        $service = $pdo->prepare(
            "INSERT INTO services(user_id, package_id, domain, status, provider_ref, source_order_item_id,
                provisioning_mode, billing_interval_months, started_at, expires_at, created_at)
             VALUES(?, NULL, ?, 'active', 'webnexus_ike', ?, 'manual', 12, ?, ?, NOW())"
        );
        $service->execute([(int)$order['user_id'], $subdomain . '.webnexus.gr', (int)$items[0]['id'], $date, $nextDue]);
        $serviceId = (int)$pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO wn_ike_subscriptions(order_id, order_item_id, service_id, user_id, subdomain, activated_on,
                status, delivery_evidence, activated_by)
             VALUES(?, ?, ?, ?, ?, ?, 'active', ?, ?)"
        )->execute([
            $orderId, (int)$items[0]['id'], $serviceId, (int)$order['user_id'], $subdomain, $date,
            trim($evidence), $actor
        ]);
        $pdo->prepare(
            "INSERT INTO wn_ike_renewal_entries(subscription_id, period_number, due_on, amount_net_cents,
                vat_cents, amount_gross_cents, currency, status)
             VALUES(LAST_INSERT_ID(), 2, ?, 3900, 936, 4836, 'EUR', 'expected')"
        )->execute([$nextDue]);
        $reservation = $pdo->prepare(
            "UPDATE wn_website_subdomain_attempts SET state = 'confirmed', updated_at = CURRENT_TIMESTAMP
             WHERE order_id = ? AND subdomain = ? AND state = 'pending_payment'"
        );
        $reservation->execute([$orderId, $subdomain]);
        if ($reservation->rowCount() !== 1) throw new RuntimeException('Η δέσμευση subdomain δεν μπορεί να επιβεβαιωθεί.');

        $pdo->prepare(
            "UPDATE orders SET status = 'completed', provisioning_status = 'provisioned'
             WHERE id = ? AND status = 'processing' AND payment_status = 'paid' AND provisioning_status = 'not_started'"
        )->execute([$orderId]);
        if ($pdo->query('SELECT ROW_COUNT()')->fetchColumn() !== 1) {
            throw new RuntimeException('Η κατάσταση παραγγελίας άλλαξε κατά την ενεργοποίηση.');
        }
        $meta = json_encode([
            'order_id' => $orderId, 'service_id' => $serviceId, 'subdomain' => $subdomain . '.webnexus.gr',
            'activated_on' => $date, 'first_renewal_due_on' => $nextDue,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $pdo->prepare('INSERT INTO audit_log(user_id,event,ip,meta,created_at) VALUES(?,?,?,?,NOW())')
            ->execute([$actor, 'ike.service.activated', client_ip(), $meta]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}

function wn_ike_renewal_month_rows(PDO $pdo, string $monthStart, string $monthEnd): array
{
    if (!wn_ike_schema_ready($pdo) || !wn_ike_valid_date($monthStart) || !wn_ike_valid_date($monthEnd)) {
        throw new RuntimeException('Το ημερολόγιο ανανεώσεων IKE δεν είναι διαθέσιμο.');
    }
    $query = $pdo->prepare(
        'SELECT r.id, r.subscription_id, r.period_number, r.due_on, r.amount_net_cents, r.vat_cents,
            r.amount_gross_cents, r.currency, r.status, r.paid_on, r.payment_reference,
            s.order_id, s.user_id, s.subdomain, s.activated_on, u.name AS customer_name, u.email
         FROM wn_ike_renewal_entries r
         JOIN wn_ike_subscriptions s ON s.id = r.subscription_id
         JOIN users u ON u.id = s.user_id
         WHERE r.due_on >= ? AND r.due_on <= ?
         ORDER BY r.due_on, s.subdomain'
    );
    $query->execute([$monthStart, $monthEnd]);
    return $query->fetchAll(PDO::FETCH_ASSOC);
}

function wn_ike_renewal_mark_paid(PDO $pdo, int $actor, int $entryId, string $paidOn, string $reference, bool $paymentConfirmed): void
{
    $reference = trim($reference);
    $today = (new DateTimeImmutable('now', new DateTimeZone('Europe/Athens')))->format('Y-m-d');
    if ($pdo->inTransaction() || $actor < 1 || $entryId < 1 || !wn_ike_schema_ready($pdo)
        || !wn_ike_valid_date($paidOn) || $paidOn > $today || !$paymentConfirmed
        || mb_strlen($reference, 'UTF-8') < 6 || mb_strlen($reference, 'UTF-8') > 100
        || preg_match('/[\x00-\x1f\x7f]/', $reference)) {
        throw new InvalidArgumentException('Εισαγάγετε έγκυρη ημερομηνία και αναφορά επιβεβαιωμένης πληρωμής.');
    }
    $pdo->beginTransaction();
    try {
        $admin = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'admin' AND status = 'active' FOR UPDATE");
        $admin->execute([$actor]);
        if (!$admin->fetchColumn()) throw new RuntimeException('Απαιτείται ενεργός λογαριασμός διαχειριστή.');
        $query = $pdo->prepare(
            'SELECT r.*, s.activated_on, s.status AS subscription_status, s.id AS subscription_id,
                s.service_id, s.subdomain, s.user_id
             FROM wn_ike_renewal_entries r JOIN wn_ike_subscriptions s ON s.id = r.subscription_id
             WHERE r.id = ? FOR UPDATE'
        );
        $query->execute([$entryId]);
        $entry = $query->fetch(PDO::FETCH_ASSOC);
        if (!$entry || $entry['subscription_status'] !== 'active') throw new RuntimeException('Η συνδρομή IKE δεν είναι ενεργή.');
        if ($entry['status'] === 'paid') {
            if ($entry['paid_on'] === $paidOn && $entry['payment_reference'] === $reference) {
                $pdo->commit();
                return;
            }
            throw new RuntimeException('Η πληρωμή της περιόδου έχει ήδη καταχωριστεί.');
        }
        if ($entry['status'] !== 'expected') throw new RuntimeException('Η περίοδος δεν είναι διαθέσιμη για καταχώριση πληρωμής.');

        $update = $pdo->prepare(
            "UPDATE wn_ike_renewal_entries SET status = 'paid', paid_on = ?, payment_reference = ?, paid_by = ?
             WHERE id = ? AND status = 'expected'"
        );
        $update->execute([$paidOn, $reference, $actor, $entryId]);
        if ($update->rowCount() !== 1) throw new RuntimeException('Η περίοδος άλλαξε. Ανανεώστε τη σελίδα.');
        $nextPeriod = (int)$entry['period_number'] + 1;
        $nextDue = wn_ike_anniversary((string)$entry['activated_on'], (int)$entry['period_number']);
        $pdo->prepare(
            "INSERT INTO wn_ike_renewal_entries(subscription_id, period_number, due_on, amount_net_cents,
                vat_cents, amount_gross_cents, currency, status)
             VALUES(?, ?, ?, 3900, 936, 4836, 'EUR', 'expected')"
        )->execute([(int)$entry['subscription_id'], $nextPeriod, $nextDue]);
        $service = $pdo->prepare('UPDATE services SET expires_at = ? WHERE id = ? AND user_id = ? AND status = ?');
        $service->execute([$nextDue, (int)$entry['service_id'], (int)$entry['user_id'], 'active']);
        if ($service->rowCount() !== 1) throw new RuntimeException('Η ημερομηνία λήξης της υπηρεσίας δεν ενημερώθηκε.');
        $meta = json_encode([
            'renewal_entry_id' => $entryId, 'subscription_id' => (int)$entry['subscription_id'],
            'period_number' => (int)$entry['period_number'], 'paid_on' => $paidOn,
            'payment_reference' => $reference, 'next_due_on' => $nextDue,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $pdo->prepare('INSERT INTO audit_log(user_id,event,ip,meta,created_at) VALUES(?,?,?,?,NOW())')
            ->execute([$actor, 'ike.renewal.payment_recorded', client_ip(), $meta]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}

function wn_ike_subscription_for_order(PDO $pdo, int $orderId): ?array
{
    if (!wn_ike_schema_ready($pdo)) throw new RuntimeException('Η αποθήκευση συνδρομών IKE δεν είναι διαθέσιμη.');
    $query = $pdo->prepare(
        'SELECT s.*, r.due_on AS next_renewal_due_on, r.amount_gross_cents AS renewal_amount_gross_cents
         FROM wn_ike_subscriptions s
         LEFT JOIN wn_ike_renewal_entries r ON r.subscription_id = s.id AND r.status = ?
         WHERE s.order_id = ? ORDER BY r.period_number LIMIT 1'
    );
    $query->execute(['expected', $orderId]);
    $result = $query->fetch(PDO::FETCH_ASSOC);
    return $result ?: null;
}

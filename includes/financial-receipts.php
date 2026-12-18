<?php
declare(strict_types=1);

function wn_finance_money(int $minor): string
{
    return number_format($minor / 100, 2, ',', '.') . ' €';
}

function wn_finance_table_exists(PDO $pdo, string $table): bool
{
    $query = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name=?")
        : $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    $query->execute([$table]);
    return (int)$query->fetchColumn() === 1;
}

function wn_finance_period(array $input): array
{
    $today = new DateTimeImmutable('today', new DateTimeZone('Europe/Athens'));
    $range = $input['range'] ?? 'month';
    if (!is_string($range) || !in_array($range, ['today', 'month', 'prev_month', 'year', 'custom'], true)) {
        throw new InvalidArgumentException('Μη έγκυρο διάστημα αναφοράς.');
    }
    $from = match ($range) {
        'today' => $today,
        'prev_month' => $today->modify('first day of last month'),
        'year' => $today->setDate((int)$today->format('Y'), 1, 1),
        default => $today->modify('first day of this month'),
    };
    $to = $range === 'prev_month' ? $today->modify('last day of last month') : $today;
    if ($range === 'custom') {
        $dates = [];
        foreach (['from', 'to'] as $name) {
            $raw = $input[$name] ?? null;
            $date = is_string($raw) ? DateTimeImmutable::createFromFormat('!Y-m-d', $raw, new DateTimeZone('Europe/Athens')) : false;
            if (!$date || $date->format('Y-m-d') !== $raw) throw new InvalidArgumentException('Συμπλήρωσε έγκυρες ημερομηνίες αναφοράς.');
            $dates[] = $date;
        }
        [$from, $to] = $dates;
        if ($from > $to) throw new InvalidArgumentException('Η αρχική ημερομηνία πρέπει να προηγείται της τελικής.');
    }
    return [$range, $from, $to];
}

function wn_finance_receipts(PDO $pdo, DateTimeImmutable $from, DateTimeImmutable $to): array
{
    $tables = [];
    foreach (['orders', 'payments', 'users', 'wn_bank_receipts', 'wn_bank_receipt_allocations', 'wn_bank_transfer_credits',
        'wn_offer_cash_receipts', 'wn_guest_live_balance_cash_receipts', 'wn_guest_live_bank_credits', 'wn_guest_live_orders', 'wn_guest_live_offers',
        'wn_guest_live_client_links', 'wn_guest_live_card_attempts', 'wn_guest_live_audit'] as $table) {
        $tables[$table] = wn_finance_table_exists($pdo, $table);
    }
    foreach (['orders', 'payments', 'users'] as $table) {
        if (!$tables[$table]) throw new RuntimeException('Λείπει βασική αποθήκευση της οικονομικής αναφοράς: ' . $table);
    }
    $warnings = [];
    foreach (['wn_bank_receipts', 'wn_bank_transfer_credits', 'wn_offer_cash_receipts', 'wn_guest_live_balance_cash_receipts'] as $table) {
        if (!$tables[$table]) $warnings[] = 'Μη εγκατεστημένη πηγή εισπράξεων: ' . $table . '. Η κάλυψη αναφοράς είναι μερική.';
    }
    if ($tables['wn_offer_cash_receipts'] && (int)$pdo->query('SELECT COUNT(*) FROM wn_offer_cash_receipts r LEFT JOIN orders o ON o.id=r.portal_order_id WHERE o.id IS NULL')->fetchColumn() !== 0) {
        throw new RuntimeException('Υπάρχει είσπραξη μετρητών χωρίς αντίστοιχη παραγγελία.');
    }
    if ($tables['wn_guest_live_balance_cash_receipts']
        && (int)$pdo->query('SELECT COUNT(*) FROM wn_guest_live_balance_cash_receipts r LEFT JOIN orders o ON o.id=r.balance_portal_order_id WHERE o.id IS NULL')->fetchColumn() !== 0) {
        throw new RuntimeException('Υπάρχει είσπραξη υπολοίπου χωρίς αντίστοιχη παραγγελία.');
    }
    if ($tables['wn_bank_transfer_credits'] && (int)$pdo->query('SELECT COUNT(*) FROM wn_bank_transfer_credits c LEFT JOIN orders o ON o.id=c.order_id WHERE o.id IS NULL')->fetchColumn() !== 0) {
        throw new RuntimeException('Υπάρχει τραπεζική πίστωση χωρίς αντίστοιχη παραγγελία.');
    }
    if ($tables['wn_bank_receipts'] && $tables['wn_bank_receipt_allocations']
        && (int)$pdo->query('SELECT COUNT(*) FROM wn_bank_receipt_allocations a LEFT JOIN wn_bank_receipts r ON r.id=a.receipt_id WHERE r.id IS NULL')->fetchColumn() !== 0) {
        throw new RuntimeException('Υπάρχει κατανομή χωρίς αρχική κατάθεση.');
    }
    $realOrder = static fn(string $alias): string => "COALESCE($alias.order_source,'') NOT IN ('guest_offer_test','website_monthly_test') AND COALESCE($alias.order_source,'') NOT LIKE '%test%' AND $alias.payment_status NOT IN ('test_paid') AND $alias.status NOT IN ('test_completed')";
    $parts = [];
    $excludePayments = [];
    $reference = static fn(string $column): string => $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
        ? "CONVERT($column USING utf8mb4) COLLATE utf8mb4_unicode_ci" : $column;
    if ($tables['wn_bank_receipts']) {
        if (!$tables['wn_bank_receipt_allocations']) throw new RuntimeException('Λείπει η αποθήκευση κατανομών καταθέσεων. Δεν μπορεί να αποτραπεί διπλομέτρηση.');
        $parts[] = "SELECT r.id,'bank_receipt' source,r.customer_id user_id,NULL order_id," . $reference('r.bank_reference') . " reference,
            r.amount_minor, r.credited_on occurred_on,r.amount_minor-COALESCE((SELECT SUM(a.amount_minor) FROM wn_bank_receipt_allocations a WHERE a.receipt_id=r.id),0) unallocated_minor
            FROM wn_bank_receipts r";
    }
    if ($tables['wn_bank_transfer_credits']) {
        $notAllocated = '';
        if ($tables['wn_bank_receipt_allocations']) {
            $equals = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                ? 'CAST(a.credit_reference AS BINARY)=CAST(c.bank_reference AS BINARY)'
                : 'a.credit_reference=c.bank_reference COLLATE BINARY';
            $notAllocated = " AND NOT EXISTS(SELECT 1 FROM wn_bank_receipt_allocations a WHERE a.order_id=c.order_id AND $equals)";
        } else {
            $warnings[] = 'Οι εσωτερικές κατανομές WN-ALLOC- δεν προσμετρώνται ως νέες καταθέσεις.';
        }
        $parts[] = "SELECT c.id,'bank_credit' source,c.customer_id user_id,c.order_id," . $reference('c.bank_reference') . " reference,
            c.amount_minor,c.credited_on occurred_on,0 unallocated_minor FROM wn_bank_transfer_credits c
            JOIN orders o ON o.id=c.order_id WHERE " . $realOrder('o') . " AND c.bank_reference NOT LIKE 'WN-ALLOC-%'" . $notAllocated;
        $excludePayments[] = 'NOT EXISTS(SELECT 1 FROM wn_bank_transfer_credits c WHERE c.payment_id=p.id)';
    }
    if ($tables['wn_offer_cash_receipts']) {
        $parts[] = "SELECT r.id,'cash' source,o.user_id,r.portal_order_id order_id," . $reference('r.receipt_reference') . " reference,
            r.amount_minor,r.received_on occurred_on,0 unallocated_minor FROM wn_offer_cash_receipts r
            JOIN orders o ON o.id=r.portal_order_id WHERE " . $realOrder('o');
        $excludePayments[] = "NOT EXISTS(SELECT 1 FROM wn_offer_cash_receipts r WHERE r.portal_order_id=p.order_id AND p.gateway='cash')";
    }
    if ($tables['wn_guest_live_balance_cash_receipts']) {
        $parts[] = "SELECT r.guest_order_id,'guest_balance_cash' source,o.user_id,r.balance_portal_order_id order_id," . $reference('r.receipt_reference') . " reference,
            r.amount_minor,r.received_on occurred_on,0 unallocated_minor FROM wn_guest_live_balance_cash_receipts r
            JOIN orders o ON o.id=r.balance_portal_order_id WHERE " . $realOrder('o');
        $excludePayments[] = "NOT EXISTS(SELECT 1 FROM wn_guest_live_balance_cash_receipts r WHERE r.balance_portal_order_id=p.order_id AND p.gateway='cash')";
    }
    $guestAvailable = $tables['wn_guest_live_orders'] && $tables['wn_guest_live_offers'] && $tables['wn_guest_live_client_links'];
    if (!$guestAvailable || !$tables['wn_guest_live_bank_credits'] || !$tables['wn_guest_live_card_attempts'] || !$tables['wn_guest_live_audit']) {
        $warnings[] = 'Οι πηγές εισπράξεων προσφορών ιστοσελίδας δεν είναι πλήρως εγκατεστημένες. Η κάλυψη αναφοράς είναι μερική.';
    }
    if ($guestAvailable && $tables['wn_guest_live_bank_credits']) {
        $parts[] = "SELECT b.id,'guest_bank' source,l.client_id user_id,l.portal_order_id order_id," . $reference('b.bank_reference') . " reference,
            b.amount_minor,b.credited_on occurred_on,0 unallocated_minor FROM wn_guest_live_bank_credits b
            JOIN wn_guest_live_orders g ON g.id=b.order_id JOIN wn_guest_live_offers f ON f.id=g.offer_id
            LEFT JOIN wn_guest_live_client_links l ON l.order_id=g.id
            WHERE f.customer_email NOT LIKE '%@example.invalid' AND g.status='bank_confirmed'";
        $excludePayments[] = "NOT EXISTS(SELECT 1 FROM wn_guest_live_client_links l JOIN wn_guest_live_bank_credits b ON b.order_id=l.order_id WHERE l.portal_payment_id=p.id)";
    } elseif ($tables['wn_guest_live_bank_credits']) {
        throw new RuntimeException('Η αποθήκευση τραπεζικών εισπράξεων ιστοσελίδων δεν είναι πλήρης.');
    }
    if ($guestAvailable && $tables['wn_guest_live_card_attempts'] && $tables['wn_guest_live_audit']) {
        $parts[] = "SELECT a.id,'guest_card' source,l.client_id user_id,l.portal_order_id order_id," . $reference('a.provider_order_id') . " reference,
            a.amount_minor,(SELECT MIN(v.created_at) FROM wn_guest_live_audit v WHERE v.order_id=g.id AND v.event IN ('card_verified','card_verified_admin')) occurred_on,
            0 unallocated_minor FROM wn_guest_live_card_attempts a
            JOIN wn_guest_live_orders g ON g.id=a.order_id JOIN wn_guest_live_offers f ON f.id=g.offer_id
            LEFT JOIN wn_guest_live_client_links l ON l.order_id=g.id
            WHERE a.state='verified' AND a.currency='EUR' AND g.status='card_confirmed' AND f.customer_email NOT LIKE '%@example.invalid'";
        $excludePayments[] = "NOT EXISTS(SELECT 1 FROM wn_guest_live_client_links l JOIN wn_guest_live_card_attempts a ON a.order_id=l.order_id WHERE l.portal_payment_id=p.id AND a.state='verified')";
    }
    $parts[] = "SELECT p.id,'payment' source,p.user_id,p.order_id," . $reference('p.gateway_reference') . " reference,ROUND(p.amount*100) amount_minor,
        p.paid_at occurred_on,0 unallocated_minor FROM payments p JOIN orders o ON o.id=p.order_id
        WHERE p.status='paid' AND p.currency='EUR' AND (p.mode='live' OR (p.mode='manual' AND p.gateway IN ('cash','bank_transfer')))
        AND p.gateway NOT IN ('safe_test','revolut_sandbox_guest') AND " . $realOrder('o')
        . ($excludePayments ? ' AND ' . implode(' AND ', $excludePayments) : '');
    $union = implode(' UNION ALL ', $parts);
    $duplicates = $pdo->query("SELECT COUNT(*) FROM (SELECT LOWER(reference) FROM ($union) r
        WHERE source IN ('bank_receipt','bank_credit','guest_bank') GROUP BY LOWER(reference) HAVING COUNT(*)>1) d");
    if ((int)$duplicates->fetchColumn() !== 0) throw new RuntimeException('Ίδια τραπεζική αναφορά σε περισσότερες από μία πηγές. Απαιτείται συμφωνία πριν την αναφορά.');
    $check = $pdo->query("SELECT COUNT(*) FROM ($union) r WHERE occurred_on IS NULL OR amount_minor IS NULL OR amount_minor<0 OR unallocated_minor IS NULL OR unallocated_minor<0");
    if ((int)$check->fetchColumn() !== 0) throw new RuntimeException('Υπάρχουν εισπράξεις χωρίς ημερομηνία ή με ασυνεπές ποσό/κατανομή. Απαιτείται συμφωνία.');
    $where = "r.occurred_on>=? AND r.occurred_on<?";
    $params = [$from->format('Y-m-d'), $to->modify('+1 day')->format('Y-m-d')];
    $query = $pdo->prepare("SELECT COUNT(*) count,COALESCE(SUM(amount_minor),0) amount_minor,COALESCE(SUM(unallocated_minor),0) unallocated_minor FROM ($union) r WHERE $where");
    $query->execute($params);
    $totals = $query->fetch(PDO::FETCH_ASSOC);
    $query = $pdo->prepare("SELECT source,COUNT(*) count,SUM(amount_minor) amount_minor FROM ($union) r WHERE $where GROUP BY source ORDER BY amount_minor DESC");
    $query->execute($params);
    $sources = $query->fetchAll(PDO::FETCH_ASSOC);
    $query = $pdo->prepare("SELECT r.*,u.name customer_name FROM ($union) r LEFT JOIN users u ON u.id=r.user_id WHERE $where ORDER BY r.occurred_on DESC,r.source,r.id DESC LIMIT 50");
    $query->execute($params);
    return ['totals' => $totals, 'sources' => $sources, 'rows' => $query->fetchAll(PDO::FETCH_ASSOC), 'warnings' => $warnings];
}

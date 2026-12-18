<?php
declare(strict_types=1);
require_once __DIR__ . '/website-saas-draft.php';
require_once __DIR__ . '/website-guest-offer-terms.php';

function wn_guest_offer_amount_minor(mixed $value): ?int
{
    if (!is_string($value) || !preg_match('/\A(0|[1-9][0-9]{0,7})(?:[.,]([0-9]{1,2}))?\z/D', trim($value), $parts)) {
        return null;
    }
    $minor = ((int)$parts[1] * 100) + (int)str_pad($parts[2] ?? '', 2, '0');
    return $minor <= 999999999 ? $minor : null;
}

function wn_guest_offer_today(): string
{
    return (new DateTimeImmutable('today', new DateTimeZone('Europe/Athens')))->format('Y-m-d');
}

function wn_guest_offer_validate_input(array $input, bool $fixedDeposit, bool $monthlyFirst): array
{
    $data = [];
    foreach (['customer_name' => 160, 'customer_email' => 254] as $key => $limit) {
        $value = $input[$key] ?? null;
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException('Συμπλήρωσε έγκυρα στοιχεία προσφοράς.');
        }
        $value = trim($value);
        if ($value === '' || mb_strlen($value, 'UTF-8') > $limit) {
            throw new InvalidArgumentException('Συμπλήρωσε όλα τα στοιχεία εντός των επιτρεπόμενων ορίων.');
        }
        $data[$key] = $value;
    }
    if (!filter_var($data['customer_email'], FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Συμπλήρωσε έγκυρο email πελάτη.');
    }
    $data['requested_subdomain'] = wn_website_validate_requested_subdomain($input['requested_subdomain'] ?? null);
    if ($data['requested_subdomain'] === '') {
        throw new InvalidArgumentException('Συμπλήρωσε το επιθυμητό subdomain.');
    }
    foreach (['construction', 'monthly', 'vat'] as $name) {
        if (!in_array($input[$name . '_enabled'] ?? '', ['', 'yes'], true)) {
            throw new InvalidArgumentException('Μη έγκυρη επιλογή προσφοράς.');
        }
    }
    $data['construction_minor'] = null;
    $data['monthly_minor'] = null;
    foreach (['construction', 'monthly'] as $name) {
        if (($input[$name . '_enabled'] ?? '') === 'yes') {
            $amount = wn_guest_offer_amount_minor($input[$name . '_amount'] ?? null);
            if ($amount === null) {
                throw new InvalidArgumentException('Συμπλήρωσε έγκυρο ποσό για κάθε επιλεγμένη υπηρεσία.');
            }
            $data[$name . '_minor'] = $amount;
        }
    }
    $data['document_type'] = $input['document_type'] ?? '';
    if (!in_array($data['document_type'], ['receipt', 'invoice'], true)) {
        throw new InvalidArgumentException('Επίλεξε απόδειξη ή τιμολόγιο.');
    }
    $data['vat_rate'] = ($input['vat_enabled'] ?? '') === 'yes' ? 24 : 0;
    $data['offer_category'] = 'SaaS';
    $data['description'] = '';
    $terms = wn_guest_offer_terms($data['construction_minor'], $data['monthly_minor'], $monthlyFirst);
    $data['total_minor'] = $terms['total_minor'];
    $data['initial_month_minor'] = $terms['initial_month_minor'];
    $data['deposit_minor'] = $fixedDeposit ? $terms['deposit_minor'] : wn_guest_offer_amount_minor($input['deposit'] ?? null);
    if ($data['deposit_minor'] === null || $data['deposit_minor'] > $data['total_minor']) {
        throw new InvalidArgumentException('Η προκαταβολή πρέπει να είναι έγκυρη και να μην υπερβαίνει το κόστος κατασκευής.');
    }
    $date = $input['valid_until'] ?? null;
    if (!is_string($date)) {
        throw new InvalidArgumentException('Συμπλήρωσε την ημερομηνία λήξης.');
    }
    $today = new DateTimeImmutable(wn_guest_offer_today(), new DateTimeZone('Europe/Athens'));
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('Europe/Athens'));
    if (!$parsed || $parsed->format('Y-m-d') !== $date || $parsed < $today || $parsed > $today->modify('+90 days')) {
        throw new InvalidArgumentException('Η προσφορά πρέπει να λήγει από σήμερα έως και σε 90 ημέρες.');
    }
    $data['valid_until'] = $date;
    return $data;
}

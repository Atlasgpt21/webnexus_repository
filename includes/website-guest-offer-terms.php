<?php
declare(strict_types=1);

/**
 * Calculate the initial payment from the selected services in integer cents.
 * A null construction amount means that construction was not selected.
 */
function wn_guest_offer_terms(?int $constructionMinor, ?int $monthlyMinor, bool $monthlyFirst): array
{
    foreach ([$constructionMinor, $monthlyMinor] as $amount) {
        if ($amount !== null && ($amount < 0 || $amount > 999999999)) {
            throw new InvalidArgumentException('Μη έγκυρο ποσό υπηρεσίας.');
        }
    }
    if ($constructionMinor === null && $monthlyMinor === null) {
        throw new InvalidArgumentException('Επίλεξε τουλάχιστον μία υπηρεσία.');
    }
    $initialMonthMinor = null;
    if ($monthlyFirst && $constructionMinor === null) {
        if ($monthlyMinor === 0) {
            throw new InvalidArgumentException('Η μηνιαία συνδρομή πρέπει να είναι μεγαλύτερη από 0 € όταν αποτελεί τη μοναδική υπηρεσία.');
        }
        $initialMonthMinor = $monthlyMinor;
    }
    $totalMinor = $constructionMinor ?? 0;
    $depositMinor = intdiv($totalMinor + 1, 2);
    return [
        'total_minor' => $totalMinor,
        'deposit_minor' => $depositMinor,
        'initial_month_minor' => $initialMonthMinor,
        'due_minor' => $initialMonthMinor ?? $depositMinor,
    ];
}

function wn_guest_offer_stored_amount(mixed $value, bool $nullable): ?int
{
    if ($value === null && $nullable) return null;
    if ((!is_int($value) && (!is_string($value) || !ctype_digit($value)))
        || (is_string($value) && strlen($value) > 9)
        || (int)$value < 0 || (int)$value > 999999999) {
        throw new InvalidArgumentException('Μη έγκυρο αποθηκευμένο ποσό προσφοράς.');
    }
    return (int)$value;
}

function wn_guest_offer_snapshot_terms(array $offer): array
{
    foreach (['construction_minor', 'monthly_minor', 'total_minor', 'deposit_minor', 'initial_month_minor'] as $field) {
        if (!array_key_exists($field, $offer)) {
            throw new InvalidArgumentException('Λείπουν οικονομικοί όροι της προσφοράς.');
        }
    }
    $terms = wn_guest_offer_terms(
        wn_guest_offer_stored_amount($offer['construction_minor'], true),
        wn_guest_offer_stored_amount($offer['monthly_minor'], true),
        true
    );
    foreach (['total_minor', 'deposit_minor', 'initial_month_minor'] as $field) {
        if (wn_guest_offer_stored_amount($offer[$field], $field === 'initial_month_minor') !== $terms[$field]) {
            throw new InvalidArgumentException('Οι οικονομικοί όροι της προσφοράς δεν συμφωνούν.');
        }
    }
    return $terms;
}

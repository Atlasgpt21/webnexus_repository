<?php
declare(strict_types=1);

function wn_pointer_decimal_hundredths(string $value, int $maximum): int {
    if (!preg_match('/^(0|[1-9][0-9]{0,6})(?:\.([0-9]{1,2}))?$/D', $value, $match)) {
        throw new InvalidArgumentException('Invalid pricing decimal.');
    }
    $result=(int)$match[1]*100+(int)str_pad($match[2]??'',2,'0');
    if ($result>$maximum) throw new InvalidArgumentException('Pricing decimal out of range.');
    return $result;
}

/**
 * Calculate a VAT-inclusive Pointer retail price in cents from a net API cost.
 * The fixed TLD and manual price overrides deliberately do not apply.
 */
function wn_pointer_price_cents(string $cost, array $rules): int {
    $required=['registration_markup_pct','vat_pct','rounding_mode','minimum_margin',
        'premium_threshold','premium_markup_pct','premium_minimum_margin'];
    foreach ($required as $key) {
        if (!isset($rules[$key]) || !is_string($rules[$key])) {
            throw new InvalidArgumentException('Missing or invalid pricing rule: '.$key);
        }
    }
    $costCents=wn_pointer_decimal_hundredths($cost,10000000);
    if ($costCents===0) throw new InvalidArgumentException('Pointer cost must be positive.');
    $threshold=wn_pointer_decimal_hundredths($rules['premium_threshold'],10000000);
    $premium=$costCents >= $threshold;
    $markup=wn_pointer_decimal_hundredths($rules[$premium?'premium_markup_pct':'registration_markup_pct'],99999);
    $minimum=wn_pointer_decimal_hundredths($rules[$premium?'premium_minimum_margin':'minimum_margin'],10000000);
    $vat=wn_pointer_decimal_hundredths($rules['vat_pct'],99999);
    $netNumerator=max($costCents*(10000+$markup),($costCents+$minimum)*10000);
    $grossNumerator=$netNumerator*(10000+$vat);
    $denominator=100000000;
    $mode=$rules['rounding_mode'];
    if ($mode==='up_050') {
        return intdiv($grossNumerator+50*$denominator-1,50*$denominator)*50;
    }
    if ($mode==='up_090' || $mode==='up_099') {
        $ending=$mode==='up_090'?90:99;
        $remaining=max(0,$grossNumerator-$ending*$denominator);
        return intdiv($remaining+100*$denominator-1,100*$denominator)*100+$ending;
    }
    if ($mode==='none' || $mode==='round_2') {
        return intdiv($grossNumerator+intdiv($denominator,2),$denominator);
    }
    throw new InvalidArgumentException('Unsupported pricing rounding mode.');
}

<?php
declare(strict_types=1);
require_once __DIR__.'/pointer-pricing-math.php';

function wn_pointer_parse_response(string $body): SimpleXMLElement {
    if (strlen($body)>5000000 || stripos($body,'<!DOCTYPE')!==false) {
        throw new RuntimeException('Unsafe Pointer XML response.');
    }
    $previous=libxml_use_internal_errors(true);
    try {
        $xml=simplexml_load_string($body,SimpleXMLElement::class,LIBXML_NONET);
        if ($xml===false || $xml->getName()!=='pointer' || count($xml->code)!==1 ||
            trim((string)$xml->code)!=='200') {
            throw new RuntimeException('Pointer response is invalid or unsuccessful.');
        }
        return $xml;
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
}

function wn_pointer_exact_availability(SimpleXMLElement $xml, string $domain): bool {
    if (!preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/D',$domain)) {
        throw new InvalidArgumentException('Invalid domain.');
    }
    $items=$xml->xpath('/pointer/domain-check/result/item');
    if ($items===false || count($items)!==1) throw new RuntimeException('Ambiguous availability response.');
    $item=$items[0];
    if (count($item->domain)!==1 || count($item->available)!==1 ||
        strtolower(trim((string)$item->domain))!==$domain) {
        throw new RuntimeException('Pointer availability domain mismatch.');
    }
    $value=trim((string)$item->available);
    if ($value!=='0' && $value!=='1') throw new RuntimeException('Invalid Pointer availability.');
    return $value==='1';
}

function wn_pointer_exact_availability_batch(SimpleXMLElement $xml, array $domains): array {
    if (!$domains || count($domains)>4 || count(array_unique($domains))!==count($domains)) {
        throw new InvalidArgumentException('Invalid availability batch.');
    }
    $items=$xml->xpath('/pointer/domain-check/result/item');
    if ($items===false || count($items)!==count($domains)) throw new RuntimeException('Ambiguous availability response.');
    $results=[];
    foreach ($items as $item) {
        if (count($item->domain)!==1 || count($item->available)!==1) throw new RuntimeException('Invalid availability response.');
        $domain=strtolower(trim((string)$item->domain));
        $value=trim((string)$item->available);
        if (!in_array($domain,$domains,true) || array_key_exists($domain,$results) ||
            ($value!=='0' && $value!=='1')) throw new RuntimeException('Unexpected availability result.');
        $results[$domain]=$value==='1';
    }
    return $results;
}

/** Returns the catalog price only; it does not establish a domain-specific premium price. */
function wn_pointer_catalog_price(SimpleXMLElement $xml, string $tld, int $months): string {
    if (!preg_match('/^\.[a-z0-9-]{2,38}$/D',$tld) || $months<12 || $months>120 || $months%12!==0) {
        throw new InvalidArgumentException('Invalid Pointer product request.');
    }
    $items=$xml->xpath('/pointer/products/item');
    if ($items===false) throw new RuntimeException('Pointer product list missing.');
    $matches=[];
    foreach ($items as $item) {
        if (count($item->categoryId)!==1 || count($item->tld)!==1) continue;
        if (trim((string)$item->categoryId)==='1' &&
            '.'.ltrim(strtolower(trim((string)$item->tld)),'.')===$tld) $matches[]=$item;
    }
    if (count($matches)!==1) throw new RuntimeException('Missing or ambiguous Pointer product.');
    $product=$matches[0];
    if (count($product->min_months)!==1 || count($product->max_months)!==1 ||
        !preg_match('/^[0-9]{1,3}$/D',trim((string)$product->min_months)) ||
        !preg_match('/^[0-9]{1,3}$/D',trim((string)$product->max_months))) {
        throw new RuntimeException('Invalid Pointer product period.');
    }
    $min=(int)$product->min_months;
    $max=(int)$product->max_months;
    if ($min<12 || $max<$min || $max>120 || $months<$min || $months>$max ||
        count($product->prices)!==1) throw new RuntimeException('Unsupported Pointer product period.');
    $prices=[];
    foreach ($product->prices->item as $item) {
        if (count($item->months)!==1 || !preg_match('/^[0-9]{1,3}$/D',trim((string)$item->months))) {
            throw new RuntimeException('Invalid Pointer price period.');
        }
        if ((int)$item->months===$months) $prices[]=$item;
    }
    if (count($prices)!==1 || count($prices[0]->registrationPrice)!==1) {
        throw new RuntimeException('Missing or ambiguous Pointer price.');
    }
    $cost=trim((string)$prices[0]->registrationPrice);
    if (wn_pointer_decimal_hundredths($cost,10000000)===0) {
        throw new RuntimeException('Pointer price must be positive.');
    }
    return $cost;
}

<?php
declare(strict_types=1);
/** Shared, read-only IPHOST price quote for domain search, cart and checkouts.
 * Default selects the shortest available create period; optional $months requests an exact period.
 * The legacy second argument is retained for backwards compatibility (settings govern markup).
 */
function wn_iphost_retail_preview(string $domain, float $markup = 40.0, ?int $months = null): ?array {
    $domain = strtolower(rtrim(trim($domain), '.'));
    if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/D', $domain)) return null;
    if ($months !== null && ($months < 12 || $months > 240 || $months % 12 !== 0)) return null;
    $csv = __DIR__.'/../data/iphost-reseller-pricelist.csv';
    $settingsFile = __DIR__.'/../config/iphost-pricing-settings.json';
    if (!is_readable($csv) || !is_readable($settingsFile)) return null;
    $settings = json_decode((string)file_get_contents($settingsFile), true);
    if (!is_array($settings) || !isset($settings['default_markup']) || !is_numeric($settings['default_markup'])) return null;
    $defaultMarkup = (float)$settings['default_markup'];
    if ($defaultMarkup < 0 || $defaultMarkup > 300) return null;
    $overrides = isset($settings['overrides']) && is_array($settings['overrides']) ? $settings['overrides'] : [];
    $fh = fopen($csv, 'rb');
    if (!$fh) return null;
    $header = fgetcsv($fh);
    if (is_array($header) && isset($header[0])) $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
    if ($header !== ['Product','Charge Period','create','renew','transfer','reregister','change_owner']) { fclose($fh); return null; }
    $rows = [];
    $invalid = [];
    while (($r = fgetcsv($fh)) !== false) {
        if (count($r) !== 7) continue;
        $category = strtolower(trim((string)$r[0]));
        if (!preg_match('/^\.[a-z0-9-]+(?: (?:2 )?(?:latin|greek) chars)?$/D', $category)) continue;
        $period = trim((string)$r[1]);
        if (strcasecmp($period, 'year') === 0) $years = 1;
        elseif (preg_match('/^(\d+)\s+years?$/i', $period, $m)) $years = (int)$m[1];
        else continue;
        if ($years < 1 || $years > 20) continue;
        $key = $category.'|'.$years;
        if (isset($rows[$key]) || isset($invalid[$key])) { unset($rows[$key]); $invalid[$key] = true; continue; }
        $raw = trim((string)$r[2]);
        if ($raw === '' || !is_numeric($raw) || !is_finite((float)$raw) || (float)$raw < 0) continue;
        $rows[$key] = ['category'=>$category, 'years'=>$years, 'cost'=>(float)$raw];
    }
    fclose($fh);
    $suffixes = [];
    foreach ($rows as $row) {
        if (preg_match('/^(\.[a-z0-9-]+)/D', $row['category'], $m)) $suffixes[$m[1]] = true;
    }
    $suffixes = array_keys($suffixes);
    usort($suffixes, static fn($a,$b) => strlen($b) <=> strlen($a));
    foreach ($suffixes as $suffix) {
        if (!str_ends_with($domain, $suffix)) continue;
        $base = substr($domain, 0, -strlen($suffix));
        if ($base === '' || str_ends_with($base, '.')) return null;
        $labels = explode('.', $base);
        $label = end($labels);
        if (!is_string($label) || $label === '') return null;
        $isTwo = strlen($label) === 2;
        $candidateCategories = $isTwo
            ? [$suffix.' 2 latin chars', $suffix.' 2 greek chars']
            : [$suffix.' latin chars', $suffix];
        // Do not silently use a normal tariff for a premium two-character domain.
        if ($isTwo) {
            $hasPremium = false;
            foreach ($rows as $row) {
                if (in_array($row['category'], $candidateCategories, true)) { $hasPremium = true; break; }
            }
            if (!$hasPremium) $candidateCategories = [$suffix.' latin chars', $suffix];
        }
        foreach ($candidateCategories as $category) {
            $eligible = [];
            foreach ($rows as $row) {
                if ($row['category'] !== $category) continue;
                if ($months !== null && $row['years']*12 !== $months) continue;
                $eligible[] = $row;
            }
            if (!$eligible) continue;
            usort($eligible, static fn($a,$b) => $a['years'] <=> $b['years']);
            $categorySettings = isset($overrides[$category]) && is_array($overrides[$category]) ? $overrides[$category] : [];
            if (array_key_exists('active', $categorySettings) && $categorySettings['active'] === false) return null;
            $selectedMarkup = $categorySettings['markup'] ?? $defaultMarkup;
            if (!is_numeric($selectedMarkup) || (float)$selectedMarkup < 0 || (float)$selectedMarkup > 300) return null;
            $chosen = $eligible[0];
            $net = round($chosen['cost'] * (1 + (float)$selectedMarkup / 100), 2);
            return ['category'=>$category, 'months'=>$chosen['years']*12, 'cost'=>$chosen['cost'],
                'net'=>$net, 'gross'=>round($net*1.24, 2), 'indicative'=>true];
        }
        return null;
    }
    return null;
}

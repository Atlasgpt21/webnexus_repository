<?php
declare(strict_types=1);
require_once __DIR__.'/pointer-pricing-math.php';

function wn_pointer_quote_domain(string $domain): bool {
    return (bool)preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9][a-z0-9-]{0,61}[a-z0-9]$/D',$domain);
}

function wn_pointer_quote_amounts(string $cost, array $rules): array {
    $costMinor=wn_pointer_decimal_hundredths($cost,10000000);
    $grossMinor=wn_pointer_price_cents($cost,$rules);
    $vat=wn_pointer_decimal_hundredths($rules['vat_pct'],99999);
    $denominator=10000+$vat;
    $netMinor=intdiv($grossMinor*10000+intdiv($denominator,2),$denominator);
    if ($costMinor<1 || $grossMinor<1 || $netMinor<$costMinor) {
        throw new RuntimeException('Invalid Pointer quote amounts.');
    }
    return ['cost_minor'=>$costMinor,'gross_minor'=>$grossMinor,'net_minor'=>$netMinor,
        'vat_minor'=>$grossMinor-$netMinor,'vat_basis_points'=>$vat];
}

function wn_pointer_quote_money(int $minor): string {
    if ($minor<0) throw new InvalidArgumentException('Invalid amount.');
    return intdiv($minor,100).'.'.str_pad((string)($minor%100),2,'0',STR_PAD_LEFT);
}

function wn_pointer_quote_find(PDO $pdo,string $domain,bool $lock=false): ?array {
    if (!wn_pointer_quote_domain($domain)) throw new InvalidArgumentException('Invalid domain.');
    if ($lock && !$pdo->inTransaction()) throw new InvalidArgumentException('Quote lock requires a transaction.');
    $q=$pdo->prepare('SELECT domain,registration_months,cost_minor,gross_minor,vat_basis_points,revision,expires_at
        FROM wn_pointer_domain_quotes WHERE domain=? AND expires_at>NOW()'.($lock?' FOR UPDATE':''));
    $q->execute([$domain]); $row=$q->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $months=(int)$row['registration_months']; $cost=(int)$row['cost_minor'];
    $gross=(int)$row['gross_minor']; $vat=(int)$row['vat_basis_points'];
    if ($row['domain']!==$domain || $months<12 || $months>120 || $months%12!==0 ||
        $cost<1 || $cost>10000000 || $gross<1 || $gross>999999999 || $vat<0 || $vat>99999 ||
        !preg_match('/^[a-f0-9]{64}$/D',(string)$row['revision'])) {
        throw new RuntimeException('Invalid stored Pointer quote.');
    }
    $denominator=10000+$vat;
    $net=intdiv($gross*10000+intdiv($denominator,2),$denominator);
    if ($net<$cost) throw new RuntimeException('Stored Pointer quote is below cost.');
    return ['domain'=>$domain,'months'=>$months,'cost_minor'=>$cost,'gross_minor'=>$gross,
        'net_minor'=>$net,'vat_minor'=>$gross-$net,'vat_basis_points'=>$vat,
        'revision'=>$row['revision'],'expires_at'=>$row['expires_at']];
}

/** Resolve the registration period (whole years, months) for a TLD from synced Pointer data.
 *  Prefers the Pointer minimum registration period, then the configured billing period, else 12. */
function wn_pointer_auto_quote_months(array $pricingRow): int {
    foreach (['provider_min_months','billing_period_months'] as $key) {
        if (isset($pricingRow[$key])) {
            $m=(int)$pricingRow[$key];
            if ($m>=12 && $m<=120 && $m%12===0) return $m;
        }
    }
    return 12;
}

/** Build a WebNexus retail quote directly from Pointer catalog cost + configured pricing rules.
 *  Returns the same shape as wn_pointer_quote_find() with a deterministic revision, or null when
 *  no Pointer cost / pricing rule is available. No database writes, no availability call. */
function wn_pointer_auto_quote(PDO $pdo,string $domain): ?array {
    $domain=strtolower(rtrim(trim($domain),'.'));
    if (!wn_pointer_quote_domain($domain)) return null;
    $dot=strrpos($domain,'.');
    if ($dot===false) return null;
    $tld=substr($domain,$dot);
    try {
        $ps=$pdo->prepare('SELECT provider_registration_cost,provider_min_months,billing_period_months
            FROM domain_pricing WHERE tld=? AND active=1 LIMIT 1');
        $ps->execute([$tld]);
        $pricing=$ps->fetch(PDO::FETCH_ASSOC);
        if (!$pricing) return null;
        $rules=$pdo->query('SELECT registration_markup_pct,vat_pct,rounding_mode,minimum_margin,
            premium_threshold,premium_markup_pct,premium_minimum_margin FROM domain_pricing_rules WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        if (!$rules) return null;
        $core=$pdo->prepare('SELECT registration_price,active FROM domain_pricing_core_overrides WHERE tld=? LIMIT 1');
        $core->execute([$tld]);
        $core=$core->fetch(PDO::FETCH_ASSOC);
        $months=wn_pointer_auto_quote_months($pricing);
        $costRaw=$pricing['provider_registration_cost'];
        $hasCost=$costRaw!==null && $costRaw!=='' && is_numeric($costRaw) && (float)$costRaw>0;
        $vat=wn_pointer_decimal_hundredths((string)$rules['vat_pct'],99999);
        $denominator=10000+$vat;
        if ($core && (int)($core['active']??0)===1 && $core['registration_price']!==null && $core['registration_price']!=='') {
            $grossMinor=wn_pointer_decimal_hundredths((string)$core['registration_price'],999999999);
            $costMinor=$hasCost?wn_pointer_decimal_hundredths((string)$costRaw,10000000):0;
            $netMinor=intdiv($grossMinor*10000+intdiv($denominator,2),$denominator);
            $vatMinor=$grossMinor-$netMinor;
        } else {
            if (!$hasCost) return null;
            $amounts=wn_pointer_quote_amounts((string)$costRaw,$rules);
            $grossMinor=$amounts['gross_minor'];
            $costMinor=$amounts['cost_minor'];
            $netMinor=$amounts['net_minor'];
            $vatMinor=$amounts['vat_minor'];
        }
        if ($grossMinor<1) return null;
        $revision=hash('sha256','auto|'.$domain.'|'.$months.'|'.$grossMinor.'|'.$vat);
        return ['domain'=>$domain,'months'=>$months,'cost_minor'=>$costMinor,'gross_minor'=>$grossMinor,
            'net_minor'=>$netMinor,'vat_minor'=>$vatMinor,'vat_basis_points'=>$vat,
            'revision'=>$revision,'expires_at'=>null,'source'=>'auto'];
    } catch (Throwable $e) {
        return null;
    }
}

/** Prefer a manually verified quote; otherwise fall back to the automatic Pointer-cost quote. */
function wn_pointer_resolve_quote(PDO $pdo,string $domain): ?array {
    try {
        $saved=wn_pointer_quote_find($pdo,$domain);
        if ($saved!==null) return $saved;
    } catch (Throwable $e) {
        // A corrupt/edge-case stored quote must not break the public search; fall back to auto.
    }
    return wn_pointer_auto_quote($pdo,$domain);
}

function wn_pointer_quote_save(PDO $pdo,int $adminId,string $domain,int $months,string $cost,string $evidence,array $expectedAmounts): void {
    if ($adminId<1 || !wn_pointer_quote_domain($domain) || $months<12 || $months>120 ||
        $months%12!==0 || mb_strlen($evidence,'UTF-8')<20 || mb_strlen($evidence,'UTF-8')>1000 ||
        $pdo->inTransaction()) {
        throw new InvalidArgumentException('Invalid Pointer quote input.');
    }
    foreach (['users','domain_pricing_rules','wn_pointer_domain_quotes','audit_log'] as $table) {
        $q=$pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $q->execute([$table]);
        if (strcasecmp((string)$q->fetchColumn(),'InnoDB')!==0) throw new RuntimeException('Pointer quote storage is not ready.');
    }
    $pdo->beginTransaction();
    try {
        $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND status='active' FOR UPDATE");
        $q->execute([$adminId]);
        if (!$q->fetchColumn()) throw new RuntimeException('Active administrator required.');
        $q=$pdo->query('SELECT registration_markup_pct,vat_pct,rounding_mode,minimum_margin,premium_threshold,premium_markup_pct,premium_minimum_margin FROM domain_pricing_rules WHERE id=1 FOR UPDATE');
        $rules=$q->fetch(PDO::FETCH_ASSOC);
        if (!$rules) throw new RuntimeException('Pointer pricing rules missing.');
        $amounts=wn_pointer_quote_amounts($cost,$rules);
        if ($amounts!==$expectedAmounts) throw new RuntimeException('Pricing rules changed; review the quote again.');
        $revision=bin2hex(random_bytes(32));
        $q=$pdo->prepare('INSERT INTO wn_pointer_domain_quotes
            (domain,registration_months,cost_minor,gross_minor,vat_basis_points,evidence,verified_by,verified_at,expires_at,revision)
            VALUES(?,?,?,?,?,?,?,NOW(),DATE_ADD(NOW(),INTERVAL 24 HOUR),?)
            ON DUPLICATE KEY UPDATE registration_months=VALUES(registration_months),cost_minor=VALUES(cost_minor),
              gross_minor=VALUES(gross_minor),vat_basis_points=VALUES(vat_basis_points),evidence=VALUES(evidence),
              verified_by=VALUES(verified_by),verified_at=VALUES(verified_at),expires_at=VALUES(expires_at),revision=VALUES(revision)');
        $q->execute([$domain,$months,$amounts['cost_minor'],$amounts['gross_minor'],$amounts['vat_basis_points'],$evidence,$adminId,$revision]);
        $q=$pdo->prepare('INSERT INTO audit_log(user_id,event,ip,meta,created_at) VALUES(?,?,?,?,NOW())');
        $q->execute([$adminId,'pointer.quote.verified',client_ip(),json_encode([
            'domain'=>$domain,'months'=>$months,'gross_minor'=>$amounts['gross_minor'],'revision'=>$revision
        ],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

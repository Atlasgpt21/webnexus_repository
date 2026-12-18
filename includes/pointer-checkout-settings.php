<?php
declare(strict_types=1);

final class WnPointerCheckoutSettings {
    public static function nameservers(PDO $pdo): array {
        $ns1=strtolower(rtrim(trim(provider_get($pdo,'domain_defaults','nameserver1')),'.'));
        $ns2=strtolower(rtrim(trim(provider_get($pdo,'domain_defaults','nameserver2')),'.'));
        $pattern='/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D';
        if (!preg_match($pattern,$ns1) || !preg_match($pattern,$ns2) || $ns1===$ns2) {
            throw new RuntimeException('Δεν έχουν ρυθμιστεί έγκυροι και διαφορετικοί nameservers στο Portal.');
        }
        return [$ns1,$ns2];
    }

    public static function seller(PDO $pdo): string {
        $seller=trim(provider_get($pdo,'pointer_checkout','seller_details'));
        if ($seller==='') throw new RuntimeException('Τα στοιχεία πωλητή δεν έχουν ρυθμιστεί.');
        return $seller;
    }

    public static function bank(PDO $pdo): array {
        $iban=strtoupper(preg_replace('/\s+/','',provider_get($pdo,'bank','iban')));
        $beneficiary=trim(provider_get($pdo,'bank','beneficiary'));
        $bic=strtoupper(trim(provider_get($pdo,'pointer_checkout','bic')));
        if (!preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/D',$iban) || $beneficiary==='' ||
            !preg_match('/^[A-Z]{6}[A-Z0-9]{2}(?:[A-Z0-9]{3})?$/D',$bic)) {
            throw new RuntimeException('Τα τραπεζικά στοιχεία δεν έχουν ρυθμιστεί πλήρως.');
        }
        return ['iban'=>$iban,'beneficiary'=>$beneficiary,'bic'=>$bic];
    }
}

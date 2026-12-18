<?php
declare(strict_types=1);
require_once __DIR__.'/pointer-domain-quotes.php';
require_once __DIR__.'/pointer-readonly.php';
require_once __DIR__.'/r22-production-storage.php';
require_once __DIR__.'/pointer-manual-paid.php';

function wn_pointer_store_assert_storage(PDO $pdo): void {
    WnPointerManualPaid::assertStorage($pdo);
    foreach (['users','orders','order_items','domain_registration_snapshots','domains','wn_pointer_domain_quotes',
        'wn_live_order_authorizations','wn_store_checkout_details','wn_bank_transfer_orders',
        'wn_order_legal_acceptances','audit_log'] as $table) {
        $q=$pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $q->execute([$table]);
        if (strcasecmp((string)$q->fetchColumn(),'InnoDB')!==0) throw new RuntimeException('Η αποθήκευση της παραγγελίας δεν είναι έτοιμη.');
    }
    foreach (['wn_pointer_domain_quotes'=>['domain'],'wn_live_order_authorizations'=>['order_id'],
        'domain_registration_snapshots'=>['order_item_id'],'domains'=>['domain']] as $table=>$columns) {
        $q=$pdo->prepare('SELECT INDEX_NAME,SEQ_IN_INDEX,COLUMN_NAME,NON_UNIQUE,SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
        $q->execute([$table]);
        if (!WnR22ProductionStorage::hasUniqueIndex($q->fetchAll(PDO::FETCH_ASSOC),$columns)) {
            throw new RuntimeException('Λείπει απαιτούμενη προστασία μοναδικότητας.');
        }
    }
}

function wn_pointer_store_quote(PDO $pdo,string $domain): array {
    if (!wn_pointer_quote_domain($domain)) throw new InvalidArgumentException('Μη έγκυρο domain.');
    $quote=wn_pointer_resolve_quote($pdo,$domain);
    if ($quote===null) throw new RuntimeException('Δεν βρέθηκε διαθέσιμη τιμή Pointer για αυτό το domain.');
    $dot=strrpos($domain,'.');
    if ($dot===false || !wn_pointer_readonly_check($pdo,$domain,substr($domain,$dot))) {
        throw new RuntimeException('Το domain δεν επιβεβαιώθηκε διαθέσιμο από την Pointer.');
    }
    return $quote;
}

function wn_pointer_store_cart_item(array $quote): array {
    return ['domain'=>$quote['domain'],'gross'=>$quote['gross_minor']/100,'period'=>$quote['months'],
        'currency'=>'EUR','quote_revision'=>$quote['revision'],'registrar'=>'pointer'];
}

function wn_pointer_store_quote_matches(array $quote,array $item): bool {
    return ($item['registrar']??null)==='pointer' && ($item['currency']??null)==='EUR' &&
        ($item['domain']??null)===$quote['domain'] &&
        is_string($item['quote_revision']??null) && hash_equals($quote['revision'],$item['quote_revision']) &&
        (int)($item['period']??0)===$quote['months'] && is_numeric($item['gross']??null) &&
        (int)round((float)$item['gross']*100)===$quote['gross_minor'];
}

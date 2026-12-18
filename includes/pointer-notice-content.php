<?php
declare(strict_types=1);

function wn_pointer_notice_content(int $orderId, array $items): string {
    if ($orderId<1 || !$items) throw new InvalidArgumentException('Invalid Pointer notice.');
    $lines=[];
    foreach ($items as $item) {
        $domain=$item['domain']??null;
        $state=$item['state']??null;
        if (!is_string($domain) ||
            !preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9][a-z0-9-]{0,61}[a-z0-9]$/D',$domain) ||
            !in_array($state,['awaiting_purchase','completed'],true)) {
            throw new RuntimeException('Invalid Pointer notice item.');
        }
        $lines[]=$domain.' - '.($state==='completed'?'η κατοχύρωση καταγράφηκε':'αναμένει χειροκίνητη αγορά');
    }
    return "Η παραγγελία #".$orderId." εξοφλήθηκε.\n\n".
        "Κατάσταση κατά την προετοιμασία της ειδοποίησης:\n".implode("\n",$lines).
        "\n\nΗ διαθεσιμότητα δεν αποτελεί κράτηση. Έλεγξε την τρέχουσα κατάσταση στο portal πριν από την αγορά.";
}

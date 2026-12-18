<?php
declare(strict_types=1);
/** Read-only IPHOST reconciliation. Never writes or authorizes registration/retry. */
require_once __DIR__.'/iphost-registrar-read.php';
require_once __DIR__.'/iphost-order-monitor.php';
function wn_iphost_reconcile_read(PDO $pdo, string $domain, ?string $providerOrderId=null): array {
    $domain=strtolower(trim($domain));
    if (!preg_match('/^(?=.{3,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $domain)) {
        throw new InvalidArgumentException('Invalid domain');
    }
    $result=['domain'=>$domain,'domain_check'=>'UNVERIFIED','registrar_id'=>null,'status'=>null,'order_check'=>'NOT_AVAILABLE','provider_order_id'=>$providerOrderId?:null,'order_http_status'=>null,'decision'=>'NEEDS_REVIEW','explanation'=>'Δεν επιτρέπεται αυτόματη επανάληψη κατοχύρωσης.'];
    [$ok,$data,$reason]=wn_iphost_registrar_read($pdo,'domains',$domain);
    if (!$ok) {
        $result['domain_check']=str_contains((string)$reason,'HTTP 403')?'HTTP_403_NOT_OWNED_OR_FORBIDDEN':(str_contains((string)$reason,'HTTP 401')?'HTTP_401_AUTHORIZATION_ERROR':'UNVERIFIED');
    } else {
        $entry=$data['domain']??null;
        $name=is_array($entry)?strtolower(trim((string)($entry['name']??''))):'';
        $id=is_array($entry)?filter_var($entry['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false;
        $rawStatus=is_array($entry)?($entry['status']??null):null;
        $status=is_array($rawStatus)?(string)($rawStatus['title']??''):(is_string($rawStatus)?$rawStatus:'');
        if ($name===$domain && $id!==false) {
            $result['domain_check']='FOUND_IN_IPHOST_ACCOUNT';
            $result['registrar_id']=$id;
            $result['status']=strtoupper(trim($status))?:null;
        } else {
            $result['domain_check']='RESPONSE_MISMATCH';
        }
    }
    $providerOrderId=trim((string)$providerOrderId);
    if ($providerOrderId!=='' && preg_match('/^[0-9]{1,32}$/D',$providerOrderId)) {
        $probe=wn_iphost_order_probe($pdo,$providerOrderId);
        $result['order_http_status']=$probe['http_status'];
        $result['order_check']=($probe['provider_success']===true && (int)$probe['http_status']===200)?'ORDER_EXISTS_CONTENT_UNVERIFIED':'ORDER_UNVERIFIED';
    } elseif ($providerOrderId!=='') {
        $result['order_check']='INVALID_LINKED_ORDER_ID';
    }
    if ($result['domain_check']==='FOUND_IN_IPHOST_ACCOUNT') {
        $result['explanation']='Το domain υπάρχει στον λογαριασμό IPHOST. Αυτό ΔΕΝ αποδεικνύει ότι δημιουργήθηκε από τη συγκεκριμένη παραγγελία. Απαιτείται ταυτοποίηση order/domain πριν από οποιαδήποτε αλλαγή κατάστασης.';
    } elseif ($result['domain_check']==='HTTP_403_NOT_OWNED_OR_FORBIDDEN') {
        $result['explanation']='HTTP 403: η IPHOST περιορίζει την ανάγνωση σε domains του API χρήστη. Δεν τεκμηριώνει διαθεσιμότητα ή αποτυχία κατοχύρωσης.';
    }
    return $result;
}

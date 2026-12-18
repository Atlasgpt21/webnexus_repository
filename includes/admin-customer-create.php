<?php
declare(strict_types=1);
require_once __DIR__.'/wn-customer360-shared.php';
require_once __DIR__.'/wn-iphost-auto-sync.php';

function wn_admin_customer_create(PDO $pdo,int $adminId):int {
    if($adminId<1 || $pdo->inTransaction())throw new RuntimeException('Μη έγκυρη συνεδρία δημιουργίας πελάτη.');
    foreach($_POST as $value){
        if(!is_string($value))throw new RuntimeException('Μη έγκυρη μορφή στοιχείων πελάτη.');
    }
    $data=wn26_validate($pdo);
    if(strlen($data['email'])>190)throw new RuntimeException('Το email δεν μπορεί να υπερβαίνει τους 190 χαρακτήρες.');
    if($data['type']==='business' && $data['country']!=='GR'){
        throw new RuntimeException('Η τρέχουσα εταιρική επαλήθευση ΑΑΔΕ αφορά μόνο ελληνικό ΑΦΜ και χώρα GR.');
    }
    $tables=['users','customer_profiles','wn_customer_regions','wn_customer_iphost_fields','wn_customer_billing_preferences','audit_log'];
    $q=$pdo->prepare('SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('.implode(',',array_fill(0,count($tables),'?')).')');
    $q->execute($tables);$engines=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$engines[$row['TABLE_NAME']]=$row['ENGINE'];
    foreach($tables as $table){
        if(strcasecmp((string)($engines[$table]??''),'InnoDB')!==0){
            throw new RuntimeException('Η πλήρης αποθήκευση πελάτη απαιτεί όλους τους πίνακες Customer 360 σε InnoDB. Ελέγξτε την εγκατάσταση.');
        }
    }
    $pdo->beginTransaction();
    try{
        $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND status='active' FOR UPDATE");
        $q->execute([$adminId]);
        if(!$q->fetchColumn())throw new RuntimeException('Απαιτείται ενεργός διαχειριστής.');
        $q=$pdo->prepare('SELECT id FROM users WHERE email=? LIMIT 1');
        $q->execute([$data['email']]);
        if($q->fetchColumn())throw new RuntimeException('Υπάρχει ήδη λογαριασμός με αυτό το email. Άνοιξε τον υπάρχοντα πελάτη.');
        $hash=password_hash(bin2hex(random_bytes(32)),defined('PASSWORD_ARGON2ID')?PASSWORD_ARGON2ID:PASSWORD_DEFAULT);
        $q=$pdo->prepare("INSERT INTO users(name,email,password_hash,role,status,created_at) VALUES(?,?,?,'client','active',NOW())");
        $q->execute([trim($data['first'].' '.$data['last']),$data['email'],$hash]);
        $id=(int)$pdo->lastInsertId();
        wn26_store($pdo,$id,$data);
        // Validate the actual stored registrar mapping without creating a remote contact.
        wn_sync_payload($pdo,$id);
        $q=$pdo->prepare('INSERT INTO audit_log(user_id,event,ip,meta,created_at) VALUES(?,?,?,?,NOW())');
        $q->execute([$adminId,'customer.created',client_ip(),json_encode(
            ['customer_id'=>$id,'type'=>$data['type'],'source'=>'admin_customer360','aade_verified'=>$data['aade_verified']],
            JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
        $pdo->commit();
        return $id;
    }catch(Throwable $e){
        if($pdo->inTransaction())$pdo->rollBack();
        throw $e;
    }
}

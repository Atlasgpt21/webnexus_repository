<?php
declare(strict_types=1);
/**
 * WebNexus / IPHOST contact contract preview.
 * READ ONLY: no network calls, no SQL writes, no token usage, no live contact creation.
 */
require __DIR__ . '/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'");
function wnch($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function wncs($v): string { return trim((string)($v ?? '')); }
function wnci(string $value): ?string {
    if ($value === '') return '';
    if (function_exists('transliterator_transliterate')) {
        $x = transliterator_transliterate('Any-Latin; Latin-ASCII', $value);
        if (is_string($x) && $x !== '') return $x;
    }
    if (preg_match('/^[\x20-\x7E]+$/D', $value)) return $value;
    return null; // Never silently send Greek text as "international" data.
}
function wncp(array $s, array $countries): array {
    $issues = [];
    $full = preg_replace('/\s+/u', ' ', wncs($s['full_name'] ?? '')) ?: '';
    $parts = preg_split('/\s+/u', $full) ?: [];
    $first = count($parts) > 1 ? array_shift($parts) : $full;
    $last = count($parts) > 1 ? implode(' ', $parts) : (count($parts) === 1 && $first !== $parts[0] ? $parts[0] : '');
    // A full name cannot be reliably split into legal given/family names.
    $issues[] = 'Επιβεβαίωσε χειροκίνητα τον διαχωρισμό ονόματος και επωνύμου πριν από οποιαδήποτε LIVE χρήση.';
    $organization = wncs($s['organization'] ?? '');
    $address = wncs($s['address_line1'] ?? '');
    $city = wncs($s['city'] ?? '');
    $province = wncs($s['state_province'] ?? '');
    $phone = wncs($s['phone'] ?? '');
    $email = wncs($s['email'] ?? '');
    $country = strtoupper(wncs($s['country_code'] ?? ''));
    $type = wncs($s['customer_type'] ?? '');
    // Documentation doesn't establish enum meanings or country numeric mapping.
    $issues[] = 'Το type της IPHOST απαιτεί επιβεβαίωση της σημασίας των επιτρεπτών τιμών.';
    if (!isset($countries[$country])) $issues[] = 'Η χώρα δεν αντιστοιχίζεται στη διαθέσιμη λίστα IPHOST.';
    $issues[] = 'Τα citizenship, tax_office και occupation χρειάζονται επιβεβαίωση απαιτήσεων ανά TLD/τύπο επαφής.';
    if ($type === '') $issues[] = 'Δεν υπάρχει customer_type στο snapshot.';
    if ($country === '' || !preg_match('/^[A-Z]{2}$/D', $country)) $issues[] = 'Λείπει έγκυρος διγράμματος ISO κωδικός χώρας.';
    if ($first === '' || $last === '') $issues[] = 'Λείπει σαφές όνομα ή επώνυμο.';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $issues[] = 'Λείπει έγκυρο email.';
    foreach (['address' => $address, 'city' => $city, 'postcode' => wncs($s['postal_code'] ?? '')] as $k => $v) {
        if ($v === '') $issues[] = "Λείπει το πεδίο $k.";
    }
    $intl = [];
    foreach (['name'=>$first,'surname'=>$last,'organization'=>$organization,'address'=>$address,'city'=>$city,'province'=>$province] as $key=>$value) {
        $intl[$key] = wnci($value);
        if ($intl[$key] === null) $issues[] = "Απαιτείται επιβεβαιωμένη λατινική γραφή για $key (δεν υπάρχει ασφαλής μεταγραφή).";
    }
    $phones = [];
    if ($phone !== '') {
        // IPHOST's sample uses +30.2101234567; don't guess phone country codes.
        if (preg_match('/^\+[0-9][0-9 .()-]{5,24}$/D', $phone)) $phones[] = $phone;
        else $issues[] = 'Το τηλέφωνο απαιτεί επιβεβαίωση σε διεθνή μορφή (+...).';
    } else $issues[] = 'Δεν υπάρχει τηλέφωνο επικοινωνίας.';
    $body = [
        'type'=>null,
        'name'=>$first,
        'int_name'=>$intl['name'],
        'surname'=>$last,
        'int_surname'=>$intl['surname'],
        'organization'=>$organization,
        'int_organization'=>$intl['organization'],
        'email'=>$email,
        'address'=>$address,
        'int_address'=>$intl['address'],
        'city'=>$city,
        'int_city'=>$intl['city'],
        'province'=>$province,
        'int_province'=>$intl['province'],
        'country_id'=>isset($countries[$country]) ? (int)$countries[$country]['id'] : null,
        'citizenship'=>null,
        'postcode'=>wncs($s['postal_code'] ?? ''),
        'telephones'=>$phones,
        'mobiles'=>[],
        'faxes'=>[],
        'tax_id'=>'',
        'tax_office'=>'',
        'occupation'=>'',
    ];
    $issues[] = 'Απαιτείται έλεγχος υπάρχουσας επαφής πριν από δημιουργία, ώστε να αποφευχθούν διπλές επαφές.';
    $issues[] = 'Η εντολή POST /contact είναι απενεργοποιημένη. Το contact_id δεν έχει δημιουργηθεί.';
    return [$body,$issues];
}
$countries = json_decode((string)file_get_contents(__DIR__ . '/../data/iphost-countries-reference.json'), true) ?: [];
$id = filter_input(INPUT_GET, 'order_id', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) ?: 20;
$rows = []; $error = '';
try {
    $q = $pdo->prepare("SELECT o.id AS order_id, o.payment_status, oi.id AS item_id, oi.reference, s.registrant_json, s.registrant_confirmed
        FROM orders o JOIN order_items oi ON oi.order_id=o.id
        LEFT JOIN domain_registration_snapshots s ON s.order_item_id=oi.id
        WHERE o.id=? AND oi.item_type='domain_registration' ORDER BY oi.id");
    $q->execute([$id]);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $error = 'Αδυναμία ανάγνωσης των στοιχείων παραγγελίας. Δεν έγινε καμία αλλαγή.';
}
?><!doctype html>
<html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>WebNexus · IPHOST Contacts Locked Mode</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f2f6fc;color:#152c4f;font:14px system-ui,Arial}
.wrap{max-width:1040px;margin:32px auto;padding:0 18px}
.hero{background:linear-gradient(120deg,#081d3c,#1559b0);color:white;padding:30px;border-radius:19px}
.hero small{letter-spacing:2px;color:#a9d2ff}.hero h1{font-size:27px;margin:10px 0}.hero p{color:#d3e3fa;line-height:1.6}
.panel{background:white;border:1px solid #dae5f5;border-radius:16px;margin-top:16px;padding:22px;box-shadow:0 10px 25px #0c2b5010}
.locked{display:inline-block;background:#ffe7e5;color:#a12727;padding:8px 11px;border-radius:9px;font-weight:800}
.links{display:flex;gap:10px;flex-wrap:wrap;margin:17px 0}.links a,button{background:#e5edfc;color:#184a96;text-decoration:none;padding:10px 14px;border:0;border-radius:9px;font-weight:700;cursor:pointer}.links a:first-child,button{background:#205ed5;color:white}
input{padding:10px;border:1px solid #bfcde0;border-radius:8px;width:100px}ul{line-height:1.8;padding-left:23px}
pre{background:#0b1d37;color:#e3f0ff;padding:19px;border-radius:12px;white-space:pre-wrap;overflow-wrap:anywhere;line-height:1.6}
.muted{color:#607592}h2{font-size:19px;margin:0 0 13px}@media(max-width:600px){.hero{padding:21px}.hero h1{font-size:22px}}
</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap">
<header class="hero"><small>WEBNEXUS · IPHOST · CONTACTS PREFLIGHT</small><h1>IPHOST Contacts — Locked Mode</h1>
<span class="locked">LIVE CONTACT CREATION DISABLED</span>
<p>Προεπισκόπηση της δομής POST /contact και αντιστοίχιση χώρας από την τεκμηριωμένη λίστα IPHOST (252 χώρες). Μόνο SELECT στη βάση: κανένα HTTP αίτημα, καμία εγγραφή, καμία δημιουργία επαφής.</p></header>
<nav class="links"><a href="/admin/orders.php">← Παραγγελίες</a>
<a href="/admin/iphost-live-locked.php?order_id=<?= (int)$id ?>">Registration Preview</a>
<a href="/admin/iphost-order-readiness.php">Readiness</a>
<a href="/admin/iphost-contact-diagnostic.php">Contact API Diagnostic</a></nav>
<section class="panel"><form method="get"><label for="order_id">Παραγγελία </label>
<input id="order_id" name="order_id" type="number" min="1" value="<?= (int)$id ?>" required>
<button type="submit">Προβολή</button></form></section>
<?php if($error): ?><section class="panel"><?=wnch($error)?></section>
<?php elseif(!$rows): ?><section class="panel">Δεν βρέθηκε καταχώριση domain για την παραγγελία #<?= (int)$id ?>.</section>
<?php else: foreach($rows as $r):
$s = json_decode((string)($r['registrant_json']??''),true);
if (!is_array($s)) $s=[];
[$body,$issues] = wncp($s,$countries);
if ((int)$r['registrant_confirmed'] !== 1) array_unshift($issues,'Ο κάτοχος δεν έχει επιβεβαιώσει το snapshot.');
?>
<section class="panel"><h2>Παραγγελία #<?= (int)$r['order_id'] ?> · <?=wnch($r['reference'])?></h2>
<p class="muted">Item #<?= (int)$r['item_id'] ?> · Payment: <?=wnch($r['payment_status'])?> · Τα στοιχεία περιλαμβάνουν προσωπικά δεδομένα. Μην κοινοποιήσεις screenshot με ανοιχτό JSON.</p>
<p><strong>Country Mapping:</strong> <?=wnch(strtoupper(wncs($s['country_code']??'')))?> → <?=wnch($body['country_id'] ?? 'μη διαθέσιμο')?> <?= isset($countries[strtoupper(wncs($s['country_code']??''))]) ? '(' . wnch($countries[strtoupper(wncs($s['country_code']??''))]['name']) . ')' : '' ?></p>
<h2>Εκκρεμότητες αντιστοίχισης</h2><ul><?php foreach($issues as $issue): ?><li><?=wnch($issue)?></li><?php endforeach;?></ul>
<h2>Ενδεικτικό JSON — μη εκτελέσιμο</h2>
<p class="muted">Το type παραμένει null μέχρι να επιβεβαιωθεί η σημασία του. Το country_id προκύπτει από την παρεχόμενη λίστα χωρών IPHOST. Δεν έχει εκδοθεί contact_id. Το όνομα/επώνυμο και η διεθνής γραφή απαιτούν έλεγχο.</p>
<details><summary><strong>Εμφάνιση JSON επαφής (περιέχει προσωπικά δεδομένα)</strong></summary>
<pre><?=wnch(json_encode($body,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE))?></pre></details>
<p><strong>IPHOST:</strong> POST https://api.portal.iphost.net/contact · Example response: success, msg, contact_id.</p>
<p class="locked">ΚΑΜΙΑ LIVE ΕΝΤΟΛΗ · ΚΑΜΙΑ ΑΛΛΑΓΗ ΔΕΔΟΜΕΝΩΝ</p></section>
<?php endforeach; endif; ?></main></body></html>

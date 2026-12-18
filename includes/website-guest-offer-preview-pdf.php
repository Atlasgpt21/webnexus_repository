<?php
declare(strict_types=1);
require_once __DIR__ . '/website-guest-offer-preview.php';

function wn_guest_offer_preview_pdf_html(array $offer): string
{
    return wn_guest_offer_pdf_html($offer, 'preview');
}

function wn_guest_offer_pdf_validate_live(array $offer): void
{
    $name = $offer['customer_name'] ?? null;
    $email = $offer['customer_email'] ?? null;
    $subdomain = $offer['requested_subdomain'] ?? null;
    $date = $offer['valid_until'] ?? null;
    $parsedDate = is_string($date) ? DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('Europe/Athens')) : false;
    if ((int)($offer['id'] ?? 0) < 1 || ($offer['offer_category'] ?? null) !== 'SaaS'
        || !is_string($name) || !mb_check_encoding($name, 'UTF-8') || trim($name) === ''
        || mb_strlen($name, 'UTF-8') > 160 || preg_match('/[\x00-\x1f\x7f]/', $name)
        || !is_string($email) || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)
        || !is_string($subdomain) || $subdomain === ''
        || wn_website_validate_requested_subdomain($subdomain) !== $subdomain
        || !$parsedDate || $parsedDate->format('Y-m-d') !== $date
        || !in_array($offer['document_type'] ?? null, ['receipt', 'invoice'], true)
        || !in_array($offer['vat_rate'] ?? null, [0, 24, '0', '24'], true)) {
        throw new InvalidArgumentException('Μη έγκυρα στοιχεία προσφοράς PDF.');
    }
    wn_guest_offer_snapshot_terms($offer);
}

function wn_guest_offer_pdf_html(array $offer, string $mode): string
{
    if (!in_array($mode, ['preview', 'live'], true)) {
        throw new InvalidArgumentException('Μη έγκυρος τύπος προσφοράς PDF.');
    }
    if ($mode === 'live') wn_guest_offer_pdf_validate_live($offer);
    $escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $money = static fn(int $amount): string => wn_guest_offer_preview_money($amount) . ' €';
    $total = (int)$offer['total_minor'];
    $deposit = (int)$offer['deposit_minor'];
    $vatRate = (int)$offer['vat_rate'];
    $construction = $offer['construction_minor'] === null ? null : (int)$offer['construction_minor'];
    $monthly = $offer['monthly_minor'] === null ? null : (int)$offer['monthly_minor'];
    $document = $offer['document_type'] === 'invoice' ? 'Τιμολόγιο' : 'Απόδειξη';
    $id = (int)$offer['id'];
    $logoPath = __DIR__ . '/../assets/img/guest-offer-signature-logo.jpg';
    if (!is_readable($logoPath)) {
        throw new RuntimeException('PDF signature logo is unavailable.');
    }
    $logo = file_get_contents($logoPath);
    if ($logo === false) {
        throw new RuntimeException('Unable to read PDF signature logo.');
    }
    $logoUri = 'data:image/jpeg;base64,' . base64_encode($logo);
    ob_start();
    ?>
<!doctype html>
<html lang="el"><head><meta charset="utf-8"><style>
@page { margin: 34px 42px; }
body { font-family: DejaVu Sans, sans-serif; font-size: 10px; line-height: 1.5; color: #233a5b; }
.header { padding: 4px 0 12px; border-bottom: 2px solid #e0e8f4; }
.header-logo { display: block; width: 190px; height: auto; }
.header-label { margin-top: 5px; font-size: 9px; color: #587393; }
.test { margin: 16px 0; padding: 10px 12px; background: #fff5dd; color: #76531b; font-weight: bold; }
h1 { margin: 18px 0 3px; color: #102a55; font-size: 22px; }
.muted { color: #687d99; }
.meta { width: 100%; margin: 18px 0; border-collapse: collapse; }
.meta td { width: 50%; padding: 9px 10px; border: 1px solid #e0e8f4; vertical-align: top; overflow-wrap: break-word; }
.label { color: #7185a0; font-size: 9px; }
.value { color: #18395f; font-weight: bold; }
h2 { color: #102a55; font-size: 13px; margin: 20px 0 8px; }
.items { width: 100%; border-collapse: collapse; }
.items th { background: #edf4ff; color: #496486; text-align: left; font-size: 9px; padding: 9px; }
.items td { border-bottom: 1px solid #e5ebf4; padding: 10px 9px; }
.amount { text-align: right !important; white-space: nowrap; }
.summary { width: 100%; margin-top: 15px; border-collapse: collapse; }
.summary td { padding: 5px 9px; }
.summary .total { background: #edf4ff; font-weight: bold; color: #124fb5; }
.notes { margin-top: 17px; padding: 12px; background: #f5f8fc; color: #546a87; font-size: 9px; }
.footer { margin-top: 18px; padding-top: 10px; border-top: 1px solid #e0e8f3; color: #536a88; page-break-inside: avoid; }
.signature-name { color: #18395f; font-weight: bold; margin-bottom: 5px; }
.signature-logo { display: block; width: 145px; height: auto; }
.signature-contact { margin-top: 4px; font-size: 9px; }
</style></head><body>
<div class="header"><img class="header-logo" src="<?=$logoUri?>" alt="WebNexus"><div class="header-label">WEBSITE SERVICES · ΠΡΟΣΦΟΡΑ SAAS</div></div>
<?php if ($mode === 'preview'): ?><div class="test">ΕΣΩΤΕΡΙΚΗ ΔΟΚΙΜΗ — Δεν αποτελεί πραγματική προσφορά.</div><?php endif; ?>
<h1>Προσφορά ιστοσελίδας</h1><div class="muted"><?= $mode === 'preview' ? 'Δοκιμαστική προσφορά' : 'Προσφορά' ?> #<?=$id?></div>
<?php if (isset($offer['customer_snapshot_json']) && (json_decode($offer['customer_snapshot_json'], true, 16, JSON_THROW_ON_ERROR)['payment_method'] ?? 'online') === 'cash'): ?>
<p>Τρόπος πληρωμής: μετρητά. Η αποδοχή εγκρίνει τη χρέωση και την έναρξη υλοποίησης, όχι την είσπραξη.</p>
<?php endif; ?>
<table class="meta"><tr><td><div class="label">ΠΕΛΑΤΗΣ</div><div class="value"><?=$escape((string)$offer['customer_name'])?></div><div><?=$escape((string)$offer['customer_email'])?></div></td><td><div class="label">ΙΣΧΥΕΙ ΕΩΣ</div><div class="value"><?=$escape((string)$offer['valid_until'])?></div><div class="label">ΠΑΡΑΣΤΑΤΙΚΟ</div><div><?=$escape($document)?></div></td></tr>
<?php if (($offer['customer_snapshot_json'] ?? null) !== null):
    $customer = json_decode($offer['customer_snapshot_json'], true, 16, JSON_THROW_ON_ERROR);
    $billing = $customer['billing'];
?><tr><td colspan="2"><div class="label">ΣΤΟΙΧΕΙΑ ΤΙΜΟΛΟΓΗΣΗΣ ΠΡΟΣΦΟΡΑΣ</div>
<?php foreach (['company_name' => 'Επωνυμία', 'tax_id' => 'ΑΦΜ', 'tax_office' => 'ΔΟΥ', 'billing_address' => 'Διεύθυνση', 'billing_city' => 'Πόλη', 'billing_postcode' => 'ΤΚ'] as $field => $label):
    if (($billing[$field] ?? '') !== ''): ?><div><?=$escape($label)?>: <?=$escape($billing[$field])?></div><?php endif; endforeach; ?>
</td></tr><?php endif; ?>
<tr><td colspan="2"><div class="label">ΕΠΙΘΥΜΗΤΗ ΔΙΕΥΘΥΝΣΗ</div><div class="value"><?=$escape((string)$offer['requested_subdomain'])?>.webnexus.gr</div><div class="muted">Η διαθεσιμότητα δεν έχει ελεγχθεί και η διεύθυνση δεν έχει δεσμευτεί ή δημιουργηθεί.</div></td></tr></table>
<h2>Υπηρεσίες και χρεώσεις</h2><table class="items"><thead><tr><th>ΥΠΗΡΕΣΙΑ</th><th class="amount">ΠΟΣΟ</th></tr></thead><tbody>
<?php if ($construction !== null): ?><tr><td>Κατασκευή ιστοσελίδας<br><span class="muted">Εφάπαξ κόστος</span></td><td class="amount"><?=$escape($money($construction))?></td></tr><?php endif; ?>
<?php if ($monthly !== null): ?><tr><td>Μηνιαία συνδρομή<br><span class="muted"><?=($offer['initial_month_minor'] ?? null) !== null ? 'Πρώτος μήνας πληρωτέος ολόκληρος' : 'Πρώτος μήνας δωρεάν'?> · Στη συνέχεια ανά μήνα</span></td><td class="amount"><?=$escape($money($monthly))?> / μήνα</td></tr><?php endif; ?>
</tbody></table>
<table class="summary"><tr><td>Τελικό ποσό κατασκευής</td><td class="amount"><?=$escape($money($total))?></td></tr>
<?php if ($vatRate === 24): ?><tr><td>Συμπεριλαμβανόμενος ΦΠΑ κατασκευής 24%</td><td class="amount"><?=$escape($money(wn_guest_offer_preview_vat($total, 24)))?></td></tr><?php if ($monthly !== null): ?><tr><td>Συμπεριλαμβανόμενος ΦΠΑ μηνιαίας συνδρομής 24%</td><td class="amount"><?=$escape($money(wn_guest_offer_preview_vat($monthly, 24)))?></td></tr><?php endif; ?><?php else: ?><tr><td>ΦΠΑ</td><td class="amount">Χωρίς ΦΠΑ</td></tr><?php endif; ?>
<tr><td>Προκαταβολή</td><td class="amount"><?=$escape($money($deposit))?></td></tr><tr class="total"><td>Υπόλοιπο κατασκευής</td><td class="amount"><?=$escape($money($total - $deposit))?></td></tr><?php if (($offer['initial_month_minor'] ?? null) !== null): ?><tr><td>Πληρωμή πρώτου μήνα</td><td class="amount"><?=$escape($money(wn_guest_offer_preview_due_minor($offer)))?></td></tr><?php endif; ?></table>
<div class="notes">Τα ποσά είναι τελικά. Η μηνιαία συνδρομή δεν προστίθεται στο κόστος κατασκευής. <?php if ($mode === 'preview'): ?>Το παρόν είναι αποκλειστικά δοκιμαστικό: δεν δημιουργεί παραγγελία, πληρωμή ή subdomain.<?php else: ?>Το τυχόν υπόλοιπο κατασκευής θα ζητηθεί αργότερα. Η επιθυμητή διεύθυνση δεν έχει δεσμευτεί ή δημιουργηθεί.<?php endif; ?></div>
<div class="footer"><div class="signature-name">Μπολοβίνης Αθανάσιος</div><img class="signature-logo" src="<?=$logoUri?>" alt="WebNexus"><div class="signature-contact">info@webnexus.gr · webnexus.gr</div></div>
</body></html>
    <?php
    $html = ob_get_clean();
    if ($html === false) {
        throw new RuntimeException('Unable to build test offer PDF HTML.');
    }
    return $html;
}

function wn_guest_offer_preview_pdf_render(array $offer): string
{
    return wn_guest_offer_pdf_render($offer, 'preview');
}

function wn_guest_offer_pdf_render(array $offer, string $mode): string
{
    $autoload = __DIR__ . '/guest-offer-pdf-deps/vendor/autoload.php';
    if (!is_file($autoload)) {
        throw new RuntimeException('PDF renderer dependencies are unavailable.');
    }
    require_once $autoload;
    $options = new Dompdf\Options();
    $options->set('isRemoteEnabled', false);
    $options->set('isPhpEnabled', false);
    $options->set('isJavascriptEnabled', false);
    $options->set('defaultFont', 'DejaVu Sans');
    $pdf = new Dompdf\Dompdf($options);
    $pdf->setPaper('A4');
    $pdf->loadHtml(wn_guest_offer_pdf_html($offer, $mode), 'UTF-8');
    $pdf->render();
    $result = $pdf->output();
    if (!str_starts_with($result, '%PDF-')) {
        throw new RuntimeException('PDF renderer returned invalid output.');
    }
    return $result;
}

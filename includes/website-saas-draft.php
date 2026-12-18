<?php
declare(strict_types=1);
require_once __DIR__ . '/website-saas-template.php';

function wn_website_draft_enabled(): bool
{
    return getenv('WN_WEBSITE_DRAFT_ENABLED') === 'yes';
}

/** @return array<string,string> */
function wn_website_business_sectors(): array
{
    return [
        'general' => 'Γενική επιχείρηση',
        'accounting' => 'Λογιστικό γραφείο',
        'legal' => 'Δικηγορικό γραφείο',
        'restaurant' => 'Εστίαση',
        'retail' => 'Εμπόριο / Κατάστημα',
        'services' => 'Υπηρεσίες',
        'construction' => 'Τεχνική / Κατασκευαστική εταιρεία',
        'health' => 'Υγεία / Ευεξία',
        'other' => 'Άλλο',
    ];
}

function wn_website_validate_requested_subdomain(mixed $value): string
{
    if (!is_string($value)) {
        throw new InvalidArgumentException('Συμπλήρωσε έγκυρη επιθυμητή διεύθυνση.');
    }
    $subdomain = strtolower(trim($value));
    if ($subdomain !== '' && (!preg_match('/\A[a-z0-9][a-z0-9-]{1,38}[a-z0-9]\z/D', $subdomain)
        || str_starts_with($subdomain, 'xn--')
        || in_array($subdomain, ['www', 'portal', 'admin', 'api', 'mail', 'ftp', 'smtp', 'imap', 'staging', 'staging-portal'], true))) {
        throw new InvalidArgumentException('Το όνομα πρέπει να έχει 3–40 λατινικά γράμματα, αριθμούς ή ενωτικά, χωρίς ενωτικό στην αρχή ή στο τέλος, και να μην είναι δεσμευμένο.');
    }
    return $subdomain;
}

/**
 * @return array{business_name:string,headline:string,introduction:string,services:list<string>,contact_email:string,theme_code:string,requested_subdomain:string,business_sector:string,business_sector_other:string}
 */
function wn_website_draft_validate(array $input): array
{
    $values = [];
    foreach (['business_name' => 160, 'headline' => 200, 'introduction' => 3000, 'contact_email' => 254] as $key => $limit) {
        $value = $input[$key] ?? null;
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException('Τα πεδία πρέπει να περιέχουν έγκυρο κείμενο.');
        }
        $value = trim($value);
        if ($value === '' || mb_strlen($value, 'UTF-8') > $limit) {
            throw new InvalidArgumentException('Συμπλήρωσε όλα τα πεδία εντός των επιτρεπόμενων ορίων.');
        }
        $values[$key] = $value;
    }

    if (!filter_var($values['contact_email'], FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Συμπλήρωσε έγκυρη διεύθυνση email επικοινωνίας.');
    }
    $rawServices = $input['services'] ?? null;
    if (!is_string($rawServices) || !mb_check_encoding($rawServices, 'UTF-8') || mb_strlen($rawServices, 'UTF-8') > 2000) {
        throw new InvalidArgumentException('Συμπλήρωσε έγκυρες υπηρεσίες, μία ανά γραμμή.');
    }
    $services = array_values(array_filter(array_map('trim', preg_split('/\R/u', $rawServices)), static fn(string $s): bool => $s !== ''));
    if (!$services || count($services) > 10) {
        throw new InvalidArgumentException('Πρόσθεσε από 1 έως 10 υπηρεσίες, μία ανά γραμμή.');
    }
    foreach ($services as $service) {
        if (mb_strlen($service, 'UTF-8') > 160) {
            throw new InvalidArgumentException('Κάθε υπηρεσία μπορεί να έχει έως 160 χαρακτήρες.');
        }
    }
    $theme = $input['theme_code'] ?? 'modern';
    if (!is_string($theme) || !array_key_exists($theme, wn_website_business_themes())) {
        throw new InvalidArgumentException('Επίλεξε έγκυρο πρότυπο ιστοσελίδας.');
    }
    $subdomain = wn_website_validate_requested_subdomain($input['requested_subdomain'] ?? '');
    $sector = $input['business_sector'] ?? 'general';
    if (!is_string($sector) || !array_key_exists($sector, wn_website_business_sectors())) {
        throw new InvalidArgumentException('Επίλεξε έγκυρο αντικείμενο επιχείρησης.');
    }
    $sectorOther = $input['business_sector_other'] ?? '';
    if (!is_string($sectorOther) || !mb_check_encoding($sectorOther, 'UTF-8')) {
        throw new InvalidArgumentException('Συμπλήρωσε έγκυρο αντικείμενο επιχείρησης.');
    }
    $sectorOther = trim($sectorOther);
    if (mb_strlen($sectorOther, 'UTF-8') > 120 || ($sector === 'other' && $sectorOther === '')) {
        throw new InvalidArgumentException('Για την επιλογή «Άλλο», συμπλήρωσε το αντικείμενο της επιχείρησης με έως 120 χαρακτήρες.');
    }
    if ($sector !== 'other') {
        $sectorOther = '';
    }
    $values['services'] = $services;
    $values['theme_code'] = $theme;
    $values['requested_subdomain'] = $subdomain;
    $values['business_sector'] = $sector;
    $values['business_sector_other'] = $sectorOther;
    return $values;
}

function wn_website_draft_load(PDO $pdo, int $userId): ?array
{
    if ($userId < 1) {
        throw new InvalidArgumentException('Invalid customer.');
    }
    $query = $pdo->prepare('SELECT business_name, headline, introduction, services_json, contact_email, theme_code, requested_subdomain, business_sector, business_sector_other FROM wn_website_drafts WHERE user_id = ?');
    $query->execute([$userId]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }
    $services = json_decode((string)$row['services_json'], true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($services) || !array_is_list($services)) {
        throw new UnexpectedValueException('Invalid stored website services.');
    }
    foreach ($services as $service) {
        if (!is_string($service)) {
            throw new UnexpectedValueException('Invalid stored website service.');
        }
    }
    return wn_website_draft_validate([
        'business_name' => $row['business_name'],
        'headline' => $row['headline'],
        'introduction' => $row['introduction'],
        'services' => implode("\n", $services),
        'contact_email' => $row['contact_email'],
        'theme_code' => $row['theme_code'],
        'requested_subdomain' => $row['requested_subdomain'],
        'business_sector' => $row['business_sector'],
        'business_sector_other' => $row['business_sector_other'],
    ]);
}

function wn_website_draft_save(PDO $pdo, int $userId, array $content): void
{
    if ($userId < 1) {
        throw new InvalidArgumentException('Invalid customer.');
    }
    $query = $pdo->prepare('INSERT INTO wn_website_drafts (user_id, business_name, headline, introduction, services_json, contact_email, theme_code, requested_subdomain, business_sector, business_sector_other)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE business_name=VALUES(business_name), headline=VALUES(headline),
        introduction=VALUES(introduction), services_json=VALUES(services_json), contact_email=VALUES(contact_email), theme_code=VALUES(theme_code),
        requested_subdomain=VALUES(requested_subdomain), business_sector=VALUES(business_sector), business_sector_other=VALUES(business_sector_other)');
    $query->execute([
        $userId, $content['business_name'], $content['headline'], $content['introduction'],
        json_encode($content['services'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $content['contact_email'], $content['theme_code'], $content['requested_subdomain'],
        $content['business_sector'], $content['business_sector_other'],
    ]);
}

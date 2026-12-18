<?php
declare(strict_types=1);

function wn_guest_live_smtp_config(PDO $pdo): array
{
    $query = $pdo->prepare('SELECT setting_key, setting_value, is_secret FROM provider_settings WHERE provider = ?');
    $query->execute(['mail_info']);
    $values = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (!in_array($row['setting_key'], ['smtp_host', 'smtp_port', 'smtp_security', 'username', 'password'], true)) continue;
        $values[$row['setting_key']] = (int)$row['is_secret'] === 1
            ? secret_decrypt((string)$row['setting_value']) : (string)$row['setting_value'];
    }
    foreach (['smtp_host', 'smtp_port', 'smtp_security', 'username', 'password'] as $name) {
        if (!isset($values[$name]) || !is_string($values[$name]) || $values[$name] === '') {
            throw new RuntimeException('Οι ρυθμίσεις SMTP του λογαριασμού info δεν είναι πλήρεις.');
        }
    }
    if (!ctype_digit($values['smtp_port']) || !in_array($values['smtp_security'], ['ssl', 'tls'], true)) {
        throw new RuntimeException('Οι ρυθμίσεις ασφαλούς SMTP του λογαριασμού info δεν είναι έγκυρες.');
    }
    return ['host' => $values['smtp_host'], 'port' => (int)$values['smtp_port'],
        'security' => $values['smtp_security'] === 'tls' ? 'starttls' : 'ssl',
        'username' => $values['username'], 'password' => $values['password']];
}

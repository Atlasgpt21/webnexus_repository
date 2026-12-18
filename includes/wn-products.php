<?php

/**
 * WebNexus product catalog for quotes (CSP-safe, runtime-created schema,
 * following the same CREATE TABLE IF NOT EXISTS pattern as ClubPilot/HPF).
 * Products are reusable offer lines (SaaS packages, subscriptions, services).
 */
function wn_products_get_pdo() {
    return $GLOBALS['pdo'] ?? null;
}

function wn_products_ensure_schema(): void {
    static $done = false;
    if ($done) return;
    $pdo = wn_products_get_pdo();
    if ($pdo === null) throw new RuntimeException('Database connection unavailable.');
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS wn_products(
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(190) NOT NULL,
            description TEXT NULL,
            category VARCHAR(60) NOT NULL DEFAULT 'service',
            price_gross DECIMAL(12,2) NOT NULL DEFAULT 0,
            vat_pct DECIMAL(5,2) NOT NULL DEFAULT 24,
            billing_type ENUM('one_off','recurring') NOT NULL DEFAULT 'one_off',
            billing_interval_months INT NOT NULL DEFAULT 12,
            active TINYINT(1) NOT NULL DEFAULT 1,
            sort_order INT NOT NULL DEFAULT 100,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX(active), INDEX(category)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $done = true;
}

function wn_products_all(bool $activeOnly = true): array {
    wn_products_ensure_schema();
    $pdo = wn_products_get_pdo();
    $sql = 'SELECT * FROM wn_products' . ($activeOnly ? ' WHERE active=1' : '') . ' ORDER BY sort_order, id';
    return $pdo->query($sql)->fetchAll();
}

function wn_products_find($idOrPdo,int $id=null): ?array {
    if($idOrPdo instanceof PDO){$pdo=$idOrPdo;$id=$id??0;}else{$pdo=wn_products_get_pdo();$id=(int)$idOrPdo;}
    wn_products_ensure_schema();
    $s = $pdo->prepare('SELECT * FROM wn_products WHERE id=? LIMIT 1');
    $s->execute([$id]);
    $row = $s->fetch();
    return $row === false ? null : $row;
}

function wn_product_save(int $adminId, array $d): int {
    wn_products_ensure_schema();
    $pdo = wn_products_get_pdo();
    if ($pdo === null) throw new RuntimeException('Database connection unavailable.');
    $name = trim((string)($d['name'] ?? ''));
    if ($name === '' || mb_strlen($name) > 190) throw new RuntimeException('Συμπλήρωσε όνομα προϊόντος (έως 190 χαρακτήρες).');
    $price = (float)($d['price_gross'] ?? 0);
    if ($price < 0) throw new RuntimeException('Η τιμή δεν μπορεί να είναι αρνητική.');
    $vat = (float)($d['vat_pct'] ?? 24);
    if ($vat < 0 || $vat > 100) throw new RuntimeException('Μη έγκυρος ΦΠΑ.');
    $billing = ($d['billing_type'] ?? 'one_off') === 'recurring' ? 'recurring' : 'one_off';
    $months = $billing === 'recurring' ? max(1, (int)($d['billing_interval_months'] ?? 12)) : 12;
    $active = !empty($d['active']) ? 1 : 0;
    $sort = (int)($d['sort_order'] ?? 100);
    $category = trim((string)($d['category'] ?? 'service'));
    if ($category === '' || mb_strlen($category) > 60) $category = 'service';
    $description = trim((string)($d['description'] ?? ''));
    $id = (int)($d['id'] ?? 0);
    if ($id > 0) {
        $s = $pdo->prepare('UPDATE wn_products SET name=?,description=?,category=?,price_gross=?,vat_pct=?,billing_type=?,billing_interval_months=?,active=?,sort_order=? WHERE id=?');
        $s->execute([$name, $description ?: null, $category, $price, $vat, $billing, $months, $active, $sort, $id]);
        return $id;
    }
    $s = $pdo->prepare('INSERT INTO wn_products(name,description,category,price_gross,vat_pct,billing_type,billing_interval_months,active,sort_order) VALUES(?,?,?,?,?,?,?,?,?)');
    $s->execute([$name, $description ?: null, $category, $price, $vat, $billing, $months, $active, $sort]);
    return (int)$pdo->lastInsertId();
}

function wn_product_delete(int $id): void {
    wn_products_ensure_schema();
    $pdo = wn_products_get_pdo();
    if ($id < 1) throw new RuntimeException('Μη έγκυρο προϊόν.');
    $s = $pdo->prepare('DELETE FROM wn_products WHERE id=?');
    $s->execute([$id]);
}
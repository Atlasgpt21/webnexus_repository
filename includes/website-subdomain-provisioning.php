<?php
declare(strict_types=1);
require_once __DIR__ . '/website-guest-live-link.php';
require_once __DIR__ . '/r22-production-storage.php';
require_once __DIR__ . '/website-subdomain-directory-guard.php';
require_once __DIR__ . '/offer-cash.php';

interface WnWebsiteSubdomainProvider
{
    public function configured(): bool;
    public function list(): array;
    public function create(string $subdomain, string $directory): void;
}

final class WnWebsiteHostingerProvider implements WnWebsiteSubdomainProvider
{
    public function configured(): bool
    {
        $username = getenv('WN_WEBSITE_HOSTINGER_USERNAME');
        $token = getenv('WN_WEBSITE_HOSTINGER_API_TOKEN');
        return !wn_guest_live_test_mode()
            && getenv('WN_WEBSITE_SUBDOMAIN_ENABLED') === 'yes'
            && getenv('WN_GUEST_LIVE_OFFERS_ENABLED') === 'yes'
            && strtolower((string)($_SERVER['HTTP_HOST'] ?? '')) === 'portal.webnexus.gr'
            && !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off'
            && is_string($username) && preg_match('/\A[a-zA-Z0-9_-]{1,80}\z/D', $username) === 1
            && is_string($token) && $token !== '' && !preg_match('/[\x00-\x20\x7f]/', $token)
            && function_exists('curl_init');
    }

    private function request(string $method, ?array $body): array
    {
        if (!$this->configured() || !in_array($method, ['GET', 'POST'], true)) {
            throw new RuntimeException('Η σύνδεση Hostinger δεν είναι διαθέσιμη.');
        }
        $username = (string)getenv('WN_WEBSITE_HOSTINGER_USERNAME');
        $token = (string)getenv('WN_WEBSITE_HOSTINGER_API_TOKEN');
        $url = 'https://developers.hostinger.com/api/hosting/v1/accounts/' . rawurlencode($username)
            . '/websites/webnexus.gr/subdomains';
        $curl = curl_init($url);
        if ($curl === false) throw new RuntimeException('Η σύνδεση Hostinger δεν δημιουργήθηκε.');
        try {
            $options = [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 25, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Accept: application/json',
                    'Content-Type: application/json'],
            ];
            if ($body !== null) $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_THROW_ON_ERROR);
            if (!curl_setopt_array($curl, $options)) throw new RuntimeException('Η σύνδεση Hostinger δεν ρυθμίστηκε.');
            $raw = curl_exec($curl);
            $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        } finally {
            curl_close($curl);
        }
        if (!is_string($raw) || $status !== 200) {
            throw new RuntimeException('Η απάντηση Hostinger δεν επιβεβαιώθηκε.');
        }
        $decoded = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        if ($method === 'POST') {
            if (!is_object($decoded)) throw new RuntimeException('Η απάντηση Hostinger δεν είναι έγκυρη.');
            return get_object_vars($decoded);
        }
        if (!is_array($decoded)) throw new RuntimeException('Η λίστα subdomains δεν είναι έγκυρη.');
        $rows = [];
        foreach ($decoded as $row) {
            if (!is_object($row)) throw new RuntimeException('Η λίστα subdomains είναι ελλιπής.');
            $rows[] = get_object_vars($row);
        }
        return $rows;
    }

    public function list(): array
    {
        $rows = $this->request('GET', null);
        $index = 0;
        foreach ($rows as $key => $row) {
            if ($key !== $index++) throw new RuntimeException('Η λίστα subdomains δεν είναι έγκυρη.');
            if (!is_array($row) || !is_string($row['domain'] ?? null)
                || !is_string($row['root_directory'] ?? null)) {
                throw new RuntimeException('Η λίστα subdomains είναι ελλιπής.');
            }
        }
        return $rows;
    }

    public function create(string $subdomain, string $directory): void
    {
        $paths = wn_website_subdomain_config($subdomain);
        if ($directory !== $paths['directory']) throw new InvalidArgumentException('Μη έγκυρος φάκελος subdomain.');
        $this->request('POST', ['subdomain' => $subdomain, 'directory' => $directory,
            'is_using_public_directory' => false]);
    }
}

function wn_website_subdomain_config(string $slug): array
{
    if ($slug === '' || wn_website_validate_requested_subdomain($slug) !== $slug) {
        throw new InvalidArgumentException('Μη έγκυρο subdomain.');
    }
    $parent = getenv('WN_WEBSITE_SUBDOMAIN_DIRECTORY');
    $root = getenv('WN_WEBSITE_SUBDOMAIN_ABSOLUTE_ROOT');
    if (!is_string($parent) || !preg_match('~\A[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*\z~D', $parent)
        || !is_string($root) || !preg_match('~\A/(?:[a-zA-Z0-9._-]+/)*[a-zA-Z0-9._-]+\z~D', $root)
        || in_array('.', explode('/', $root), true) || in_array('..', explode('/', $root), true)
        || !str_ends_with($root, '/' . $parent)
        || strlen($parent . '/' . $slug) > 190 || strlen($root . '/' . $slug) > 500) {
        throw new RuntimeException('Οι αποκλειστικοί φάκελοι subdomains δεν έχουν ρυθμιστεί.');
    }
    return ['directory' => $parent . '/' . $slug, 'expected_root' => $root . '/' . $slug];
}

function wn_website_subdomain_require(PDO $pdo, WnWebsiteSubdomainProvider $provider): void
{
    wn_guest_live_require_enabled();
    if (getenv('WN_WEBSITE_SUBDOMAIN_ENABLED') !== 'yes' || $pdo->inTransaction() || !$provider->configured()) {
        throw new RuntimeException('Η δημιουργία subdomain δεν είναι διαθέσιμη.');
    }
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver !== 'mysql' && !($driver === 'sqlite' && wn_guest_live_test_mode())) {
        throw new RuntimeException('Η αποθήκευση subdomain δεν υποστηρίζεται.');
    }
    if ($driver === 'mysql') {
        $query = $pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        foreach (['users', 'wn_guest_live_offers', 'wn_guest_live_orders', 'wn_guest_live_mail_outbox',
            'wn_guest_live_client_links', 'wn_website_subdomain_attempts'] as $table) {
            $query->execute([$table]);
            if (strcasecmp((string)$query->fetchColumn(), 'InnoDB') !== 0) {
                throw new RuntimeException('Η αποθήκευση subdomain δεν είναι έτοιμη.');
            }
        }
        $query = $pdo->prepare('SELECT INDEX_NAME,SEQ_IN_INDEX,COLUMN_NAME,NON_UNIQUE,SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
        foreach ([['order_id'], ['subdomain']] as $columns) {
            $query->execute(['wn_website_subdomain_attempts']);
            if (!WnR22ProductionStorage::hasUniqueIndex($query->fetchAll(PDO::FETCH_ASSOC), $columns)) {
                throw new RuntimeException('Οι περιορισμοί subdomain δεν είναι έτοιμοι.');
            }
        }
    }
}

function wn_website_subdomain_state(PDO $pdo, int $orderId, string $from, string $to): void
{
    $query = $pdo->prepare('UPDATE wn_website_subdomain_attempts SET state = ?, updated_at = CURRENT_TIMESTAMP WHERE order_id = ? AND state = ?');
    $query->execute([$to, $orderId, $from]);
    if ($query->rowCount() !== 1) throw new RuntimeException('Η κατάσταση subdomain χρειάζεται έλεγχο.');
}

function wn_website_subdomain_create(PDO $pdo, int $adminId, int $orderId, WnWebsiteSubdomainProvider $provider,
    ?WnWebsiteSubdomainDirectoryGuard $guard = null): void
{
    $guard ??= new WnWebsiteSubdomainFilesystemGuard();
    wn_website_subdomain_require($pdo, $provider);
    if ($orderId < 1) throw new InvalidArgumentException('Μη έγκυρη παραγγελία.');
    $query = $pdo->prepare('SELECT offer_id FROM wn_guest_live_orders WHERE id = ?');
    $query->execute([$orderId]);
    $offerId = $query->fetchColumn();
    if ($offerId === false) throw new RuntimeException('Η παραγγελία δεν βρέθηκε.');
    $pdo->beginTransaction();
    try {
        wn_guest_live_lock_admin($pdo, $adminId);
        [$offer, $order] = wn_guest_live_admin_locked_order($pdo, $orderId, (int)$offerId);
        $query = $pdo->prepare('SELECT client_id FROM wn_guest_live_client_links WHERE order_id = ?' . wn_guest_live_lock_suffix($pdo));
        $query->execute([$orderId]);
        if ($query->fetchColumn() === false
            || (!in_array($order['status'], ['card_confirmed', 'bank_confirmed', 'no_initial_payment_due'], true)
                && !wn_offer_cash_guest_check($pdo, $offer, $order))) {
            throw new RuntimeException('Απαιτείται συνδεδεμένη παραγγελία με επιβεβαιωμένη πληρωμή ή αποδεκτή συμφωνία μετρητών.');
        }
        $slug = (string)$offer['requested_subdomain'];
        $paths = wn_website_subdomain_config($slug);
        $query = $pdo->prepare("INSERT INTO wn_website_subdomain_attempts (order_id, subdomain, directory, expected_root, state, requested_by) VALUES (?, ?, ?, ?, 'requesting', ?)");
        $query->execute([$orderId, $slug, $paths['directory'], $paths['expected_root'], $adminId]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
    try {
        $entries = $provider->list();
        foreach ($entries as $entry) {
            if (!is_array($entry) || !is_string($entry['domain'] ?? null)
                || !is_string($entry['root_directory'] ?? null)) {
                throw new RuntimeException('Η λίστα subdomains είναι ελλιπής.');
            }
            if (strcasecmp($entry['domain'], $slug . '.webnexus.gr') === 0
                || rtrim($entry['root_directory'], '/') === $paths['expected_root']) {
                wn_website_subdomain_state($pdo, $orderId, 'requesting', 'conflict');
                throw new RuntimeException('Η διεύθυνση ή ο φάκελος χρησιμοποιείται ήδη. Απαιτείται έλεγχος.');
            }
        }
        $parent = getenv('WN_WEBSITE_SUBDOMAIN_ABSOLUTE_ROOT');
        if (!is_string($parent)) throw new RuntimeException('Ο φάκελος subdomains δεν έχει ρυθμιστεί.');
        $guard->prepare($parent, $slug);
    } catch (Throwable $exception) {
        $query = $pdo->prepare("UPDATE wn_website_subdomain_attempts SET state = 'review', updated_at = CURRENT_TIMESTAMP WHERE order_id = ? AND state = 'requesting'");
        $query->execute([$orderId]);
        throw $exception;
    }
    try {
        $provider->create($slug, $paths['directory']);
    } catch (Throwable $exception) {
        wn_website_subdomain_state($pdo, $orderId, 'requesting', 'uncertain');
        throw new RuntimeException('Η δημιουργία subdomain είναι αβέβαιη. Μην επιχειρήσεις ξανά χωρίς έλεγχο.', 0, $exception);
    }
    wn_website_subdomain_state($pdo, $orderId, 'requesting', 'submitted');
}

function wn_website_subdomain_verify(PDO $pdo, int $adminId, int $orderId, WnWebsiteSubdomainProvider $provider,
    ?WnWebsiteSubdomainDirectoryGuard $guard = null): void
{
    $guard ??= new WnWebsiteSubdomainFilesystemGuard();
    wn_website_subdomain_require($pdo, $provider);
    $pdo->beginTransaction();
    try {
        wn_guest_live_lock_admin($pdo, $adminId);
        $query = $pdo->prepare('SELECT subdomain, expected_root, state FROM wn_website_subdomain_attempts WHERE order_id = ?' . wn_guest_live_lock_suffix($pdo));
        $query->execute([$orderId]);
        $attempt = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($attempt) || $attempt['state'] !== 'submitted') {
            throw new RuntimeException('Η προσπάθεια δεν είναι διαθέσιμη για επαλήθευση.');
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
    $matches = 0;
    foreach ($provider->list() as $entry) {
        if (!is_array($entry) || !is_string($entry['domain'] ?? null) || !is_string($entry['root_directory'] ?? null)) {
            throw new RuntimeException('Η λίστα subdomains είναι ελλιπής.');
        }
        $sameName = strcasecmp($entry['domain'], $attempt['subdomain'] . '.webnexus.gr') === 0;
        $sameRoot = rtrim($entry['root_directory'], '/') === $attempt['expected_root'];
        if ($sameName) {
            if (!$sameRoot) {
                throw new RuntimeException('Ο φάκελος του subdomain δεν συμφωνεί. Απαιτείται έλεγχος.');
            }
            $matches++;
        } elseif ($sameRoot) {
            throw new RuntimeException('Ο φάκελος χρησιμοποιείται και από άλλη διεύθυνση. Απαιτείται έλεγχος.');
        }
    }
    if ($matches !== 1) throw new RuntimeException('Το subdomain δεν έχει επιβεβαιωθεί ακόμη.');
    $paths = wn_website_subdomain_config((string)$attempt['subdomain']);
    if ($paths['expected_root'] !== $attempt['expected_root']) {
        throw new RuntimeException('Η ρύθμιση φακέλου άλλαξε. Απαιτείται έλεγχος.');
    }
    $parent = getenv('WN_WEBSITE_SUBDOMAIN_ABSOLUTE_ROOT');
    if (!is_string($parent)) throw new RuntimeException('Ο φάκελος subdomains δεν έχει ρυθμιστεί.');
    $guard->verify($parent, (string)$attempt['subdomain']);
    wn_website_subdomain_state($pdo, $orderId, 'submitted', 'confirmed');
}

function wn_website_subdomain_reconcile_root(
    PDO $pdo,
    int $adminId,
    int $orderId,
    string $previousRoot,
    string $correctedRoot,
    WnWebsiteSubdomainProvider $provider,
    ?WnWebsiteSubdomainDirectoryGuard $guard = null
): void {
    $guard ??= new WnWebsiteSubdomainFilesystemGuard();
    wn_website_subdomain_require($pdo, $provider);
    if ($orderId < 1 || $previousRoot === '' || $correctedRoot === '' || $previousRoot === $correctedRoot) {
        throw new InvalidArgumentException('Οι διαδρομές χρειάζονται επανέλεγχο.');
    }
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $query = $pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $query->execute(['audit_log']);
        if (strcasecmp((string)$query->fetchColumn(), 'InnoDB') !== 0) {
            throw new RuntimeException('Η καταγραφή ελέγχου δεν είναι έτοιμη.');
        }
    }
    $read = static function () use ($pdo, $adminId, $orderId, $previousRoot, $correctedRoot): array {
        wn_guest_live_lock_admin($pdo, $adminId);
        $query = $pdo->prepare('SELECT a.subdomain, a.directory, a.expected_root, a.state, o.status, l.client_id
            FROM wn_website_subdomain_attempts a JOIN wn_guest_live_orders o ON o.id = a.order_id
            LEFT JOIN wn_guest_live_client_links l ON l.order_id = o.id WHERE a.order_id = ?' . wn_guest_live_lock_suffix($pdo));
        $query->execute([$orderId]);
        $attempt = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($attempt) || $attempt['state'] !== 'submitted'
            || $attempt['client_id'] === null
            || !in_array($attempt['status'], ['card_confirmed', 'bank_confirmed', 'no_initial_payment_due', 'cash_pending', 'cash_confirmed'], true)
            || !hash_equals((string)$attempt['expected_root'], $previousRoot)) {
            throw new RuntimeException('Η προσπάθεια άλλαξε ή δεν είναι διαθέσιμη για συμφωνία.');
        }
        if (in_array($attempt['status'], ['cash_pending', 'cash_confirmed'], true)) {
            $query = $pdo->prepare('SELECT offer_id FROM wn_guest_live_orders WHERE id=?');
            $query->execute([$orderId]);
            [$offer, $order] = wn_guest_live_admin_locked_order($pdo, $orderId, (int)$query->fetchColumn());
            if (!wn_offer_cash_guest_check($pdo, $offer, $order)) throw new RuntimeException('Η συμφωνία μετρητών δεν επαληθεύτηκε.');
        }
        $paths = wn_website_subdomain_config((string)$attempt['subdomain']);
        if (!hash_equals($paths['directory'], (string)$attempt['directory'])
            || !hash_equals($paths['expected_root'], $correctedRoot)) {
            throw new RuntimeException('Οι ρυθμίσεις φακέλου άλλαξαν. Απαιτείται επανέλεγχος.');
        }
        return $attempt;
    };
    $pdo->beginTransaction();
    try {
        $attempt = $read();
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
    $matches = 0;
    foreach ($provider->list() as $entry) {
        if (!is_array($entry) || !is_string($entry['domain'] ?? null)
            || !is_string($entry['root_directory'] ?? null)) {
            throw new RuntimeException('Η λίστα subdomains είναι ελλιπής.');
        }
        $sameName = strcasecmp($entry['domain'], $attempt['subdomain'] . '.webnexus.gr') === 0;
        $sameRoot = rtrim($entry['root_directory'], '/') === $correctedRoot;
        if ($sameName && $sameRoot) $matches++;
        elseif ($sameName || $sameRoot) throw new RuntimeException('Η διεύθυνση ή ο φάκελος χρειάζεται έλεγχο.');
    }
    if ($matches !== 1) throw new RuntimeException('Η Hostinger δεν επιβεβαιώνει ακριβώς τον νέο φάκελο.');
    $parent = getenv('WN_WEBSITE_SUBDOMAIN_ABSOLUTE_ROOT');
    if (!is_string($parent)) throw new RuntimeException('Ο φάκελος subdomains δεν έχει ρυθμιστεί.');
    $guard->verify($parent, (string)$attempt['subdomain']);
    $pdo->beginTransaction();
    try {
        $current = $read();
        if ($current['subdomain'] !== $attempt['subdomain'] || $current['directory'] !== $attempt['directory']
            || $current['client_id'] !== $attempt['client_id'] || $current['status'] !== $attempt['status']) {
            throw new RuntimeException('Η προσπάθεια άλλαξε. Απαιτείται επανέλεγχος.');
        }
        $query = $pdo->prepare("UPDATE wn_website_subdomain_attempts SET expected_root = ?, state = 'confirmed', updated_at = CURRENT_TIMESTAMP
            WHERE order_id = ? AND state = 'submitted' AND expected_root = ?");
        $query->execute([$correctedRoot, $orderId, $previousRoot]);
        if ($query->rowCount() !== 1) throw new RuntimeException('Η κατάσταση subdomain χρειάζεται έλεγχο.');
        $meta = json_encode(['order_id' => $orderId, 'previous_root' => $previousRoot,
            'confirmed_root' => $correctedRoot], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $query = $pdo->prepare('INSERT INTO audit_log (user_id, event, meta, created_at) VALUES (?, ?, ?, CURRENT_TIMESTAMP)');
        $query->execute([$adminId, 'website_subdomain_root_reconciled', $meta]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}

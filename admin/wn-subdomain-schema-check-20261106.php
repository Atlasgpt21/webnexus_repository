<?php
declare(strict_types=1);
$cli = PHP_SAPI === 'cli';
if ($cli) {
    if (getenv('WN_GUEST_SCHEMA_LOCAL_TEST') !== 'yes') throw new RuntimeException('Local test explicitly required.');
    $dsn = (string)getenv('WN_GUEST_SCHEMA_LOCAL_DSN');
    if (!preg_match('/\Amysql:host=127\.0\.0\.1;port=[0-9]{2,5};dbname=wn_schema_fixture;charset=utf8mb4\z/D', $dsn)) throw new RuntimeException('Invalid local test DSN.');
    $pdo = new PDO($dsn, 'root', (string)getenv('WN_GUEST_SCHEMA_LOCAL_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} else {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        header('Allow: GET');
        http_response_code(405);
        exit('Method not allowed.');
    }
    if (strtolower((string)($_SERVER['HTTP_HOST'] ?? '')) !== 'portal.webnexus.gr'
        || empty($_SERVER['HTTPS']) || strtolower((string)$_SERVER['HTTPS']) === 'off') {
        http_response_code(404);
        exit('Not found.');
    }
    require __DIR__ . '/../includes/bootstrap.php';
    require_auth();
    if (!admin()) {
        http_response_code(403);
        exit('Forbidden.');
    }
    header('Cache-Control: no-store, private');
    header('X-Robots-Tag: noindex, nofollow');
    header('Content-Type: text/plain; charset=UTF-8');
}
$spec = array (
  'wn_website_subdomain_attempts' => 
  array (
    'columns' => 
    array (
      'id' => 
      array (
        'type' => 'bigint',
        'length' => NULL,
        'unsigned' => true,
        'nullable' => false,
        'auto' => true,
        'collation' => NULL,
        'default' => NULL,
        'has_default' => false,
      ),
      'order_id' => 
      array (
        'type' => 'bigint',
        'length' => NULL,
        'unsigned' => true,
        'nullable' => false,
        'auto' => false,
        'collation' => NULL,
        'default' => NULL,
        'has_default' => false,
      ),
      'subdomain' => 
      array (
        'type' => 'varchar',
        'length' => 40,
        'unsigned' => false,
        'nullable' => false,
        'auto' => false,
        'collation' => 'ascii_bin',
        'default' => NULL,
        'has_default' => false,
      ),
      'directory' => 
      array (
        'type' => 'varchar',
        'length' => 190,
        'unsigned' => false,
        'nullable' => false,
        'auto' => false,
        'collation' => 'ascii_bin',
        'default' => NULL,
        'has_default' => false,
      ),
      'expected_root' => 
      array (
        'type' => 'varchar',
        'length' => 500,
        'unsigned' => false,
        'nullable' => false,
        'auto' => false,
        'collation' => 'ascii_bin',
        'default' => NULL,
        'has_default' => false,
      ),
      'state' => 
      array (
        'type' => 'varchar',
        'length' => 24,
        'unsigned' => false,
        'nullable' => false,
        'auto' => false,
        'collation' => 'ascii_bin',
        'default' => NULL,
        'has_default' => false,
      ),
      'requested_by' => 
      array (
        'type' => 'bigint',
        'length' => NULL,
        'unsigned' => true,
        'nullable' => false,
        'auto' => false,
        'collation' => NULL,
        'default' => NULL,
        'has_default' => false,
      ),
      'created_at' => 
      array (
        'type' => 'datetime',
        'length' => NULL,
        'unsigned' => false,
        'nullable' => false,
        'auto' => false,
        'collation' => NULL,
        'default' => 'current_timestamp',
        'has_default' => true,
      ),
      'updated_at' => 
      array (
        'type' => 'datetime',
        'length' => NULL,
        'unsigned' => false,
        'nullable' => false,
        'auto' => false,
        'collation' => NULL,
        'default' => 'current_timestamp',
        'has_default' => true,
      ),
    ),
    'indexes' => 
    array (
      'PRIMARY' => 
      array (
        'unique' => true,
        'columns' => 
        array (
          0 => 'id',
        ),
      ),
      'uq_website_subdomain_order' => 
      array (
        'unique' => true,
        'columns' => 
        array (
          0 => 'order_id',
        ),
      ),
      'uq_website_subdomain_name' => 
      array (
        'unique' => true,
        'columns' => 
        array (
          0 => 'subdomain',
        ),
      ),
    ),
    'foreign' => 
    array (
      'fk_website_subdomain_order' => 
      array (
        'column' => 'order_id',
        'table' => 'wn_guest_live_orders',
        'referenced' => 'id',
      ),
    ),
  ),
);
$problems = [];
try {
    foreach ($spec as $table => $expected) {
        $q = $pdo->prepare('SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $q->execute([$table]);
        $actualTable = $q->fetch(PDO::FETCH_ASSOC);
        if (!$actualTable || strcasecmp((string)$actualTable['ENGINE'], 'InnoDB') !== 0
            || strtolower((string)$actualTable['TABLE_COLLATION']) !== 'utf8mb4_unicode_ci') {
            $problems[] = $table . ': table engine or collation mismatch';
        }
        $q = $pdo->prepare('SELECT COLUMN_NAME, DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, COLUMN_TYPE, IS_NULLABLE, EXTRA, COLLATION_NAME, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $q->execute([$table]);
        $columns = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $column) $columns[$column['COLUMN_NAME']] = $column;
        foreach ($expected['columns'] as $name => $want) {
            $got = $columns[$name] ?? null;
            if (!is_array($got)) { $problems[] = $table . '.' . $name . ': missing column'; continue; }
            $default = $got['COLUMN_DEFAULT'];
            if (is_string($default)) {
                if (strlen($default) >= 2 && $default[0] === "'" && substr($default, -1) === "'") $default = substr($default, 1, -1);
                if (preg_match('/^current_timestamp(?:\(\))?$/i', $default)) $default = 'current_timestamp';
                if (strtoupper($default) === 'NULL') $default = null;
            }
            $text = in_array($want['type'], ['char', 'varchar', 'text', 'mediumtext'], true);
            $collation = $text ? ($want['collation'] ?? 'utf8mb4_unicode_ci') : null;
            if (strtolower((string)$got['DATA_TYPE']) !== $want['type']
                || ($want['length'] !== null && (int)$got['CHARACTER_MAXIMUM_LENGTH'] !== $want['length'])
                || (strpos(strtolower((string)$got['COLUMN_TYPE']), 'unsigned') !== false) !== $want['unsigned']
                || (($got['IS_NULLABLE'] === 'YES') !== $want['nullable'])
                || (strpos(strtolower((string)$got['EXTRA']), 'auto_increment') !== false) !== $want['auto']
                || ($text && strtolower((string)$got['COLLATION_NAME']) !== $collation)
                || ($want['has_default'] && $default !== $want['default'])) {
                $problems[] = $table . '.' . $name . ': column definition mismatch';
            }
        }
        if (count($columns) !== count($expected['columns'])) $problems[] = $table . ': unexpected column count';
        $q = $pdo->prepare('SELECT INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, NON_UNIQUE, SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY INDEX_NAME, SEQ_IN_INDEX');
        $q->execute([$table]);
        $indexes = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $index) {
            $name = $index['INDEX_NAME'];
            $indexes[$name]['unique'] = (int)$index['NON_UNIQUE'] === 0;
            $indexes[$name]['columns'][] = $index['COLUMN_NAME'];
            if ($index['SUB_PART'] !== null) $indexes[$name]['prefix'] = true;
        }
        foreach ($expected['indexes'] as $name => $want) {
            if (($indexes[$name]['unique'] ?? null) !== $want['unique']
                || ($indexes[$name]['columns'] ?? null) !== $want['columns']
                || !empty($indexes[$name]['prefix'])) $problems[] = $table . '.' . $name . ': index mismatch';
        }
        $q = $pdo->prepare('SELECT CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND REFERENCED_TABLE_NAME IS NOT NULL');
        $q->execute([$table]);
        $foreign = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $fk) $foreign[$fk['CONSTRAINT_NAME']][] = [
            'column' => $fk['COLUMN_NAME'], 'table' => $fk['REFERENCED_TABLE_NAME'], 'referenced' => $fk['REFERENCED_COLUMN_NAME']];
        foreach ($expected['foreign'] as $name => $want) {
            if (($foreign[$name] ?? null) !== [$want]) $problems[] = $table . '.' . $name . ': foreign key mismatch';
        }
        if (count($foreign) !== count($expected['foreign'])) $problems[] = $table . ': unexpected foreign key count';
    }
} catch (Throwable $e) {
    error_log('Subdomain schema diagnostic failed: ' . get_class($e));
    if (!$cli) http_response_code(500);
    echo "RESULT: ERROR\n";
    if ($cli) throw $e;
    exit;
}
echo 'Tables checked: ', count($spec), "\n";
echo 'Problems: ', count($problems), "\n";
echo $problems === [] ? "RESULT: CHECKED_SCHEMA_MATCH\n" : "RESULT: HOLD\n";
foreach ($problems as $problem) echo $problem, "\n";
echo "Checks metadata only; this does not verify payments, mail or production readiness.\n";
if ($cli && $problems !== []) exit(1);
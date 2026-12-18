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
  'wn_guest_live_offers' => 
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
      'request_key' => 
      array (
        'type' => 'char',
        'length' => 64,
        'unsigned' => false,
        'nullable' => false,
        'auto' => false,
        'collation' => 'ascii_bin',
        'default' => NULL,
        'has_default' => false,
      ),
      'token_hash' => 
      array (
        'type' => 'char',
        'length' => 64,
        'unsigned' => false,
        'nullable' => false,
        'auto' => false,
        'collation' => 'ascii_bin',
        'default' => NULL,
        'has_default' => false,
      ),
      'customer_name' => 
      array (
        'type' => 'varchar',
        'length' => 160,
        'unsigned' => false,
        'nullable' => false,
        'auto' => false,
        'collation' => NULL,
        'default' => NULL,
        'has_default' => false,
      ),
      'customer_email' => 
      array (
        'type' => 'varchar',
        'length' => 254,
        'unsigned' => false,
        'nullable' => false,
        'auto' => false,
        'collation' => NULL,
        'default' => NULL,
        'has_default' => false,
      ),
      'requested_subdomain' => 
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
      'construction_minor' => 
      array (
        'type' => 'bigint',
        'length' => NULL,
        'unsigned' => true,
        'nullable' => true,
        'auto' => false,
        'collation' => NULL,
        'default' => NULL,
        'has_default' => false,
      ),
      'monthly_minor' => 
      array (
        'type' => 'bigint',
        'length' => NULL,
        'unsigned' => true,
        'nullable' => true,
        'auto' => false,
        'collation' => NULL,
        'default' => NULL,
        'has_default' => false,
      ),
      'total_minor' => 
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
      'deposit_minor' => 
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
      'initial_month_minor' => 
      array (
        'type' => 'bigint',
        'length' => NULL,
        'unsigned' => true,
        'nullable' => true,
        'auto' => false,
        'collation' => NULL,
        'default' => NULL,
        'has_default' => false,
      ),
      'document_type' => 
      array (
        'type' => 'varchar',
        'length' => 16,
        'unsigned' => false,
        'nullable' => false,
        'auto' => false,
        'collation' => 'ascii_bin',
        'default' => NULL,
        'has_default' => false,
      ),
      'vat_rate' => 
      array (
        'type' => 'smallint',
        'length' => NULL,
        'unsigned' => true,
        'nullable' => false,
        'auto' => false,
        'collation' => NULL,
        'default' => NULL,
        'has_default' => false,
      ),
      'valid_until' => 
      array (
        'type' => 'date',
        'length' => NULL,
        'unsigned' => false,
        'nullable' => false,
        'auto' => false,
        'collation' => NULL,
        'default' => NULL,
        'has_default' => false,
      ),
      'status' => 
      array (
        'type' => 'varchar',
        'length' => 16,
        'unsigned' => false,
        'nullable' => false,
        'auto' => false,
        'collation' => 'ascii_bin',
        'default' => 'offered',
        'has_default' => true,
      ),
      'created_by' => 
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
      'accepted_at' => 
      array (
        'type' => 'datetime',
        'length' => NULL,
        'unsigned' => false,
        'nullable' => true,
        'auto' => false,
        'collation' => NULL,
        'default' => NULL,
        'has_default' => false,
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
      'uq_guest_live_request' => 
      array (
        'unique' => true,
        'columns' => 
        array (
          0 => 'request_key',
        ),
      ),
      'uq_guest_live_token' => 
      array (
        'unique' => true,
        'columns' => 
        array (
          0 => 'token_hash',
        ),
      ),
    ),
    'foreign' => 
    array (
    ),
  ),
  'wn_guest_live_orders' => 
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
      'offer_id' => 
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
      'total_minor' => 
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
      'deposit_minor' => 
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
      'initial_month_minor' => 
      array (
        'type' => 'bigint',
        'length' => NULL,
        'unsigned' => true,
        'nullable' => true,
        'auto' => false,
        'collation' => NULL,
        'default' => NULL,
        'has_default' => false,
      ),
      'due_minor' => 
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
      'currency' => 
      array (
        'type' => 'char',
        'length' => 3,
        'unsigned' => false,
        'nullable' => false,
        'auto' => false,
        'collation' => 'ascii_bin',
        'default' => 'EUR',
        'has_default' => true,
      ),
      'status' => 
      array (
        'type' => 'varchar',
        'length' => 24,
        'unsigned' => false,
        'nullable' => false,
        'auto' => false,
        'collation' => 'ascii_bin',
        'default' => 'awaiting_payment',
        'has_default' => true,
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
      'uq_guest_live_order_offer' => 
      array (
        'unique' => true,
        'columns' => 
        array (
          0 => 'offer_id',
        ),
      ),
    ),
    'foreign' => 
    array (
      'fk_guest_live_order_offer' => 
      array (
        'column' => 'offer_id',
        'table' => 'wn_guest_live_offers',
        'referenced' => 'id',
      ),
    ),
  ),
  'wn_guest_live_mail_outbox' => 
  array (
    'columns' => 
    array (
      'offer_id' => 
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
      'message_cipher' => 
      array (
        'type' => 'mediumtext',
        'length' => NULL,
        'unsigned' => false,
        'nullable' => false,
        'auto' => false,
        'collation' => 'ascii_bin',
        'default' => NULL,
        'has_default' => false,
      ),
      'message_sha256' => 
      array (
        'type' => 'char',
        'length' => 64,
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
        'default' => 'ready',
        'has_default' => true,
      ),
      'attempt_id' => 
      array (
        'type' => 'char',
        'length' => 64,
        'unsigned' => false,
        'nullable' => true,
        'auto' => false,
        'collation' => 'ascii_bin',
        'default' => NULL,
        'has_default' => false,
      ),
      'attempted_by' => 
      array (
        'type' => 'bigint',
        'length' => NULL,
        'unsigned' => true,
        'nullable' => true,
        'auto' => false,
        'collation' => NULL,
        'default' => NULL,
        'has_default' => false,
      ),
      'claimed_at' => 
      array (
        'type' => 'datetime',
        'length' => NULL,
        'unsigned' => false,
        'nullable' => true,
        'auto' => false,
        'collation' => NULL,
        'default' => NULL,
        'has_default' => false,
      ),
      'completed_at' => 
      array (
        'type' => 'datetime',
        'length' => NULL,
        'unsigned' => false,
        'nullable' => true,
        'auto' => false,
        'collation' => NULL,
        'default' => NULL,
        'has_default' => false,
      ),
    ),
    'indexes' => 
    array (
      'PRIMARY' => 
      array (
        'unique' => true,
        'columns' => 
        array (
          0 => 'offer_id',
        ),
      ),
    ),
    'foreign' => 
    array (
      'fk_guest_live_mail_offer' => 
      array (
        'column' => 'offer_id',
        'table' => 'wn_guest_live_offers',
        'referenced' => 'id',
      ),
    ),
  ),
  'wn_guest_live_card_attempts' => 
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
      'reference' => 
      array (
        'type' => 'varchar',
        'length' => 80,
        'unsigned' => false,
        'nullable' => false,
        'auto' => false,
        'collation' => 'ascii_bin',
        'default' => NULL,
        'has_default' => false,
      ),
      'idempotency_key' => 
      array (
        'type' => 'char',
        'length' => 64,
        'unsigned' => false,
        'nullable' => false,
        'auto' => false,
        'collation' => 'ascii_bin',
        'default' => NULL,
        'has_default' => false,
      ),
      'amount_minor' => 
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
      'currency' => 
      array (
        'type' => 'char',
        'length' => 3,
        'unsigned' => false,
        'nullable' => false,
        'auto' => false,
        'collation' => 'ascii_bin',
        'default' => NULL,
        'has_default' => false,
      ),
      'provider_order_id' => 
      array (
        'type' => 'char',
        'length' => 36,
        'unsigned' => false,
        'nullable' => true,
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
      'uq_guest_live_card_order' => 
      array (
        'unique' => true,
        'columns' => 
        array (
          0 => 'order_id',
        ),
      ),
      'uq_guest_live_card_reference' => 
      array (
        'unique' => true,
        'columns' => 
        array (
          0 => 'reference',
        ),
      ),
      'uq_guest_live_card_idempotency' => 
      array (
        'unique' => true,
        'columns' => 
        array (
          0 => 'idempotency_key',
        ),
      ),
      'uq_guest_live_card_provider' => 
      array (
        'unique' => true,
        'columns' => 
        array (
          0 => 'provider_order_id',
        ),
      ),
    ),
    'foreign' => 
    array (
      'fk_guest_live_card_order' => 
      array (
        'column' => 'order_id',
        'table' => 'wn_guest_live_orders',
        'referenced' => 'id',
      ),
    ),
  ),
  'wn_guest_live_bank_credits' => 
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
      'bank_reference' => 
      array (
        'type' => 'varchar',
        'length' => 190,
        'unsigned' => false,
        'nullable' => false,
        'auto' => false,
        'collation' => NULL,
        'default' => NULL,
        'has_default' => false,
      ),
      'amount_minor' => 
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
      'credited_on' => 
      array (
        'type' => 'date',
        'length' => NULL,
        'unsigned' => false,
        'nullable' => false,
        'auto' => false,
        'collation' => NULL,
        'default' => NULL,
        'has_default' => false,
      ),
      'evidence' => 
      array (
        'type' => 'text',
        'length' => NULL,
        'unsigned' => false,
        'nullable' => false,
        'auto' => false,
        'collation' => NULL,
        'default' => NULL,
        'has_default' => false,
      ),
      'confirmed_by' => 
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
      'uq_guest_live_bank_order' => 
      array (
        'unique' => true,
        'columns' => 
        array (
          0 => 'order_id',
        ),
      ),
      'uq_guest_live_bank_reference' => 
      array (
        'unique' => true,
        'columns' => 
        array (
          0 => 'bank_reference',
        ),
      ),
    ),
    'foreign' => 
    array (
      'fk_guest_live_bank_order' => 
      array (
        'column' => 'order_id',
        'table' => 'wn_guest_live_orders',
        'referenced' => 'id',
      ),
    ),
  ),
  'wn_guest_live_audit' => 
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
      'actor_id' => 
      array (
        'type' => 'bigint',
        'length' => NULL,
        'unsigned' => true,
        'nullable' => true,
        'auto' => false,
        'collation' => NULL,
        'default' => NULL,
        'has_default' => false,
      ),
      'event' => 
      array (
        'type' => 'varchar',
        'length' => 32,
        'unsigned' => false,
        'nullable' => false,
        'auto' => false,
        'collation' => 'ascii_bin',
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
      'ix_guest_live_audit_order' => 
      array (
        'unique' => false,
        'columns' => 
        array (
          0 => 'order_id',
        ),
      ),
    ),
    'foreign' => 
    array (
      'fk_guest_live_audit_order' => 
      array (
        'column' => 'order_id',
        'table' => 'wn_guest_live_orders',
        'referenced' => 'id',
      ),
    ),
  ),
  'wn_guest_live_client_links' => 
  array (
    'columns' => 
    array (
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
      'client_id' => 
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
      'portal_order_id' => 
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
      'portal_payment_id' => 
      array (
        'type' => 'bigint',
        'length' => NULL,
        'unsigned' => true,
        'nullable' => true,
        'auto' => false,
        'collation' => NULL,
        'default' => NULL,
        'has_default' => false,
      ),
      'linked_by' => 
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
    ),
    'indexes' => 
    array (
      'PRIMARY' => 
      array (
        'unique' => true,
        'columns' => 
        array (
          0 => 'order_id',
        ),
      ),
      'uq_guest_live_portal_order' => 
      array (
        'unique' => true,
        'columns' => 
        array (
          0 => 'portal_order_id',
        ),
      ),
      'uq_guest_live_portal_payment' => 
      array (
        'unique' => true,
        'columns' => 
        array (
          0 => 'portal_payment_id',
        ),
      ),
    ),
    'foreign' => 
    array (
      'fk_guest_live_link_order' => 
      array (
        'column' => 'order_id',
        'table' => 'wn_guest_live_orders',
        'referenced' => 'id',
      ),
    ),
  ),
  'wn_guest_live_mail_test_once' => 
  array (
    'columns' => 
    array (
      'singleton_id' => 
      array (
        'type' => 'tinyint',
        'length' => NULL,
        'unsigned' => true,
        'nullable' => false,
        'auto' => false,
        'collation' => NULL,
        'default' => NULL,
        'has_default' => false,
      ),
      'offer_id' => 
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
      'recipient_hash' => 
      array (
        'type' => 'char',
        'length' => 64,
        'unsigned' => false,
        'nullable' => false,
        'auto' => false,
        'collation' => 'ascii_bin',
        'default' => NULL,
        'has_default' => false,
      ),
      'message_cipher' => 
      array (
        'type' => 'mediumtext',
        'length' => NULL,
        'unsigned' => false,
        'nullable' => false,
        'auto' => false,
        'collation' => 'ascii_bin',
        'default' => NULL,
        'has_default' => false,
      ),
      'message_sha256' => 
      array (
        'type' => 'char',
        'length' => 64,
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
      'attempt_id' => 
      array (
        'type' => 'char',
        'length' => 64,
        'unsigned' => false,
        'nullable' => false,
        'auto' => false,
        'collation' => 'ascii_bin',
        'default' => NULL,
        'has_default' => false,
      ),
      'attempted_by' => 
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
      'claimed_at' => 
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
      'completed_at' => 
      array (
        'type' => 'datetime',
        'length' => NULL,
        'unsigned' => false,
        'nullable' => true,
        'auto' => false,
        'collation' => NULL,
        'default' => NULL,
        'has_default' => false,
      ),
    ),
    'indexes' => 
    array (
      'PRIMARY' => 
      array (
        'unique' => true,
        'columns' => 
        array (
          0 => 'singleton_id',
        ),
      ),
    ),
    'foreign' => 
    array (
      'fk_guest_live_mail_test_offer' => 
      array (
        'column' => 'offer_id',
        'table' => 'wn_guest_live_offers',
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
    error_log('Guest schema diagnostic failed: ' . get_class($e));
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
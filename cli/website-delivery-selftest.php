<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
require __DIR__ . '/offer-customer-cash-deletion-selftest.php';
ob_end_clean();
require_once __DIR__ . '/../includes/website-delivery.php';
feature_check(!wn_website_delivery_ready($pdo), 'Delivery storage is opt-in and does not change existing financial state');
$pdo->exec("CREATE TABLE wn_website_deliveries(guest_order_id INTEGER PRIMARY KEY,portal_order_id INTEGER UNIQUE,delivered_on TEXT,
 evidence TEXT,completed_by INTEGER,completed_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$deliveryInput = ['delivered_on' => wn_guest_offer_today(), 'delivery_evidence' => 'Synthetic website delivery and customer acceptance.', 'delivery_checked' => '1'];
$deliveryPortalId = (int)$pdo->query('SELECT portal_order_id FROM wn_guest_live_client_links WHERE order_id=' . (int)$unlinked['id'])->fetchColumn();
$paymentsBeforeDelivery = (int)$pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn();
feature_reject(static fn() => wn_website_delivery_complete($pdo, 3, (int)$unlinked['id'], $deliveryInput), 'Inactive admin cannot close an order');
$invalidDelivery = $deliveryInput;
$invalidDelivery['delivery_checked'] = '';
feature_reject(static fn() => wn_website_delivery_complete($pdo, 1, (int)$unlinked['id'], $invalidDelivery), 'Delivery needs explicit real acceptance');
$invalidDelivery['delivery_checked'] = '1';
$invalidDelivery['delivered_on'] = '2099-12-31';
feature_reject(static fn() => wn_website_delivery_complete($pdo, 1, (int)$unlinked['id'], $invalidDelivery), 'Future delivery is rejected');
$pdo->exec("CREATE TRIGGER reject_delivery_audit BEFORE INSERT ON audit_log WHEN NEW.event='website.delivery.completed' BEGIN SELECT RAISE(FAIL,'Audit unavailable'); END");
feature_reject(static fn() => wn_website_delivery_complete($pdo, 1, (int)$unlinked['id'], $deliveryInput), 'Mandatory audit failure rolls back closure');
feature_check((int)$pdo->query('SELECT COUNT(*) FROM wn_website_deliveries')->fetchColumn() === 0
    && $pdo->query('SELECT status FROM orders WHERE id=' . $deliveryPortalId)->fetchColumn() === 'processing', 'Failed closure leaves no delivery or completed state');
$pdo->exec('DROP TRIGGER reject_delivery_audit');
wn_website_delivery_complete($pdo, 1, (int)$unlinked['id'], $deliveryInput);
wn_website_delivery_complete($pdo, 1, (int)$unlinked['id'], $deliveryInput);
$closed = $pdo->query('SELECT * FROM orders WHERE id=' . $deliveryPortalId)->fetch(PDO::FETCH_ASSOC);
feature_check($closed['status'] === 'completed' && $closed['payment_status'] === 'unpaid', 'Delivery closes implementation while keeping cash unpaid');
feature_check((int)$pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn() === $paymentsBeforeDelivery
    && (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE event='website.delivery.completed'")->fetchColumn() === 1,
    'Repeated closure does not create payments or duplicate delivery audit');
$stillOrder = $pdo->query('SELECT * FROM wn_guest_live_orders WHERE id=' . (int)$unlinked['id'])->fetch(PDO::FETCH_ASSOC);
feature_check((int)$stillOrder['total_minor'] - (int)$stillOrder['deposit_minor'] === 5000 && $stillOrder['status'] === 'cash_pending',
    'Remaining construction balance and payment evidence stay unchanged');
$changedDelivery = $deliveryInput;
$changedDelivery['delivery_evidence'] = 'Different synthetic delivery assertion.';
feature_reject(static fn() => wn_website_delivery_complete($pdo, 1, (int)$unlinked['id'], $changedDelivery), 'Conflicting replay is rejected');
$afterDeliveryReceipt = $receipt;
$afterDeliveryReceipt['receipt_reference'] = 'SYNTHETIC-AFTER-DELIVERY';
wn_offer_cash_receipt($pdo, 1, 'guest', (int)$unlinked['id'], $afterDeliveryReceipt);
feature_check($pdo->query('SELECT status FROM orders WHERE id=' . $deliveryPortalId)->fetchColumn() === 'completed'
    && $pdo->query('SELECT payment_status FROM orders WHERE id=' . $deliveryPortalId)->fetchColumn() === 'paid',
    'Later real initial cash receipt preserves completed delivery');
wn_website_delivery_complete($pdo, 1, (int)$cashOrder['id'], $deliveryInput);
feature_check($pdo->query('SELECT payment_status FROM orders WHERE id=' . $portalId)->fetchColumn() === 'paid', 'Closing a paid initial order preserves recorded cash payment');
wn_website_delivery_complete($pdo, 1, (int)$cardLink['order_id'], $deliveryInput);
feature_check($pdo->query('SELECT status FROM orders WHERE id=' . (int)$cardLink['portal_order_id'])->fetchColumn() === 'completed',
    'Existing verified online-payment orders can also be completed without new provider calls');
echo "Delivery self-test passed; synthetic data, no provider or payment calls.\n";

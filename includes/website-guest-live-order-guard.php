<?php
declare(strict_types=1);

function wn_guest_live_portal_order_is_managed(PDO $pdo, int $orderId): bool
{
    $query = $pdo->prepare('SELECT order_source FROM orders WHERE id = ?');
    $query->execute([$orderId]);
    $source = $query->fetchColumn();
    return in_array($source, ['guest_offer', 'guest_offer_test'], true);
}

function wn_guest_live_portal_payment_order(PDO $pdo, int $paymentId): ?int
{
    $query = $pdo->prepare("SELECT o.id FROM payments p JOIN orders o ON o.id = p.order_id WHERE p.id = ? AND o.order_source IN ('guest_offer', 'guest_offer_test')");
    $query->execute([$paymentId]);
    $orderId = $query->fetchColumn();
    return $orderId === false ? null : (int)$orderId;
}

function wn_website_monthly_portal_order_is_managed(PDO $pdo, int $orderId): bool
{
    $query = $pdo->prepare('SELECT order_source FROM orders WHERE id = ?');
    $query->execute([$orderId]);
    return in_array($query->fetchColumn(), ['website_monthly', 'website_monthly_test'], true);
}

function wn_website_monthly_portal_payment_order(PDO $pdo, int $paymentId): ?int
{
    $query = $pdo->prepare("SELECT o.id FROM payments p JOIN orders o ON o.id = p.order_id WHERE p.id = ? AND o.order_source IN ('website_monthly', 'website_monthly_test')");
    $query->execute([$paymentId]);
    $orderId = $query->fetchColumn();
    return $orderId === false ? null : (int)$orderId;
}

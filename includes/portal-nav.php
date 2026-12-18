<?php
/**
 * Shared WebNexus navigation shell for admin and client pages.
 * Keep the role-specific menu items separate while sharing the same visual language.
 */
function wn_nav_escape(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function wn_render_admin_nav(string $currentPath = '/admin/'): string {
    $items = [
        ['⌂', 'Επισκόπηση', '/admin/'],
        ['♙', 'Πελάτες', '/admin/customers.php'],
        ['▣', 'Παραγγελίες', '/admin/orders.php'],
        ['◉', 'Πληρωμές', '/admin/payments.php'],
        ['▤', 'Τιμολόγηση', '/admin/invoicing.php'],
        ['◎', 'Domains', '/admin/domain-pricing.php'],
        ['▤', 'Υπηρεσίες', '/admin/hosting-packages.php'],
        ['▥', 'Οικονομικά', '/admin/financial-overview.php'],
        ['◷', 'Ανανεώσεις', '/admin/renewals.php'],
        ['♧', 'HPF Club Sites', '/admin/hpf-clubs.php'],
        ['♧', 'Πάροχοι', '/admin/providers.php'],
        ['⚙', 'Ρυθμίσεις πληρωμών', '/admin/payment-settings.php'],
        ['♢', 'Ειδοποιήσεις', '/admin/notifications.php'],
        ['✚', 'Υγεία συστήματος', '/admin/system-health.php'],
        ['⚑', 'Beta Control', '/admin/beta-control.php'],
    ];

    $html = '<aside class="wn-sidebar" aria-label="Μενού διαχείρισης"><a class="wn-brand" href="/admin/">Web<span>Nexus</span><small>ADMINISTRATION PORTAL</small></a><nav class="wn-menu" aria-label="Μενού διαχείρισης">';
    foreach ($items as [$icon, $label, $url]) {
        $active = ($currentPath === $url) || ($url === '/admin/' && in_array($currentPath, ['/admin/', '/admin/index.php'], true));
        $html .= '<a href="' . wn_nav_escape($url) . '"' . ($active ? ' class="active" aria-current="page"' : '') . '><span class="wn-symbol" aria-hidden="true">' . wn_nav_escape($icon) . '</span>' . wn_nav_escape($label) . '</a>';
    }
    $html .= '</nav></aside>';
    return $html;
}

function wn_render_customer_nav(string $currentPath = '/customer-dashboard.php'): string {
    $items = [
        ['⌂', 'Πίνακας', '/customer-dashboard.php'],
        ['▣', 'Παραγγελίες', '/customer-dashboard.php#orders'],
        ['◍', 'Τιμολόγια', '/customer-billing.php'],
        ['◎', 'Domains', '/domain-store.php'],
        ['▤', 'Hosting', '/customer-hosting.php'],
        ['◌', 'Αγορά υπηρεσιών', '/customer-shop.php'],
        ['⚙', 'Ρυθμίσεις', '/customer-billing.php'],
    ];

    $html = '<aside class="wn-sidebar" aria-label="Μενού πελάτη"><a class="wn-brand" href="/customer-dashboard.php">Web<span>Nexus</span><small>CUSTOMER PORTAL</small></a><nav class="wn-menu" aria-label="Μενού πελάτη">';
    foreach ($items as [$icon, $label, $url]) {
        $active = rtrim($currentPath, '/') === rtrim($url, '/');
        $active = $active || ($url === '/customer-dashboard.php' && in_array($currentPath, ['/customer-dashboard.php', '/customer-dashboard.php#orders'], true));
        $html .= '<a href="' . wn_nav_escape($url) . '"' . ($active ? ' class="active" aria-current="page"' : '') . '><span class="wn-symbol" aria-hidden="true">' . wn_nav_escape($icon) . '</span>' . wn_nav_escape($label) . '</a>';
    }
    $html .= '</nav></aside>';
    return $html;
}

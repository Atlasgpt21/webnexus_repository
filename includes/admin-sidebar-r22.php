<?php
$wnAdminPath = parse_url($_SERVER['SCRIPT_NAME'] ?? '', PHP_URL_PATH) ?: '';
$wnAdminLinks = [
 ['overview','Επισκόπηση','/admin/','Κεντρικά'],
 ['customers','Πελάτες','/admin/customers.php','Πωλήσεις'],
 ['products','Προϊόντα','/admin/products.php','Πωλήσεις'],
 ['invoices','Προσφορές','/admin/quotes.php','Πωλήσεις'],
 ['orders','Παραγγελίες','/admin/orders.php','Πωλήσεις'],
 ['payments','Πληρωμές','/admin/payments.php','Πωλήσεις'],
 ['invoices','Τιμολόγηση','/admin/invoicing.php','Πωλήσεις'],
 ['domains','Domains','/admin/domain-pricing.php','Κατάλογος'],
 ['services','Υπηρεσίες','/admin/hosting-packages.php','Κατάλογος'],
 ['renewals','Ανανεώσεις','/admin/renewals.php','Κατάλογος'],
 ['finance','Οικονομικά','/admin/financial-overview.php','Κατάλογος'],
 ['calendar','Οικονομικό Ημερολόγιο','/admin/clubpilot-calendar.php','Κατάλογος'],
 ['clubs','HPF Club Sites','/admin/hpf-clubs.php','Κατάλογος'],
 ['providers','Πάροχοι','/admin/providers.php','Σύστημα'],
 ['settings','Ρυθμίσεις πληρωμών','/admin/payment-settings.php','Σύστημα'],
 ['notifications','Ειδοποιήσεις','/admin/notifications.php','Σύστημα'],
 ['notifications','Email','/admin/mail.php','Σύστημα'],
 ['health','Έλεγχοι','/admin/system-health.php','Σύστημα'],
];
$wnLiveWebsiteMenu = getenv('WN_GUEST_LIVE_ADMIN_ENABLED') === 'yes'
 && (getenv('WN_GUEST_LIVE_OFFERS_ENABLED') === 'yes'
  || (getenv('WN_GUEST_LIVE_TEST') === 'yes'
   && strtolower((string)($_SERVER['HTTP_HOST'] ?? '')) === 'staging-portal.webnexus.gr'))
 && is_file(__DIR__ . '/../admin/website-guest-live.php');
if ($wnLiveWebsiteMenu) {
 array_splice($wnAdminLinks, 5, 0, [['services','Ιστοσελίδες','/admin/website-guest-live.php','Πωλήσεις']]);
}
$wnAdminIcons = [
 'overview'=>'<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/>',
 'customers'=>'<path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="10" cy="7" r="4"/><path d="M20 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>',
 'orders'=>'<path d="M8 6h13M8 12h13M8 18h13"/><path d="M3 6h.01M3 12h.01M3 18h.01"/>',
 'payments'=>'<rect x="2.5" y="5" width="19" height="14" rx="2"/><path d="M2.5 10h19"/>',
 'invoices'=>'<path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6"/>',
 'domains'=>'<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a15 15 0 0 1 0 18M12 3a15 15 0 0 0 0 18"/>',
 'services'=>'<rect x="3" y="4" width="18" height="6" rx="2"/><rect x="3" y="14" width="18" height="6" rx="2"/><path d="M7 7h.01M7 17h.01"/>',
 'renewals'=>'<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
 'finance'=>'<path d="M3 3v18h18"/><path d="m19 9-5 5-4-4-4 4"/>',
 'calendar'=>'<rect x="3" y="4" width="18" height="17" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/><path d="M8 15h.01M12 15h.01"/>',
 'clubs'=>'<path d="M12 3a3 3 0 1 0 0 6 3 3 0 0 0 0-6ZM5 20v-2a4 4 0 0 1 4-4h6a4 4 0 0 1 4 4v2"/><path d="M5 9a3 3 0 1 0 0 6M19 9a3 3 0 1 1 0 6"/>',
 'providers'=>'<path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/><path d="m9 12 2 2 4-4"/>',
 'settings'=>'<circle cx="12" cy="12" r="3"/><path d="m19 15 1.5 1-1.5 2.5-2-.7-1.4.8-.4 2h-3l-.4-2-1.4-.8-2 .7L7 16l1.5-1a6 6 0 0 1 0-2L7 12l1.5-2.5 2 .7 1.4-.8.4-2h3l.4 2 1.4.8 2-.7 1.5 2.5-1.5 1a6 6 0 0 1 0 2Z"/>',
 'notifications'=>'<path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"/><path d="M10 21h4"/>',
 'health'=>'<path d="M3 12h4l3-8 4 16 3-8h4"/>',
 'beta'=>'<path d="M5 21V4"/><path d="M5 4c6-3 9 3 15 0v11c-6 3-9-3-15 0"/>',
];
$wnSubMenus = [
 '/admin/quotes.php' => [
  ['Νέα προσφορά','/admin/quote-new.php'],
 ],
 '/admin/orders.php' => [
  ['Παραγγελία domain για πελάτη','/admin/domain-order-new.php'],
 ],
 '/admin/payments.php' => [
  ['Επιβεβαίωση τραπεζικής κατάθεσης','/admin/bank-transfer-confirmation.php'],
  ['Συμφωνία πληρωμών','/admin/r22-reconciliation.php'],
  ['Επιστροφές','/admin/r22-refunds.php'],
  ['Εκκαθαρίσεις','/admin/r22-statement-import.php'],
  ['Προεπισκόπηση CSV','/admin/r22-statement-preview.php'],
 ],
 '/admin/domain-pricing.php' => [
  ['Παραγγελία domain για πελάτη','/admin/domain-order-new.php'],
  ['Παρακολούθηση domains','/admin/domain-monitor.php'],
  ['Domain Watchlist','/admin/domain-watchlist.php'],
  ['Έλεγχος διαθεσιμότητας','/admin/domain-availability.php'],
  ['Domains λογαριασμού IPHOST','/admin/iphost-registrar.php?view=domains'],
  ['Ελεγχόμενη κατοχύρωση','/admin/iphost-registration.php'],
  ['Αυτόματες αγορές API','/admin/iphost-automation.php'],
 ],
 '/admin/hosting-packages.php' => [
  ['Provisioning','/admin/provisioning.php'],
 ],
 '/admin/providers.php' => [
  ['Αλλαγές τιμών','/admin/provider-price-changes.php'],
 ],
 '/admin/invoicing.php' => [
  ['Τιμολόγια','/admin/invoices.php'],
 ],
 '/admin/mail.php' => [
  ['Ρυθμίσεις email','/admin/mail-settings.php'],
 ],
 '/admin/system-health.php' => [
  ['Υγεία συστήματος','/admin/system-health.php'],
  ['Beta Control','/admin/beta-control.php'],
  ['Αρχείο ελέγχου','/admin/audit.php'],
  ['Έλεγχος τιμών','/admin/pricing-audit.php'],
  ['Έλεγχος πληρωμών','/admin/r22-control.php'],
  ['Revolut Production','/admin/r22-production.php'],
  ['Ετοιμότητα πληρωμών','/admin/r22-production-readiness.php'],
 ],
];
if ($wnLiveWebsiteMenu) {
 $wnSubMenus['/admin/quotes.php'][] = ['Προσφορές επαγγελματικών ιστοσελίδων','/admin/website-guest-live.php'];
}
if ($wnLiveWebsiteMenu && getenv('WN_WEBSITE_MONTHLY_ENABLED') === 'yes'
 && is_file(__DIR__ . '/../admin/website-monthly-review.php')) {
 $wnSubMenus['/admin/website-guest-live.php'] = [
  ['Μηνιαίες περίοδοι','/admin/website-monthly-review.php'],
 ];
}
if (getenv('WN_GUEST_WEBSITE_OFFER_PREVIEW') === 'yes'
 && strtolower((string)($_SERVER['HTTP_HOST'] ?? '')) === 'staging-portal.webnexus.gr'
 && is_file(__DIR__ . '/../admin/website-offer-preview.php')) {
 $wnSubMenus['/admin/system-health.php'][] = ['Δοκιμή προσφοράς ιστοσελίδας','/admin/website-offer-preview.php'];
}
$wnRouteParents = [
 '/admin/customer' => '/admin/customers.php',
 '/admin/order' => '/admin/orders.php',
 '/admin/quote' => '/admin/quotes.php',
 '/admin/website-guest-live' => '/admin/website-guest-live.php',
 '/admin/website-subdomain' => '/admin/website-guest-live.php',
 '/admin/website-monthly' => '/admin/website-guest-live.php',
 '/admin/website-offer-preview' => '/admin/system-health.php',
 '/admin/website-guest-bank-simulation' => '/admin/system-health.php',
 '/admin/website-guest-offer-snapshot-review' => '/admin/system-health.php',
 '/admin/website-guest-one-mail-test' => '/admin/system-health.php',
 '/admin/payment-settings.php' => '/admin/payment-settings.php',
 '/admin/payment' => '/admin/payments.php',
 '/admin/r22-control.php' => '/admin/system-health.php',
 '/admin/r22-production.php' => '/admin/system-health.php',
 '/admin/r22-production-' => '/admin/system-health.php',
 '/admin/r22-audit-' => '/admin/system-health.php',
 '/admin/r22-' => '/admin/payments.php',
 '/admin/revolut-' => '/admin/payments.php',
 '/admin/domain-order-new.php' => '/admin/orders.php',
 '/admin/domain' => '/admin/domain-pricing.php',
 '/admin/wn-domain' => '/admin/domain-pricing.php',
 '/admin/iphost-' => '/admin/domain-pricing.php',
 '/admin/wn-iphost-' => '/admin/domain-pricing.php',
 '/admin/wn-pricing' => '/admin/domain-pricing.php',
 '/admin/hosting' => '/admin/hosting-packages.php',
 '/admin/provisioning' => '/admin/hosting-packages.php',
 '/admin/hpf-club' => '/admin/hpf-clubs.php',
 '/admin/provider' => '/admin/providers.php',
 '/admin/notification' => '/admin/notifications.php',
 '/admin/mail' => '/admin/mail.php',
 '/admin/invoice' => '/admin/invoicing.php',
 '/admin/beta' => '/admin/system-health.php',
 '/admin/pricing-audit' => '/admin/system-health.php',
 '/admin/test-' => '/admin/system-health.php',
 '/admin/audit' => '/admin/system-health.php',
];
$wnRouteParent = null;
foreach ($wnRouteParents as $wnRoutePrefix => $wnRouteParentPath) {
 if (str_starts_with($wnAdminPath, $wnRoutePrefix)) {
  $wnRouteParent = $wnRouteParentPath;
  break;
 }
}
$wnNavEscape = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$wnLastGroup = '';
?>
<aside class="wn22-sidebar" aria-label="Μενού διαχείρισης">
  <link rel="stylesheet" href="/assets/css/wn-admin-navigation.css?v=20261106-2">
  <?php if (in_array($wnAdminPath, ['/admin/quote-new.php', '/admin/domain-order-new.php'], true)): ?>
  <link rel="stylesheet" href="/assets/css/wn-admin-commercial-forms.css?v=20261106-1">
  <?php endif; ?>
  <a class="wn22-brand" href="/admin/" aria-label="WebNexus Admin">
    <span class="wn22-brand-mark">WN</span>
    <span class="wn22-brand-name">Web<span>Nexus</span><small>ADMINISTRATION PORTAL</small></span>
  </a>
  <nav class="wn22-menu" aria-label="Μενού διαχείρισης">
    <?php foreach ($wnAdminLinks as [$wnIcon, $wnLabel, $wnUrl, $wnGroup]):
      $wnChildren = $wnSubMenus[$wnUrl] ?? [];
      $wnActive = $wnUrl === '/admin/'
        ? in_array($wnAdminPath, ['/admin/', '/admin/index.php'], true)
        : ($wnAdminPath === $wnUrl || $wnRouteParent === $wnUrl);
      foreach ($wnChildren as $wnChild) {
        if ($wnAdminPath === parse_url($wnChild[1], PHP_URL_PATH)
          && ($wnRouteParent === null || $wnRouteParent === $wnUrl)) {
          $wnActive = true;
        }
      }
      if ($wnGroup !== $wnLastGroup):
        $wnLastGroup = $wnGroup;
    ?>
      <div class="wn22-navlabel"><?= $wnNavEscape($wnGroup) ?></div>
    <?php endif; ?>
      <a href="<?= $wnNavEscape($wnUrl) ?>"<?= $wnActive ? ' class="active"' : '' ?><?= $wnAdminPath === $wnUrl || ($wnUrl === '/admin/' && in_array($wnAdminPath, ['/admin/', '/admin/index.php'], true)) ? ' aria-current="page"' : '' ?>>
        <span class="wn22-symbol" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><?= $wnAdminIcons[$wnIcon] ?></svg></span>
        <span><?= $wnNavEscape($wnLabel) ?></span>
      </a>
      <?php if ($wnChildren): ?>
        <details class="wn22-submenu"<?= $wnActive ? ' open' : '' ?>>
          <summary aria-label="Υπομενού <?= $wnNavEscape($wnLabel) ?>">Περισσότερα <span aria-hidden="true">⌄</span></summary>
          <div class="wn22-submenu-links">
            <?php foreach ($wnChildren as [$wnChildLabel, $wnChildUrl]):
              $wnChildActive = $wnAdminPath === parse_url($wnChildUrl, PHP_URL_PATH) && $wnChildUrl !== $wnUrl
                && ($wnRouteParent === null || $wnRouteParent === $wnUrl); ?>
              <a href="<?= $wnNavEscape($wnChildUrl) ?>"<?= $wnChildActive ? ' class="active" aria-current="page"' : '' ?>><?= $wnNavEscape($wnChildLabel) ?></a>
            <?php endforeach; ?>
          </div>
        </details>
      <?php endif; ?>
    <?php endforeach; ?>
  </nav>
  <div class="wn22-sidebar-bottom"><span class="wn22-dot"></span><span>WebNexus · Διαχείριση</span></div>
</aside>

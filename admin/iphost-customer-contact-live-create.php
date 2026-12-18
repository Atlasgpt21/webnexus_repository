<?php
/** IPHOST Contacts: legacy LIVE endpoint disabled to prevent duplicate contacts.
 * Use the read-only preflight instead. No external HTTP or SQL writes.
 */
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'");
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
 http_response_code(405); header('Allow: GET');
 exit('LIVE IPHOST Contact creation is disabled. No contact was created.');
}
$id=filter_input(INPUT_GET,'id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
if ($id < 1) {http_response_code(400); exit('Invalid customer ID');}
header('Location: iphost-customer-contact-preflight.php?id='.$id, true, 303);
exit;

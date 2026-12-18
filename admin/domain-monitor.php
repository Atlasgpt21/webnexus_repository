<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store');
// Serve the premium stylesheet from this same authenticated PHP file.
// Avoids CSS path/404 issues while remaining compatible with CSP style-src 'self'.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && ($_GET['wn_style'] ?? '') === '1') {
 header('Content-Type: text/css; charset=utf-8');
 header('X-Content-Type-Options: nosniff');
 echo base64_decode('Cjpyb290e2ZvbnQtZmFtaWx5OkludGVyLHN5c3RlbS11aSwtYXBwbGUtc3lzdGVtLCJTZWdvZSBVSSIsc2Fucy1zZXJpZjtjb2xvcjojMTIyYjU0O2JhY2tncm91bmQ6I2YyZjZmZn0KKntib3gtc2l6aW5nOmJvcmRlci1ib3h9CmJvZHkud24tbW9uaXRvci1wcmVtaXVte21hcmdpbjowO2JhY2tncm91bmQ6I2YyZjZmZjtjb2xvcjojMTQyYzUzO2ZvbnQtc2l6ZToxNHB4O2xpbmUtaGVpZ2h0OjEuNX0KYXtjb2xvcjojMTM1OWNiO3RleHQtZGVjb3JhdGlvbjpub25lfQphOmhvdmVye3RleHQtZGVjb3JhdGlvbjp1bmRlcmxpbmV9Ci5zaWRlYmFye3Bvc2l0aW9uOmZpeGVkO2luc2V0OjAgYXV0byAwIDA7d2lkdGg6MjQ0cHg7YmFja2dyb3VuZDojZmZmO2JvcmRlci1yaWdodDoxcHggc29saWQgI2UzZWFmNjt6LWluZGV4OjMwO292ZXJmbG93OmF1dG87cGFkZGluZzoyN3B4IDEzcHh9Ci5zaWRlYmFyIC5sb2dve2ZvbnQtc2l6ZToyNXB4O2ZvbnQtd2VpZ2h0Ojg1MDtsZXR0ZXItc3BhY2luZzotMXB4O3BhZGRpbmc6MCAxM3B4O2NvbG9yOiMwYjI0NTJ9Ci5zaWRlYmFyIC5sb2dvIHNwYW57Y29sb3I6IzE0NjRlN30KLnNpZGViYXIgLmxvZ28tc3Vie2ZvbnQtc2l6ZTo5cHg7bGV0dGVyLXNwYWNpbmc6MnB4O2ZvbnQtd2VpZ2h0OjgwMDtjb2xvcjojN2U5NWI1O3BhZGRpbmc6MCAxM3B4IDIwcHh9Ci5zaWRlYmFyIC5uYXZ7ZGlzcGxheTpmbGV4O2ZsZXgtZGlyZWN0aW9uOmNvbHVtbjtnYXA6M3B4fQouc2lkZWJhciAubmF2IGF7ZGlzcGxheTpmbGV4O2FsaWduLWl0ZW1zOmNlbnRlcjtnYXA6MTFweDtwYWRkaW5nOjExcHggMTJweDtib3JkZXItcmFkaXVzOjlweDtjb2xvcjojMWIzNzYzO2ZvbnQtc2l6ZToxMnB4O2ZvbnQtd2VpZ2h0OjY1MDt3aGl0ZS1zcGFjZTpub3dyYXB9Ci5zaWRlYmFyIC5uYXYgYTpob3ZlcntiYWNrZ3JvdW5kOiNmMGY1ZmY7dGV4dC1kZWNvcmF0aW9uOm5vbmV9Ci5zaWRlYmFyIC5uYXYgYS5hY3RpdmV7YmFja2dyb3VuZDojZThmMGZmO2NvbG9yOiMwOTVjZTY7Ym9yZGVyLWxlZnQ6M3B4IHNvbGlkICMxMjY2ZmZ9Ci5zaWRlYmFyIC5pY297ZGlzcGxheTppbmxpbmUtZmxleDt3aWR0aDoxOXB4O2FsaWduLWl0ZW1zOmNlbnRlcjtqdXN0aWZ5LWNvbnRlbnQ6Y2VudGVyfQoudG9we2hlaWdodDo2OHB4O2JhY2tncm91bmQ6bGluZWFyLWdyYWRpZW50KDEwMGRlZywjMGIxZTQwLCMxNTRjOTMpO2NvbG9yOiNmZmY7bWFyZ2luLWxlZnQ6MjQ0cHg7ZGlzcGxheTpmbGV4O2FsaWduLWl0ZW1zOmNlbnRlcjtqdXN0aWZ5LWNvbnRlbnQ6c3BhY2UtYmV0d2VlbjtwYWRkaW5nOjAgMzBweDtmb250LXNpemU6MTJweH0KLnRvcCBhe2NvbG9yOiNmZmY7Zm9udC13ZWlnaHQ6NjUwO21hcmdpbi1sZWZ0OjIwcHh9Ci5tYWlue21hcmdpbi1sZWZ0OjI0NHB4O3BhZGRpbmc6MjRweCAzMHB4IDM2cHh9Ci5tb25pdG9yLW1haW57d2lkdGg6MTAwJTttYXgtd2lkdGg6MTUwMHB4O21hcmdpbjphdXRvfQoubW9uaXRvci1pbnRyb3tiYWNrZ3JvdW5kOmxpbmVhci1ncmFkaWVudCgxMTJkZWcsIzEwMmI1OSwjMTY0OThkIDcyJSwjMWE2MmI4KTtjb2xvcjojZmZmO2JvcmRlci1yYWRpdXM6MTdweDtwYWRkaW5nOjMwcHggMzVweDtkaXNwbGF5OmZsZXg7YWxpZ24taXRlbXM6Y2VudGVyO2p1c3RpZnktY29udGVudDpzcGFjZS1iZXR3ZWVuO2dhcDoyMHB4O2JveC1zaGFkb3c6MCA4cHggMjNweCAjMGQzNjcwMTl9Ci5tb25pdG9yLWV5ZWJyb3d7Y29sb3I6I2FjZDBmZjt0ZXh0LXRyYW5zZm9ybTp1cHBlcmNhc2U7Zm9udC1zaXplOjEwcHg7Zm9udC13ZWlnaHQ6ODUwO2xldHRlci1zcGFjaW5nOjJweH0KLm1vbml0b3ItaW50cm8gaDF7Y29sb3I6I2ZmZjtmb250LXNpemU6Y2xhbXAoMjRweCwyLjh2dywzNHB4KTtsZXR0ZXItc3BhY2luZzotLjdweDtsaW5lLWhlaWdodDoxLjI7bWFyZ2luOjEwcHggMH0KLm1vbml0b3ItaW50cm8gcHtjb2xvcjojZTNlZWZmO21hcmdpbjowO2ZvbnQtc2l6ZToxM3B4fQoubW9uaXRvci10YWd7Ym9yZGVyOjFweCBzb2xpZCAjODhiOGY4O2JvcmRlci1yYWRpdXM6OTk5cHg7Y29sb3I6I2ZmZjtwYWRkaW5nOjEwcHggMTZweDtmb250LXNpemU6MTFweDt3aGl0ZS1zcGFjZTpub3dyYXB9Ci5tb25pdG9yLXN0YXRze2Rpc3BsYXk6Z3JpZDtncmlkLXRlbXBsYXRlLWNvbHVtbnM6cmVwZWF0KDMsbWlubWF4KDAsMWZyKSk7Z2FwOjE2cHg7bWFyZ2luOjE4cHggMH0KLm1vbml0b3Itc3RhdHM+ZGl2e2JhY2tncm91bmQ6I2ZmZjtib3JkZXI6MXB4IHNvbGlkICNlNGVhZjU7Ym9yZGVyLXJhZGl1czoxM3B4O3BhZGRpbmc6MjBweCAyMnB4O2JveC1zaGFkb3c6MCAzcHggMTRweCAjMTQzNTY4MGF9Ci5tb25pdG9yLXN0YXRzIHNwYW57ZGlzcGxheTpibG9jaztjb2xvcjojNzI4N2E3O2ZvbnQtc2l6ZToxMnB4fQoubW9uaXRvci1zdGF0cyBzdHJvbmd7ZGlzcGxheTpibG9jaztmb250LXNpemU6MjhweDtsaW5lLWhlaWdodDoxLjM7bWFyZ2luLXRvcDo3cHg7Y29sb3I6IzExMmQ1Yn0KLm1vbml0b3ItbGF5b3V0e2Rpc3BsYXk6Z3JpZDtncmlkLXRlbXBsYXRlLWNvbHVtbnM6bWlubWF4KDI5MHB4LDM2NXB4KSBtaW5tYXgoMCwxZnIpO2dhcDoxOHB4O2FsaWduLWl0ZW1zOnN0YXJ0fQoubW9uaXRvci1wYW5lbHttaW4td2lkdGg6MDtiYWNrZ3JvdW5kOiNmZmY7Ym9yZGVyOjFweCBzb2xpZCAjZTNlYWY1O2JvcmRlci1yYWRpdXM6MTRweDtwYWRkaW5nOjI0cHg7Ym94LXNoYWRvdzowIDRweCAxNnB4ICMxNzM5NjcwYn0KLm1vbml0b3ItcGFuZWwgaDJ7bWFyZ2luOjAgMCA3cHg7Zm9udC1zaXplOjE5cHg7Y29sb3I6IzEyMmM1N30KLm1vbml0b3ItcGFuZWwgLmhpbnR7Zm9udC1zaXplOjEycHg7Y29sb3I6IzgyOTNhZDttYXJnaW46MCAwIDE4cHh9Ci5tb25pdG9yLXBhbmVsIGZvcm0+bGFiZWx7ZGlzcGxheTpibG9jaztmb250LXNpemU6MTJweDtmb250LXdlaWdodDo3MDA7Y29sb3I6IzIyM2E2MzttYXJnaW46MCAwIDE0cHh9Ci5tb25pdG9yLXBhbmVsIGZvcm0+bGFiZWwgaW5wdXQsLm1vbml0b3ItcGFuZWwgZm9ybT5sYWJlbCB0ZXh0YXJlYXtkaXNwbGF5OmJsb2NrO3dpZHRoOjEwMCU7bWluLXdpZHRoOjA7bWFyZ2luLXRvcDo3cHg7Ym9yZGVyOjFweCBzb2xpZCAjZDdlMmYzO2JvcmRlci1yYWRpdXM6OXB4O2JhY2tncm91bmQ6I2ZiZmRmZjtjb2xvcjojMTQyZDU0O3BhZGRpbmc6MTFweCAxMnB4O2ZvbnQ6aW5oZXJpdDtmb250LXNpemU6MTNweH0KLm1vbml0b3ItcGFuZWwgZm9ybT5sYWJlbCBpbnB1dDpmb2N1cywubW9uaXRvci1wYW5lbCBmb3JtPmxhYmVsIHRleHRhcmVhOmZvY3Vze291dGxpbmU6MnB4IHNvbGlkICNhN2M3ZmY7Ym9yZGVyLWNvbG9yOiM0Mzg5ZmF9Ci5tb25pdG9yLXBhbmVsIC5yZGFwLWNvbnRyb2xze2Rpc3BsYXk6YmxvY2s7bWFyZ2luOi0zcHggMCAxN3B4fQoubW9uaXRvci1wYW5lbCAjcmRhcC1sb29rdXAsLm1vbml0b3ItcGFuZWwgLmFjdGlvbnMgYnV0dG9ue2JvcmRlcjowO2JvcmRlci1yYWRpdXM6OXB4O2JhY2tncm91bmQ6IzE1NWNkZTtjb2xvcjojZmZmO3BhZGRpbmc6MTJweCAxM3B4O2ZvbnQtc2l6ZToxMnB4O2ZvbnQtd2VpZ2h0OjgwMDtjdXJzb3I6cG9pbnRlcn0KLm1vbml0b3ItcGFuZWwgI3JkYXAtbG9va3Vwe2Rpc3BsYXk6YmxvY2s7d2lkdGg6MTAwJX0KLm1vbml0b3ItcGFuZWwgI3JkYXAtbG9va3VwOmhvdmVyLC5tb25pdG9yLXBhbmVsIC5hY3Rpb25zIGJ1dHRvbjpob3ZlcntiYWNrZ3JvdW5kOiMwYjQ2YjN9Ci5tb25pdG9yLXBhbmVsICNyZGFwLXN0YXR1c3tkaXNwbGF5OmJsb2NrO21hcmdpbi10b3A6OXB4O2NvbG9yOiM1YTZmOGU7Zm9udC1zaXplOjEycHg7bGluZS1oZWlnaHQ6MS41fQoubW9uaXRvci1wYW5lbCAuYWN0aW9uc3tkaXNwbGF5OmZsZXg7YWxpZ24taXRlbXM6Y2VudGVyO2dhcDoxNHB4fQoubW9uaXRvci1wYW5lbCBkZXRhaWxze21heC13aWR0aDoxMDAlO292ZXJmbG93OmhpZGRlbjttYXJnaW4tdG9wOjEwcHh9Ci5tb25pdG9yLXBhbmVsIGRldGFpbHMgc3VtbWFyeXtmb250LXNpemU6MTJweDtjdXJzb3I6cG9pbnRlcjtjb2xvcjojMjQ1MThmfQoubW9uaXRvci1wYW5lbCBkZXRhaWxzIHByZXt3aGl0ZS1zcGFjZTpwcmUtd3JhcDtvdmVyZmxvdy13cmFwOmFueXdoZXJlO3dvcmQtYnJlYWs6YnJlYWstd29yZDttYXgtaGVpZ2h0OjMyMHB4O292ZXJmbG93OmF1dG99Ci5tb25pdG9yLXBhbmVsIC5oZWFkaW5ne2Rpc3BsYXk6ZmxleDthbGlnbi1pdGVtczpjZW50ZXI7anVzdGlmeS1jb250ZW50OnNwYWNlLWJldHdlZW59Ci5tb25pdG9yLXBhbmVsIC50YWJsZXdyYXB7bWF4LXdpZHRoOjEwMCU7b3ZlcmZsb3cteDphdXRvO2JvcmRlcjoxcHggc29saWQgI2U0ZWFmNDtib3JkZXItcmFkaXVzOjEwcHh9Ci5tb25pdG9yLXBhbmVsIHRhYmxle2JvcmRlci1jb2xsYXBzZTpjb2xsYXBzZTt3aWR0aDoxMDAlO21pbi13aWR0aDo2ODBweDtmb250LXNpemU6MTJweH0KLm1vbml0b3ItcGFuZWwgdGh7YmFja2dyb3VuZDojZjJmNmZkO3RleHQtdHJhbnNmb3JtOnVwcGVyY2FzZTtmb250LXNpemU6MTBweDtsZXR0ZXItc3BhY2luZzouMzVweDtjb2xvcjojNmI4MGEyO3RleHQtYWxpZ246bGVmdDtwYWRkaW5nOjE0cHggMTJweH0KLm1vbml0b3ItcGFuZWwgdGR7cGFkZGluZzoxM3B4IDEycHg7Ym9yZGVyLXRvcDoxcHggc29saWQgI2VkZjFmODt2ZXJ0aWNhbC1hbGlnbjptaWRkbGV9Ci5tb25pdG9yLXBhbmVsIHRkIHN0cm9uZ3tjb2xvcjojMTQyZjYxfQoubW9uaXRvci1wYW5lbCB0ZCBzbWFsbHtkaXNwbGF5OmJsb2NrO2NvbG9yOiM3ZDhiYTU7bWFyZ2luLXRvcDozcHh9Ci5tb25pdG9yLXBhbmVsIHRib2R5IHRyOmhvdmVye2JhY2tncm91bmQ6I2Y4ZmJmZn0KLm1vbml0b3ItcGFuZWwgLnBpbGx7ZGlzcGxheTppbmxpbmUtYmxvY2s7cGFkZGluZzo1cHggOXB4O2JvcmRlci1yYWRpdXM6OTk5cHg7Zm9udC1zaXplOjExcHg7Zm9udC13ZWlnaHQ6NzUwO3doaXRlLXNwYWNlOm5vd3JhcH0KLm1vbml0b3ItcGFuZWwgLnBpbGwuZ29vZHtjb2xvcjojMTQ3YjQ0O2JhY2tncm91bmQ6I2U3ZjhlZH0KLm1vbml0b3ItcGFuZWwgLnBpbGwud2Fybntjb2xvcjojOGI1OTAwO2JhY2tncm91bmQ6I2ZmZjNkNn0KLm1vbml0b3ItcGFuZWwgLnBpbGwuYmFke2NvbG9yOiNiNTJjMzc7YmFja2dyb3VuZDojZmZlYmVlfQoubW9uaXRvci1wYW5lbCAuY2VsbGFjdGlvbnN7d2hpdGUtc3BhY2U6bm93cmFwfQoubW9uaXRvci1wYW5lbCAuY2VsbGFjdGlvbnMgYXtmb250LXdlaWdodDo4MDB9Ci5tb25pdG9yLXBhbmVsIC5jZWxsYWN0aW9ucyBmb3Jte2Rpc3BsYXk6aW5saW5lO21hcmdpbi1sZWZ0OjlweH0KLm1vbml0b3ItcGFuZWwgLmRlbGV0ZXtib3JkZXI6MDtiYWNrZ3JvdW5kOnRyYW5zcGFyZW50O2NvbG9yOiNjNDQyNTA7Y3Vyc29yOnBvaW50ZXI7Zm9udC1zaXplOjEycHh9Ci5tb25pdG9yLXBhbmVsIC5lbXB0eXt0ZXh0LWFsaWduOmNlbnRlcjtjb2xvcjojODU5NGFkO3BhZGRpbmc6MzVweH0KLm1vbml0b3ItbWFpbj4uYWxlcnR7cGFkZGluZzoxM3B4IDE3cHg7Ym9yZGVyLXJhZGl1czo5cHg7bWFyZ2luLWJvdHRvbToxNXB4fQoubW9uaXRvci1tYWluPi5hbGVydC5lcnJvcntiYWNrZ3JvdW5kOiNmZmViZWQ7Y29sb3I6I2E1MmQ0MH0KLm1vbml0b3ItbWFpbj4uYWxlcnQuc3VjY2Vzc3tiYWNrZ3JvdW5kOiNlNWY4ZWM7Y29sb3I6IzE4NzI0NH0KLm1vbml0b3ItbWFpbj5mb290ZXJ7Zm9udC1zaXplOjExcHg7Y29sb3I6IzhiOWRiNzttYXJnaW46MjJweCAwIDB9CkBtZWRpYShtYXgtd2lkdGg6MTIwMHB4KXsubW9uaXRvci1sYXlvdXR7Z3JpZC10ZW1wbGF0ZS1jb2x1bW5zOjFmcn0ubW9uaXRvci1wYW5lbC53aWRle2dyaWQtY29sdW1uOjF9fQpAbWVkaWEobWF4LXdpZHRoOjg1MHB4KXsuc2lkZWJhcntwb3NpdGlvbjpyZWxhdGl2ZTt3aWR0aDphdXRvO2hlaWdodDphdXRvO3BhZGRpbmc6MTVweH0uc2lkZWJhciAubmF2e2ZsZXgtZGlyZWN0aW9uOnJvdztvdmVyZmxvdy14OmF1dG99LnNpZGViYXIgLm5hdiBhe2ZsZXgtc2hyaW5rOjB9LnRvcCwubWFpbnttYXJnaW4tbGVmdDowfS50b3B7cGFkZGluZzowIDE4cHh9Lm1haW57cGFkZGluZzoxOHB4fS5tb25pdG9yLWludHJve3BhZGRpbmc6MjRweDtmbGV4LWRpcmVjdGlvbjpjb2x1bW47YWxpZ24taXRlbXM6ZmxleC1zdGFydH0ubW9uaXRvci1zdGF0c3tncmlkLXRlbXBsYXRlLWNvbHVtbnM6MWZyfX0K', true);
 exit;
}

// Read-only RDAP lookup. Never registers, renews or changes a domain.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'rdap_lookup') {
 header('Content-Type: application/json; charset=utf-8');
 $respond = static function(array $body, int $status=200): never { http_response_code($status); echo json_encode($body,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit; };
 try {
  if (!function_exists('verify_csrf') || !verify_csrf($_POST['csrf'] ?? '')) throw new RuntimeException('Η συνεδρία έληξε. Ανανέωσε τη σελίδα.');
  $domain=strtolower(trim((string)($_POST['domain_name']??'')));
  if(strlen($domain)>253 || !preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D',$domain)) throw new RuntimeException('Συμπλήρωσε έγκυρο domain με λατινικούς χαρακτήρες.');
  if(!function_exists('curl_init')) throw new RuntimeException('Η επέκταση cURL δεν είναι διαθέσιμη στον server.');
  // Greek domains: IPHOST WHOIS returns JSON with an HTML WHOIS body.
  // This endpoint is informational only; no registration/renewal action.
  if (true) { // IPHOST WHOIS lookup for all TLDs
   require_once __DIR__.'/../includes/iphost-domain.php';
   $token=wn_iphost_token($pdo);
   if($token==='') throw new RuntimeException('Δεν έχει ρυθμιστεί IPHOST API token.');
   $ch=curl_init('https://api.portal.iphost.net/domain/whois');
   $opts=[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode(['domain'=>$domain],JSON_THROW_ON_ERROR),CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>20,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Accept: application/json','Content-Type: application/json'],CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2];
   if(defined('CURLOPT_PROTOCOLS_STR'))$opts[CURLOPT_PROTOCOLS_STR]='https';
   elseif(defined('CURLOPT_PROTOCOLS'))$opts[CURLOPT_PROTOCOLS]=CURLPROTO_HTTPS;
   curl_setopt_array($ch,$opts);
   $raw=curl_exec($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
   if(!is_string($raw))throw new RuntimeException('Αδυναμία σύνδεσης με το IPHOST WHOIS.');
   if(strlen($raw)>1048576)throw new RuntimeException('Υπερβολικά μεγάλη απάντηση IPHOST WHOIS.');
   if($http===401||$http===403)throw new RuntimeException('Η IPHOST απέρριψε την αυθεντικοποίηση WHOIS (HTTP '.$http.').');
   if($http!==200)$respond(['ok'=>false,'message'=>'Η υπηρεσία IPHOST WHOIS επέστρεψε HTTP '.$http.'.','raw_response'=>mb_substr($raw,0,30000,'UTF-8')],422);
   $data=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
   if(!is_array($data)||($data['success']??null)!==true||!is_string($data['whois']??null))$respond(['ok'=>false,'message'=>'Η IPHOST δεν επέστρεψε έγκυρα στοιχεία WHOIS.','raw_response'=>mb_substr($raw,0,30000,'UTF-8')],422);
   $whois=$data['whois'];
   // Administrator-only WHOIS response inspection (read-only). The returned
   // body is capped and never includes request headers or API credentials.
   $debugResponse=mb_substr($raw,0,30000,'UTF-8');

   // Normalize both registry HTML and IPHOST <pre> key:value formats.
   $whois=preg_replace('~<head\b[^>]*>.*?</head\s*>~is','',$whois);
   $whois=preg_replace('~<\s*br\s*/?\s*>~i',"\n",$whois);
   $whois=preg_replace('~</(?:p|div|tr|li)\s*>~i',"\n",$whois);
   $plain=html_entity_decode(strip_tags($whois),ENT_QUOTES|ENT_HTML5,'UTF-8');
   $plain=str_replace(['\r\n','\n','\r',"\r\n","\r"],"\n",$plain);
   // Some IPHOST records are a single concatenated <pre> string with \n
   // delimiters; others contain genuine newline characters.
   $plain=preg_replace('/(?<![A-Za-z])(?=(?:handle|protocol|status|bundles|nameservers|secureDNS|createDate|updateDate|expireDate|registrar|domainName|Domain Name|Expiration Date|Creation Date)\s*:)/i',"\n",$plain);
   $field=static function(string $key)use($plain):string {
    return preg_match('/^\s*'.preg_quote($key,'/').'\s*:\s*([^\r\n]*)/mi',$plain,$m)?trim($m[1]):'';
   };
   $returnedDomain=strtolower(rtrim($field('Domain Name')?:$field('domainName'),'.'));
   $identityKnown=$returnedDomain!=='';
   if($identityKnown && $returnedDomain!==$domain)
    $respond(['ok'=>false,'message'=>'Το WHOIS επέστρεψε διαφορετικό domain ('.$returnedDomain.').','raw_response'=>$debugResponse],422);
   // Some .gr WHOIS responses omit domainName entirely. Such data is shown
   // as unverified and requires explicit administrator confirmation.
   $registrar=mb_substr($field('Registrar'),0,160);
   $parseDate=static function(string $value):string {
    $value=trim($value);
    if(preg_match('/^(\d{2})-(\d{2})-(\d{4})$/D',$value,$m))$iso=$m[3].'-'.$m[2].'-'.$m[1];
    elseif(preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?)?$/D',$value,$m))$iso=$m[1].'-'.$m[2].'-'.$m[3];
    else return '';
    $dt=DateTimeImmutable::createFromFormat('!Y-m-d',$iso);
    return $dt && $dt->format('Y-m-d')===$iso?$iso:'';
   };
   $expiry=$parseDate($field('Registry Expiry Date')?:$field('Registrar Registration Expiration Date')?:$field('Expiration Date')?:$field('expireDate'));
   $created=$parseDate($field('Creation Date')?:$field('createDate'));
   if($registrar==='' && $expiry==='')throw new RuntimeException('Η IPHOST δεν επέστρεψε registrar ή ημερομηνία λήξης.');
   $respond(['ok'=>true,'domain'=>$domain,'registrar'=>$registrar,'expires_on'=>$expiry,'created_on'=>$created,'source'=>'IPHOST WHOIS','partial'=>($registrar===''||$expiry===''),'verified_domain'=>$identityKnown,'raw_response'=>$debugResponse]);
  }
  // rdap.org provides bootstrap routing to registry RDAP services; the public
  // registry may not publish registrar or expiration for every TLD.
  $url='https://rdap.org/domain/'.rawurlencode($domain);
  $ch=curl_init($url);
  $opts=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>13,CURLOPT_FOLLOWLOCATION=>true,CURLOPT_MAXREDIRS=>3,CURLOPT_USERAGENT=>'WebNexus-DomainMonitor/2.0 (read-only RDAP)',CURLOPT_HTTPHEADER=>['Accept: application/rdap+json, application/json'],CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2];
  if(defined('CURLOPT_PROTOCOLS_STR')) $opts[CURLOPT_PROTOCOLS_STR]='https';
  elseif(defined('CURLOPT_PROTOCOLS')) $opts[CURLOPT_PROTOCOLS]=CURLPROTO_HTTPS;
  if(defined('CURLOPT_REDIR_PROTOCOLS_STR')) $opts[CURLOPT_REDIR_PROTOCOLS_STR]='https';
  elseif(defined('CURLOPT_REDIR_PROTOCOLS')) $opts[CURLOPT_REDIR_PROTOCOLS]=CURLPROTO_HTTPS;
  curl_setopt_array($ch,$opts);
  $raw=curl_exec($ch); $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); $err=curl_error($ch); curl_close($ch);
  if($raw===false || $http<200 || $http>=300) throw new RuntimeException('Δεν ήταν δυνατή η ανάκτηση RDAP για αυτό το domain (HTTP '.($http?:'—').').'.($err?' '.$err:''));
  if(strlen($raw)>1024*1024) throw new RuntimeException('Η απάντηση RDAP είναι υπερβολικά μεγάλη.');
  $data=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
  if(!is_array($data) || (!isset($data['ldhName']) && !isset($data['unicodeName']) && !isset($data['objectClassName']))) throw new RuntimeException('Η υπηρεσία δεν επέστρεψε αναγνωρίσιμα στοιχεία domain.');
  $registrar='';
  foreach(($data['entities']??[]) as $entity){
   if(!is_array($entity) || !in_array('registrar',$entity['roles']??[],true)) continue;
   foreach(($entity['vcardArray'][1]??[]) as $entry){if(is_array($entry) && ($entry[0]??'')==='fn' && is_string($entry[3]??null)){$registrar=trim($entry[3]);break;}}
   if(!$registrar && is_string($entity['handle']??null)) $registrar=trim($entity['handle']);
   if($registrar) break;
  }
  $expiry='';$created='';
  foreach(($data['events']??[]) as $event){
   if(!is_array($event))continue;
   $kind=strtolower((string)($event['eventAction']??'')); $date=(string)($event['eventDate']??'');
   if(!preg_match('/^\d{4}-\d{2}-\d{2}/',$date))continue;
   $date=substr($date,0,10);
   $dt=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
   if(!$dt || $dt->format('Y-m-d')!==$date)continue;
   if(in_array($kind,['expiration','expiry','registration expiration'],true))$expiry=$date;
   if(in_array($kind,['registration','created'],true))$created=$date;
  }
  $respond(['ok'=>true,'domain'=>$domain,'registrar'=>mb_substr($registrar,0,160),'expires_on'=>$expiry,'created_on'=>$created,'source'=>'RDAP','partial'=>($registrar===''||$expiry==='')]);
 } catch(Throwable $e){$respond(['ok'=>false,'message'=>$e->getMessage()],422);}
}

$h=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$error=''; $message='';
try { $pdo->query('SELECT id FROM wn_monitored_domains LIMIT 1'); }
catch(Throwable $e) { http_response_code(503); exit('Domain Monitoring: λείπει ο πίνακας. Εκτέλεσε πρώτα το migrations/wn_monitored_domains.sql στο phpMyAdmin.'); }
if ($_SERVER['REQUEST_METHOD']==='POST') {
 try {
  if(!function_exists('verify_csrf') || !verify_csrf($_POST['csrf']??'')) throw new RuntimeException('Η συνεδρία έληξε. Ανανέωσε τη σελίδα.');
  $action=(string)($_POST['action']??'');
  $id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT);
  if($action==='delete') {
   if(!$id || $id<1) throw new RuntimeException('Μη έγκυρη εγγραφή.');
   $q=$pdo->prepare('DELETE FROM wn_monitored_domains WHERE id=?');$q->execute([$id]);
   $message='Το domain αφαιρέθηκε από την παρακολούθηση.';
  } elseif($action==='save') {
   $domain=strtolower(trim((string)($_POST['domain_name']??'')));
   $registrar=trim((string)($_POST['registrar']??''));
   $expiry=trim((string)($_POST['expires_on']??''));
   $notes=trim((string)($_POST['notes']??''));
   if(strlen($domain)>253 || !preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D',$domain)) throw new RuntimeException('Συμπλήρωσε έγκυρο domain με λατινικούς χαρακτήρες (π.χ. example.gr).');
   if($registrar==='' || mb_strlen($registrar)>160) throw new RuntimeException('Συμπλήρωσε registrar (έως 160 χαρακτήρες).');
   $dt=DateTimeImmutable::createFromFormat('!Y-m-d',$expiry);
   if(!$dt || $dt->format('Y-m-d')!==$expiry) throw new RuntimeException('Συμπλήρωσε έγκυρη ημερομηνία λήξης.');
   if(mb_strlen($notes)>5000) throw new RuntimeException('Οι σημειώσεις είναι πολύ μεγάλες.');
   if($id && $id>0) {
    $q=$pdo->prepare('UPDATE wn_monitored_domains SET domain_name=?,registrar=?,expires_on=?,notes=? WHERE id=?');
    $q->execute([$domain,$registrar,$expiry,$notes,$id]);
   } else {
    $q=$pdo->prepare('INSERT INTO wn_monitored_domains (domain_name,registrar,expires_on,notes) VALUES (?,?,?,?)');
    $q->execute([$domain,$registrar,$expiry,$notes]);
   }
   $message='Το domain αποθηκεύτηκε.';
  } else throw new RuntimeException('Μη έγκυρη ενέργεια.');
 } catch(PDOException $e) { $error=$e->getCode()==='23000'?'Το domain υπάρχει ήδη.':'Η αποθήκευση απέτυχε. Ελέγξτε τα δεδομένα.'; }
   catch(Throwable $e) { $error=$e->getMessage(); }
}
$edit=null;
if(isset($_GET['edit'])) { $id=filter_var($_GET['edit'],FILTER_VALIDATE_INT);if($id){$q=$pdo->prepare('SELECT * FROM wn_monitored_domains WHERE id=?');$q->execute([$id]);$edit=$q->fetch()?:null;} }
$rows=$pdo->query('SELECT *, DATEDIFF(expires_on,CURDATE()) AS days_left FROM wn_monitored_domains ORDER BY expires_on ASC,domain_name ASC')->fetchAll();
$total=count($rows);$expired=0;$soon=0;
foreach($rows as $r){if((int)$r['days_left']<0)$expired++;elseif((int)$r['days_left']<=30)$soon++;}
?><?php
$nav=[
 ['⌂','Επισκόπηση','/admin/'],['♙','Πελάτες','/admin/customers.php'],['▣','Παραγγελίες','/admin/orders.php'],['◉','Πληρωμές','/admin/payments.php'],['▤','Τιμολόγηση','/admin/invoicing.php'],['◎','Domains','/admin/domain-pricing.php'],['▤','Υπηρεσίες','/admin/hosting-packages.php'],['▥','Οικονομικά','/admin/financial-overview.php'],['◷','Ανανεώσεις','/admin/renewals.php'],['♧','HPF Club Sites','/admin/hpf-clubs.php'],['♧','Πάροχοι','/admin/providers.php'],['⚙','Ρυθμίσεις πληρωμών','/admin/payment-settings.php'],['♢','Ειδοποιήσεις','/admin/notifications.php'],['✚','Υγεία συστήματος','/admin/system-health.php'],['⚑','Beta Control','/admin/beta-control.php']
];
$monitorNav=$nav;
array_splice($monitorNav,6,0,[['◉','Domain Monitoring','/admin/domain-monitor.php']]);
?>
<!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Domain Monitoring | WebNexus Admin</title>
<link rel="stylesheet" href="/admin/domain-monitor.php?wn_style=1&amp;v=12"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body class="wn-monitor-premium">
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>

<aside class="sidebar"><div class="logo">Web<span>Nexus</span></div><div class="logo-sub">ADMINISTRATION PORTAL</div><nav class="nav" aria-label="Μενού διαχείρισης">
<?php foreach($monitorNav as $item): ?><a href="<?= $h($item[2]) ?>" class="<?= $item[2]==='/admin/domain-monitor.php'?'active':'' ?>"><span class="ico"><?= $h($item[0]) ?></span><?= $h($item[1]) ?></a><?php endforeach; ?></nav></aside>
<header class="top"><strong>WebNexus · Διαχείριση</strong><div><a href="/admin/">Αρχική</a><a href="/admin/domain-pricing.php">Domain Pricing</a></div></header>
<div class="main">
<main class="monitor-main"><div class="monitor-intro"><div><div class="monitor-eyebrow">WEBNEXUS / DOMAIN MONITORING</div><h1>Παρακολούθηση Domains</h1><p>Registrar, ημερομηνία λήξης και ανανεώσεις — ανεξάρτητα από πάροχο.</p></div><div class="monitor-tag">IPHOST WHOIS / RDAP + επιβεβαίωση</div></div>
<div class="monitor-stats"><div><span>Σύνολο domains</span><strong><?= $total ?></strong></div><div><span>Λήγουν σε 30 ημέρες</span><strong><?= $soon ?></strong></div><div><span>Έχουν λήξει</span><strong><?= $expired ?></strong></div></div>
<?php if($error): ?><div class="alert error"><?= $h($error) ?></div><?php endif; ?><?php if($message): ?><div class="alert success"><?= $h($message) ?></div><?php endif; ?>
<div class="monitor-layout"><section class="monitor-panel"><h2><?= $edit?'Επεξεργασία domain':'Προσθήκη domain' ?></h2><p class="hint">Η καταχώριση δεν πραγματοποιεί αγορά, ανανέωση ή αλλαγή DNS.</p><form method="post"><input type="hidden" name="csrf" value="<?= $h(csrf()) ?>"><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= $h($edit['id']??'') ?>"><label>Domain<input required name="domain_name" placeholder="example.gr" maxlength="253" value="<?= $h($edit['domain_name']??'') ?>"></label><div class="rdap-controls"><button type="button" id="rdap-lookup">Αυτόματη αναζήτηση WHOIS / RDAP</button><span id="rdap-status" role="status" aria-live="polite"></span><details id="whois-debug" style="display:none; margin-top:12px"><summary>Πραγματική απάντηση IPHOST WHOIS (JSON)</summary><pre id="whois-debug-raw" style="white-space:pre-wrap;white-space:pre-wrap;word-break:break-word;max-width:100%;overflow-wrap:anywhere;max-height:360px;overflow:auto;background:#f3f6fa;padding:12px;border-radius:8px;font-size:12px"></pre></details></div><label>Registrar<input required name="registrar" maxlength="160" placeholder="π.χ. IPHOST, Pointer, GoDaddy" value="<?= $h($edit['registrar']??'') ?>"></label><label>Ημερομηνία λήξης<input required type="date" name="expires_on" value="<?= $h($edit['expires_on']??'') ?>"></label><label>Σημειώσεις (προαιρετικά)<textarea name="notes" rows="3" maxlength="5000" placeholder="Στοιχεία ανανέωσης, λογαριασμός registrar κ.λπ."><?= $h($edit['notes']??'') ?></textarea></label><div class="actions"><button type="submit">Αποθήκευση domain</button><?php if($edit): ?><a href="/admin/domain-monitor.php">Ακύρωση</a><?php endif; ?></div></form></section>
<section class="monitor-panel wide"><div class="heading"><div><h2>Τα domains μου</h2><p class="hint">Ταξινόμηση με βάση την ημερομηνία λήξης.</p></div></div><div class="tablewrap"><table><thead><tr><th>Domain</th><th>Registrar</th><th>Λήξη</th><th>Κατάσταση</th><th>Ενέργειες</th></tr></thead><tbody><?php foreach($rows as $r): $d=(int)$r['days_left'];$class=$d<0?'bad':($d<=30?'warn':'good');$label=$d<0?'Έληξε πριν '.abs($d).' ημέρες':($d===0?'Λήγει σήμερα':($d<=30?'Σε '.$d.' ημέρες':'Ενεργό · '.$d.' ημέρες')); ?><tr><td><strong><?= $h($r['domain_name']) ?></strong><?php if($r['notes']): ?><small title="<?= $h($r['notes']) ?>"><?= $h(mb_strimwidth($r['notes'],0,75,'…')) ?></small><?php endif; ?></td><td><?= $h($r['registrar']) ?></td><td><?= $h(date('d/m/Y',strtotime($r['expires_on']))) ?></td><td><span class="pill <?= $class ?>"><?= $h($label) ?></span></td><td class="cellactions"><a href="?edit=<?= (int)$r['id'] ?>">Επεξεργασία</a><form method="post"><input type="hidden" name="csrf" value="<?= $h(csrf()) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="delete" type="submit">Αφαίρεση</button></form></td></tr><?php endforeach; ?><?php if(!$rows): ?><tr><td colspan="5" class="empty">Δεν έχουν καταχωριστεί domains ακόμη.</td></tr><?php endif; ?></tbody></table></div></section></div><footer>Τα στοιχεία WHOIS / RDAP είναι πληροφοριακά και απαιτούν επιβεβαίωση πριν την αποθήκευση. Δεν εκτελείται αυτόματη ανανέωση ή αγορά.</footer></main></div><script src="/assets/js/wn-domain-monitor-rdap.js?v=9" defer></script></body></html>

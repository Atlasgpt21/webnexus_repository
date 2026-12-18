WebNexus Portal - Revolut Sandbox Stage 6

Changes:
1. revolut-sandbox-status.php: one automatic verification when page loads; manual retry remains. Does NOT create a new charge/order. Still requires authenticated customer and server-side provider verification.
2. api/v1/payments/revolut-confirm-sandbox.php: verify committed database state before returning success on a new settlement.
3. diagnostics/ORDER_14_READ_ONLY.sql: safe read-only queries to establish whether admin and customer views use consistent records and why pending payments exist.

IMPORTANT: No code change can prove why an already-installed remote Portal shows conflicting statuses without querying its actual database and verifying deployment/cache. The existing API uses a single transaction to insert payment, mark order paid, and mark attempt verified. Do not manually mark order #14 paid or delete payments.

Deployment: Backup the current Portal and database first. Upload changed PHP files preserving paths. diagnostics/ is documentation only; preferably do not upload diagnostics/ to public webroot. Never upload configuration secrets. Do not modify order #5. Pointer/WHM provisioning remains disabled by these changes.

Test: open /revolut-sandbox-status.php?order_id=14 as the order owner, then refresh both /customer-dashboard.php and /admin/orders.php. If discrepancy persists, execute read-only SQL in phpMyAdmin and inspect results before further changes.

Limitations: This is automatic verification on visiting the status page, not a full Revolut webhook integration or automatic redirect from Revolut hosted checkout. No provider end-to-end tests were possible in the local archive.

-- READ ONLY: execute in the SAME database configured for the Portal. No writes.
SELECT DATABASE() AS active_database;
SELECT id,user_id,status,payment_status,provisioning_status,total,currency FROM orders WHERE id IN (5,14) ORDER BY id;
SELECT id,order_id,user_id,gateway,gateway_reference,amount,currency,status,mode,created_at,paid_at FROM payments WHERE order_id IN (5,14) ORDER BY order_id,id;
SELECT id,webnexus_order_id,attempt_reference,provider_order_id,amount_minor,currency,state,verified_at FROM wn_revolut_sandbox_payment_attempts WHERE webnexus_order_id=14 ORDER BY id;
SELECT order_id,gateway,status,COUNT(*) AS rows_count FROM payments WHERE order_id IN (5,14) GROUP BY order_id,gateway,status ORDER BY order_id,gateway,status;
SELECT p.order_id,COUNT(*) AS pending_count FROM payments p JOIN orders o ON o.id=p.order_id WHERE o.user_id=(SELECT user_id FROM orders WHERE id=14) AND p.status='pending' GROUP BY p.order_id ORDER BY pending_count DESC;

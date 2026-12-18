ALTER TABLE payments ADD COLUMN IF NOT EXISTS reconciliation_status VARCHAR(30) NOT NULL DEFAULT 'unreconciled' AFTER status;
ALTER TABLE payments ADD COLUMN IF NOT EXISTS reconciled_at DATETIME NULL AFTER paid_at;
ALTER TABLE payments ADD COLUMN IF NOT EXISTS notes VARCHAR(500) NULL AFTER reconciled_at;
UPDATE payments p JOIN invoices i ON i.order_id=p.order_id SET p.invoice_id=i.id WHERE p.invoice_id IS NULL;

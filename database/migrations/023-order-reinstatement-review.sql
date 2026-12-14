-- 023: a cancelled order that is reactivated in WooCommerce is flagged for the accountant
-- ('reinstate' adjustments), and cancel cycles get their own adjustment row.
CREATE TABLE IF NOT EXISTS mda_order_adjustments_v23 (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 order_id BIGINT NOT NULL,
 adjustment_type TEXT NOT NULL CHECK (adjustment_type IN ('cancel','refund','reinstate')),
 woo_refund_id BIGINT NOT NULL DEFAULT 0,
 sales_return_id INTEGER,
 status TEXT NOT NULL CHECK (status IN ('applied','skipped','needs_review')),
 message TEXT,
 created_at TEXT NOT NULL,
 UNIQUE (order_id, adjustment_type, woo_refund_id)
);
INSERT INTO mda_order_adjustments_v23 (id,order_id,adjustment_type,woo_refund_id,sales_return_id,status,message,created_at)
 SELECT id,order_id,adjustment_type,woo_refund_id,sales_return_id,status,message,created_at FROM mda_order_adjustments;
DROP TABLE mda_order_adjustments;
ALTER TABLE mda_order_adjustments_v23 RENAME TO mda_order_adjustments;

-- The existing in_transit state now also covers an in-person handover.
ALTER TABLE return_shipments
    ADD COLUMN IF NOT EXISTS handover_jpeg MEDIUMBLOB NULL,
    ADD COLUMN IF NOT EXISTS seller_issue VARCHAR(500) NULL,
    ADD COLUMN IF NOT EXISTS issue_at DATETIME NULL,
    ADD COLUMN IF NOT EXISTS reviewed_by INT UNSIGNED NULL;

-- Restore missing manual returns without confirming receipt or paying anyone.
INSERT INTO return_shipments (dispute_id, transaction_id, status, notes)
SELECT d.dispute_id, d.transaction_id, 'pending', 'Pemulangan tunai menunggu penyerahan barang.'
FROM disputes d JOIN transactions t ON t.transaction_id=d.transaction_id
WHERE d.status='Selesai' AND d.resolution='Memihak Pembeli'
  AND d.settlement_status='queued' AND d.settlement_return_required=1
  AND t.payment_status IN ('paid_cash','paid')
  AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.transaction_id=t.transaction_id AND p.status IN ('completed','refunded'))
  AND NOT EXISTS (SELECT 1 FROM return_shipments r WHERE r.dispute_id=d.dispute_id);

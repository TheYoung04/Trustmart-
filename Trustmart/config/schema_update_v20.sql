-- Closed buyer claims without a financial decision need a human review.
-- Only confirmed amounts enter settlement. No automatic payment or backdating.
CREATE OR REPLACE SQL SECURITY INVOKER VIEW cash_claims_to_review AS
SELECT d.dispute_id,t.transaction_id,t.total_amount,t.item_name,d.resolved_at,
       b.full_name AS buyer_name,s.full_name AS seller_name
FROM disputes d JOIN transactions t ON t.transaction_id=d.transaction_id
JOIN users b ON b.user_id=t.buyer_id JOIN users s ON s.user_id=t.seller_id
WHERE d.status='Selesai' AND d.resolution='Memihak Pembeli' AND d.settlement_status='none'
  AND d.settled_at IS NULL AND d.settlement_refund_amount IS NULL
  AND t.payment_type='cash' AND t.payment_status='paid_cash'
  AND NOT EXISTS (SELECT 1 FROM return_shipments rs WHERE rs.dispute_id=d.dispute_id)
  AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.transaction_id=t.transaction_id AND p.status IN ('completed','refunded'));

-- Keep upheld PTU cancellations in the same three-event cap. They count
-- for quality and evidence only, not as a second seller cancellation.
CREATE OR REPLACE SQL SECURITY INVOKER VIEW tm_seller_events AS
SELECT transaction_id,buyer_id,seller_id,status,cancelled_by,created_at,confirmed_at,completed_at,cancelled_at,
 ROW_NUMBER() OVER (PARTITION BY seller_id,buyer_id
 ORDER BY IF(status='Selesai',completed_at,cancelled_at) DESC,transaction_id DESC) AS event_rank
FROM transactions WHERE (status='Selesai' AND completed_at IS NOT NULL)
 OR (status='Dibatalkan' AND cancelled_at IS NOT NULL AND
    (cancelled_by='seller' OR (cancelled_by='admin' AND EXISTS (
        SELECT 1 FROM disputes d WHERE d.transaction_id=transactions.transaction_id
        AND d.status='Selesai' AND d.resolution='Memihak Pembeli'))));
SET @OLD_SQL_MODE = @@SQL_MODE;
SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';

-- ------------------------------------------------------------
-- Seller profile (TikTok-style pillars)
-- ------------------------------------------------------------
DELIMITER //
CREATE OR REPLACE PROCEDURE recalculate_trust_score(IN p_seller_id INT UNSIGNED)
proc: BEGIN
  DECLARE v_role VARCHAR(20) DEFAULT NULL;
  DECLARE v_is_verified TINYINT DEFAULT 0;

  DECLARE v_90 DATETIME;
  DECLARE v_cutoff DATETIME;
  DECLARE v_win_events INT UNSIGNED DEFAULT 0;
  DECLARE v_window_label VARCHAR(24) DEFAULT '90 hari terkini';

  DECLARE v_completed INT UNSIGNED DEFAULT 0;
  DECLARE v_seller_cancelled INT UNSIGNED DEFAULT 0;
  DECLARE v_fulfilment_metric DECIMAL(8,4) DEFAULT 0;
  DECLARE v_fulfilment_points DECIMAL(8,4) DEFAULT 0;

  DECLARE v_decisions INT UNSIGNED DEFAULT 0;
  DECLARE v_timely_decisions INT UNSIGNED DEFAULT 0;
  DECLARE v_response_metric DECIMAL(8,4) DEFAULT 0;
  DECLARE v_response_points DECIMAL(8,4) DEFAULT 0;
  DECLARE v_response_seconds INT DEFAULT NULL;

  DECLARE v_neg_reviews INT UNSIGNED DEFAULT 0;
  DECLARE v_adverse_disputes INT UNSIGNED DEFAULT 0;
  DECLARE v_defect_rate DECIMAL(10,6) DEFAULT 0;
  DECLARE v_quality_metric DECIMAL(8,4) DEFAULT 0;
  DECLARE v_quality_points DECIMAL(8,4) DEFAULT 0;
  DECLARE v_identity_points DECIMAL(8,4) DEFAULT 0;

  DECLARE v_counterparties INT UNSIGNED DEFAULT 0;
  DECLARE v_evidence_units DECIMAL(8,2) DEFAULT 0;
  DECLARE v_confidence DECIMAL(8,4) DEFAULT 0;
  DECLARE v_confidence_label VARCHAR(20) DEFAULT 'Tiada';
  DECLARE v_raw_score DECIMAL(8,4) DEFAULT 0;
  DECLARE v_score DECIMAL(8,4) DEFAULT 0;
  DECLARE v_level VARCHAR(32) DEFAULT 'Baharu';

  SELECT role, is_verified INTO v_role, v_is_verified
    FROM users WHERE user_id = p_seller_id LIMIT 1;
  IF v_role IS NULL OR v_role <> 'penjual' THEN
    LEAVE proc;
  END IF;

  -- Rolling window: 90 days, or the full record when the window is empty.
  SET v_90 = DATE_SUB(NOW(), INTERVAL 90 DAY);
  SELECT COUNT(*) INTO v_win_events
    FROM tm_seller_events
   WHERE seller_id = p_seller_id
     AND ((status = 'Selesai' AND completed_at >= v_90)
       OR (status = 'Dibatalkan' AND cancelled_by IN ('seller','admin') AND cancelled_at >= v_90));
  SET v_cutoff = IF(v_win_events > 0, v_90, '1970-01-01 00:00:00');
  SET v_window_label = IF(v_win_events > 0, '90 hari terkini', 'semua rekod');

  -- Pillar 1: fulfilment (40). Buyer-confirmed completions vs seller-caused
  -- cancellations; Beta(2,1) prior keeps one trade from looking conclusive.
  SELECT
    COALESCE(SUM(status = 'Selesai'), 0),
    COALESCE(SUM(status = 'Dibatalkan' AND cancelled_by = 'seller'), 0)
    INTO v_completed, v_seller_cancelled
    FROM tm_seller_events
   WHERE event_rank<=3 AND seller_id = p_seller_id
     AND ((status = 'Selesai' AND completed_at >= v_cutoff)
       OR (status = 'Dibatalkan' AND cancelled_by = 'seller' AND cancelled_at >= v_cutoff));
  SET v_fulfilment_metric =
    ((v_completed + 2.0000) / (v_completed + v_seller_cancelled + 3.0000)) * 100;
  SET v_fulfilment_points = 40.0000 * v_fulfilment_metric / 100.0000;

  -- Pillar 2: service (30). Order decisions within 24 hours (campus target).
  SELECT
    COUNT(*),
    COALESCE(SUM(TIMESTAMPDIFF(SECOND, created_at,
      CASE WHEN confirmed_at IS NOT NULL THEN confirmed_at ELSE cancelled_at END
    ) BETWEEN 0 AND 86400), 0),
    AVG(TIMESTAMPDIFF(SECOND, created_at,
      CASE WHEN confirmed_at IS NOT NULL THEN confirmed_at ELSE cancelled_at END
    ))
    INTO v_decisions, v_timely_decisions, v_response_seconds
    FROM tm_service_events
   WHERE event_rank<=3 AND seller_id = p_seller_id
     AND ((confirmed_at IS NOT NULL AND confirmed_at >= v_cutoff)
       OR (status = 'Dibatalkan' AND cancelled_by = 'seller' AND cancelled_at >= v_cutoff));
  SET v_response_metric =
    ((v_timely_decisions + 2.0000) / (v_decisions + 3.0000)) * 100;
  SET v_response_points = 30.0000 * v_response_metric / 100.0000;

  -- Pillar 3: quality & safety (25). Negative reviews (1-2 stars, TikTok's
  -- NRR signal) plus upheld buyer disputes, smoothed; a 25% defect rate
  -- exhausts the pillar.
  SELECT COUNT(*) INTO v_neg_reviews
    FROM reviews rv
    JOIN tm_seller_events tx ON tx.transaction_id = rv.transaction_id
   WHERE tx.event_rank<=3 AND rv.seller_id = p_seller_id
     AND rv.rating <= 2
     AND tx.status = 'Selesai'
     AND tx.completed_at >= v_cutoff
     AND NOT EXISTS (SELECT 1 FROM disputes dx WHERE dx.transaction_id=tx.transaction_id
       AND dx.status='Selesai' AND dx.resolution='Memihak Pembeli');

  SELECT COUNT(DISTINCT d.transaction_id) INTO v_adverse_disputes
    FROM disputes d
    JOIN tm_seller_events t ON t.transaction_id = d.transaction_id
   WHERE event_rank<=3 AND t.seller_id = p_seller_id
     AND d.status = 'Selesai'
     AND d.resolution = 'Memihak Pembeli'
     AND IF(t.status='Dibatalkan',t.cancelled_at,t.completed_at) >= v_cutoff;

  SET v_defect_rate = (v_adverse_disputes + v_neg_reviews + 0.5000)
                    / (v_completed + v_seller_cancelled + 10.0000);
  SET v_quality_metric = 100.0000
    * (1.0000 - LEAST(1.0000, v_defect_rate / 0.2500));
  SET v_quality_points = 25.0000 * v_quality_metric / 100.0000;
  SET v_identity_points = IF(v_is_verified = 1, 5.0000, 0.0000);

  -- Confidence is INFORMATION ONLY in v3 (never multiplies the score).
  -- Evidence still capped at three terminal outcomes per counterparty.
  SELECT COUNT(*), COALESCE(SUM(LEAST(e.event_count, 3)), 0)
    INTO v_counterparties, v_evidence_units
    FROM (
      SELECT buyer_id, COUNT(*) AS event_count
        FROM tm_seller_events
       WHERE event_rank<=3 AND seller_id = p_seller_id
         AND ((status = 'Selesai' AND completed_at >= v_cutoff)
           OR (status = 'Dibatalkan' AND cancelled_by IN ('seller','admin') AND cancelled_at >= v_cutoff))
       GROUP BY buyer_id
    ) AS e;

  IF v_evidence_units > 0 THEN
    SET v_confidence = LEAST(100.0000,
      100.0000 * LN(1.0000 + v_evidence_units) / LN(11.0000));
  ELSE
    SET v_confidence = 0.0000;
  END IF;

  SET v_raw_score = v_fulfilment_points + v_response_points
                  + v_quality_points + v_identity_points;
  -- No confidence discount in v3, but zero evidence still stores 0 so
  -- brand-new accounts never look trusted on legacy surfaces.
  SET v_score = IF(v_evidence_units = 0, 0.0000,
                   GREATEST(0, LEAST(100, v_raw_score)));

  SET v_confidence_label = CASE
    WHEN v_confidence = 0 THEN 'Tiada'
    WHEN v_confidence < 40 THEN 'Rendah'
    WHEN v_confidence < 80 THEN 'Sederhana'
    ELSE 'Tinggi'
  END;
  SET v_level = CASE
    WHEN v_evidence_units = 0 THEN 'Baharu'
    WHEN v_confidence < 40 THEN 'Awal'
    WHEN v_score < 50 THEN 'Membina'
    WHEN v_score < 70 THEN 'Sederhana'
    WHEN v_score < 85 THEN 'Dipercayai'
    ELSE 'Sangat Dipercayai'
  END;

  INSERT INTO trust_profiles (
    user_id, profile_role, score, raw_score, confidence,
    confidence_label, trust_level, evidence_units,
    distinct_counterparties, completed_transactions, formula_version
  ) VALUES (
    p_seller_id, 'penjual', ROUND(v_score,2), ROUND(v_raw_score,2),
    ROUND(v_confidence,2), v_confidence_label, v_level,
    v_evidence_units, v_counterparties, v_completed, 'TM-TRUST-3.2'
  )
  ON DUPLICATE KEY UPDATE
    score=VALUES(score), raw_score=VALUES(raw_score),
    confidence=VALUES(confidence), confidence_label=VALUES(confidence_label),
    trust_level=VALUES(trust_level), evidence_units=VALUES(evidence_units),
    distinct_counterparties=VALUES(distinct_counterparties),
    completed_transactions=VALUES(completed_transactions),
    formula_version=VALUES(formula_version), calculated_at=CURRENT_TIMESTAMP;

  DELETE FROM trust_score_components
   WHERE user_id=p_seller_id AND profile_role='penjual';
  INSERT INTO trust_score_components
    (user_id, profile_role, component_code, component_label,
     component_order, max_points, metric_value, points, evidence_count, details)
  VALUES
    (p_seller_id,'penjual','fulfilment','Kebolehpercayaan pesanan',1,40,
     ROUND(v_fulfilment_metric,2),ROUND(v_fulfilment_points,2),
     v_completed + v_seller_cancelled,
     CONCAT(v_completed,' selesai; ',v_seller_cancelled,' dibatalkan penjual · ',v_window_label)),
    (p_seller_id,'penjual','service','Respons pantas',2,30,
     ROUND(v_response_metric,2),ROUND(v_response_points,2),v_decisions,
     CONCAT(v_timely_decisions,'/',v_decisions,' keputusan dalam 24 jam · ',v_window_label)),
    (p_seller_id,'penjual','quality','Kualiti & keselamatan',3,25,
     ROUND(v_quality_metric,2),ROUND(v_quality_points,2),
     v_neg_reviews + v_adverse_disputes,
     CONCAT(v_neg_reviews,' ulasan negatif; ',v_adverse_disputes,' aduan memihak pembeli · ',v_window_label)),
    (p_seller_id,'penjual','identity','Pengesahan identiti PTU',4,5,
     IF(v_is_verified=1,100,0),ROUND(v_identity_points,2),v_is_verified,
     IF(v_is_verified=1,'Penjual disahkan PTU','Penjual belum disahkan PTU'));

  UPDATE users
     SET trust_score=ROUND(v_score,2), response_time_avg=v_response_seconds
   WHERE user_id=p_seller_id;
END //
DELIMITER ;
-- Rebuild every profile under v3
-- ------------------------------------------------------------
DROP PROCEDURE IF EXISTS _tm_backfill_v20;
DELIMITER //
CREATE PROCEDURE _tm_backfill_v20()
BEGIN
  DECLARE done INT DEFAULT 0;
  DECLARE v_uid INT UNSIGNED;
  DECLARE v_role VARCHAR(20);
  DECLARE cur CURSOR FOR
    SELECT user_id,role FROM users WHERE role IN ('pembeli','penjual');
  DECLARE CONTINUE HANDLER FOR NOT FOUND SET done=1;
  OPEN cur;
  loop_users: LOOP
    FETCH cur INTO v_uid,v_role;
    IF done THEN LEAVE loop_users; END IF;
    CALL recalculate_buyer_trust_score(v_uid);
    IF v_role='penjual' THEN CALL recalculate_trust_score(v_uid); END IF;
  END LOOP;
  CLOSE cur;
END //
DELIMITER ;
CALL _tm_backfill_v20();
DROP PROCEDURE IF EXISTS _tm_backfill_v20;

SET SQL_MODE = @OLD_SQL_MODE;
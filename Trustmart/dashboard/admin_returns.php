<?php
/**
 * admin_returns.php
 * Admin interface for managing return shipments
 * Handles return verification and refund release
 */

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/payment.php';

refresh_session_user($pdo);
require_role(['pentadbir']);

$user = current_user();

// ── AJAX action router ────────────────────────────────────────
if (isset($_GET['action'])) {
    header('Content-Type: application/json');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') csrf_validate();

    switch ($_GET['action']) {

        case 'reply_photo':
        case 'handover_photo':
            $column = $_GET['action']==='reply_photo' ? 'reply_jpeg' : 'handover_jpeg';
            $stmt = $pdo->prepare("SELECT $column FROM return_shipments WHERE return_id=?");
            $stmt->execute([(int)($_GET['return_id'] ?? 0)]);
            $photo = $stmt->fetchColumn();
            header('Cache-Control: private, no-store');
            if (!$photo) {
                http_response_code(404);
                exit;
            }
            header('Content-Type: image/jpeg');
            header('Content-Disposition: inline; filename="bukti-penyerahan.jpg"');
            echo $photo;
            exit;

        // ── Get all pending returns ───────────────────────────
        case 'get_pending_returns':
            try {
                // L9: a transaction can hold more than one 'completed' payment
                // (e.g. a superseded attempt that still ended completed). Joining
                // payments directly would duplicate every return row. Collapse to
                // the single latest completed payment per transaction via a
                // derived table so one return always yields exactly one row.
                $where = isset($_GET['history'])
                    ? "rs.status IN ('verified','cancelled')"
                    : "rs.status IN ('pending','in_transit','received')";
                $stmt = $pdo->query("
                    SELECT
                        rs.return_id,
                        rs.dispute_id,
                        rs.transaction_id,
                        rs.tracking_number,
                        rs.carrier,
                        rs.status,
                        rs.return_requested_at,
                        rs.shipped_at,
                        rs.received_at,
                        rs.notes, rs.seller_issue, rs.issue_at, rs.verified_at,
                        rs.handover_jpeg IS NOT NULL AS has_photo,
                        d.settlement_status, t.payment_type,
                        d.title AS dispute_reason,
                        t.total_amount,
                        t.item_name AS product_name, rs.issue_decision,rs.issue_resolved_at,rs.issue_resolved_by,
                        rs.buyer_reply,rs.replied_at,rs.reply_jpeg IS NOT NULL AS has_reply_photo,
                        dl.due_at,dl.due_at<NOW() AS overdue,
                        buyer.full_name AS buyer_name,
                        buyer.email AS buyer_email,
                        seller.full_name AS seller_name,
                        pay.payment_id,
                        pay.refund_status,
                        COALESCE(d.settlement_refund_amount,pay.amount,t.total_amount) AS refund_amount
                    FROM return_shipments rs
                    JOIN disputes d ON d.dispute_id = rs.dispute_id
                    JOIN transactions t ON t.transaction_id = rs.transaction_id
                    JOIN return_deadlines dl ON dl.return_id=rs.return_id
                    JOIN users buyer ON buyer.user_id = t.buyer_id
                    JOIN users seller ON seller.user_id = t.seller_id
                    LEFT JOIN (
                        SELECT p2.payment_id, p2.transaction_id, p2.refund_status, p2.amount
                          FROM payments p2
                          JOIN (
                              SELECT transaction_id, MAX(payment_id) AS latest_id
                                FROM payments
                               WHERE status IN ('completed','refunded')
                               GROUP BY transaction_id
                          ) lp ON lp.latest_id = p2.payment_id
                    ) pay ON pay.transaction_id = t.transaction_id
                    WHERE {$where}
                    ORDER BY overdue DESC,rs.return_requested_at DESC
                ");

                echo json_encode([
                    'success' => true,
                    'returns' => $stmt->fetchAll(PDO::FETCH_ASSOC)
                ]);
            } catch (PDOException $e) {
                error_log('[get_pending_returns] ' . $e->getMessage());
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Ralat pangkalan data']);
            }
            exit;

        case 'resolve_issue':
        case 'update_return_status':
        case 'waive_return':
            $resolve = $_GET['action']==='resolve_issue';
            $waive = $_GET['action'] === 'waive_return';
            $id = (int)($_POST['return_id'] ?? 0);
            $reason = trim((string)($_POST['reason'] ?? ''));
            if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$id ||
                (($waive || $resolve) ? ($reason === '' || mb_strlen($reason) > 500) : ($_POST['status'] ?? '') !== 'verified')) {
                http_response_code(422);
                exit(json_encode(['success'=>false, 'message'=>'Tindakan tidak sah. Keputusan memerlukan sebab (1–500 aksara).']));
            }
            try {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare("SELECT r.issue_at,r.issue_resolved_at,r.status,r.dispute_id,r.transaction_id,r.shipped_at,r.received_at,
                        d.settlement_status,d.settlement_return_required,t.payment_status
                    FROM return_shipments r
                    JOIN disputes d ON d.dispute_id=r.dispute_id AND d.transaction_id=r.transaction_id
                    JOIN transactions t ON t.transaction_id=r.transaction_id
                    WHERE r.return_id=? FOR UPDATE");
                $stmt->execute([$id]);
                $row = $stmt->fetch();
                if (!$row || $row['settlement_status'] !== 'queued' || !$row['settlement_return_required']
                    || !in_array($row['status'], ['pending','in_transit','received'], true)) {
                    throw new DomainException('Rekod pemulangan tidak tersedia atau telah disemak.');
                }
                $open = $row['issue_at'] && !$row['issue_resolved_at'];
                if ($resolve) {
                    if (!$open || $row['status'] !== 'in_transit') {
                        throw new DomainException('Tiada isu terbuka.');
                    }
                    $pdo->prepare('UPDATE return_shipments SET issue_decision=?,issue_resolved_by=?,issue_resolved_at=NOW()
                                   WHERE return_id=?')->execute([$reason,$user['user_id'],$id]);
                    $pdo->commit();
                    exit(json_encode(['success'=>true,'message'=>'Keputusan direkod. Menunggu pengesahan penjual.']));
                }
                if ($open) throw new DomainException('Selesaikan siasatan PTU dahulu.');
                if (!$waive && ($row['status'] !== 'received' || !$row['shipped_at'] || !$row['received_at'])) {
                    throw new DomainException('Pengesahan pembeli dan penjual diperlukan dahulu.');
                }
                $stmt = $pdo->prepare("SELECT payment_id,refund_status FROM payments
                    WHERE transaction_id=? AND status='completed' ORDER BY payment_id DESC LIMIT 1 FOR UPDATE");
                $stmt->execute([$row['transaction_id']]);
                $payment = $stmt->fetch();
                if ($payment ? $payment['refund_status'] !== 'pending_return'
                             : !in_array($row['payment_status'], ['paid','paid_cash'], true)) {
                    throw new DomainException('Status bayaran tidak sepadan. Semak rekod bayaran dahulu.');
                }

                $note = $waive ? 'PTU mengecualikan pemulangan: ' . $reason : 'PTU mengesahkan pemulangan.';
                $pdo->prepare("UPDATE return_shipments
                    SET status=?, reviewed_by=?, verified_at=IF(?=1,NULL,NOW()),
                        notes=CONCAT_WS(CHAR(10),notes,CONCAT(NOW(),' ',?))
                    WHERE return_id=?")->execute([$waive ? 'cancelled' : 'verified', $user['user_id'], (int)$waive, $note, $id]);
                if ($waive) {
                    // The manual and online refund gates both consult this flag.
                    $pdo->prepare('UPDATE disputes SET settlement_return_required=0 WHERE dispute_id=?')
                        ->execute([$row['dispute_id']]);
                }
                if ($payment) {
                    $pdo->prepare("UPDATE payments SET refund_status='requested' WHERE payment_id=?")
                        ->execute([$payment['payment_id']]);
                }
                $pdo->commit();
                if (!$payment) {
                    echo json_encode(['success'=>true, 'message'=>'Semakan direkodkan. Serahkan wang kepada pembeli dan sahkan di Pulangan Wang.']);
                    exit;
                }
                $result = process_payment_refund($pdo, $payment['payment_id'], $note, 'admin');
                echo json_encode(['success'=>true, 'warning'=>!$result['success'],
                    'message'=>$result['success'] ? $result['message'] : 'Semakan disimpan. Bayaran balik gagal. Semak Pulangan Wang.']);
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $known = $e instanceof DomainException;
                if (!$known) error_log('[return_review] ' . $e->getMessage());
                http_response_code($known ? 409 : 500);
                echo json_encode(['success'=>false,'message'=>$known ? $e->getMessage() : 'Semak status pulangan sebelum mencuba lagi.']);
            }
            exit;

        default:
            http_response_code(400);
            die(json_encode(['success' => false, 'message' => 'Tindakan tidak diketahui']));
    }
}

// ── This file is now AJAX-only ────────────────────
// The return-management UI has been moved into admin.php as the
// "Pulangan Barang" tab (<div id="tab-barang">), so it shares the
// same sidebar / topbar / styling as every other admin console
// view. Visiting admin_returns.php directly (old bookmark, manual
// navigation) is redirected to that tab. The three AJAX endpoints
// above (get_pending_returns, update_return_status, waive_return)
// remain here and are what the tab fetches.
header('Location: admin.php?tab=barang');
exit;

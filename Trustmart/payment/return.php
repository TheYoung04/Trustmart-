<?php
/**
 * Payment Return Page
 * 
 * User returns here after payment (success or failure)
 */

require_once __DIR__ . '/../config/payment.php';

// A return from ToyyibPay can omit the SameSite=Strict cookie. Starting PHP's
// session now would overwrite the buyer's session with an anonymous one.
// Render a document first so the next navigation starts on TrustMart itself.
// A server-side 302 would still be part of the cross-site redirect chain.
$payment_ref = payment_input('ref', 64, '/^[A-Za-z0-9_\-]+$/');
$status      = payment_input('status', 16, '/^[a-z]+$/');
if ($payment_ref && !isset($_COOKIE[session_name()]) && !isset($_GET['resume'])) {
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header("Content-Security-Policy: default-src 'none'; base-uri 'none'; frame-ancestors 'none'");
    // Only retry once. Expired sessions still go through the normal login guard.
    $next = htmlspecialchars('return.php?' . http_build_query([
        'ref' => $payment_ref, 'status' => $status, 'resume' => 1,
    ]), ENT_QUOTES, 'UTF-8');
    ?>
    <!doctype html>
    <html lang="ms">
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="refresh" content="0;url=<?= $next ?>">
    <title>Status Pembayaran | TrustMart</title>
    <p>Menyemak status pembayaran… <a href="<?= $next ?>">Lihat status pembayaran</a></p>
    </html>
    <?php
    exit;
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth_check.php';

refresh_session_user($pdo);
require_role(['pembeli', 'penjual']);

if (empty($payment_ref)) {
    $_SESSION['error_msg'] = 'Rujukan pembayaran tidak sah';
    header('Location: ../dashboard/buyer.php');
    exit;
}

// Fetch payment details
$stmt = $pdo->prepare("
    SELECT p.*, t.transaction_id, t.buyer_id, t.total_amount,
           t.item_name AS product_name
    FROM payments p
    JOIN transactions t ON t.transaction_id = p.transaction_id
    JOIN products pr ON pr.product_id = t.product_id
    WHERE p.payment_reference = ?
    LIMIT 1
");
$stmt->execute([$payment_ref]);
$payment = $stmt->fetch(PDO::FETCH_ASSOC);

// Session user lives under $_SESSION['user']['user_id']; PDO returns buyer_id
// as a string, so compare on ints to avoid a false "not found" on every load.
$current_uid = (int) ($_SESSION['user']['user_id'] ?? 0);
if (!$payment || $current_uid === 0 || (int) $payment['buyer_id'] !== $current_uid) {
    $_SESSION['error_msg'] = 'Pembayaran tidak ditemui';
    header('Location: ../dashboard/buyer.php');
    exit;
}

$page_title = 'Status Pembayaran';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container" style="max-width: 600px; margin: 40px auto; text-align: center;">
    
    <?php if ($payment['status'] === 'refunded' || $payment['refund_status'] === 'completed'): ?>
        <section style="padding:30px;background:#eaf4ff;border-radius:12px">
            <h2>Bayaran balik <?= $payment['status']==='refunded' ? 'penuh' : 'sebahagian' ?> selesai</h2>
            <p>Jumlah asal RM <?= number_format($payment['amount'],2) ?> · Dipulangkan RM <?= number_format($payment['refund_amount'] ?? $payment['amount'],2) ?></p>
            <a href="../dashboard/buyer.php?tab=orders">Lihat Pesanan Saya</a>
        </section>
    <?php elseif ($payment['refund_status'] !== 'none'): ?>
        <h2><?= match ($payment['refund_status']) {
            'failed'=>'Bayaran balik memerlukan semakan PTU', 'pending_return'=>'Menunggu pemulangan barang',
            default=>'Bayaran balik dalam proses'} ?></h2>
        <a href="../dashboard/buyer.php?tab=orders">Lihat Pesanan Saya</a>
    <?php elseif ($payment['status'] === 'completed'): ?>
        <!-- Payment Success -->
        <div style="padding: 40px; background: #d4edda; border: 2px solid #28a745; border-radius: 12px;">
            <div style="font-size: 64px; margin-bottom: 20px;">✅</div>
            <h2 style="color: #155724; margin-bottom: 10px;">Pembayaran Berjaya!</h2>
            <p style="color: #155724; font-size: 18px;">
                Pembayaran anda sebanyak <strong>RM <?= number_format($payment['amount'], 2) ?></strong> 
                telah diterima.
            </p>
            
            <div style="margin: 30px 0; padding: 20px; background: white; border-radius: 8px; text-align: left;">
                <h4 style="margin-top: 0;">Butiran Pembayaran</h4>
                <dl>
                    <dt>Rujukan:</dt>
                    <dd><code><?= htmlspecialchars($payment['payment_reference']) ?></code></dd>
                    
                    <dt>Produk:</dt>
                    <dd><?= htmlspecialchars($payment['product_name']) ?></dd>
                    
                    <dt>Jumlah:</dt>
                    <dd>RM <?= number_format($payment['amount'], 2) ?></dd>
                    
                    <dt>Tarikh & Masa:</dt>
                    <dd><?= date('d/m/Y H:i', strtotime($payment['paid_at'])) ?></dd>
                    
                    <dt>Kaedah:</dt>
                    <dd><?= htmlspecialchars(get_payment_method_name($payment['payment_method'])) ?></dd>
                </dl>
            </div>
            
            <div style="margin-top: 30px;">
                <a href="../dashboard/buyer.php" class="btn btn-primary" style="margin: 5px;">
                    Lihat Pesanan Saya
                </a>
                <a href="../receipt.php?txn=<?= $payment['transaction_id'] ?>" class="btn btn-secondary" style="margin: 5px;" target="_blank">
                    📄 Cetak Resit
                </a>
            </div>
        </div>
        
    <?php elseif ($payment['status'] === 'failed'): ?>
        <!-- Payment Failed -->
        <div style="padding: 40px; background: #f8d7da; border: 2px solid #dc3545; border-radius: 12px;">
            <div style="font-size: 64px; margin-bottom: 20px;">❌</div>
            <h2 style="color: #721c24; margin-bottom: 10px;">Pembayaran Gagal</h2>
            <p style="color: #721c24; font-size: 18px;">
                Maaf, pembayaran anda tidak dapat diproses.
            </p>
            
            <div style="margin: 30px 0; padding: 20px; background: white; border-radius: 8px;">
                <p style="margin: 0;">
                    Ini mungkin disebabkan oleh baki tidak mencukupi, masalah teknikal,
                    atau pembayaran yang dibatalkan.
                </p>
            </div>
            
            <div style="margin-top: 30px;">
                <a href="pay.php?txn=<?= $payment['transaction_id'] ?>" class="btn btn-primary" style="margin: 5px;">
                    Cuba Lagi
                </a>
                <a href="../dashboard/buyer.php" class="btn btn-secondary" style="margin: 5px;">
                    Kembali ke Papan Pemuka
                </a>
            </div>
        </div>
        
    <?php else: ?>
        <!-- Payment Pending -->
        <div style="padding: 40px; background: #fff3cd; border: 2px solid #ffc107; border-radius: 12px;">
            <div style="font-size: 64px; margin-bottom: 20px;">⏳</div>
            <h2 style="color: #856404; margin-bottom: 10px;">Pembayaran Dalam Proses</h2>
            <p style="color: #856404; font-size: 18px;">
                Pembayaran anda sedang diproses. Sila tunggu sebentar.
            </p>
            
            <div style="margin: 30px 0; padding: 20px; background: white; border-radius: 8px;">
                <p style="margin: 0;">
                    Status pembayaran akan dikemas kini secara automatik.
                    Sila semak dashboard anda dalam beberapa minit.
                </p>
            </div>
            
            <div style="margin-top: 30px;">
                <a href="../dashboard/buyer.php" class="btn btn-primary">
                    Kembali ke Papan Pemuka
                </a>
            </div>
        </div>
    <?php endif; ?>
    
</div>

<style>
    dl {
        margin: 10px 0;
    }
    dt {
        font-weight: 600;
        color: #666;
        margin-top: 10px;
    }
    dd {
        margin: 5px 0 0 0;
        color: #333;
    }
    code {
        padding: 4px 8px;
        background: #f1f3f5;
        border-radius: 4px;
        font-family: monospace;
        font-size: 14px;
    }
</style>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>

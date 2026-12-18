<?php
// Personal returns in the orders tab. Sellers may also shop in buyer mode.
require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/dispute_photo.php';
require_once __DIR__ . '/../includes/notifications.php';
refresh_session_user($pdo);
$buyer = ($_GET['view'] ?? '') === 'buyer';
require_role($buyer ? ['pembeli', 'penjual'] : 'penjual');
$uid = current_user()['user_id'];
$owner = $buyer ? 't.buyer_id' : 't.seller_id';
header('Cache-Control: private, no-store');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_validate();
    header('Content-Type: application/json');
    $id = (int)($_POST['return_id'] ?? 0);
    $action = $_POST['action'] ?? '';
    try {
        $pdo->beginTransaction();
        $lock = $pdo->prepare("SELECT r.status, r.issue_at, r.issue_resolved_at, r.replied_at
            FROM return_shipments r
            JOIN transactions t ON t.transaction_id=r.transaction_id
            JOIN disputes d ON d.dispute_id=r.dispute_id AND d.transaction_id=t.transaction_id
            WHERE r.return_id=? AND $owner=? AND t.buyer_id<>t.seller_id
              AND d.settlement_status='queued' AND d.settlement_return_required=1
            FOR UPDATE");
        $lock->execute([$id, $uid]);
        $row = $lock->fetch();
        $investigating = $row && $row['issue_at'] && !$row['issue_resolved_at'];
        $reply = $buyer && $action === 'reply' && $investigating && !$row['replied_at'];
        if (!$row || ($investigating && !$reply) ||
            $row['status'] !== ($buyer && !$reply ? 'pending' : 'in_transit')) {
            throw new DomainException('Pemulangan tidak tersedia atau sudah dikemas kini.');
        }
        if ($reply) {
            $reason = trim((string)($_POST['reason'] ?? ''));
            if ($reason === '' || mb_strlen($reason) > 500) {
                throw new InvalidArgumentException('Nyatakan jawapan dalam 1 hingga 500 aksara.');
            }
            $image = dispute_photo_jpeg($_FILES['photo'] ?? null);
            $pdo->prepare('UPDATE return_shipments SET buyer_reply=?, reply_jpeg=?, replied_at=NOW()
                           WHERE return_id=?')->execute([$reason,$image,$id]);
            $message = 'Jawapan dihantar kepada PTU.';
        } elseif ($buyer && $action === 'handover') {
            $image = dispute_photo_jpeg($_FILES['photo'] ?? null);
            $save = $pdo->prepare("UPDATE return_shipments SET status='in_transit',
                shipped_at=NOW(), handover_jpeg=? WHERE return_id=?");
            $save->bindValue(1, $image, $image === null ? PDO::PARAM_NULL : PDO::PARAM_LOB);
            $save->bindValue(2, $id, PDO::PARAM_INT);
            $save->execute();
            $message = 'Penyerahan direkodkan. Menunggu pengesahan penjual.';
        } elseif (!$buyer && $action === 'receive') {
            $pdo->prepare("UPDATE return_shipments SET status='received', received_at=NOW()
                WHERE return_id=?")->execute([$id]);
            $message = 'Penerimaan direkodkan. Menunggu semakan PTU.';
        } elseif (!$buyer && $action === 'issue' && !$row['issue_at']) {
            $reason = trim((string)($_POST['reason'] ?? ''));
            if ($reason === '' || mb_strlen($reason) > 500) {
                throw new InvalidArgumentException('Nyatakan isu dalam 1 hingga 500 aksara.');
            }
            $pdo->prepare('UPDATE return_shipments SET seller_issue=?, issue_at=NOW()
                WHERE return_id=?')->execute([$reason, $id]);
            $message = 'Isu dihantar kepada PTU. Bayaran balik masih ditahan.';
        } else {
            throw new DomainException('Tindakan tidak dibenarkan untuk pemulangan ini.');
        }
        $pdo->commit();
        echo json_encode(['success'=>true, 'message'=>$message]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $known = $e instanceof DomainException || $e instanceof InvalidArgumentException;
        if (!$known) error_log('[item_returns] ' . $e->getMessage());
        http_response_code($known ? ($e instanceof DomainException ? 409 : 422) : 500);
        echo json_encode(['success'=>false, 'message'=>$known ? $e->getMessage() : 'Gagal menyimpan pemulangan. Cuba lagi.']);
    }
    exit;
}

$other = $buyer ? 't.seller_id' : 't.buyer_id';
$list = $pdo->prepare("SELECT r.return_id, r.transaction_id, r.status, r.shipped_at,
        r.received_at, r.verified_at, r.issue_at, r.handover_jpeg IS NOT NULL AS has_photo,
        t.product_id, t.seller_id, u.full_name, t.item_name AS name, d.settlement_status, t.total_amount,
    r.seller_issue,r.buyer_reply,r.replied_at,r.issue_decision,r.issue_resolved_at,
    dl.due_at,dl.due_at<NOW() AS overdue,
        COALESCE(d.settlement_refund_amount,t.total_amount) AS amount,
        (SELECT p.refund_status FROM payments p WHERE p.transaction_id=t.transaction_id
          AND p.status IN ('completed','refunded') ORDER BY p.payment_id DESC LIMIT 1) AS refund_status
    FROM return_shipments r
    JOIN transactions t ON t.transaction_id=r.transaction_id
    JOIN disputes d ON d.dispute_id=r.dispute_id AND d.transaction_id=t.transaction_id
    JOIN users u ON u.user_id=$other
    JOIN return_deadlines dl ON dl.return_id=r.return_id
    WHERE $owner=? ORDER BY d.settlement_status='queued' DESC, r.return_id DESC");
$list->execute([$uid]);
$rows = $list->fetchAll();
header('Content-Type: text/html; charset=utf-8');
$notify = pending_actions($pdo, $uid, $buyer ? 'pembeli' : 'penjual');
header('X-Order-Counts: ' . json_encode(array_intersect_key($notify, array_flip(['action','reviews','disputes']))));
if (!$rows) exit;
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$shortDate = static function ($value) {
    $date = new DateTimeImmutable($value);
    $months = ['Jan','Feb','Mac','Apr','Mei','Jun','Jul','Ogo','Sep','Okt','Nov','Dis'];
    return $date->format('j').' '.$months[(int)$date->format('n')-1].$date->format(' Y · H:i');
};
?>
<section class="return-section">
  <header class="return-heading">
    <h2>Pulangan Barang <span><?= count($rows) ?></span></h2>
    <button type="button" class="btn btn-sm" data-reload>
      <svg width="15" height="15" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 11a8 8 0 1 0-2 6M20 4v7h-7"/></svg>
      Muat semula
    </button>
  </header>
  <?php foreach ($rows as $r):
    $id = (int)$r['return_id'];
    $status = $r['status'];
    $done = $r['settlement_status'] === 'completed';
    $investigating = $r['issue_at'] && !$r['issue_resolved_at'];
    $stage = $done ? 'Bayaran balik selesai' : match ($status) {
        'pending' => 'Menunggu pemulangan',
        'in_transit' => $investigating ? 'Dalam siasatan PTU' : 'Menunggu pengesahan penjual',
        'received' => 'Menunggu semakan PTU',
        default => match ($r['refund_status']) {
            'completed' => 'Bayaran balik selesai',
            'failed' => 'Bayaran balik memerlukan tindakan PTU',
            'processing' => 'Bayaran balik sedang diproses',
            null => 'Menunggu bayaran balik manual oleh PTU',
            default => 'Menunggu bayaran balik',
        },
    };
    $alert = !$done && ($r['overdue'] || $investigating || $r['refund_status']==='failed');
    $timeline = [
        'shipped_at'=>'Pembeli menyerahkan barang',
        'issue_at'=>'Penjual melaporkan isu',
        'replied_at'=>'Pembeli menjawab',
        'issue_resolved_at'=>'PTU menyelesaikan isu',
        'received_at'=>'Penjual menerima barang',
        'verified_at'=>'PTU mengesahkan pemulangan',
    ];
    $events = array_filter($timeline, static fn($key)=>!empty($r[$key]), ARRAY_FILTER_USE_KEY);
  ?>
  <details class="return-item" <?= $done ? '' : 'open' ?>>
    <summary>
      <span class="return-icon" aria-hidden="true">
        <svg width="23" height="23" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linejoin="round" stroke-linecap="round" stroke-width="1.7"><path d="M3 10V6.5L12 2l9 4.5v11L12 22l-2-1M3 6.5l9 4.5 9-4.5M12 11v6M7.5 4.25l9 4.5M5 12l-3 3 3 3M2 15h5a3 3 0 0 1 3 3"/></svg>
      </span>
      <span class="return-title">
        <b><?= $h($r['name']) ?></b>
        <small>Pesanan #<?= (int)$r['transaction_id'] ?> · <?= $buyer ? 'Penjual' : 'Pembeli' ?> <?= $h($r['full_name']) ?></small>
      </span>
      <span class="return-stage <?= $done ? 'complete' : ($alert ? 'alert' : '') ?>"><?= $stage ?></span>
      <svg class="return-arrow" width="17" height="17" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="m5 8 5 5 5-5"/></svg>
    </summary>
    <div class="return-body">
      <dl class="return-amounts">
        <div><dt>Jumlah asal</dt><dd>RM <?= number_format($r['total_amount'],2) ?></dd></div>
        <div><dt>Bayaran balik</dt><dd>RM <?= number_format($r['amount'],2) ?></dd></div>
        <div><dt>Baki selepas pulangan</dt><dd>RM <?= number_format($r['total_amount']-$r['amount'],2) ?></dd></div>
        <?php if (!$done && $r['due_at']): ?>
          <div class="return-due <?= $r['overdue'] ? 'alert' : '' ?>">
            <dt><?= $r['overdue'] ? 'Lewat · Perhatian PTU' : 'Tarikh akhir tindakan' ?> (MYT)</dt>
            <dd><svg width="15" height="15" fill="none" stroke="currentColor" stroke-width="1.7" viewBox="0 0 20 20" aria-hidden="true"><circle cx="10" cy="10" r="8"/><path d="M10 5v5l3 2"/></svg><?= $shortDate($r['due_at']) ?></dd>
          </div>
        <?php endif ?>
      </dl>
      <?php if ($events): ?>
      <ol class="return-events">
        <?php foreach ($events as $key=>$label): ?>
          <li><span><?= $label ?></span><time><?= $shortDate($r[$key]) ?></time></li>
        <?php endforeach ?>
      </ol>
      <?php endif ?>
    <?php foreach (['seller_issue'=>'Isu penjual','buyer_reply'=>'Jawapan pembeli','issue_decision'=>'Keputusan PTU'] as $key=>$label):
        if ($r[$key] !== null): ?>
      <p style="overflow-wrap:anywhere"><?= $label ?> · <?= $h($r[$key]) ?></p>
    <?php endif; endforeach ?>
    <?php if (!$done && $buyer && $investigating && !$r['replied_at']): ?>
      <form>
        <input type="hidden" name="return_id" value="<?= $id ?>">
        <input type="hidden" name="action" value="reply">
        <textarea name="reason" aria-label="Jawapan pembeli" required maxlength="500" placeholder="Jawab isu penjual untuk semakan PTU"></textarea>
        <label>Bukti tambahan untuk PTU (pilihan, JPG, PNG atau WebP sehingga 5 MB)
          <input type="file" name="photo" accept="image/jpeg,image/png,image/webp">
        </label>
        <img hidden alt="Pratonton bukti jawapan">
        <button type="button" data-remove hidden>Buang gambar</button>
        <button class="btn btn-primary">Hantar Jawapan</button>
      </form>
    <?php endif ?>
    <?php if ($r['has_photo']): ?><div class="return-time">Gambar penyerahan dilampirkan untuk PTU.</div><?php endif ?>
    <?php if ($status === 'cancelled'): ?><p>PTU mengecualikan pemulangan barang.</p><?php endif ?>
    <?php if (!$done && $buyer && in_array($status, ['pending','in_transit'], true)): ?>
      <p>Atur penyerahan bersemuka dengan penjual. Sahkan hanya selepas menyerahkan barang.</p>
      <a href="buyer.php?tab=chat&amp;seller_id=<?= (int)$r['seller_id'] ?>&amp;product_id=<?= (int)$r['product_id'] ?>">Hubungi Penjual</a>
      <?php if ($status === 'pending'): ?>
      <form data-confirm="Anda sudah menyerahkan barang kepada penjual?">
        <input type="hidden" name="return_id" value="<?= $id ?>">
        <input type="hidden" name="action" value="handover">
        <label>Gambar penyerahan untuk PTU (pilihan, JPG, PNG atau WebP sehingga 5 MB)
          <input type="file" name="photo" accept="image/jpeg,image/png,image/webp">
        </label>
        <img hidden alt="Pratonton bukti penyerahan">
        <button type="button" data-remove hidden>Buang gambar</button>
        <button class="btn btn-primary">Barang Telah Dipulangkan</button>
      </form>
      <?php endif ?>
    <?php elseif (!$done && !$buyer && !$investigating && $status === 'in_transit'): ?>
      <p>Sahkan hanya selepas menerima dan memeriksa barang. Jika ada isu, tunggu sehingga isu selesai sebelum mengesahkan.</p>
      <form data-confirm="Anda sudah menerima barang dan tiada isu yang belum selesai?">
        <input type="hidden" name="return_id" value="<?= $id ?>">
        <input type="hidden" name="action" value="receive">
        <button class="btn btn-primary">Barang Telah Diterima</button>
      </form>
      <?php if (!$r['issue_at']): ?>
      <details><summary>Laporkan Isu</summary>
        <form>
          <input type="hidden" name="return_id" value="<?= $id ?>">
          <input type="hidden" name="action" value="issue">
          <textarea name="reason" aria-label="Butiran isu" placeholder="Contoh: Barang yang dipulangkan berbeza." required maxlength="500"></textarea>
          <button class="btn">Hantar kepada PTU</button>
        </form>
      </details>
      <?php endif ?>
    <?php endif ?>
    </div>
  </details>
  <?php endforeach ?>
</section>

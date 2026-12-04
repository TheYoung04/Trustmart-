<?php
/**
 * scratch/test_timezone_fix.php
 *
 * Verifies the Malaysia-time alignment fix:
 *   1. config/env.php pins PHP to Asia/Kuala_Lumpur.
 *   2. config/db.php pins the MySQL session to '+08:00' and NOW() agrees
 *      with PHP's clock.
 *   3. dashboard/admin.php header renders the Malaysian-time clock over
 *      real HTTP with an admin session.
 *   4. SQL NOW()-based expiry (shared payment_expiry.php helpers) still
 *      classifies fresh vs stale orders correctly under the new session tz.
 *
 * Run: C:\xampp\php\php.exe scratch/test_timezone_fix.php
 * Self-cleans: temp transactions removed, product stock snapshot restored,
 * cookie jar deleted.
 */
$base = rtrim($argv[1] ?? 'http://localhost/Trustmart', '/');
$root = dirname(__DIR__);
require_once $root . '/config/db.php';
require_once $root . '/includes/payment_expiry.php';

$pass = 0; $fail = 0;
function check($n, $c, $d = '') {
    global $pass, $fail;
    echo ($c ? "  [PASS] " : "  [FAIL] ") . $n . ($d !== '' ? "  ($d)" : "") . "\n";
    $c ? $pass++ : $fail++;
}
$jar = sys_get_temp_dir() . '/tm_tzfix.txt'; @unlink($jar);
function http($url, $post = null, $hdr = []) {
    global $jar;
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 25]);
    if ($hdr) curl_setopt($ch, CURLOPT_HTTPHEADER, $hdr);
    if ($post !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $b = curl_exec($ch); $c = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return [$c, (string) $b];
}
function token_from($b) {
    if (preg_match('/name="csrf-token" content="([^"]+)"/', $b, $m)) return $m[1];
    if (preg_match('/name="_csrf_token" value="([^"]+)"/', $b, $m)) return $m[1];
    return '';
}

echo "== TrustMart timezone fix: PHP + MySQL session agree on Malaysia time ==\n";
echo "Target: $base\n";

// ── 1. PHP side ───────────────────────────────────────────────
check('PHP default timezone is Asia/Kuala_Lumpur after config bootstrap',
    date_default_timezone_get() === 'Asia/Kuala_Lumpur', date_default_timezone_get());

// ── 2. MySQL session side ─────────────────────────────────────
$sessTz = $pdo->query("SELECT @@session.time_zone")->fetchColumn();
check("MySQL session time_zone is '+08:00'", $sessTz === '+08:00', (string) $sessTz);

$sqlNow = $pdo->query("SELECT NOW()")->fetchColumn();
$phpNow = date('Y-m-d H:i:s');
$drift  = abs(strtotime($sqlNow) - strtotime($phpNow));
check('SQL NOW() matches PHP clock (<= 2s drift)', $drift <= 2,
    "SQL=$sqlNow PHP=$phpNow drift={$drift}s");

// ── 3. Admin header over real HTTP ────────────────────────────
[, $probe] = http("$base/public/");
if ($probe === '') { echo "TIADA respons dari $base/public/ — nyalakan Apache dulu.\n"; exit(2); }

$adminEmail = $pdo->query("SELECT email FROM users WHERE role='pentadbir' AND is_active=1 LIMIT 1")->fetchColumn();
if (!$adminEmail) { echo "Tiada akaun pentadbir aktif untuk uji header.\n"; exit(2); }

[, $page] = http("$base/public/"); $tok = token_from($page);
http("$base/auth/login.php", ['email' => $adminEmail, 'password' => 'password123', '_csrf_token' => $tok],
   ['X-CSRF-Token: ' . $tok, 'Accept: application/json']);
[$code, $dash] = http("$base/dashboard/admin.php");
check('admin session persisted (dashboard returns 200)', $code === 200, "HTTP $code");

$headerOk = false; $found = '';
if (preg_match('/(\d{2} [A-Za-z]{3} \d{4}, \d{2}:\d{2})/', $dash, $m)) {
    $found = $m[1];
    $dt = DateTime::createFromFormat('d M Y, H:i', $found, new DateTimeZone('Asia/Kuala_Lumpur'));
    // Tolerate a minute boundary between render and this comparison.
    $headerOk = $dt && abs($dt->getTimestamp() - time()) <= 120;
}
check('admin.php header clock shows current Malaysian time', $headerOk,
    "header='$found' expected~'" . date('d M Y, H:i') . "'");

// ── 4. NOW()-based expiry under the new session tz ────────────
$prod = $pdo->query("SELECT product_id, seller_id, price FROM products
                      WHERE status='Aktif' AND stock > 2 ORDER BY product_id ASC LIMIT 1")
            ->fetch(PDO::FETCH_ASSOC);
$buyerId = (int) $pdo->query("SELECT user_id FROM users WHERE role='pembeli' AND is_active=1 ORDER BY user_id LIMIT 1")->fetchColumn();
if (!$prod || !$buyerId) { echo "Katalog/akaun tidak cukup untuk uji expiry.\n"; exit(2); }
$productId = (int) $prod['product_id']; $sellerId = (int) $prod['seller_id'];
$snap = $pdo->query("SELECT stock, sold_count FROM products WHERE product_id=$productId")->fetch(PDO::FETCH_ASSOC);

$timeout = payment_timeout_minutes();
$madeTxn = [];
try {
    $mk = function ($age_min) use ($pdo, $buyerId, $sellerId, $productId, $prod, &$madeTxn) {
        $ref = 'TZFIX-' . bin2hex(random_bytes(4));
        $pdo->prepare(
            "INSERT INTO transactions
                (buyer_id, seller_id, product_id, quantity, total_amount, payment_method, payment_type,
                 payment_status, status, payment_reference, created_at)
             VALUES (?,?,?,1,?,'E-Wallet','online','unpaid','Menunggu',?,(NOW() - INTERVAL ? MINUTE))"
        )->execute([$buyerId, $sellerId, $productId, $prod['price'], $ref, $age_min]);
        $id = (int) $pdo->lastInsertId(); $madeTxn[] = $id;
        return $id;
    };

    $fresh = $mk(max(0, $timeout - 5));   // 5 min inside the window
    $stale = $mk($timeout + 5);           // 5 min past the window

    $ageFresh = payment_order_age_minutes($pdo, $fresh);
    $ageStale = payment_order_age_minutes($pdo, $stale);
    check('fresh order age measured correctly by SQL clock',
        $ageFresh !== null && $ageFresh < $timeout, "age={$ageFresh}min timeout={$timeout}min");
    check('stale order age measured correctly by SQL clock',
        $ageStale !== null && $ageStale >= $timeout, "age={$ageStale}min timeout={$timeout}min");

    // pay.php gates on age_min > timeout before calling expire_stale_order;
    // mirror that gate here — a fresh order must never reach the expiry path.
    $freshGateTrips = $ageFresh > $timeout;
    check('pay.php age gate keeps the fresh order payable (state untouched)',
        !$freshGateTrips
        && $pdo->query("SELECT status FROM transactions WHERE transaction_id=$fresh")->fetchColumn() === 'Menunggu',
        "age={$ageFresh}min gate=" . ($freshGateTrips ? 'expired' : 'payable'));

    $rStale = expire_stale_order($pdo, $stale, 'tzfix-test');
    $staleRow = $pdo->query("SELECT status, payment_status FROM transactions WHERE transaction_id=$stale")->fetch(PDO::FETCH_ASSOC);
    check('expire_stale_order expires the stale order under +08:00 session',
        $rStale['ok'] === true && $staleRow['status'] === 'Dibatalkan' && $staleRow['payment_status'] === 'failed',
        json_encode($staleRow));
} finally {
    foreach ($madeTxn as $id) {
        $pdo->prepare("DELETE FROM payments WHERE transaction_id=?")->execute([$id]);
        $pdo->prepare("DELETE FROM transactions WHERE transaction_id=?")->execute([$id]);
    }
    // expire_stale_order gave stock back for the stale row; restore the exact snapshot.
    $pdo->prepare("UPDATE products SET stock=?, sold_count=? WHERE product_id=?")
        ->execute([$snap['stock'], $snap['sold_count'], $productId]);
    @unlink($jar);
    echo "Cleanup: " . count($madeTxn) . " temp transactions removed, product $productId stock restored.\n";
}

echo "\nResult: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
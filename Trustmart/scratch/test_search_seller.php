<?php
/**
 * Read-only guard: catalogue search must match seller name as well as
 * product name/description (the "Cari produk, penjual..." promise).
 * Mirrors the get_products search branch in dashboard/buyer.php.
 * Run: php scratch/test_search_seller.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once dirname(__DIR__) . '/config/db.php';

$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $extra = ''): void {
    global $pass, $fail;
    echo ($ok ? 'PASS' : 'FAIL') . "  $label" . ($extra !== '' ? "  [$extra]" : '') . "\n";
    $ok ? $pass++ : $fail++;
}

// Same predicate builder as buyer.php get_products (search part only)
function searchRows(PDO $pdo, string $search, int $viewerId): array {
    $params = [$viewerId];
    $where  = ["p.status = 'Aktif'", "p.stock > 0", "u.is_verified = 1 AND u.is_active = 1", "p.seller_id <> ?"];
    if ($search !== '') {
        $clean_search = trim(preg_replace('/[+\-><\(\)~*\"@]/u', ' ', $search));
        $words = array_filter(explode(' ', $clean_search), fn($w) => mb_strlen($w) > 0);
        if (!empty($words)) {
            $boolean_query = implode(' ', array_map(fn($w) => '+' . $w . '*', $words));
            $where[]  = '(MATCH(p.name, p.description) AGAINST (? IN BOOLEAN MODE) OR p.name LIKE ? OR p.description LIKE ? OR u.full_name LIKE ?)';
            $params[] = $boolean_query;
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
        } else {
            $where[]  = '(p.name LIKE ? OR p.description LIKE ? OR u.full_name LIKE ?)';
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
        }
    }
    $w = implode(' AND ', $where);
    $sql = "SELECT p.product_id, p.name, u.full_name AS seller_name
              FROM products p
              JOIN users u ON p.seller_id = u.user_id
         LEFT JOIN trust_profiles tp ON tp.user_id = p.seller_id AND tp.profile_role = 'penjual'
             WHERE $w ORDER BY p.created_at DESC LIMIT 50";
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

// A viewer who owns no products (pure buyer), so self-exclusion never interferes
$viewer = (int) $pdo->query("SELECT user_id FROM users WHERE role='pembeli' ORDER BY user_id LIMIT 1")->fetchColumn();

// Find a verified, active seller who owns at least one buyable product
$target = $pdo->query(
    "SELECT u.user_id, u.full_name FROM users u
      JOIN products p ON p.seller_id = u.user_id
     WHERE u.role='penjual' AND u.is_verified=1 AND u.is_active=1
       AND p.status='Aktif' AND p.stock>0
     GROUP BY u.user_id, u.full_name ORDER BY u.user_id LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);

if (!$target) { echo "No eligible seller with buyable products — cannot test.\n"; exit(1); }
echo "Target seller: #{$target['user_id']} {$target['full_name']} (viewer #$viewer)\n\n";

// 1. Full seller name finds their products
$rows = searchRows($pdo, $target['full_name'], $viewer);
$all_theirs = !empty($rows);
foreach ($rows as $r) { if ($r['seller_name'] !== $target['full_name']) { $all_theirs = false; } }
check('search by full seller name returns only their products', $all_theirs, count($rows) . ' rows');

// 2. Partial seller name (first word) still matches via LIKE
$firstWord = explode(' ', trim($target['full_name']))[0];
$rows2 = searchRows($pdo, $firstWord, $viewer);
$found = false;
foreach ($rows2 as $r) { if ($r['seller_name'] === $target['full_name']) { $found = true; } }
check("partial seller name '$firstWord' finds the seller", $found, count($rows2) . ' rows');

// 3. Regression: product-name keyword search still works
$prod = $pdo->query("SELECT name FROM products WHERE status='Aktif' AND stock>0 ORDER BY product_id LIMIT 1")->fetchColumn();
$kw = explode(' ', trim((string)$prod))[0];
$rows3 = searchRows($pdo, $kw, $viewer);
check("product keyword '$kw' still returns results", count($rows3) > 0, count($rows3) . ' rows');

// 4. Nonsense search returns nothing
$rows4 = searchRows($pdo, 'zzxq9v7nonexistent', $viewer);
check('nonsense search returns 0 rows', count($rows4) === 0);

// 5. Operator-only input falls back to LIKE branch without SQL error
try {
    $rows5 = searchRows($pdo, '+++***', $viewer);
    check('operator-only input handled safely', true, count($rows5) . ' rows');
} catch (Throwable $e) {
    check('operator-only input handled safely', false, $e->getMessage());
}

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
<?php
/**
 * One-off maintenance: rename the seeded "(Demo AI)" product and replace
 * "Lapisan AI" with "Lapisan Risiko" in its description (no-AI branding).
 * Run on the server: php rename_demo_ai_product.php   (CLI only)
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require __DIR__ . '/config/db.php';

$before = $pdo->query(
    "SELECT product_id, name, description FROM products
      WHERE name LIKE '%Demo AI%' OR description LIKE '%Lapisan AI%'"
)->fetchAll(PDO::FETCH_ASSOC);

if (!$before) {
    echo "No matching product found — nothing to rename.\n";
    exit(0);
}

foreach ($before as $r) {
    echo "BEFORE #{$r['product_id']}: {$r['name']} | {$r['description']}\n";
}

$n = $pdo->exec(
    "UPDATE products
        SET name = REPLACE(name, '(Demo AI)', '(Demo Risiko)'),
            description = REPLACE(description, 'Lapisan AI', 'Lapisan Risiko')
      WHERE name LIKE '%Demo AI%' OR description LIKE '%Lapisan AI%'"
);
echo "Rows updated: {$n}\n";

$ids = implode(',', array_map('intval', array_column($before, 'product_id')));
$after = $pdo->query("SELECT product_id, name, description FROM products WHERE product_id IN ($ids)")->fetchAll(PDO::FETCH_ASSOC);
foreach ($after as $r) {
    echo "AFTER  #{$r['product_id']}: {$r['name']} | {$r['description']}\n";
}
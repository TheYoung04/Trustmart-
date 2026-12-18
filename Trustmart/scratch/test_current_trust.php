<?php
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../config/db.php';
require __DIR__ . '/../includes/ai_trust.php';

// Read-only fixtures. A baseline may change before the next risk worker run.
foreach ([
    [70, 1, 0, 0, '70'],
    [78, 3, 76, -2, '76'],
    [80, 4, 76, -2, '78'],
    [64.10, 3, 40.04, 0, '64'],
    [67, 1, null, null, '67'],
    [0, 0, 0, -2, 'Baharu'],
    [1, 1, 20, -2, '0'],
] as [$base, $units, $cached, $adjustment, $expected]) {
    $stmt = $pdo->prepare('SELECT tp.score AS trust_baseline, ' . TRUST_ADJUSTED_SQL .
        ' AS ai_trust_score, ' . TRUST_CURRENT_SQL . ' AS current_score
        FROM (SELECT CAST(? AS DECIMAL(6,2)) AS score, ? AS ai_trust_score,
              CAST(? AS DECIMAL(6,2)) AS ai_adjustment) tp');
    $stmt->execute([$base, $cached, $adjustment]);
    $row = $stmt->fetch();
    $row['trust_evidence'] = $units;
    $card = trust_display_from_row($row);
    $product = trust_score_display(['score' => $row['current_score'], 'evidence_units' => $units]);
    if ($card['label'] !== $expected || $product !== ($units ? "$expected/100" : 'Baharu')) {
        throw new RuntimeException(json_encode([$row, $card, $product, $expected]));
    }
    echo "PASS baseline=$base cached=$cached adjustment=$adjustment display=$product\n";
}

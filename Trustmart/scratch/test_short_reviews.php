<?php
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../includes/ai_trust.php';
foreach (['', 'Terbaik', 'Bagus', 'Sangat bagus', 'Good', 'Nice', 'Thank you'] as $comment) {
    [$score] = ai_heuristic_review_credibility($comment, 5);
    if ($score !== 70) throw new RuntimeException("Expected neutral score for '$comment', got $score");
}
foreach (['good good', 'barang rosak', 'teruk sangat rosak barang tipu', 'Bagus!!!'] as $comment) {
    [$score] = ai_heuristic_review_credibility($comment, 5);
    if ($score >= 70) throw new RuntimeException("Missing warning for '$comment'");
}
echo "PASS short reviews, repeated wording, sentiment mismatch and excessive punctuation\n";

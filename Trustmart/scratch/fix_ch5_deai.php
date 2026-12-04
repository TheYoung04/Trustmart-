<?php
/**
 * One-off: de-AI the Chapter 5 report wording (matches the app/deck rename).
 * "AI Trust Layer" -> "Risk Layer", "TM-AI-1.0" -> "TM-RISK 1.0", etc.
 * Code identifiers (ai_trust.php, AI_TRUST_HOLD_RISK, AI_SCAM_PATTERNS) stay.
 *
 * SAFE method: edits ONLY the text content of <w:t> nodes (never XML tags),
 * matches are confined to a single paragraph, and the result is validated
 * as well-formed XML BEFORE the docx is touched. CLI only.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

$root   = dirname(__DIR__, 2);
$docx   = $root . '/CHAPTER_5_TrustMart.docx';
$backup = $root . '/CHAPTER_5_TrustMart.pre-deai.docx';

$zip = new ZipArchive();
if ($zip->open($docx) !== true) { fwrite(STDERR, "Cannot open docx (is it open in Word?)\n"); exit(1); }
$idx = $zip->locateName('word/document.xml');
if ($idx === false) { fwrite(STDERR, "word/document.xml not found\n"); exit(1); }
$xml = $zip->getFromIndex($idx);
$zip->close();

$map = [
    'AI Trust Layer'    => 'Risk Layer',
    'AI trust layer'    => 'risk layer',
    'AI Risk Panel'     => 'Risk Panel',
    'AI risk panel'     => 'risk panel',
    'AI trust settings' => 'risk settings',
    'AI layer'          => 'risk layer',
    'TM-AI-1.0'         => 'TM-RISK 1.0',
    'AI-hold copy'      => 'risk-hold copy',
    'AI gate'           => 'risk gate',
];

// ── Collect <w:t> nodes and paragraph boundaries ─────────────────────────
preg_match_all('/<w:t(?:\s[^>]*)?>.*?<\/w:t>|<\/w:p>/s', $xml, $m, PREG_OFFSET_CAPTURE);
$nodes = [];          // each: [pos, full, open, text, para]
$para = 0;
$byPara = [];         // para => [node indexes]
foreach ($m[0] as $hit) {
    [$tok, $pos] = $hit;
    if ($tok === '</w:p>') { $para++; continue; }
    if (preg_match('/^(<w:t(?:\s[^>]*)?>)(.*)<\/w:t>$/s', $tok, $mm)) {
        $i = count($nodes);
        $nodes[$i] = ['pos' => $pos, 'full' => $tok, 'open' => $mm[1], 'text' => $mm[2], 'para' => $para];
        $byPara[$para][] = $i;
    }
}

// ── Replace phrases inside each paragraph's concatenated text ────────────
$counts = array_fill_keys(array_keys($map), 0);
foreach ($byPara as $p => $idxs) {
    // char map: concat position => [nodeIndex, offsetInNode]
    $concat = '';
    $cmap = [];
    foreach ($idxs as $ni) {
        $t = $nodes[$ni]['text'];
        for ($k = 0; $k < strlen($t); $k++) { $cmap[] = [$ni, $k]; }
        $concat .= $t;
    }
    // find all occurrences of all phrases, then apply right-to-left
    $hits = [];
    foreach ($map as $from => $to) {
        $off = 0;
        while (($s = strpos($concat, $from, $off)) !== false) {
            $hits[] = ['s' => $s, 'len' => strlen($from), 'from' => $from, 'to' => $to];
            $off = $s + strlen($from);
        }
    }
    usort($hits, fn($a, $b) => $b['s'] <=> $a['s']);
    foreach ($hits as $h) {
        $counts[$h['from']]++;
        // Group the matched chars by node using ORIGINAL offsets. Within a node
        // the matched chars are contiguous, so each node is edited exactly once.
        $ranges = []; // ni => [start, count]
        for ($c = $h['s']; $c < $h['s'] + $h['len']; $c++) {
            [$ni, $k] = $cmap[$c];
            if (!isset($ranges[$ni])) { $ranges[$ni] = ['start' => $k, 'count' => 0]; }
            $ranges[$ni]['count']++;
        }
        $first = true;
        foreach ($ranges as $ni => $r) {
            if ($first) {
                // leftmost node: swap its matched slice for the full replacement
                $nodes[$ni]['text'] = substr_replace($nodes[$ni]['text'], $h['to'], $r['start'], $r['count']);
                $first = false;
            } else {
                // remaining nodes: drop their matched slice entirely
                $nodes[$ni]['text'] = substr_replace($nodes[$ni]['text'], '', $r['start'], $r['count']);
            }
        }
        // rebuild concat + cmap for this paragraph (cheap: paragraphs are small)
        $concat = '';
        $cmap = [];
        foreach ($idxs as $ni) {
            $t = $nodes[$ni]['text'];
            for ($k = 0; $k < strlen($t); $k++) { $cmap[] = [$ni, $k]; }
            $concat .= $t;
        }
        // right-to-left order: hits further left keep their positions
    }
}

// ── Rebuild XML with modified node texts (tags never touched) ────────────
$out = $xml;
foreach (array_reverse($nodes) as $n) {
    $newFull = $n['open'] . $n['text'] . '</w:t>';
    if ($newFull !== $n['full']) {
        $out = substr_replace($out, $newFull, $n['pos'], strlen($n['full']));
    }
}

$total = array_sum($counts);
foreach ($counts as $from => $n) {
    if ($n > 0) echo str_pad($from, 20) . " -> " . str_pad($map[$from], 16) . " : $n\n";
}
if ($total === 0) { echo "Nothing replaced — docx untouched.\n"; exit(0); }

// ── Validate BEFORE writing ───────────────────────────────────────────────
$dom = new DOMDocument();
if (!@$dom->loadXML($out)) { fwrite(STDERR, "RESULT XML INVALID — aborting, docx untouched\n"); exit(1); }
echo "XML validation: OK\n";

if (!file_exists($backup) && !copy($docx, $backup)) { fwrite(STDERR, "Backup failed — aborting\n"); exit(1); }
$zip = new ZipArchive();
if ($zip->open($docx) !== true) { fwrite(STDERR, "Cannot reopen docx for writing\n"); exit(1); }
$idx = $zip->locateName('word/document.xml');
$zip->deleteIndex($idx);
$zip->addFromString('word/document.xml', $out);
$zip->close();
echo "UPDATED $docx (total $total replacements)\n";
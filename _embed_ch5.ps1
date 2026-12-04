# Embed Chapter 5 figures into CHAPTER_5_TrustMart.docx via Word COM.
# Replaces each "[Insert screenshot: ...]" placeholder paragraph with one image.
$ErrorActionPreference = 'Stop'
$root = 'c:\Users\USER\Desktop\PSM FAIQ\TrustmartFaiq-main'
$fig  = Join-Path $root '_ch5_figures'
$docx = Join-Path $root 'CHAPTER_5_TrustMart.docx'

$map = @(
  @{ k='XAMPP Control Panel with Apache';             img="$fig\fig5_1.png" },
  @{ k='trustmart database in the database tool';     img="$fig\fig5_2.png" },
  @{ k='editor with the TrustMart folder tree';       img="$fig\fig5_3.png" },
  @{ k='auth/register.php: the block that validates'; img="$fig\fig5_5.png" },
  @{ k='registration page showing Jenis Akaun';       img="$root\stf_P1_register_pelajar.png" },
  @{ k='seller.php: the product edit/delete handler'; img="$fig\fig5_7.png" },
  @{ k='seller console produk tab';                   img="$fig\fig5_8.png" },
  @{ k='config/payment.php: apply_payment_gateway_result'; img="$fig\fig5_9.png" },
  @{ k='buyer pesanan tab (Bayar';                    img="$fig\fig5_10.png" },
  @{ k='config/schema_update_v16.sql: the recalculate'; img="$fig\fig5_11.png" },
  @{ k='product.php: the seller trust breakdown';     img="$root\product_ai_breakdown.png" },
  @{ k='buyer explore tab with product cards';        img="$root\verify_cp1b_grid_baharu_cards.png" },
  @{ k='config/ai_trust.php: AI_TRUST_MAX_PENALTY';   img="$fig\fig5_14.png" },
  @{ k='admin dashboard AI risk panel';               img="$root\uat_A8_ai_risk_panel.png" },
  @{ k='admin dispute-resolution handler';            img="$fig\fig5_16.png" },
  @{ k='buyer dispute modal (order number';           img="$fig\fig5_17.png" },
  @{ k='includes/notifications.php: the pending_actions'; img="$fig\fig5_18.png" },
  @{ k='seller console topbar with the red chip';     img="$fig\fig5_19.png" }
)

$word = New-Object -ComObject Word.Application
$word.Visible = $false
$doc = $word.Documents.Open($docx)

function Set-FigSize($shape) {
    $shape.LockAspectRatio = -1
    $shape.Width = 440
    if ($shape.Height -gt 700) { $shape.Height = 700 }
}

$hits = @()
$total = $doc.Paragraphs.Count
for ($i = 1; $i -le $total; $i++) {
    $t = $doc.Paragraphs.Item($i).Range.Text
    if ($t.Trim().StartsWith('[Insert screenshot:')) { $hits += $i }
}
Write-Output ("placeholder paragraphs found: " + $hits.Count)

$inserted = 0
foreach ($idx in ($hits | Sort-Object -Descending)) {
    $t = $doc.Paragraphs.Item($idx).Range.Text
    $entry = $map | Where-Object { $t.Contains($_.k) } | Select-Object -First 1
    if (-not $entry) { Write-Output ("NO MATCH (left blank): " + $t.Trim().Substring(0,[Math]::Min(60,$t.Trim().Length))); continue }
    if (-not (Test-Path $entry.img)) { Write-Output ("MISSING IMG: " + $entry.img); continue }

    $cur = $doc.Paragraphs.Item($idx)
    $rng = $cur.Range
    $rng.End = $rng.End - 1                      # drop trailing paragraph mark
    $txt = $rng.Text
    $lead = 0
    while ($lead -lt $txt.Length -and [char]::IsWhiteSpace($txt[$lead])) { $lead++ }
    if ($lead -gt 0) { $rng.Start = $rng.Start + $lead }
    while ($rng.End -gt $rng.Start -and [char]::IsWhiteSpace($rng.Text[$rng.Text.Length - 1])) { $rng.End = $rng.End - 1 }
    $shp = $rng.InlineShapes.AddPicture($entry.img, $false, $true, $rng)
    Set-FigSize $shp
    $inserted++
    Write-Output ("inserted: " + $entry.k)
}

$doc.Save()
$doc.Close()
$word.Quit()
Write-Output ("figures inserted: " + $inserted)
Write-Output "DONE"

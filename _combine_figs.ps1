# Stack two screenshots vertically into one figure image (System.Drawing).
Add-Type -AssemblyName System.Drawing
$root = 'c:\Users\USER\Desktop\PSM FAIQ\TrustmartFaiq-main'
$out  = Join-Path $root '_ch5_figures'
$W = 900
$gap = 8

function Combine($a, $b, $dest) {
    $ia = [System.Drawing.Image]::FromFile($a)
    $ib = [System.Drawing.Image]::FromFile($b)
    $ha = [int]($ia.Height * ($W / $ia.Width))
    $hb = [int]($ib.Height * ($W / $ib.Width))
    $bmp = New-Object System.Drawing.Bitmap($W, ($ha + $hb + $gap))
    $g = [System.Drawing.Graphics]::FromImage($bmp)
    $g.Clear([System.Drawing.Color]::White)
    $g.InterpolationMode = [System.Drawing.Drawing2D.InterpolationMode]::HighQualityBicubic
    $g.DrawImage($ia, 0, 0, $W, $ha)
    $g.DrawImage($ib, 0, $ha + $gap, $W, $hb)
    $g.Dispose(); $ia.Dispose(); $ib.Dispose()
    $bmp.Save($dest, [System.Drawing.Imaging.ImageFormat]::Png)
    $bmp.Dispose()
    Write-Output ("combined -> " + (Split-Path $dest -Leaf))
}

Combine "$root\uat_S2_seller_products.png"  "$root\uat_A3_sellers_all_verified.png"  "$out\fig5_8.png"
Combine "$root\uat_B7_my_orders.png"        "$root\uat_S3_seller_orders.png"        "$out\fig5_10.png"
Combine "$root\uatC_step5_modal_open.png"   "$root\uat_A4_resolve_modal_settlement.png" "$out\fig5_17.png"
Combine "$root\notif_seller_narrow_fixed.png" "$root\notif_seller_desktop_fixed.png" "$out\fig5_19.png"
Write-Output "COMBINE DONE"

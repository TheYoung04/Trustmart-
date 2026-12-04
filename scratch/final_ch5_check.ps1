Add-Type -AssemblyName System.IO.Compression.FileSystem
$docx = 'c:\Users\USER\Desktop\PSM FAIQ\TrustmartFaiq-main\CHAPTER_5_TrustMart.docx'
$z = [System.IO.Compression.ZipFile]::OpenRead($docx)
$e = $z.GetEntry('word/document.xml')
$r = New-Object System.IO.StreamReader($e.Open())
$t = $r.ReadToEnd()
$r.Close()
$z.Dispose()
try {
    $x = New-Object System.Xml.XmlDocument
    $x.LoadXml($t)
    Write-Output 'XML: well-formed OK'
} catch { Write-Output ('XML BROKEN: ' + $_.Exception.Message) }
$plain = [regex]::Replace($t, '<[^>]+>', '')
foreach ($w in @('risk settings and migrations', 'risk-hold copy 11, risk gate 6', 'ai_trust.php', 'AI_TRUST_HOLD_RISK', 'AI_SCAM_PATTERNS')) {
    if ($plain.Contains($w)) { Write-Output ("PRESENT: " + $w) } else { Write-Output ("MISSING: " + $w) }
}
$left = [regex]::Matches($plain, '(?i)\bAI\b|TM-AI|artificial intelligence')
Write-Output ("Standalone AI mentions left: " + $left.Count)
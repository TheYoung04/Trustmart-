Add-Type -AssemblyName System.IO.Compression.FileSystem
$docx = 'c:\Users\USER\Desktop\PSM FAIQ\TrustmartFaiq-main\CHAPTER_5_TrustMart.docx'
$z = [System.IO.Compression.ZipFile]::OpenRead($docx)
$e = $z.GetEntry('word/document.xml')
$r = New-Object System.IO.StreamReader($e.Open())
$t = $r.ReadToEnd()
$r.Close()
$z.Dispose()

# 1. XML well-formedness
try {
    $x = New-Object System.Xml.XmlDocument
    $x.LoadXml($t)
    Write-Output 'XML: well-formed OK'
} catch {
    Write-Output ('XML BROKEN: ' + $_.Exception.Message)
}

# 2. Remaining AI mentions per paragraph (identifiers like ai_trust.php are expected)
$paras = [regex]::Split($t, '</w:p>')
$i = 0
foreach ($p in $paras) {
    $plain = [regex]::Replace($p, '<[^>]+>', '')
    if ($plain -match '(?i)\bAI\b|TM-AI|artificial intelligence') {
        Write-Output ("[para $i] " + $plain)
        Write-Output '====='
    }
    $i++
}

# 3. Confirm new wording present
foreach ($w in @('Risk Layer Module', 'TM-RISK 1.0', 'Risk Panel User Interface', 'risk layer')) {
    $plain = [regex]::Replace($t, '<[^>]+>', '')
    if ($plain.Contains($w)) { Write-Output ("PRESENT: " + $w) } else { Write-Output ("MISSING: " + $w) }
}
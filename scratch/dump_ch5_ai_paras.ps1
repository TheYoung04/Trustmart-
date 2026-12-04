Add-Type -AssemblyName System.IO.Compression.FileSystem
$docx = 'c:\Users\USER\Desktop\PSM FAIQ\TrustmartFaiq-main\CHAPTER_5_TrustMart.docx'
$z = [System.IO.Compression.ZipFile]::OpenRead($docx)
$e = $z.GetEntry('word/document.xml')
$r = New-Object System.IO.StreamReader($e.Open())
$t = $r.ReadToEnd()
$r.Close()
$z.Dispose()
$paras = [regex]::Split($t, '</w:p>')
$i = 0
foreach ($p in $paras) {
    $plain = [regex]::Replace($p, '<[^>]+>', '')
    if ($plain -match '(?i)\bAI\b|lapisan|TM-AI|artificial intelligence|kecerdasan|Risk Layer|Risk Panel|risk layer|risk panel|TM-RISK') {
        Write-Output ("[para $i] " + $plain)
        Write-Output '====='
    }
    $i++
}
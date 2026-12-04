Add-Type -AssemblyName System.IO.Compression.FileSystem
$src = 'c:\Users\USER\Desktop\PSM FAIQ\TrustmartFaiq-main\CHAPTER_5_TrustMart.docx'
$dst = 'c:\Users\USER\Desktop\PSM FAIQ\TrustmartFaiq-main\_ch5_fix'
if (Test-Path $dst) { Remove-Item $dst -Recurse -Force }
[System.IO.Compression.ZipFile]::ExtractToDirectory($src, $dst)
Get-ChildItem $dst -Recurse -Filter *.xml | ForEach-Object {
    $t = [System.IO.File]::ReadAllText($_.FullName)
    # strip tags to see the plain text, then find AI / lapisan mentions
    $plain = [regex]::Replace($t, '<[^>]+>', '')
    $ms = [regex]::Matches($plain, '(?s).{0,60}(?i)(lapisan|\bAI\b).{0,60}')
    if ($ms.Count -gt 0) {
        Write-Output ("=== " + $_.FullName + " (" + $ms.Count + " hits) ===")
        foreach ($m in $ms) { Write-Output ($m.Value -replace "`r`n", ' ' -replace "`n", ' ') ; Write-Output '---' }
    }
}
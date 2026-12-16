#Requires -Version 5.1
$ErrorActionPreference = 'Stop'
Push-Location -LiteralPath $PSScriptRoot
try {
    git status --short --branch --untracked-files=no -- . ':!backend' ':!mini-app'
    if ($LASTEXITCODE -ne 0) { throw 'Git status failed' }
    foreach ($area in 'backend','mini-app') {
        Write-Output "`n=== $area ==="
        $pending = git status --short --untracked-files=normal -- $area
        if ($pending) { $pending } else { Write-Output 'Clean' }
        git log -3 --date=short --format='%h %ad %s' --name-only -- $area
    }
    Write-Output "`n=== Untracked outside backend / mini-app ==="
    git ls-files --others --exclude-standard --directory -- . ':!backend' ':!mini-app'
    Write-Output "`n=== ROADMAP.md ==="
    Get-Content -LiteralPath ROADMAP.md -Encoding UTF8 | ForEach-Object {
        if ($_ -match '^\| ([A-Z]+-\d+) \| ([^|]+)\| ([^|]+)\|') {
            Write-Output ("{0,-8} {1} | {2}" -f $Matches[1], $Matches[2].Trim(), $Matches[3].Trim())
        }
    }
} finally {
    Pop-Location
}

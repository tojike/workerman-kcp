# Run from a machine with Docker Desktop (Linux containers), Go and 14+ logical CPUs.
param(
    [string]$Only = '',
    [ValidateRange(1,30)][int]$Rounds = 3,
    [string]$Output = "kcp-$(Get-Date -Format 'yyyyMMdd-HHmmss').jsonl"
)
$ErrorActionPreference = 'Stop'
$root = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
$dest = $ExecutionContext.SessionState.Path.GetUnresolvedProviderPathFromPSPath($Output)
if (Test-Path -LiteralPath $dest) { throw "File exists: $dest" }
$dir = Split-Path -Parent $dest
$filename = Split-Path -Leaf $dest
$binary = Join-Path ([IO.Path]::GetTempPath()) "kcp-compare-$([guid]::NewGuid())"
$oldOs,$oldArch,$oldCgo = $env:GOOS,$env:GOARCH,$env:CGO_ENABLED
Push-Location $PSScriptRoot
try {
    $env:GOOS = 'linux'
    $env:GOARCH = 'amd64'
    $env:CGO_ENABLED = '0'
    go build -trimpath -o $binary .
    if ($LASTEXITCODE) { throw 'Go build failed' }
    docker build -f Dockerfile -t kcp-compare:local .
    if ($LASTEXITCODE) { throw 'Build docker-kcp-server:latest first (see README)' }
    New-Item -ItemType Directory -Force -Path $dir | Out-Null
    docker run --rm --network none --cap-add NET_ADMIN --ulimit nofile=65536:65536 --memory=5g `
        -e "ONLY=$Only" -e "ROUNDS=$Rounds" -e "FILE=$filename" `
        -v "${root}/src:/app/src:ro" -v "${root}/docker/server.php:/app/docker/server.php:ro" `
        -v "${PSScriptRoot}:/suite:ro" -v "${binary}:/bench:ro" -v "${dir}:/results" `
        kcp-compare:local sh -ec 'cp /bench /tmp/duel && chmod +x /tmp/duel && php /suite/run.php > "/results/$FILE"'
    if ($LASTEXITCODE -or !(Get-Item -LiteralPath $dest).Length) { throw 'Incomplete run. Check the partial JSONL file.' }
    Write-Host "Saved $dest"
} finally {
    $env:GOOS,$env:GOARCH,$env:CGO_ENABLED = $oldOs,$oldArch,$oldCgo
    Pop-Location
    if (Test-Path -LiteralPath $binary) { Remove-Item -LiteralPath $binary }
}

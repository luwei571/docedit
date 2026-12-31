$ErrorActionPreference = 'Stop'
$site = $PSScriptRoot
$collabServer = Join-Path $site 'collab-server\server.js'

if (-not (Test-Path -LiteralPath $collabServer)) { Write-Host 'Collab server files not found'; exit 1 }

function Find-Node {
  $cmd = Get-Command node -ErrorAction SilentlyContinue
  if ($cmd) { return $cmd.Source }
  foreach ($p in @(
    'C:\Program Files\nodejs\node.exe',
    'C:\Program Files (x86)\nodejs\node.exe'
  )) { if (Test-Path -LiteralPath $p) { return $p } }
  return $null
}

$node = Find-Node
if (-not $node) { Write-Host 'Node.js not found. Install Node.js or start collab-server manually.'; exit 1 }

Write-Host "Node: $node"
# PHP 与 Node 必须读同一个 collab-secret；默认数据目录是站点目录同级的 docedit-data。
if (-not $env:DOCEDIT_DATA_DIR) {
  $env:DOCEDIT_DATA_DIR = Join-Path (Split-Path -Parent $site) 'docedit-data'
}
if (-not (Test-Path -LiteralPath $env:DOCEDIT_DATA_DIR)) {
  New-Item -ItemType Directory -Path $env:DOCEDIT_DATA_DIR -Force | Out-Null
}
Write-Host "Data: $env:DOCEDIT_DATA_DIR"
Get-NetTCPConnection -LocalPort 8083 -State Listen -ErrorAction SilentlyContinue |
  ForEach-Object { Stop-Process -Id $_.OwningProcess -Force -ErrorAction SilentlyContinue }
Start-Sleep -Seconds 1

Write-Host 'Starting collab WebSocket server on ws://127.0.0.1:8083 ...'
Start-Process -FilePath $node -ArgumentList @($collabServer) -WorkingDirectory $site | Out-Null
Start-Sleep -Seconds 2

try {
  (Invoke-WebRequest -Uri 'http://127.0.0.1:8083/health' -UseBasicParsing -TimeoutSec 5).Content
} catch {
  Write-Host "health check failed: $($_.Exception.Message)"
}
Write-Host ''
Write-Host 'Health: http://127.0.0.1:8083/health'
Write-Host 'Stop by closing the Node console window, or kill port 8083.'

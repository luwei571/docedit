$ErrorActionPreference = 'Stop'
$site = $PSScriptRoot

# PHP 路径：优先 DOCEDIT_PHP，其次 PATH 里的 php
function Find-Php {
  if ($env:DOCEDIT_PHP -and (Test-Path -LiteralPath $env:DOCEDIT_PHP)) { return $env:DOCEDIT_PHP }
  $cmd = Get-Command php -ErrorAction SilentlyContinue
  if ($cmd) { return $cmd.Source }
  return $null
}
$php = Find-Php
if (-not $php) { Write-Host 'PHP not found: install PHP 8.1+ or set DOCEDIT_PHP to php.exe'; exit 1 }
$ext = Join-Path (Split-Path -Parent $php) 'ext'
if (-not (Test-Path -LiteralPath $ext)) { $ext = $null }

if (-not (Test-Path -LiteralPath (Join-Path $site 'index.php'))) { Write-Host "Site files not found in $site"; exit 1 }

function Stop-Port([int]$port) {
  Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue |
    ForEach-Object { Stop-Process -Id $_.OwningProcess -Force -ErrorAction SilentlyContinue }
}

Write-Host 'Stopping old instance on port 8082 (if any)...'
Stop-Port 8082
Start-Sleep -Seconds 1

Write-Host 'Starting PHP server on http://127.0.0.1:8082 ...'
$phpArgs = @('-d','display_errors=1')
if ($ext) { $phpArgs += @('-d', "extension_dir=$ext") }
$phpArgs += @(
  '-d','extension=pdo_mysql',
  '-d','extension=mysqli',
  '-d','extension=mbstring',
  '-d','extension=zip',
  '-d','extension=gd',
  '-d','extension=openssl',
  '-d','extension=fileinfo',
  '-d','upload_max_filesize=24M',
  '-d','post_max_size=32M',
  '-S','127.0.0.1:8082',
  '-t',$site,
  (Join-Path $site 'router.php')
)
Start-Process -FilePath $php -ArgumentList $phpArgs -WorkingDirectory $site | Out-Null
Start-Sleep -Seconds 2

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
$collabServer = Join-Path $site 'collab-server\server.js'
if ($node -and (Test-Path -LiteralPath $collabServer)) {
  Write-Host 'Starting collab WebSocket server on ws://127.0.0.1:8083 ...'
  Stop-Port 8083
  Start-Process -FilePath $node -ArgumentList @($collabServer) -WorkingDirectory $site | Out-Null
  Start-Sleep -Seconds 2
} else {
  Write-Host '[warn] Node.js or collab-server not found; collaboration disabled.'
}

$gateway = Join-Path $site 'gateway-server\server.js'
if ($node -and (Test-Path -LiteralPath $gateway)) {
  Write-Host 'Starting HTTPS gateway on https://localhost:8443 ...'
  Stop-Port 8443
  Start-Process -FilePath $node -ArgumentList @($gateway) -WorkingDirectory $site | Out-Null
  Start-Sleep -Seconds 1
}

$dataDir = $env:DOCEDIT_DATA_DIR
if (-not $dataDir) { $dataDir = Join-Path (Split-Path -Parent $site) 'docedit-data' }
$tmpDir = Join-Path $dataDir 'tmp'
New-Item -ItemType Directory -Force -Path $tmpDir | Out-Null
$workerPidFile = Join-Path $tmpDir 'worker.pid'
if (Test-Path -LiteralPath $workerPidFile) {
  $oldWorker = (Get-Content -LiteralPath $workerPidFile -Raw).Trim()
  if ($oldWorker -match '^\d+$') {
    Stop-Process -Id ([int]$oldWorker) -Force -ErrorAction SilentlyContinue
    Start-Sleep -Milliseconds 500
  }
}
Write-Host 'Starting queue worker (webhook / email / PDF / bundle) ...'
Start-Process -FilePath $php -ArgumentList (Join-Path $site 'tools\worker.php') `
  -WorkingDirectory $site -WindowStyle Hidden `
  -RedirectStandardOutput (Join-Path $tmpDir 'worker-stdout.log') `
  -RedirectStandardError (Join-Path $tmpDir 'worker-stderr.log') | Out-Null
Start-Sleep -Seconds 1

Start-Process 'https://localhost:8443/'
Write-Host ''
Write-Host 'Site: http://127.0.0.1:8082/'
Write-Host 'HTTPS: https://localhost:8443/'
Write-Host 'Collab health: http://127.0.0.1:8083/health'
Write-Host "Worker pid: $workerPidFile"
Write-Host "Worker log: $(Join-Path $tmpDir 'worker.log')"
Write-Host 'Stop: kill ports 8082 / 8083 / 8443, then stop the pid in worker.pid.'

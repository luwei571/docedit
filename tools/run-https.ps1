$ErrorActionPreference = 'Stop'
$site = Split-Path -Parent $PSScriptRoot
Set-Location $site

function Test-Port([int]$port) {
    try {
        $tcp = New-Object System.Net.Sockets.TcpClient
        $tcp.Connect('127.0.0.1', $port)
        $tcp.Close()
        return $true
    } catch { return $false }
}

if (Test-Port 8443) {
    Write-Host 'HTTPS 入口 8443 已在运行，跳过启动。'
    exit 0
}

function Find-Node {
    $cmd = Get-Command node -ErrorAction SilentlyContinue
    if ($cmd) { return $cmd.Source }
    foreach ($p in @('C:\Program Files\nodejs\node.exe','C:\Program Files (x86)\nodejs\node.exe')) {
        if (Test-Path -LiteralPath $p) { return $p }
    }
    return $null
}

$node = Find-Node
if (-not $node) { throw '没有找到 Node.js' }
$log = Join-Path $site 'logs\https-service.log'
New-Item -ItemType Directory -Force -Path (Split-Path $log) | Out-Null
& $node (Join-Path $site 'gateway-server\server.js') *>> $log

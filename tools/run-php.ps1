$ErrorActionPreference = 'Stop'
$site = Split-Path -Parent $PSScriptRoot
Set-Location $site

function Test-Port([int]$port) {
    try {
        $tcp = New-Object System.Net.Sockets.TcpClient
        $tcp.Connect('127.0.0.1', $port)
        $tcp.Close()
        return $true
    } catch {
        return $false
    }
}

if (Test-Port 8082) {
    Write-Host 'PHP 8082 已在运行，跳过启动。'
    exit 0
}

function Find-Php {
    if ($env:DOCEDIT_PHP -and (Test-Path -LiteralPath $env:DOCEDIT_PHP)) { return $env:DOCEDIT_PHP }
    $cmd = Get-Command php -ErrorAction SilentlyContinue
    if ($cmd) { return $cmd.Source }
    return $null
}
$php = Find-Php
if (-not $php) { throw '没有找到 PHP：请安装 PHP 8.1+ 并加入 PATH，或设置 DOCEDIT_PHP' }
$ext = Join-Path (Split-Path -Parent $php) 'ext'
if (-not (Test-Path -LiteralPath $ext)) { $ext = $null }

$log = Join-Path $site 'logs\php-service.log'
New-Item -ItemType Directory -Force -Path (Split-Path $log) | Out-Null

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
& $php @phpArgs *>> $log

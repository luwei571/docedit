$ErrorActionPreference = 'Stop'
$port = 3306
try {
    $tcp = New-Object System.Net.Sockets.TcpClient
    $tcp.Connect('127.0.0.1', $port)
    $tcp.Close()
    Write-Host 'MySQL 已在运行，跳过启动。'
    exit 0
} catch {}

# 通过环境变量指定 MySQL 安装位置，或用默认安装路径
$mysqld = if ($env:DOCEDIT_MYSQLD) { $env:DOCEDIT_MYSQLD } else { 'C:\Program Files\MySQL\MySQL Server 8.0\bin\mysqld.exe' }
$ini = if ($env:DOCEDIT_MYSQL_INI) { $env:DOCEDIT_MYSQL_INI } else { Join-Path (Split-Path -Parent $mysqld) '..\my.ini' }
if (-not (Test-Path -LiteralPath $mysqld)) { throw "找不到 mysqld：$mysqld；请设置 DOCEDIT_MYSQLD" }
$log = Join-Path (Split-Path -Parent $mysqld) 'mysql-service.log'
& $mysqld "--defaults-file=$ini" '--console' *>> $log

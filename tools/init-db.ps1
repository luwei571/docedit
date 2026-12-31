# 初始化 docedit 库与应用账号。
# 用法：先设置环境变量，再执行本脚本
#   $env:DOCEDIT_DB_ROOT_USER = 'root'
#   $env:DOCEDIT_DB_ROOT_PASS = '你的 root 密码'
#   $env:DOCEDIT_DB_PASS      = '给 docedit_app 设的密码'
$ErrorActionPreference = 'Stop'

function Find-Tool([string]$name, [string]$envName) {
    $fromEnv = [Environment]::GetEnvironmentVariable($envName)
    if ($fromEnv -and (Test-Path -LiteralPath $fromEnv)) { return $fromEnv }
    $cmd = Get-Command $name -ErrorAction SilentlyContinue
    if ($cmd) { return $cmd.Source }
    throw "找不到 $name：请加入 PATH，或用环境变量 $envName 指定完整路径"
}
$mysql = Find-Tool 'mysql' 'DOCEDIT_MYSQL'

$rootUser = if ($env:DOCEDIT_DB_ROOT_USER) { $env:DOCEDIT_DB_ROOT_USER } else { 'root' }
$rootPass = $env:DOCEDIT_DB_ROOT_PASS
if (-not $rootPass) { throw '缺少环境变量 DOCEDIT_DB_ROOT_PASS（root 密码）' }
$appPass = $env:DOCEDIT_DB_PASS
if (-not $appPass) { throw '缺少环境变量 DOCEDIT_DB_PASS（docedit_app 密码）' }

$sql = @"
CREATE DATABASE IF NOT EXISTS docedit DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'docedit_app'@'127.0.0.1' IDENTIFIED BY '$appPass';
CREATE USER IF NOT EXISTS 'docedit_app'@'localhost' IDENTIFIED BY '$appPass';
GRANT ALL PRIVILEGES ON docedit.* TO 'docedit_app'@'127.0.0.1';
GRANT ALL PRIVILEGES ON docedit.* TO 'docedit_app'@'localhost';
FLUSH PRIVILEGES;
"@

& $mysql --protocol=TCP --host=127.0.0.1 --port=3306 "--user=$rootUser" "--password=$rootPass" --default-character-set=utf8mb4 -e $sql

Write-Host 'docedit 库与 docedit_app 账号已就绪；导入 schema.sql 后即可启动站点。'

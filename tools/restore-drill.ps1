param(
    [string]$BackupDir = ''
)
# 恢复演练：把最近一次备份恢复进临时库 docedit_restore_check 并校验行数。
# 需要环境变量 DOCEDIT_DB_ROOT_USER / DOCEDIT_DB_ROOT_PASS（或有 DROP/CREATE 权限的账号）。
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
if (-not $rootPass) { throw '缺少环境变量 DOCEDIT_DB_ROOT_PASS' }

$site = Split-Path -Parent $PSScriptRoot
$backupRoot = if ($env:DOCEDIT_BACKUP_DIR) { $env:DOCEDIT_BACKUP_DIR } else { Join-Path (Split-Path -Parent $site) 'docedit-backups' }
if ($BackupDir -eq '') {
    $BackupDir = Get-ChildItem -LiteralPath $backupRoot -Directory |
        Where-Object { Test-Path (Join-Path $_.FullName 'docedit.sql') } |
        Sort-Object LastWriteTime -Descending |
        Select-Object -First 1 -ExpandProperty FullName
}
if (-not $BackupDir -or -not (Test-Path (Join-Path $BackupDir 'docedit.sql'))) {
    throw '没有找到可用的备份目录'
}

$db = 'docedit_restore_check'
$errFile = Join-Path $env:TEMP 'docedit-restore.err'
$tmp = Join-Path $backupRoot '_restore-check'
$auth = @("--user=$rootUser", "--password=$rootPass")

& $mysql --protocol=TCP --host=127.0.0.1 --port=3306 @auth --default-character-set=utf8mb4 -e "DROP DATABASE IF EXISTS $db; CREATE DATABASE $db DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
$p = Start-Process -FilePath $mysql -ArgumentList (@('--protocol=TCP','--host=127.0.0.1','--port=3306') + $auth + @('--default-character-set=utf8mb4',$db)) `
    -RedirectStandardInput (Join-Path $BackupDir 'docedit.sql') -RedirectStandardError $errFile -Wait -PassThru -NoNewWindow
if ($p.ExitCode -ne 0) { throw "恢复失败：$(Get-Content $errFile -Raw)" }

$tables = (& $mysql --protocol=TCP --host=127.0.0.1 --port=3306 @auth --default-character-set=utf8mb4 -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$db';").Trim()
$users = (& $mysql --protocol=TCP --host=127.0.0.1 --port=3306 @auth --default-character-set=utf8mb4 -N -e "SELECT COUNT(*) FROM $db.users;").Trim()
$docs = (& $mysql --protocol=TCP --host=127.0.0.1 --port=3306 @auth --default-character-set=utf8mb4 -N -e "SELECT COUNT(*) FROM $db.documents;").Trim()

$uploadCount = -1
if (Test-Path (Join-Path $BackupDir 'uploads.zip')) {
    if (Test-Path $tmp) { Remove-Item -LiteralPath $tmp -Recurse -Force }
    New-Item -ItemType Directory -Force -Path $tmp | Out-Null
    Expand-Archive -Path (Join-Path $BackupDir 'uploads.zip') -DestinationPath $tmp -Force
    $uploadCount = (Get-ChildItem -LiteralPath $tmp -Recurse -File | Measure-Object).Count
}

& $mysql --protocol=TCP --host=127.0.0.1 --port=3306 @auth -e "DROP DATABASE IF EXISTS $db;"
if (Test-Path $tmp) { Remove-Item -LiteralPath $tmp -Recurse -Force }
Remove-Item -LiteralPath $errFile -Force -ErrorAction SilentlyContinue

if ([int]$tables -lt 18 -or [int]$users -lt 1) {
    throw "恢复演练校验失败：tables=$tables users=$users"
}

Write-Host "恢复演练通过：$BackupDir"
Write-Host "tables=$tables users=$users documents=$docs upload_files=$uploadCount"

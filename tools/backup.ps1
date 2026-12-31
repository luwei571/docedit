param(
    [int]$Keep = 14,
    [string]$Remote = $env:DOCEDIT_BACKUP_REMOTE,
    [string]$DbHost = $(if ($env:DOCEDIT_DB_HOST) { $env:DOCEDIT_DB_HOST } else { '127.0.0.1' }),
    [int]$DbPort = $(if ($env:DOCEDIT_DB_PORT) { [int]$env:DOCEDIT_DB_PORT } else { 3306 }),
    [string]$DbName = $(if ($env:DOCEDIT_DB_NAME) { $env:DOCEDIT_DB_NAME } else { 'docedit' }),
    [string]$DbUser = $(if ($env:DOCEDIT_DB_USER) { $env:DOCEDIT_DB_USER } else { 'docedit_app' })
)
$ErrorActionPreference = 'Stop'

$site = Split-Path -Parent $PSScriptRoot
$data = if ($env:DOCEDIT_DATA_DIR) { $env:DOCEDIT_DATA_DIR } else { Join-Path (Split-Path -Parent $site) 'docedit-data' }
$backupRoot = if ($env:DOCEDIT_BACKUP_DIR) { $env:DOCEDIT_BACKUP_DIR } else { Join-Path (Split-Path -Parent $site) 'docedit-backups' }
$stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
$dir = Join-Path $backupRoot "auto-$stamp"

# 数据库密码只从环境变量读取：$env:DOCEDIT_DB_PASS = '...'
$dbPass = $env:DOCEDIT_DB_PASS
if (-not $dbPass) { throw '缺少环境变量 DOCEDIT_DB_PASS（数据库密码）' }

function Find-Tool([string]$name, [string]$envName) {
    $fromEnv = [Environment]::GetEnvironmentVariable($envName)
    if ($fromEnv -and (Test-Path -LiteralPath $fromEnv)) { return $fromEnv }
    $cmd = Get-Command $name -ErrorAction SilentlyContinue
    if ($cmd) { return $cmd.Source }
    throw "找不到 $name：请加入 PATH，或用环境变量 $envName 指定完整路径"
}
$mysqlDump = Find-Tool 'mysqldump' 'DOCEDIT_MYSQLDUMP'

New-Item -ItemType Directory -Force -Path $dir | Out-Null

$dumpFile = Join-Path $dir 'docedit.sql'
$errFile = Join-Path $dir 'mysqldump.err'
$p = Start-Process -FilePath $mysqlDump -ArgumentList @(
    '--protocol=TCP',"--host=$DbHost","--port=$DbPort",
    "--user=$DbUser","--password=$dbPass",
    '--default-character-set=utf8mb4','--single-transaction','--quick',
    '--routines','--triggers',$DbName
) -RedirectStandardOutput $dumpFile -RedirectStandardError $errFile -Wait -PassThru -NoNewWindow
if ($p.ExitCode -ne 0) { throw "mysqldump 失败：$(Get-Content $errFile -Raw)" }
if ((Get-Item $dumpFile).Length -lt 1024) { throw 'mysqldump 输出过小，备份不可信' }
$tail = (Get-Content -LiteralPath $dumpFile -Tail 5) -join "`n"
if ($tail -notmatch 'Dump completed') { throw 'mysqldump 没有输出 Dump completed，备份可能被截断' }

$uploads = Join-Path $data 'uploads'
if (Test-Path -LiteralPath $uploads) {
    Compress-Archive -Path (Join-Path $uploads '*') -DestinationPath (Join-Path $dir 'uploads.zip') -CompressionLevel Optimal -Force
}

$tls = Join-Path $data 'tls'
if (Test-Path -LiteralPath $tls) {
    Copy-Item -LiteralPath $tls -Destination (Join-Path $dir 'tls') -Recurse -Force
}

$manifest = [ordered]@{
    created_at = (Get-Date).ToString('yyyy-MM-dd HH:mm:ss')
    database   = $DbName
    dump_bytes = (Get-Item $dumpFile).Length
    uploads_zip_bytes = if (Test-Path (Join-Path $dir 'uploads.zip')) { (Get-Item (Join-Path $dir 'uploads.zip')).Length } else { 0 }
    tls_copied = Test-Path (Join-Path $dir 'tls\localhost.pfx')
}
$manifest | ConvertTo-Json | Set-Content -LiteralPath (Join-Path $dir 'manifest.json') -Encoding utf8

# 可选异地备份：设置 DOCEDIT_BACKUP_REMOTE=rclone 远端（如 oss:docedit-backups/）
# 或在计划任务里传 -Remote。没有配置就只保留本机备份。
if ($Remote) {
    $rclone = Get-Command rclone -ErrorAction SilentlyContinue
    if (-not $rclone) { throw "配置了异地备份，但找不到 rclone：$Remote" }
    & $rclone.Source copy $dir $Remote --quiet
    if ($LASTEXITCODE -ne 0) { throw "rclone 上传失败（exit $LASTEXITCODE）：$Remote" }
    Write-Host "异地备份完成：$Remote"
}

Get-ChildItem -LiteralPath $backupRoot -Directory |
    Where-Object { $_.Name -like 'auto-*' } |
    Sort-Object Name -Descending |
    Select-Object -Skip $Keep |
    ForEach-Object { Remove-Item -LiteralPath $_.FullName -Recurse -Force }

Write-Host "备份完成：$dir"

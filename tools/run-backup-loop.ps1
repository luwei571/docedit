$ErrorActionPreference = 'Continue'
$backup = Join-Path $PSScriptRoot 'backup.ps1'
$log = Join-Path (Split-Path -Parent $PSScriptRoot) 'logs\backup.log'
New-Item -ItemType Directory -Force -Path (Split-Path $log) | Out-Null
Add-Content -LiteralPath $log -Value "$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') 备份循环启动，间隔 6 小时" -Encoding utf8
while ($true) {
    try {
        & $backup
        Add-Content -LiteralPath $log -Value "$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') 备份完成" -Encoding utf8
    } catch {
        $msg = "$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') 自动备份失败：$($_.Exception.Message)"
        Add-Content -LiteralPath $log -Value $msg -Encoding utf8
    }
    Start-Sleep -Seconds (6 * 3600)
}

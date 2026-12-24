# Registers a Task Scheduler job that runs deploy\monitor.ps1 every 5 minutes (run in an elevated PowerShell).
# Runs as SYSTEM so it works without anyone logged in. Re-running replaces the existing task.
$ErrorActionPreference = 'Stop'
$script = Join-Path $PSScriptRoot 'monitor.ps1'

$action = New-ScheduledTaskAction -Execute 'powershell.exe' `
    -Argument "-NoProfile -NonInteractive -ExecutionPolicy Bypass -File `"$script`""
$trigger = New-ScheduledTaskTrigger -Once -At (Get-Date) -RepetitionInterval (New-TimeSpan -Minutes 5)
$settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 4)
$principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest

Register-ScheduledTask -TaskName 'penna-monitor' -Action $action -Trigger $trigger `
    -Settings $settings -Principal $principal -Force | Out-Null

schtasks /query /tn penna-monitor /fo LIST

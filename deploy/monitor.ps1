# Penna 감시: 사이트와 백업을 확인하고, 문제가 생기거나 풀리면 메일을 보낸다.
# 작업 스케줄러 penna-monitor가 5분마다 실행한다 (deploy\register-monitor-task.ps1).
# PHP가 죽어도 동작해야 하므로 PHP를 쓰지 않는다. 메일 설정은 .env에서 읽는다.
#   받는 주소: .env의 ALERT_EMAIL (없으면 MAIL_FROM_ADDRESS)
#   시험 메일: powershell -ExecutionPolicy Bypass -File G:\penna\deploy\monitor.ps1 -TestMail
# 이 파일은 UTF-8 BOM으로 저장한다 (Windows PowerShell 5.1이 한글을 읽는 데 필요).
param(
    [string]$Url = '',                                 # 비우면 .env의 APP_URL
    [string]$LocalUrl = 'http://192.168.0.24:8765/up',
    [string]$BackupDir = 'G:\penna_backups\db',
    [string]$MirrorDir = 'D:\OneDrive\DEV\penna_backup\auto\db',
    [int]$MaxBackupHours = 26,
    [int]$FailuresBeforeAlert = 3,                     # 사이트는 연속 3번(약 10~15분) 실패해야 알린다
    [int]$RemindHours = 24,
    [string]$StateFile = '',
    [string]$EnvFile = '',                             # 비우면 이 저장소의 .env
    [switch]$TestMail,
    [switch]$DryRun                                    # 메일을 보내지 않고 내용만 출력
)

$ErrorActionPreference = 'Stop'
$root = Split-Path $PSScriptRoot -Parent
$logFile = Join-Path $root 'storage\logs\monitor.log'
if (-not $StateFile) { $StateFile = Join-Path $root 'storage\app\monitor-state.json' }
if (-not $EnvFile) { $EnvFile = Join-Path $root '.env' }
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12

function Write-Log([string]$msg) {
    $line = '{0} {1}' -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $msg
    Add-Content -Path $logFile -Value $line -Encoding UTF8
    Write-Output $line
}

function Read-Env {
    $values = @{}
    foreach ($line in [IO.File]::ReadAllLines($EnvFile)) {
        if ($line -match '^\s*([A-Z0-9_]+)\s*=\s*(.*?)\s*$') {
            $values[$Matches[1]] = $Matches[2] -replace '^"(.*)"$', '$1' -replace "^'(.*)'$", '$1'
        }
    }
    $values
}

function Send-Alert([string]$subject, [string]$body) {
    if ($DryRun) { Write-Output "[DryRun] $subject`n$body"; return }
    $to = if ($config.ALERT_EMAIL) { $config.ALERT_EMAIL } else { $config.MAIL_FROM_ADDRESS }
    $mail = New-Object Net.Mail.MailMessage $config.MAIL_FROM_ADDRESS, $to, $subject, $body
    $mail.SubjectEncoding = $mail.BodyEncoding = [Text.Encoding]::UTF8
    # SmtpClient는 465(SMTPS)를 지원하지 않아 같은 서버의 587(STARTTLS)을 쓴다.
    $smtp = New-Object Net.Mail.SmtpClient $config.MAIL_HOST, 587
    $smtp.EnableSsl = $true
    $smtp.Timeout = 30000
    $smtp.Credentials = New-Object Net.NetworkCredential $config.MAIL_USERNAME, $config.MAIL_PASSWORD
    try { $smtp.Send($mail) } finally { $mail.Dispose(); $smtp.Dispose() }
}

# 정상이면 빈 문자열, 아니면 이유
function Test-Url([string]$address) {
    try {
        Invoke-WebRequest -Uri $address -UseBasicParsing -TimeoutSec 40 | Out-Null
        ''
    }
    catch { $_.Exception.Message }
}

function Test-Backup([string]$dir) {
    $newest = Get-ChildItem $dir -Filter '*.sql.gz' -ErrorAction SilentlyContinue |
        Sort-Object LastWriteTime -Descending | Select-Object -First 1
    if (-not $newest) { return "백업 파일이 없습니다: $dir" }
    if ($newest.LastWriteTime -lt (Get-Date).AddHours(-$MaxBackupHours)) {
        return "마지막 백업이 $($newest.LastWriteTime.ToString('yyyy-MM-dd HH:mm'))입니다: $dir"
    }
    ''
}

try {
    $config = Read-Env
    if (-not $Url) { $Url = $config.APP_URL }

    if ($TestMail) {
        Send-Alert '[Penna] 알림 시험' '감시 알림 메일이 정상으로 발송됩니다.'
        Write-Log 'Test mail sent'
        exit 0
    }

    $siteError = Test-Url $Url
    if ($siteError) {
        $localError = Test-Url $LocalUrl
        $siteError += if ($localError) { "`n이 PC에서 직접 접속해도 실패합니다: $localError" }
        else { "`n이 PC의 웹 서버는 응답합니다. DB 서버, NPM, Cloudflare, 인터넷 연결을 확인하세요." }
    }

    $checks = @(
        @{ Key = 'site'; Name = '사이트 접속'; Error = $siteError; Needed = $FailuresBeforeAlert }
        @{ Key = 'backup'; Name = 'DB 백업'; Error = (Test-Backup $BackupDir); Needed = 1 }
        @{ Key = 'mirror'; Name = 'OneDrive 백업 사본'; Error = (Test-Backup $MirrorDir); Needed = 1 }
    )

    $state = @{}
    if (Test-Path $StateFile) {
        try {
            $saved = Get-Content $StateFile -Raw -Encoding UTF8 | ConvertFrom-Json
            foreach ($p in $saved.PSObject.Properties) { $state[$p.Name] = @{ Failures = [int]$p.Value.Failures; AlertedAt = [string]$p.Value.AlertedAt } }
        }
        catch { Write-Log "State file unreadable, starting over: $_" }
    }

    foreach ($c in $checks) {
        $s = $state[$c.Key]
        if (-not $s) { $s = $state[$c.Key] = @{ Failures = 0; AlertedAt = '' } }
        # 메일 발송에 실패하면 상태를 바꾸지 않아 다음 실행에서 다시 보낸다.
        try {
            if ($c.Error) {
                $s.Failures++
                Write-Log "FAIL $($c.Key) ($($s.Failures)): $($c.Error -replace '\s+', ' ')"
                $due = -not $s.AlertedAt -or [datetime]$s.AlertedAt -lt (Get-Date).AddHours(-$RemindHours)
                if ($s.Failures -ge $c.Needed -and $due) {
                    Send-Alert "[Penna] 문제 발생: $($c.Name)" "$($c.Error)`n`n확인 시각: $(Get-Date -Format 'yyyy-MM-dd HH:mm')`n주소: $Url"
                    $s.AlertedAt = (Get-Date).ToString('s')
                    Write-Log "Alert sent: $($c.Key)"
                }
            }
            else {
                if ($s.AlertedAt) {
                    Send-Alert "[Penna] 복구됨: $($c.Name)" "다시 정상입니다.`n`n확인 시각: $(Get-Date -Format 'yyyy-MM-dd HH:mm')`n주소: $Url"
                    Write-Log "Recovery sent: $($c.Key)"
                }
                $s.Failures = 0
                $s.AlertedAt = ''
            }
        }
        catch { Write-Log "Mail failed ($($c.Key)): $($_.Exception.Message)" }
    }

    $state | ConvertTo-Json | Set-Content $StateFile -Encoding UTF8
}
catch {
    Write-Log "MONITOR FAILED: $_"
    exit 1
}
exit 0

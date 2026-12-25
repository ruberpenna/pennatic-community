# Penna 감시: 사이트와 백업을 확인하고, 문제가 생기거나 풀리면 메일을 보낸다.
# 작업 스케줄러 penna-monitor가 5분마다 실행한다 (deploy\register-monitor-task.ps1).
# PHP가 죽어도 동작해야 하므로 PHP를 쓰지 않는다. 메일 설정은 .env에서 읽는다.
#   받는 주소: .env의 ALERT_EMAIL (없으면 MAIL_FROM_ADDRESS)
#   시험 메일: powershell -ExecutionPolicy Bypass -File G:\penna\deploy\monitor.ps1 -TestMail
# 이 파일은 UTF-8 BOM으로 저장한다 (Windows PowerShell 5.1이 한글을 읽는 데 필요).
param(
    [string]$Url = '',                                 # 비우면 .env의 APP_URL
    [string]$LocalUrl = 'http://192.168.0.24:8765/up',
    # 사이트가 안 열릴 때 끊긴 구간을 찾으려고 확인하는 주소
    [string]$RouterIp = '192.168.0.1',
    [string]$NpmIp = '192.168.0.33',
    [string]$DbIp = '',                                # 비우면 .env의 DB_HOST
    [string[]]$InternetIps = @('1.1.1.1', '8.8.8.8'),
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

function Test-Ping([string]$address) {
    foreach ($i in 1..3) {
        $ping = New-Object Net.NetworkInformation.Ping
        try { if ($ping.Send($address, 1500).Status -eq 'Success') { return $true } } catch { } finally { $ping.Dispose() }
    }
    $false
}

function Test-Port([string]$address, [int]$port) {
    $client = New-Object Net.Sockets.TcpClient
    try { $client.ConnectAsync($address, $port).Wait(3000) -and $client.Connected } catch { $false } finally { $client.Close() }
}

# 사이트가 안 열릴 때 구간별로 확인한다. Cause는 추정 원인(여럿이면 ', '로 연결), Report는 메일에 넣을 구간별 상태.
function Get-Outage([string]$siteError) {
    if (Test-Path (Join-Path $root 'storage\framework\down')) {
        return @{ Cause = '점검 모드'; Report = "배포 중이거나 점검 모드입니다. 배포가 끝났는데도 계속되면 php artisan up을 실행하세요." }
    }

    $localError = Test-Url $LocalUrl
    $router = Test-Ping $RouterIp
    $internet = [bool]($InternetIps | Where-Object { Test-Port $_ 443 } | Select-Object -First 1)
    $npm = Test-Ping $NpmIp
    $dbPort = Test-Port $DbIp 3306
    $db = $dbPort -or (Test-Ping $DbIp)

    $causes = @()
    if (-not $router) { $causes += '공유기 또는 이 PC의 랜선' }
    elseif (-not $internet) { $causes += '인터넷 회선(통신사 또는 공유기)' }
    if ($localError) { $causes += '이 PC의 웹 서버' }
    if (-not $npm) { $causes += 'NPM PC' }
    if (-not $db) { $causes += 'DB PC' } elseif (-not $dbPort) { $causes += 'DB PC의 MySQL' }

    # 모든 구간이 응답하면 오류 번호로 추정한다. NPM 프로그램은 이 PC에서 직접 확인할 수 없다.
    if (-not $causes) {
        $code = if ($siteError -match '\((\d{3})\)') { [int]$Matches[1] } else { 0 }
        $causes += switch ($code) {
            { $_ -ge 520 -and $_ -le 530 } { 'NPM 프로그램, 공유기 포트 전달, 공인 IP 변경 중 하나(Cloudflare가 집까지 들어오지 못함)'; break }
            { $_ -in 502, 504 } { 'NPM에서 이 PC로 가는 연결'; break }
            { $_ -in 500, 503 } { '사이트 프로그램 오류(storage\logs의 laravel 로그 확인)'; break }
            default { '알 수 없음(이 PC에서 본 구간은 모두 정상)' }
        }
    }

    $mark = { param($ok) if ($ok) { '정상' } else { '끊김' } }
    $dbState = if ($dbPort) { '정상' } elseif ($db) { 'PC는 켜져 있지만 MySQL이 응답하지 않음' } else { '끊김' }
    $lines = @(
        "- 공유기 ($RouterIp): $(& $mark $router)"
        "- 인터넷: $(& $mark $internet)"
        "- NPM PC ($NpmIp): $(& $mark $npm)"
        "- 이 PC의 웹 서버: $(if ($localError) { "응답 없음 - $localError" } else { '정상' })"
        "- DB PC ($DbIp): $dbState"
    )
    $stopped = Get-Service 'penna-*' -ErrorAction SilentlyContinue | Where-Object { $_.Status -ne 'Running' }
    if ($stopped) { $lines += "- 멈춘 서비스: $($stopped.Name -join ', ')" }

    @{ Cause = $causes -join ', '; Report = "구간별 상태`n" + ($lines -join "`n") }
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
    if (-not $DbIp) { $DbIp = if ($config.DB_HOST) { $config.DB_HOST } else { '192.168.0.27' } }

    if ($TestMail) {
        Send-Alert '[Penna] 알림 시험' '감시 알림 메일이 정상으로 발송됩니다.'
        Write-Log 'Test mail sent'
        exit 0
    }

    $siteError = Test-Url $Url
    $outage = if ($siteError) { Get-Outage $siteError } else { @{ Cause = ''; Report = '' } }

    $checks = @(
        @{ Key = 'site'; Name = '사이트 접속'; Error = $siteError; Cause = $outage.Cause; Report = $outage.Report; Needed = $FailuresBeforeAlert }
        @{ Key = 'backup'; Name = 'DB 백업'; Error = (Test-Backup $BackupDir); Needed = 1 }
        @{ Key = 'mirror'; Name = 'OneDrive 백업 사본'; Error = (Test-Backup $MirrorDir); Needed = 1 }
    )

    $state = @{}
    if (Test-Path $StateFile) {
        try {
            $saved = Get-Content $StateFile -Raw -Encoding UTF8 | ConvertFrom-Json
            foreach ($p in $saved.PSObject.Properties) { $state[$p.Name] = @{ Failures = [int]$p.Value.Failures; AlertedAt = [string]$p.Value.AlertedAt; Since = [string]$p.Value.Since; Causes = [string]$p.Value.Causes } }
        }
        catch { Write-Log "State file unreadable, starting over: $_" }
    }

    foreach ($c in $checks) {
        $s = $state[$c.Key]
        if (-not $s) { $s = $state[$c.Key] = @{ Failures = 0; AlertedAt = ''; Since = ''; Causes = '' } }
        # 메일 발송에 실패하면 상태를 바꾸지 않아 다음 실행에서 다시 보낸다.
        try {
            if ($c.Error) {
                $s.Failures++
                if (-not $s.Since) { $s.Since = (Get-Date).ToString('s') }
                # 도중에 원인이 바뀌면 모두 남긴다 (복구 메일에 쓴다).
                if ($c.Cause -and ($s.Causes -split ' → ') -notcontains $c.Cause) { $s.Causes = (@($s.Causes, $c.Cause) | Where-Object { $_ }) -join ' → ' }
                Write-Log "FAIL $($c.Key) ($($s.Failures)): $("$($c.Error) $(if ($c.Cause) { "[원인 추정: $($c.Cause)]" })" -replace '\s+', ' ')"
                $due = -not $s.AlertedAt -or [datetime]$s.AlertedAt -lt (Get-Date).AddHours(-$RemindHours)
                if ($s.Failures -ge $c.Needed -and $due) {
                    $detail = if ($c.Cause) { "원인 추정: $($c.Cause)`n`n$($c.Report)`n`n오류: $($c.Error)" } else { $c.Error }
                    Send-Alert "[Penna] 문제 발생: $($c.Name)" "$detail`n`n확인 시각: $(Get-Date -Format 'yyyy-MM-dd HH:mm')`n주소: $Url"
                    $s.AlertedAt = (Get-Date).ToString('s')
                    Write-Log "Alert sent: $($c.Key)"
                }
            }
            else {
                # 인터넷이 끊겨 문제 발생 메일을 못 보냈어도, 알릴 만큼 길었으면 복구 뒤에 알린다.
                if ($s.AlertedAt -or $s.Failures -ge $c.Needed) {
                    $detail = '다시 정상입니다.'
                    if ($s.Since) { $detail += "`n문제가 처음 확인된 시각: $(([datetime]$s.Since).ToString('yyyy-MM-dd HH:mm'))" }
                    if ($s.Causes) { $detail += "`n원인 추정: $($s.Causes)" }
                    if (-not $s.AlertedAt) { $detail += "`n그동안 메일을 보낼 수 없어 지금 알려 드립니다." }
                    Send-Alert "[Penna] 복구됨: $($c.Name)" "$detail`n`n확인 시각: $(Get-Date -Format 'yyyy-MM-dd HH:mm')`n주소: $Url"
                    Write-Log "Recovery sent: $($c.Key)"
                }
                $s.Failures = 0
                $s.AlertedAt = $s.Since = $s.Causes = ''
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

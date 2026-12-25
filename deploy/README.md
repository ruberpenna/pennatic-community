# Penna 운영 서버 (Windows)

도메인: `https://comm.pennatic.info` (Cloudflare 프록시 사용)

```
인터넷 → Cloudflare → 공유기(80/443) → Nginx Proxy Manager(HTTPS, 192.168.0.33)
       → nginx(이 PC 192.168.0.24:8765) → php-cgi 2개(127.0.0.1:9101, 9102)
       → MySQL(192.168.0.27, DB penna)
```

| 항목 | 위치 / 값 |
|---|---|
| 운영 코드 | `G:\penna` (GitHub `ruberpenna/pennatic-community`의 clone) |
| 개발 코드 | `G:\pennaticComm` |
| PHP / Composer | `G:\php\php-8.4.29`, `G:\php\composer.bat` |
| nginx | `G:\nginx\nginx-1.29.1` (설정은 `deploy\nginx.conf`가 복사됨, 원본은 `conf\nginx.conf.orig`) |
| 서비스 | `penna-php-1`, `penna-php-2`, `penna-nginx` (NSSM, 자동 시작) |
| 로그 | `G:\penna\storage\logs` (앱), `storage\logs\services` (서비스), `G:\nginx\nginx-1.29.1\logs` |
| DB 계정 | `penna_app@192.168.0.24` — `penna` 전체 권한, `myhome` 읽기 전용 |

## 업데이트

개발 PC에서 push한 뒤, **관리자 권한 명령 프롬프트**에서:

```bat
G:\penna\deploy\update.bat
```

점검 모드 → `git pull` → 패키지 설치 → 프론트 빌드 → 마이그레이션 → 캐시 → php-cgi 재시작 → 점검 해제 순서로 진행합니다.

## 도메인 연결 (NPM)

1. NPM에서 Proxy Host 추가
   - Domain: 사이트 도메인 / Scheme: `http` / Forward IP: `192.168.0.24` / Port: `8765`
   - Websockets Support는 꺼도 됩니다.
   - SSL 탭: Let's Encrypt 발급, Force SSL 켜기
   - Advanced 탭: 아래 내용 (첨부파일 업로드 크기, Cloudflare 뒤의 실제 방문자 IP)
     ```nginx
     client_max_body_size 60m;
     real_ip_header CF-Connecting-IP;
     # https://www.cloudflare.com/ips/ 의 IP 대역을 set_real_ip_from 으로 모두 추가
     ```
     실제 IP를 넘기지 않으면 로그인 실패 제한 등이 Cloudflare 서버 IP 단위로 묶입니다.
   - Cloudflare SSL/TLS 모드는 Full (strict)를 권장합니다.
2. `G:\penna\.env` 수정
   ```
   APP_URL=https://도메인
   SESSION_SECURE_COOKIE=true
   ```
3. 관리자 권한 명령 프롬프트에서 캐시 갱신 후 재시작
   ```bat
   cd /d G:\penna
   php artisan optimize
   nssm restart penna-php-1
   nssm restart penna-php-2
   ```

## 서비스 다시 설치

`deploy\install-services.ps1`을 관리자 권한 PowerShell에서 실행합니다. 이미 있는 서비스는 설정만 갱신됩니다.

## 레거시 데이터 다시 가져오기

`php artisan db:seed --class=LegacyImportSeeder --force` — 여러 번 실행해도 중복되지 않습니다.

## 메일 발송 (네이버 SMTP)

회원가입 인증 메일과 비밀번호 재설정 메일에 씁니다.

1. 네이버 메일 → 환경설정 → **POP3/IMAP 설정** → **POP3/SMTP 사용: 사용함**
2. 네이버 2단계 인증을 쓰고 있다면 네이버 계정 → 보안 설정 → **애플리케이션 비밀번호**를 하나 만듭니다.
3. `G:\penna\.env`의 `MAIL_PASSWORD=` 뒤에 비밀번호(또는 애플리케이션 비밀번호)를 넣습니다.
   `MAIL_USERNAME`, `MAIL_FROM_ADDRESS`는 보내는 네이버 메일 주소와 같아야 합니다.
4. 관리자 권한 명령 프롬프트에서 적용합니다.
   ```bat
   cd /d G:\penna
   php artisan optimize
   nssm restart penna-php-1
   nssm restart penna-php-2
   ```

메일 발송이 실패해도 가입은 완료되고, 회원은 인증 화면에서 메일을 다시 받을 수 있습니다. 실패 기록은 `storage\logs`에 남습니다.

`update.bat`은 한 번에 하나만 실행됩니다. 이미 실행 중이면 아무것도 바꾸지 않고 끝납니다(종료 코드 2).

## 장애 알림

작업 스케줄러 `penna-monitor`(SYSTEM 계정)가 5분마다 `deploy\monitor.ps1`을 실행합니다. PHP가 죽어도 동작하도록 PHP를 쓰지 않습니다.

| 확인 항목 | 메일을 보내는 때 |
|---|---|
| 사이트 접속(`APP_URL`) | 연속 3번 실패(약 10~15분) |
| DB 백업 | 가장 최근 백업이 26시간보다 오래됨 |
| OneDrive 백업 사본 | 가장 최근 사본이 26시간보다 오래됨 |

- 문제가 계속되면 24시간마다 다시 알리고, 풀리면 복구 메일을 보냅니다.
- 사이트가 안 열리면 공유기, 인터넷, NPM PC, 이 PC의 웹 서버, DB PC(3306)를 확인해 추정 원인과 구간별 상태를 메일에 적습니다. NPM 프로그램 자체는 이 PC에서 확인할 수 없어 Cloudflare 오류 번호로 추정합니다.
- 복구 메일에는 처음 확인된 시각과 추정 원인이 들어갑니다. 인터넷이 끊겨 문제 발생 메일을 못 보냈으면 복구된 뒤에 알립니다.
- 받는 주소는 `.env`의 `ALERT_EMAIL`입니다. 없으면 `MAIL_FROM_ADDRESS`로 보냅니다.
- 작업 등록(처음 한 번, 관리자 PowerShell): `powershell -ExecutionPolicy Bypass -File G:\penna\deploy\register-monitor-task.ps1`
- 시험 메일: `powershell -ExecutionPolicy Bypass -File G:\penna\deploy\monitor.ps1 -TestMail`
- 기록: `G:\penna\storage\logs\monitor.log` (문제가 있을 때만 남습니다)
- 이 PC가 꺼지거나 G: 드라이브가 끊기면 알림을 보낼 수 없습니다. 인터넷이 끊긴 동안에는 보낼 수 없고, 다시 연결되면 보냅니다.

## 보안 취약점 알림

매주 월요일 09:10에 `php artisan security:check`가 PHP 패키지(composer audit), npm 패키지(npm audit), PHP 새 버전(php.net)을 확인합니다. 일정은 `routes\console.php`에 있고 `penna-scheduler`가 실행합니다.

- 취약점이나 PHP 새 버전이 있거나 검사 자체가 실패하면 메일을 보냅니다. 이상이 없으면 보내지 않습니다. 해결할 때까지 매주 다시 알립니다.
- 받는 주소는 장애 알림과 같습니다(`ALERT_EMAIL`, 없으면 `MAIL_FROM_ADDRESS`).
- 결과만 보기: `php artisan security:check --dry-run`
- 이상이 없어도 메일 받기(시험용): `php artisan security:check --always`
- 알리기만 하고 업데이트는 하지 않습니다.
- 월요일 09:10에 이 PC가 꺼져 있으면 그 주는 건너뜁니다.

## DB 자동 백업

매일 04:30에 작업 스케줄러(`penna-backup`, SYSTEM 계정)가 `deploy\backup.ps1`을 실행합니다.

| 항목 | 내용 |
|---|---|
| DB | `G:\penna_backups\db\penna_날짜_시간.sql.gz` (30일 보관, 최소 최근 7개는 항상 유지) |
| 업로드 파일 | `G:\penna_backups\files\private`(첨부파일), `files\public`(프로필·본문 이미지) — 바뀐 파일만 복사 |
| PHP 설정 | `G:\penna_backups\config\php.ini` |
| 두 번째 사본 | `D:\OneDrive\DEV\penna_backup\auto` (다른 디스크 + OneDrive 동기화) |
| 기록 | `G:\penna\storage\logs\backup.log` |

- 작업 등록(처음 한 번, 관리자 PowerShell): `powershell -ExecutionPolicy Bypass -File G:\penna\deploy\register-backup-task.ps1`
- 바로 백업: `powershell -ExecutionPolicy Bypass -File G:\penna\deploy\backup.ps1`

### 복원

1. `php artisan down`
2. DB: `php artisan db:restore-sql G:\penna_backups\db\penna_….sql.gz` (백업에 있는 테이블을 모두 교체합니다)
3. 파일: `G:\penna_backups\files\private`, `files\public`을 `G:\penna\storage\app\` 아래로 복사
4. `php artisan up`

`G:\php`가 지워졌을 때: windows.php.net에서 같은 버전의 NTS x64 zip을 받아 `G:\php\php-8.4.29`에 풀고, 백업한 `php.ini`를 넣습니다. `G:\php\composer.phar`(getcomposer.org)와 `G:\php\extras\ssl\cacert.pem`(curl.se)도 받은 뒤 `penna-php-1`, `penna-php-2` 서비스를 재시작합니다.

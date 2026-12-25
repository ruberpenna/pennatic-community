# Penna 커뮤니티

레거시 순수 PHP 커뮤니티(Penna)를 Laravel로 다시 만든 프로젝트. 운영 중: https://comm.pennatic.info

## 작업 규칙

- **사용자에게 보내는 모든 답변은 한국어로 쓴다.** 중간 진행 보고, 백그라운드 작업 알림 직후의 짧은 보고도 포함한다. 명령어·경로·코드는 원문 그대로 둔다.
- 비밀값(DB 비밀번호, 메일 비밀번호, `YOUTUBE_API_KEY` 등)은 `.env`와 레거시 `dbconfig.php`에만 둔다. 출력하거나 커밋하지 않는다. 비밀번호와 키 입력은 사용자가 직접 한다.
- 외부 사이트에서 글을 가져올 때는 robots.txt와 사이트 규칙을 지킨다. 봇 차단(403, Disallow)은 우회하지 않는다. 본문은 옮기지 않고 제목, 짧은 요약, 원문 링크만 올린다.
- Cloudflare Rocket Loader는 꺼 둔다. 켜면 Livewire가 깨진다.
- 커밋과 push는 사용자가 요청했을 때 한다. 운영 배포는 push 다음 단계다.

## 스택

- Laravel 12, Livewire 4 / Volt, Flux UI, Filament v5(`/admin`, 운영자 전용), Tailwind v4
- 에디터는 Trix를 쓰고, 본문은 mews/purifier `'post'` 프로필로 정리한다. 외부 이미지는 막는다.
- 번역은 `lang/ko.json`을 직접 관리한다. 새 문구를 추가하면 키도 함께 넣는다.
- 테스트는 PHPUnit(`tests/Feature`)이다. 2026-12-25 기준 148개가 통과하고, 전체 실행에 약 3분 걸린다(CPU가 바쁘면 더 걸린다). 나눠서 동시에 돌릴 때는 묶음마다 `VIEW_COMPILED_PATH`를 다르게 준다. 같으면 화면 캐시 파일이 충돌해 실패한다.
- 로그인은 아이디(username)와 비밀번호로 한다. 닉네임은 `users.name`이다. 이메일 인증은 필수다.

## 개발

- 개발 코드는 `G:\pennaticComm`이다(sqlite). 레거시 코드는 `legacy/`에 있다.
- 로컬 서버는 `.claude/launch.json`의 `penna` 설정을 쓴다(포트 8010, 8000은 블로그가 사용).
- PHP는 `G:\php\php-8.4.29`, Composer는 `G:\php\composer.bat`이다.

```
php vendor/bin/phpunit            # 전체 테스트
php vendor/bin/pint --dirty       # 코드 스타일
```

## 운영 / 배포

자세한 내용은 `deploy/README.md`에 있다.

- 운영 코드는 `G:\penna`이다(GitHub private `ruberpenna/pennatic-community`의 clone).
- 접속 경로: Cloudflare → NPM(192.168.0.33) → nginx(이 PC 192.168.0.24:8765, 서비스 `penna-nginx`) → php-cgi 9101/9102(`penna-php-1/2`, NSSM) → MySQL(192.168.0.27, DB `penna`)
- **배포:** 개발 폴더에서 push한 뒤 `G:\penna\deploy\update.bat`을 관리자 권한으로 실행한다(UAC 확인 필요). git pull, 패키지 설치, 빌드, 마이그레이션, 캐시, php-cgi 재시작까지 한 번에 진행된다.
- 운영 `.env`를 고친 뒤에는 `php artisan optimize`를 실행한다.
- **스케줄러:** 작업 스케줄러 `penna-scheduler`(SYSTEM)가 매분 `schedule:run`을 실행한다. 일정은 `routes/console.php`에 있다.
- **백업:** 작업 스케줄러 `penna-backup`이 매일 04:30에 `deploy\backup.ps1`을 실행한다. DB, 업로드 파일, `php.ini`가 `G:\penna_backups`와 OneDrive에 저장된다. 이 PC에는 mysqldump가 없으므로 `php artisan db:backup-sql` / `db:restore-sql`을 쓴다.
- **장애 알림:** 작업 스케줄러 `penna-monitor`가 5분마다 `deploy\monitor.ps1`을 실행해 사이트 접속과 백업을 확인하고 메일을 보낸다. 사이트가 안 열리면 끊긴 구간(공유기, 인터넷, NPM PC, 웹 서버, DB PC)도 찾아 적는다. 받는 주소는 `.env`의 `ALERT_EMAIL`(없으면 `MAIL_FROM_ADDRESS`)이다. 이 파일은 UTF-8 BOM을 유지한다.
- **보안 취약점 알림:** 매주 월요일 09:10에 `security:check`가 PHP·npm 패키지 취약점과 PHP 새 버전을 확인하고, 있거나 검사에 실패하면 같은 주소로 메일을 보낸다. 업데이트는 하지 않는다.
- **배포 중복 방지:** `update.bat`은 `storage/framework/deploy.lock`으로 한 번에 하나만 실행된다.
- **G: 드라이브:** USB 외장하드라 부팅할 때 늦게 잡힌다. 그래서 서비스는 지연 자동 시작으로 두고, 실패하면 60초 뒤 재시작하게 설정했다(`deploy/install-services.ps1`).
- **PHP 업그레이드:** 업그레이드할 때는 NSSM 서비스 경로, `penna-scheduler` 작업(`deploy/register-scheduler-task.ps1`), deploy 스크립트들, `.claude/launch.json`의 PHP 경로를 함께 바꾼다.

## 피드 자동 게시 (알림봇)

- 관리자 > 피드 출처에서 관리한다. 글은 봇 계정 `newsbot`이 올린다. 관련 코드는 `app/Console/Commands/FetchNews.php`, `app/Support/FeedReader.php`, `app/Support/ApiFeeds.php`에 있다.
- **형식:** RSS/Atom, 그리고 키 없이 쓰는 공개 API 세 가지(Epic 무료 게임, Steam 특가, 환율 Frankfurter)가 있다. 유튜브 채널은 YouTube Data API를 쓰므로 `.env`에 `YOUTUBE_API_KEY`가 필요하다.
- **주기:**
  - 주기가 없는 출처는 매일 08:00에 가져온다. 서버나 DB가 꺼져 08:00을 놓치거나 수집에 실패한 출처는 그날 매시 정각 실행에서 다시 가져온다.
  - 주기가 있는 출처는 `fetch_interval_minutes` 값을 따른다. 고를 수 있는 값은 10분, 30분, 1/2/3/6/12시간이다. 5분마다 확인해서 주기가 지난 출처만 가져온다.
- **필터:** `categories`(가져올 분류)를 설정하면 피드의 `<category>`가 일치하는 글만 올린다. `max_items`는 실행 한 번에 올릴 최신 글 수다.
- **제목 금지어:** `blocked_words`(쉼표 구분)가 제목에 들어간 글은 올리지 않는다. 부분 일치라서 `야한`("해야한다"), `한녀`("위험한녀석") 같은 단어는 넣지 않는다.
- **보관:** `keep_days`가 있는 출처는 매일 05:00 `posts:prune-feeds`가 기한이 지난 글을 소프트 삭제한다. 고정 글과 댓글·추천이 있는 글은 남긴다. 삭제한 지 30일이 지난 글은 같은 명령이 완전히 지운다(복구 불가). `--dry-run`으로 개수만 볼 수 있다.
- **현재 출처:**
  - 소식 > 뉴스: 연합·한경·ZDNet 등 RSS와 환율
  - 게임: 인벤·루리웹 게임뉴스·게임메카 RSS, Epic, Steam
  - 핫딜: 뽐뿌·루리웹 1시간마다, 판매처 링크 포함, 30일 보관(2026-12-25부터)
  - 유튜브(#6): 침착맨 3시간마다
  - 유머 그룹 > 유머(#7, 탭 루리웹): 루리웹 유게 RSS, 분류 "유머, 자작유머"만, 30분마다 최대 10개, 30일 보관
  - 취미 그룹(2026-12-24 추가, 모두 매일 08:00, 출처마다 최대 10개, 30일 보관):
    - 자동차(#8): 오토헤럴드, 모터그래프
    - 영화(#9): 맥스무비, 제목 금지어 `[건강]`(의약품 기사 제외)
    - 애니(#10): 루리웹 애니 갤러리, 분류 "애니"만, 금지어는 유머와 같음

## 진행 상황 (2026-12-23 기준)

완료:
- 1~6단계 기능: 회원, 게시판, 댓글/추천, 쪽지·메모·출석, 관리자 화면
- 레거시 데이터 이관(운영자 1명, 폴더 1개, 공지 6건)과 운영 배포
- 보안 조치:
  - 노출된 레거시 DB 계정 비밀번호를 교체했다.
  - PHP를 8.4.29로 올렸다(2026-12-25 보안 업데이트, 그전에는 8.4.27에서 PHP2Shell CVE-2026-109618/109619 대응). 두 php.ini 모두 `session.upload_progress.enabled=Off`로 설정했다.
- 태블릿 화면용 페이지 번호를 간소화했다. 페이지 링크를 줄이고 요약은 아래 줄로 옮겼다.
- 피드 자동 게시:
  - RSS 출처를 14개 추가했다.
  - Epic, Steam, 환율 API를 붙였다.
  - 유튜브 채널을 연동했다.
  - 핫딜 글에 판매처 링크를 붙였다.
  - 08:00 수집과 놓친 실행 따라잡기를 넣었다.
  - 수집 주기를 분 단위로 바꾸고 분류 필터를 추가했다.
  - 유머 게시판을 만들었다.
- 재부팅 뒤 서비스가 뜨지 않던 문제를 지연 시작과 실패 시 재시작으로 해결했다. 블로그와 gameshot 서비스에도 같은 설정을 적용했다.
- 파비콘을 넣었다(`public/favicon.svg`, `favicon.ico`, `apple-touch-icon.png`).
- 도메인을 `myhome.pennatic.info`에서 `comm.pennatic.info`로 바꿨다. 운영 `APP_URL`도 변경했다.
- 2026-12-20에 실수로 지워진 `G:\php`를 2026-12-23에 복구했다. `php.ini`를 자동 백업에 넣었고, 복구 방법은 `deploy/README.md`에 있다. 롤백용 8.4.26 폴더는 이제 없다.
- 유머 글 자동 정리를 넣고 수집 주기를 30분으로 늘렸다.

## 남은 작업

- [ ] **실시간 채팅:** 아직 필요 없어 보류한다(2026-12-24 사용자 결정). 하게 되면 Laravel Reverb를 검토한다. 레거시 `tbl_chat`은 이관하지 않고 덤프만 보관한다.
- [ ] **유머 글 선별 한계:** 베스트 글이 아니라 최신 글을 그대로 가져온다. 부적절한 제목은 제목 금지어로만 거른다.
- **예전 주소 리다이렉트:** `myhome.pennatic.info`는 DNS에서 지워졌고, 새 주소로 연결하지 않기로 했다(2026-12-24 사용자 결정).
- [ ] **DB 서버 3306 포트:** 2026-12-24에 내부에서 공인 IP로 접속해 보니 80·443은 열려 있고 3306은 닫혀 있었다. 외부망에서 직접 확인하지는 않았다. 내부망에서는 열려 있고 `bind_address`는 `0.0.0.0`이다.
- [ ] **회원 등급 표:** 아직 필요 없어 보류한다(2026-12-24 사용자 결정). `users.level` 컬럼은 레거시 `mem_emblem`을 옮길 자리로 만들어 두었고 기본값은 1이다. 레거시 회원이 운영자 1명뿐이라 등급 표는 정하지 않았다.
- [ ] **MySQL root 비밀번호:** penna 계정에 SYSTEM_USER 권한이 없어 여기서 바꿀 수 없고, 사용자가 바꾸지 않기로 했다(2026-10-13). 기록용으로만 남긴다.

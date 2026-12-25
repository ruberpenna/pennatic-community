<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Weekly check for known vulnerabilities in the installed PHP and npm packages and for a newer PHP
 * release. Mails the operator when something is found or when a check could not run, so a broken
 * check does not look like good news. Nothing is updated here.
 */
class CheckSecurity extends Command
{
    protected $signature = 'security:check
        {--dry-run : Print the result instead of mailing it}
        {--always : Mail the result even when nothing was found}';

    protected $description = 'Mail the operator about vulnerable packages and PHP updates';

    /** Lines listed per check, the rest is only counted. */
    private const MAX_LINES = 30;

    public function handle(): int
    {
        $checks = [
            'PHP 패키지 취약점' => $this->composerFindings(...),
            'npm 패키지 취약점' => $this->npmFindings(...),
            'PHP 업데이트' => $this->phpFindings(...),
        ];

        $sections = [];
        $found = 0;
        $failed = 0;

        foreach ($checks as $name => $check) {
            try {
                $lines = $check();
                $found += count($lines);
                $sections[] = $lines === [] ? "■ {$name}: 없음" : "■ {$name}: ".count($lines)."건\n".$this->bullets($lines);
            } catch (Throwable $e) {
                $failed++;
                $sections[] = "■ {$name}: 확인하지 못함\n- ".Str::limit(Str::squish($e->getMessage()), 300);
            }
        }

        $subject = match (true) {
            $found > 0 => "[Penna] 보안 업데이트 필요: {$found}건",
            $failed > 0 => '[Penna] 보안 검사 실패',
            default => '[Penna] 보안 검사: 이상 없음',
        };

        $body = implode("\n\n", $sections)."\n\n확인 시각: ".now()->format('Y-m-d H:i')."\n주소: ".config('app.url');

        $this->line($subject."\n\n".$body);

        if (! $this->option('dry-run') && ($found || $failed || $this->option('always'))) {
            $to = config('services.security_check.mail_to') ?: config('mail.from.address');
            Mail::raw($body, fn ($message) => $message->to($to)->subject($subject));
            $this->info('Mail sent.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return list<string> */
    private function composerFindings(): array
    {
        $report = $this->auditReport(
            [PHP_BINARY, config('services.security_check.composer'), 'audit', '--locked', '--no-dev', '--format=json', '--no-interaction'],
            'advisories',
        );

        if (! empty($report['unreachable-repositories'])) {
            throw new RuntimeException('Packagist에 연결하지 못했습니다.');
        }

        $lines = [];

        foreach ($report['advisories'] as $package => $advisories) {
            foreach ($advisories as $advisory) {
                $lines[] = $this->finding($package, $advisory['severity'] ?? null, $advisory['title'] ?? '', $advisory['cve'] ?? null);
            }
        }

        // Packages on Composer's block lists (e.g. malware).
        foreach (array_keys($report['filter'] ?? []) as $package) {
            $lines[] = "{$package}: Composer 차단 목록에 올라 있음";
        }

        return $lines;
    }

    /** @return list<string> */
    private function npmFindings(): array
    {
        $report = $this->auditReport(
            [config('services.security_check.npm'), 'audit', '--package-lock-only', '--json'],
            'vulnerabilities',
        );

        $lines = [];

        foreach ($report['vulnerabilities'] as $package => $vulnerability) {
            // "via" holds advisories, or just names when the problem comes from another listed package.
            $advisory = collect($vulnerability['via'] ?? [])->first(fn ($via) => is_array($via));
            $lines[] = $this->finding($package, $vulnerability['severity'] ?? null, $advisory['title'] ?? '연결된 패키지의 취약점', null);
        }

        return $lines;
    }

    /** @return list<string> */
    private function phpFindings(): array
    {
        $branch = PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;
        $release = Http::timeout(20)->retry(2, 2000)
            ->get('https://www.php.net/releases/index.php', ['json' => 1, 'version' => $branch])
            ->throw()->json();

        if (empty($release['version']) || empty($release['supported_versions'])) {
            throw new RuntimeException('php.net 응답을 읽지 못했습니다.');
        }

        $lines = [];

        if (version_compare($release['version'], PHP_VERSION, '>')) {
            $security = in_array('security', $release['tags'] ?? [], true) ? ' (보안 업데이트)' : '';
            $lines[] = '사용 중 '.PHP_VERSION.", 새 버전 {$release['version']}{$security}";
        }

        if (! in_array($branch, $release['supported_versions'], true)) {
            $lines[] = "PHP {$branch}의 보안 지원이 끝났습니다.";
        }

        return $lines;
    }

    /**
     * Both audit tools exit with an error code when they find something, so only the report tells
     * whether the check itself worked.
     *
     * @param  list<string>  $command
     * @return array<string, mixed>
     */
    private function auditReport(array $command, string $key): array
    {
        // The scheduler runs as SYSTEM, which has no usable home folder for either tool.
        $result = Process::path(base_path())->timeout(120)->env([
            'COMPOSER_HOME' => storage_path('framework/cache/composer'),
            'npm_config_cache' => storage_path('framework/cache/npm'),
        ])->run($command);

        $report = json_decode($result->output(), true);

        if (! is_array($report) || ! is_array($report[$key] ?? null)) {
            throw new RuntimeException($result->errorOutput() ?: $result->output() ?: "종료 코드 {$result->exitCode()}");
        }

        return $report;
    }

    private function finding(string $package, ?string $severity, string $title, ?string $cve): string
    {
        $level = ['critical' => '심각', 'high' => '높음', 'moderate' => '보통', 'medium' => '보통', 'low' => '낮음', 'info' => '참고'][$severity] ?? '등급 없음';

        return "[{$level}] {$package}: ".Str::limit($title, 150).($cve ? " ({$cve})" : '');
    }

    /** @param  list<string>  $lines */
    private function bullets(array $lines): string
    {
        // Most severe first, so the cut-off never hides them. Lines without a level stay on top.
        $order = ['[심각]' => 1, '[높음]' => 2, '[보통]' => 3, '[등급 없음]' => 4, '[낮음]' => 5, '[참고]' => 6];
        $lines = collect($lines)->sortBy(fn (string $line) => $order[Str::before($line, ']').']'] ?? 0)->values()->all();

        $text = '- '.implode("\n- ", array_slice($lines, 0, self::MAX_LINES));
        $rest = count($lines) - self::MAX_LINES;

        return $rest > 0 ? "{$text}\n- 그 밖에 {$rest}건" : $text;
    }
}

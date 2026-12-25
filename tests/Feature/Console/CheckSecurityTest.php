<?php

namespace Tests\Feature\Console;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class CheckSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.security_check.mail_to' => 'operator@example.com']);
    }

    /** @param  array<string, mixed>  $release */
    private function fakeChecks(string $composer = '{"advisories":[],"abandoned":{"old/package":null}}', string $npm = '{"vulnerabilities":{}}', array $release = []): void
    {
        Http::preventStrayRequests();
        Http::fake(['www.php.net/*' => Http::response($release + [
            'version' => PHP_VERSION,
            'tags' => [],
            'supported_versions' => [PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION],
        ])]);

        // Both tools exit with 1 when they find something.
        Process::preventStrayProcesses();
        Process::fake(fn ($process) => in_array('--package-lock-only', $process->command, true)
            ? Process::result($npm, exitCode: 1)
            : Process::result($composer, exitCode: 1));
    }

    private function sentMails()
    {
        return app('mailer')->getSymfonyTransport()->messages()->map->getOriginalMessage();
    }

    public function test_no_mail_when_nothing_is_found(): void
    {
        $this->fakeChecks();

        $this->artisan('security:check')->assertSuccessful();

        $this->assertCount(0, $this->sentMails());
    }

    public function test_findings_are_mailed_to_the_operator(): void
    {
        $this->fakeChecks(
            '{"advisories":{"acme/http":[{"title":"Header injection","cve":"CVE-2026-1","severity":"high"},{"title":"Open redirect","cve":null,"severity":null}]}}',
            '{"vulnerabilities":{"vite":{"severity":"moderate","via":["esbuild",{"title":"Path traversal"}]}}}',
            ['version' => PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.'.999', 'tags' => ['security']],
        );

        $this->artisan('security:check')->assertSuccessful();

        $mail = $this->sentMails()->sole();
        $this->assertSame('operator@example.com', $mail->getTo()[0]->getAddress());
        $this->assertSame('[Penna] 보안 업데이트 필요: 4건', $mail->getSubject());
        $this->assertStringContainsString('[높음] acme/http: Header injection (CVE-2026-1)', $mail->getTextBody());
        $this->assertStringContainsString('[보통] vite: Path traversal', $mail->getTextBody());
        $this->assertStringContainsString('.999 (보안 업데이트)', $mail->getTextBody());
    }

    public function test_a_check_that_cannot_run_is_mailed_too(): void
    {
        $this->fakeChecks(npm: '{"error":{"summary":"registry unreachable"}}');

        $this->artisan('security:check')->assertFailed();

        $mail = $this->sentMails()->sole();
        $this->assertSame('[Penna] 보안 검사 실패', $mail->getSubject());
        $this->assertStringContainsString('registry unreachable', $mail->getTextBody());
    }

    public function test_unsupported_php_branch_is_reported(): void
    {
        $this->fakeChecks(release: ['supported_versions' => ['99.0']]);

        $this->artisan('security:check')->assertSuccessful();

        $this->assertStringContainsString('보안 지원이 끝났습니다', $this->sentMails()->sole()->getTextBody());
    }

    public function test_severe_findings_are_listed_before_the_cut_off(): void
    {
        $low = array_fill(0, 40, ['title' => 'Minor', 'severity' => 'low']);
        $this->fakeChecks(json_encode(['advisories' => ['acme/a' => $low, 'acme/z' => [['title' => 'Remote code execution', 'severity' => 'critical']]]]));

        $this->artisan('security:check')->assertSuccessful();

        $body = $this->sentMails()->sole()->getTextBody();
        $this->assertStringContainsString("41건\n- [심각] acme/z: Remote code execution", $body);
        $this->assertStringContainsString('그 밖에 11건', $body);
    }

    public function test_dry_run_sends_nothing(): void
    {
        $this->fakeChecks(npm: '{"vulnerabilities":{"vite":{"severity":"low","via":[]}}}');
        $this->artisan('security:check --dry-run')->assertSuccessful();
        $this->assertCount(0, $this->sentMails());
    }

    public function test_always_mails_a_clean_result(): void
    {
        $this->fakeChecks();

        $this->artisan('security:check --always')->assertSuccessful();

        $this->assertSame('[Penna] 보안 검사: 이상 없음', $this->sentMails()->sole()->getSubject());
    }
}

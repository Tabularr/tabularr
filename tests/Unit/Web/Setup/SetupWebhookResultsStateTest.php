<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Setup;

use App\Web\Setup\SetupWebhookJob;
use App\Web\Setup\SetupWebhookJobs;
use App\Web\Setup\SetupWebhookRun;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The Automation step's webhook results say where the run stands, which the step's commit waits
 * on, so one press saves the step and moves on once every app saved its webhook.
 */
final class SetupWebhookResultsStateTest extends TestCase
{
    private const int NOW = 10_000;

    public function testNoRunIsNone(): void
    {
        self::assertStringContainsString('data-setup-webhook-state="none"', $this->block(null));
    }

    public function testARunningRunNamesTheAppsItWaitsForAndTheSecondsToItsLimit(): void
    {
        $html = $this->block(new SetupWebhookRun('r', self::NOW - 30, [
            self::job('radarr', 'Radarr', SetupWebhookJob::DONE, 'Radarr calls its trigger.', self::NOW - 30),
            self::job('lidarr', 'Lidarr', SetupWebhookJob::RUNNING, '', self::NOW - 30),
            self::job('sonarr', 'Sonarr', SetupWebhookJob::RUNNING, '', self::NOW - 10),
        ]));

        self::assertStringContainsString('data-setup-webhook-state="running"', $html);
        self::assertStringContainsString('data-setup-webhook-waits="[&quot;Lidarr&quot;,&quot;Sonarr&quot;]"', $html);
        self::assertStringContainsString('data-setup-webhook-seconds="' . (SetupWebhookJobs::STALE_SECONDS - 10 + 1) . '"', $html);
        self::assertStringNotContainsString('data-setup-webhook-failed', $html);
    }

    public function testARunWhoseAppsAllSavedOrNeededNothingIsDone(): void
    {
        $html = $this->block(new SetupWebhookRun('r', self::NOW - 30, [
            self::job('radarr', 'Radarr', SetupWebhookJob::DONE, 'Radarr calls its trigger.', self::NOW - 30),
            self::job('sonarr', 'Sonarr', SetupWebhookJob::UNCHANGED, '', self::NOW - 30),
        ]));

        self::assertStringContainsString('data-setup-webhook-state="done"', $html);
        self::assertStringNotContainsString('data-setup-webhook-waits', $html);
    }

    public function testARunWithAFailedOrHeldAppGivesTheirLines(): void
    {
        $html = $this->block(new SetupWebhookRun('r', self::NOW - 30, [
            self::job('radarr', 'Radarr', SetupWebhookJob::DONE, 'Radarr calls its trigger.', self::NOW - 30),
            self::job('lidarr', 'Lidarr', SetupWebhookJob::HELD, 'Lidarr sent no test.', self::NOW - 30),
            self::job('sonarr', 'Sonarr', SetupWebhookJob::FAILED, 'Sonarr refused the webhook.', self::NOW - 30),
        ]));

        self::assertStringContainsString('data-setup-webhook-state="failed"', $html);
        self::assertStringContainsString('data-setup-webhook-failed="Lidarr sent no test. Sonarr refused the webhook."', $html);
    }

    private static function job(string $id, string $name, string $state, string $line, int $startedAt): SetupWebhookJob
    {
        return new SetupWebhookJob($id, $name, $state, $line, $startedAt, $state === SetupWebhookJob::RUNNING ? 0 : $startedAt + 5, 'http://192.168.1.10:7676');
    }

    private function block(?SetupWebhookRun $run): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/setup/automation-webhooks.php', ['webhookRun' => $run, 'now' => self::NOW]);
    }
}

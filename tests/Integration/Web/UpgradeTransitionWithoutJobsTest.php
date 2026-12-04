<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Config\AppSettingsRepository;
use App\Core\AppVersion;
use App\Web\Services\WebRuntimeBootstrapper;
use Tests\Support\AssertsResults;
use Tests\Support\Web\SettingsControllerFixture;

/**
 * The first request of a new version claims the upgrade and launches the job it owes. A server
 * that runs no jobs claims neither, so a preview does not use up another server's upgrade.
 */
final class UpgradeTransitionWithoutJobsTest extends SettingsControllerFixture
{
    use AssertsResults;

    private const string KEY = 'app.last_seen_version';
    private const string EARLIER = '0.0.1-earlier';

    public function testAServerThatRunsNoJobsLeavesTheUpgradeForTheNextServer(): void
    {
        self::assertSucceeded($this->service(AppSettingsRepository::class)->upsertRaw(self::KEY, self::EARLIER));

        putenv('APP_DISABLE_JOBS=1');
        try {
            $this->service(WebRuntimeBootstrapper::class)->bootstrap();
        } finally {
            putenv('APP_DISABLE_JOBS');
        }
        self::assertSame(self::EARLIER, $this->lastSeen());

        $this->service(WebRuntimeBootstrapper::class)->bootstrap();
        self::assertSame(AppVersion::full(), $this->lastSeen());
    }

    private function lastSeen(): mixed
    {
        return self::assertSucceeded($this->service(AppSettingsRepository::class)->getByKey(self::KEY))['value'] ?? null;
    }
}

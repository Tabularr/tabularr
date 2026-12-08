<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Health;

use App\Config\SettingsRegistry;
use App\Core\Files\MountTable;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Health\HealthSeverity;
use App\Core\Health\UnreachableRootHealthCheck;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Files\InProcessDiskQuestions;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingUnreachableRootGuard;

/**
 * The only place in the interface that says a share is down.
 *
 * Rows on a marked root render as present, so without this the user sees a table that looks
 * correct about files nothing has looked at.
 */
final class UnreachableRootHealthCheckTest extends TestCase
{
    private SettableMonotonicClock $clock;

    private InProcessDiskQuestions $disk;

    protected function setUp(): void
    {
        $this->clock = new SettableMonotonicClock();
        $this->disk = new InProcessDiskQuestions();
    }

    private function guard(): UnreachableRootGuard
    {
        return new UnreachableRootGuard(
            new SpyLogger(),
            $this->clock,
            $this->disk,
            new MountTable(sys_get_temp_dir() . '/tabularr-no-such-mounts-file'),
        );
    }

    public function testHealthyStorageReportsNothing(): void
    {
        $guard = $this->guard();
        $guard->recordProbe('F:/Youtube/a.mkv', 0.2);

        self::assertSame([], (new UnreachableRootHealthCheck($guard))->issues());
    }

    public function testAMarkedRootIsReportedAsAWarningNamingIt(): void
    {
        $guard = $this->guard();
        $guard->recordChildProbe('//nas/media/a.mkv', 2_301.0);

        $issues = (new UnreachableRootHealthCheck($guard))->issues();

        self::assertCount(1, $issues);
        self::assertSame(UnreachableRootHealthCheck::KEY, $issues[0]->key);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertStringContainsString('//nas/media', $issues[0]->message);
        self::assertFalse($issues[0]->dismissable, 'It clears when the root answers again.');
    }

    public function testTheTitleCountsTheRoots(): void
    {
        $guard = $this->guard();
        $guard->recordChildProbe('//nas/media/a.mkv', 2_301.0);
        $guard->recordChildProbe('//nas/downloads/a.mkv', 2_301.0);

        $issues = (new UnreachableRootHealthCheck($guard))->issues();

        self::assertSame('2 storage locations are not responding', $issues[0]->title);
    }

    /** A long list names three roots and counts the rest, as every message that lists paths does. */
    public function testALongListNamesThreeAndCountsTheRest(): void
    {
        $guard = $this->guard();
        foreach (['a', 'b', 'c', 'd', 'e'] as $share) {
            $guard->recordChildProbe('//nas/' . $share . '/a.mkv', 2_301.0);
        }

        $issues = (new UnreachableRootHealthCheck($guard))->issues();

        self::assertStringStartsWith('Files under //nas/a, //nas/b, //nas/c, and 2 more are listed', $issues[0]->message);
    }

    /** A disk's mark that has expired is not a fault, so the row goes on its own. */
    public function testTheIssueClearsOnceTheMarkExpires(): void
    {
        $guard = $this->guard();
        $guard->recordChildProbe('/srv/media/a.mkv', 2_301.0);
        self::assertCount(1, (new UnreachableRootHealthCheck($guard))->issues());

        $this->clock->advance(SettingsRegistry::UNREACHABLE_ROOT_RETRY_SECONDS + 1);

        self::assertSame([], (new UnreachableRootHealthCheck($guard))->issues());
    }

    /**
     * A share stays marked while its watch waits, past the 5 minutes, and the row goes as soon
     * as the share answers.
     */
    public function testAShareIssueLastsUntilTheShareAnswers(): void
    {
        $guard = $this->guard();
        $guard->recordChildProbe('//nas/media/a.mkv', 2_301.0);
        self::assertCount(1, (new UnreachableRootHealthCheck($guard))->issues());

        $this->clock->advance(SettingsRegistry::UNREACHABLE_ROOT_RETRY_SECONDS + 1);
        self::assertCount(1, (new UnreachableRootHealthCheck($guard))->issues());

        $this->disk->release('//nas/media');
        self::assertSame([], (new UnreachableRootHealthCheck($guard))->issues());
    }

    /**
     * A check runs on the request path behind the topbar badge. Stating a dead mount there
     * is a status page that hangs the app, which is worse than the fault it reports.
     */
    public function testItReadsTheGuardAndNeverProbesStorage(): void
    {
        $guard = new RecordingUnreachableRootGuard(
            new SpyLogger(),
            $this->clock,
            new MountTable(sys_get_temp_dir() . '/tabularr-no-such-mounts-file'),
        );
        $guard->recordChildProbe('//nas/media/a.mkv', 2_301.0);
        $guard->recorded = [];

        (new UnreachableRootHealthCheck($guard))->issues();

        self::assertSame([], $guard->recorded);
    }
}

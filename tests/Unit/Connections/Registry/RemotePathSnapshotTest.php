<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Config\Model\PathMapper;
use App\Config\SettingsRegistry;
use App\Connections\Registry\RemotePathRefresh;
use App\Connections\Registry\RemotePathSnapshot;
use PHPUnit\Framework\TestCase;

/** The set of busy local paths a remote service reports, its TTL, its backoff and its mapping. */
final class RemotePathSnapshotTest extends TestCase
{
    private int $fetches = 0;

    /**
     * @param list<string>|null $paths
     * @return \Closure(): (list<string>|null)
     */
    private function fetch(?array $paths): \Closure
    {
        return function () use ($paths): ?array {
            $this->fetches++;
            return $paths;
        };
    }

    /**
     * @param list<array{remote: string, local: string}> $rules
     * @return \Closure(): PathMapper
     */
    private static function mapper(array $rules = []): \Closure
    {
        return static fn(): PathMapper => new PathMapper($rules);
    }

    public function testAMappedRemotePathMatchesItsLocalFile(): void
    {
        $snapshot = new RemotePathSnapshot();

        $refresh = $snapshot->refreshIfDue(0.0, 60, $this->fetch(['/mnt/media/Movies/Film (2020)/Film.mkv']), self::mapper([
            ['remote' => '/mnt/media', 'local' => 'Z:\\'],
        ]));

        self::assertSame(RemotePathRefresh::Refreshed, $refresh);
        self::assertTrue($snapshot->contains('Z:\\Movies\\Film (2020)\\Film.mkv'));
        self::assertFalse($snapshot->contains('/mnt/media/Movies/Film (2020)/Film.mkv'));
    }

    public function testEveryLocalCandidateOfOneRemoteRootMatches(): void
    {
        $snapshot = new RemotePathSnapshot();

        $snapshot->refreshIfDue(0.0, 60, $this->fetch(['/media/Show/S01E01.mkv']), self::mapper([
            ['remote' => '/media', 'local' => 'Z:/'],
            ['remote' => '/media', 'local' => '//nas/media'],
        ]));

        self::assertTrue($snapshot->contains('Z:/Show/S01E01.mkv'));
        self::assertTrue($snapshot->contains('\\\\nas\\media\\Show\\S01E01.mkv'));
        self::assertSame(2, $snapshot->count());
    }

    public function testThePrefixFallbackNeedsItsMinimumLength(): void
    {
        $snapshot = new RemotePathSnapshot(8);
        $snapshot->refreshIfDue(0.0, 60, $this->fetch(['/cache/Episode.Title.S01E01-TdarrCacheFile-abc.mkv', '/cache/ep-x.mkv']), self::mapper());

        self::assertTrue($snapshot->contains('/library/Episode.Title.S01E01.mkv'));
        self::assertFalse($snapshot->contains('/library/ep.mkv'));
        self::assertFalse((new RemotePathSnapshot())->contains('/library/Episode.Title.S01E01.mkv'));
    }

    public function testAGoodAnswerHoldsForItsTtl(): void
    {
        $snapshot = new RemotePathSnapshot();
        $snapshot->refreshIfDue(0.0, 60, $this->fetch([]), self::mapper());

        self::assertSame(RemotePathRefresh::NotDue, $snapshot->refreshIfDue(59.9, 60, $this->fetch([]), self::mapper()));
        self::assertSame(RemotePathRefresh::Refreshed, $snapshot->refreshIfDue(60.0, 60, $this->fetch([]), self::mapper()));
        self::assertSame(2, $this->fetches);
    }

    public function testAFailureKeepsTheLastGoodSetAndReportsTheOutageOnce(): void
    {
        $snapshot = new RemotePathSnapshot();
        $snapshot->refreshIfDue(0.0, 0, $this->fetch(['/media/busy.mkv']), self::mapper());

        $first = $snapshot->refreshIfDue(1.0, 0, $this->fetch(null), self::mapper());
        $second = $snapshot->refreshIfDue(1.0 + SettingsRegistry::FILE_USE_REMOTE_RETRY_SECONDS, 0, $this->fetch(null), self::mapper());

        self::assertSame([RemotePathRefresh::OutageStarted, RemotePathRefresh::Failed], [$first, $second]);
        self::assertTrue($snapshot->contains('/media/busy.mkv'));
        self::assertTrue($snapshot->lastRefreshFailed());
    }

    public function testTheBackoffDoublesToItsCapAndResetsAfterAGoodAnswer(): void
    {
        $snapshot = new RemotePathSnapshot();
        $now = 0.0;
        $waits = [];
        $snapshot->refreshIfDue($now, 0, $this->fetch(null), self::mapper());
        for ($i = 0; $i < 6; $i++) {
            $wait = 0.0;
            while ($snapshot->refreshIfDue($now + $wait, 0, $this->fetch(null), self::mapper()) === RemotePathRefresh::NotDue) {
                $wait++;
            }
            $waits[] = $wait;
            $now += $wait;
        }

        self::assertSame([10.0, 20.0, 40.0, 80.0, 120.0, 120.0], $waits);

        while ($snapshot->refreshIfDue($now, 0, $this->fetch([]), self::mapper()) === RemotePathRefresh::NotDue) {
            $now++;
        }
        self::assertFalse($snapshot->lastRefreshFailed());
        self::assertSame(RemotePathRefresh::OutageStarted, $snapshot->refreshIfDue($now, 0, $this->fetch(null), self::mapper()));
    }

    public function testTheMapperIsAskedOnlyAfterAGoodFetch(): void
    {
        $snapshot = new RemotePathSnapshot();
        $asked = false;

        $snapshot->refreshIfDue(0.0, 0, $this->fetch(null), static function () use (&$asked): PathMapper {
            $asked = true;
            return new PathMapper([]);
        });

        self::assertFalse($asked);
    }

    public function testClearingIsACompleteEmptyAnswer(): void
    {
        $snapshot = new RemotePathSnapshot();
        $snapshot->refreshIfDue(0.0, 0, $this->fetch(null), self::mapper());

        $snapshot->clearIfDue(100.0, 60);

        self::assertFalse($snapshot->lastRefreshFailed());
        self::assertFalse($snapshot->contains('/media/anything.mkv'));
        self::assertSame(RemotePathRefresh::NotDue, $snapshot->refreshIfDue(159.0, 60, $this->fetch([]), self::mapper()));
    }
}

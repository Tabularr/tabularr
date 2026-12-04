<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Library\Scanner\VolumeSettleWait;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;

/** When a Mac library on a volume is watched before its emptied folders count as deletions. */
final class VolumeSettleWaitTest extends TestCase
{
    private const string SHARE = '/Volumes/share1/Films';
    private const string LOCAL = '/Users/me/Movies';

    /** @var list<float> */
    private array $slept = [];

    /**
     * @param list<string> $emptyFolders Folders that are there and list nothing.
     * @param \Closure(string): bool|null $holdsEntries
     */
    private function wait(bool $mac, array $emptyFolders = [], ?\Closure $holdsEntries = null, ?SettableMonotonicClock $clock = null): VolumeSettleWait
    {
        $clock ??= new SettableMonotonicClock();

        return new VolumeSettleWait(
            $mac,
            static fn(string $folder): bool => in_array($folder, $emptyFolders, true),
            $holdsEntries ?? static fn(): bool => true,
            static fn(): float => $clock->now(),
            function (float $seconds) use ($clock): void {
                $this->slept[] = $seconds;
                $clock->advance($seconds);
            },
        );
    }

    /** @return list<Library> */
    private static function libraries(): array
    {
        return [
            new Library('share', 'Share', '', [new LibraryPath(self::SHARE, 'movie', 1, null, false)]),
            new Library('local', 'Local', '', [new LibraryPath(self::LOCAL, 'movie', 1, null, false)]),
        ];
    }

    public function testAMacLibraryOnAVolumeIsWatchedWhenAMissingFilesFolderListsNothing(): void
    {
        $emptied = self::SHARE . '/Film 123 (2003)';
        $missing = [$emptied . '/Film 123 part1.mkv', self::LOCAL . '/Gone (2001)/Gone.mkv', self::SHARE . '/Other (2002)/Other.mkv'];

        self::assertSame([self::SHARE], $this->wait(true, [$emptied, self::LOCAL . '/Gone (2001)'])->watchedLibraryPaths($missing, self::libraries()));
    }

    /** A folder that still lists entries, or a folder that is gone, is an ordinary deletion. */
    public function testNothingIsWatchedWhenTheFoldersStillListOrAreGone(): void
    {
        $missing = [self::SHARE . '/Film 123 (2003)/Film 123 part1.mkv'];

        self::assertSame([], $this->wait(true)->watchedLibraryPaths($missing, self::libraries()));
    }

    public function testAHostThatIsNotAMacWatchesNothing(): void
    {
        $emptied = self::SHARE . '/Film 123 (2003)';

        self::assertSame([], $this->wait(false, [$emptied])->watchedLibraryPaths([$emptied . '/a.mkv'], self::libraries()));
    }

    /** A share whose cache runs out stops listing, and the wait ends at once. */
    public function testALibraryThatStopsListingIsReturnedWithoutWaitingTheWholePatience(): void
    {
        $asked = 0;
        $wait = $this->wait(true, holdsEntries: static function () use (&$asked): bool {
            return ++$asked < 4;
        });

        self::assertSame([self::SHARE], $wait->stoppedListing([self::SHARE]));
        self::assertSame([2.0, 2.0, 2.0], $this->slept);
    }

    /** A library that keeps listing holds real deletions, which are marked after the patience. */
    public function testALibraryThatKeepsListingIsNotReturnedAfterThePatience(): void
    {
        $clock = new SettableMonotonicClock();
        $start = $clock->now();

        self::assertSame([], $this->wait(true, clock: $clock)->stoppedListing([self::SHARE]));
        self::assertGreaterThanOrEqual(VolumeSettleWait::PATIENCE_SECONDS, $clock->now() - $start);
        self::assertLessThan(VolumeSettleWait::PATIENCE_SECONDS + VolumeSettleWait::POLL_SECONDS + 0.1, $clock->now() - $start);
    }
}

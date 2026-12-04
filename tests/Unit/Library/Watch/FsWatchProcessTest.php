<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Watch;

use App\Core\Platform\HostPlatform;
use App\Library\Watch\FsWatchProcess;
use App\Library\Watch\WatchBackendFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The fswatch translation, over lines captured on macOS 27 on 2026-11-10 with
 * `fswatch -r --event-flag-separator=, --format '%f|%p'`.
 */
final class FsWatchProcessTest extends TestCase
{
    private const string ROOT = '/Users/media/Movies';

    /** @return iterable<string, array{string, bool, ?string}> */
    public static function measuredLines(): iterable
    {
        yield 'a created file' => ['Created,IsFile|/Users/media/Movies/a.mkv', true, 'CREATE|/Users/media/Movies/a.mkv'];
        yield 'a write coalesced with its create' => ['Created,IsFile,Updated|/Users/media/Movies/a.mkv', true, 'CREATE,CLOSE_WRITE|/Users/media/Movies/a.mkv'];
        yield 'a write on exFAT' => ['IsFile,Updated|/Volumes/X/a.mkv', true, 'CLOSE_WRITE|/Volumes/X/a.mkv'];
        yield 'a chmod alone on exFAT' => ['OwnerModified,IsFile|/Volumes/X/a.mkv', true, null];
        yield 'a created folder' => ['Created,IsDir|/Users/media/Movies/Season 01', true, 'CREATE,ISDIR|/Users/media/Movies/Season 01'];
        yield 'the old end of a rename' => ['IsFile,Renamed|/Users/media/Movies/a.mkv', false, 'MOVED_FROM|/Users/media/Movies/a.mkv'];
        yield 'the new end of a rename' => ['IsFile,Renamed|/Users/media/Movies/b.mkv', true, 'MOVED_TO|/Users/media/Movies/b.mkv'];
        yield 'a renamed folder' => ['IsDir,Renamed|/Users/media/Movies/Season 1', true, 'MOVED_TO,ISDIR|/Users/media/Movies/Season 1'];
        yield 'a removed file' => ['IsFile,Removed|/Users/media/Movies/Season 1/e01.mkv', false, 'DELETE|/Users/media/Movies/Season 1/e01.mkv'];
        yield 'a removed tree' => ['IsDir,Removed,Renamed|/Users/media/Movies/Season 1', false, 'DELETE,MOVED_FROM,ISDIR|/Users/media/Movies/Season 1'];
        yield 'a flood file created and removed within the latency' => ['Created,IsFile,Removed|/Users/media/Movies/flood/f1', false, 'CREATE,DELETE|/Users/media/Movies/flood/f1'];
        yield 'dropped events under a folder' => ['PlatformSpecific,PlatformSpecific|/Users/media/Movies/flood', true, 'CREATE,ISDIR|/Users/media/Movies/flood'];
        yield 'dropped events at a watched root' => ['PlatformSpecific,PlatformSpecific|/Users/media/Movies', true, 'OVERFLOW|/Users/media/Movies'];
        yield 'an overflow at a watched root' => ['Overflow|/Users/media/Movies/', true, 'OVERFLOW|/Users/media/Movies'];
        yield 'a line with no separator' => ['garbage', true, null];
        yield 'a clone made by cp -c, before its create' => ['IsFile,PlatformSpecific|/Users/media/Movies/clone.mkv', true, null];
        yield 'a clone made by cp -c' => ['Created,IsFile,PlatformSpecific|/Users/media/Movies/clone.mkv', true, 'CREATE|/Users/media/Movies/clone.mkv'];
        yield 'the source of a clone' => ['Created,IsFile,Updated,PlatformSpecific|/Users/media/Movies/src.mkv', true, 'CREATE,CLOSE_WRITE|/Users/media/Movies/src.mkv'];
        yield 'an attribute write on a cloned source, whose flags accumulate' => ['Created,IsFile,Updated,AttributeModified,PlatformSpecific|/Users/media/Movies/src.mkv', true, 'CREATE,CLOSE_WRITE|/Users/media/Movies/src.mkv'];
    }

    #[DataProvider('measuredLines')]
    public function testEachMeasuredLineTranslates(string $line, bool $exists, ?string $expected): void
    {
        self::assertSame($expected, FsWatchProcess::translate($line, FsWatchProcess::rootSpellings([self::ROOT]), static fn(string $path): bool => $exists));
    }

    /**
     * Lines as fswatch printed them on macOS 27 for a root given in another spelling than the
     * disk's, with the root each was watched as.
     *
     * @return iterable<string, array{list<array{string, list<string>}>, string, string}>
     */
    public static function rootSpellings(): iterable
    {
        $composed = "/Users/media/S\u{e9}ries";
        $decomposed = "/Users/media/Se\u{301}ries";

        yield 'a root typed composed, stored decomposed by Finder' => [[[$composed, [$composed]]], 'Created,IsDir|' . $decomposed . '/Show', 'CREATE,ISDIR|' . $composed . '/Show'];
        yield 'a name below the root keeps the disk form' => [[[$composed, [$composed]]], 'Created,IsFile|' . $decomposed . "/Am\u{65}\u{301}lie/a.mkv", 'CREATE|' . $composed . "/Am\u{65}\u{301}lie/a.mkv"];
        yield 'a root typed in another case' => [[['/users/media/movies', ['/users/media/movies']]], 'Created,IsFile|/Users/media/Movies/a.mkv', 'CREATE|/users/media/movies/a.mkv'];
        yield 'a root reached through a link' => [[['/Users/media/Link', ['/Users/media/Link', '/Volumes/Real/Movies']]], 'Created,IsFile|/Volumes/Real/Movies/a.mkv', 'CREATE|/Users/media/Link/a.mkv'];
        yield 'dropped events on a decomposed root' => [[[$composed, [$composed]]], 'PlatformSpecific,PlatformSpecific|' . $decomposed, 'OVERFLOW|' . $composed];
        yield 'the deepest root wins' => [[['/Users/media', ['/Users/media']], ['/users/media/movies', ['/users/media/movies']]], 'Created,IsFile|/Users/media/Movies/a.mkv', 'CREATE|/users/media/movies/a.mkv'];
        yield 'a sibling sharing a prefix is not under the root' => [[['/users/media/movies', ['/users/media/movies']]], 'Created,IsFile|/Users/media/MoviesOld/a.mkv', 'CREATE|/Users/media/MoviesOld/a.mkv'];
    }

    /** @param list<array{string, list<string>}> $roots */
    #[DataProvider('rootSpellings')]
    public function testAPathComesBackOnItsRootsConfiguredSpelling(array $roots, string $line, string $expected): void
    {
        self::assertSame($expected, FsWatchProcess::translate($line, $roots, static fn(string $path): bool => true));
    }

    public function testARootReachedThroughALinkIsAlsoKnownByItsRealPath(): void
    {
        $real = (string) realpath(__DIR__);
        $link = sys_get_temp_dir() . '/fswatch-root-link-' . getmypid();
        if (!@symlink($real, $link)) {
            self::markTestSkipped('This host cannot make a symbolic link.');
        }
        try {
            self::assertSame([[$link, [$link, $real]]], FsWatchProcess::rootSpellings([$link]));
            self::assertSame([[$real, [$real]]], FsWatchProcess::rootSpellings([$real]));
        } finally {
            @unlink($link) || @rmdir($link);
        }
    }

    public function testTheCommandExcludesTheAppsOwnFoldersAndNamesTheFormat(): void
    {
        $command = (new FsWatchProcess(['/Users/media/Movies', '/Volumes/TV Shows'], '/opt/homebrew/bin/fswatch'))->command();

        self::assertSame(['/opt/homebrew/bin/fswatch', '-r', '-E', '-e'], array_slice($command, 0, 4));
        self::assertStringContainsString('.trash', $command[4]);
        self::assertContains('--event-flag-separator=,', $command);
        self::assertContains('--format=%f|%p', $command);
        self::assertSame(['/Users/media/Movies', '/Volumes/TV Shows'], array_slice($command, -2));
    }

    public function testFsEventsFollowsNewFoldersAndHasNoWatchLimit(): void
    {
        $process = new FsWatchProcess(['/Users/media/Movies']);

        self::assertTrue($process->watchesNewDirectories());
        self::assertFalse($process->hasWatchLimit());
        self::assertSame('fswatch', $process->name());
        self::assertTrue($process->start()->isSuccess() || !$process->isRunning());
        $process->stop();
    }

    public function testTheMacGetsFsWatch(): void
    {
        self::assertInstanceOf(FsWatchProcess::class, (new WatchBackendFactory(HostPlatform::MacOs))->forPaths([self::ROOT]));
    }
}

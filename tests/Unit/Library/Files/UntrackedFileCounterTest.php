<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Files;

use App\Config\SettingsRegistry;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Models\LogLevel;
use App\Core\Utils\MonotonicClock;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Files\UntrackedFileCounter;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** The disk preview is bounded and uses the scanner's path identity key. */
final class UntrackedFileCounterTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use \Tests\Support\Temp\CreatesDirectoryLinks;

    /** @param list<string> $paths */
    private function scope(array $paths = []): MediaFileScopeRepository
    {
        $scope = $this->createStub(MediaFileScopeRepository::class);
        $scope->method('streamLiveFilesByFolderPaths')->willReturnCallback(static function (array $folders, callable $onFile) use ($paths): bool {
            foreach ($paths as $id => $path) {
                if ($onFile($id + 1, $path) === false) {
                    break;
                }
            }
            return true;
        });
        return $scope;
    }

    /** @param list<\App\Config\Model\Library> $libraries */
    private function counter(MediaFileScopeRepository $scope, bool $probe = true, ?MonotonicClock $clock = null, array $libraries = []): UntrackedFileCounter
    {
        $guard = $this->createStub(UnreachableRootGuard::class);
        // A root the guard will not ask gives no answer, as a silent share gives none.
        $guard->method('directoryExists')->willReturnCallback(static fn(string $path): ?bool => $probe ? is_dir($path) : null);
        $registry = $this->createStub(\App\Config\Registry\LibraryRegistry::class);
        $registry->method('getLibrariesAndWorkFolders')->willReturn($libraries);
        return new UntrackedFileCounter($scope, $guard, $clock ?? $this->steadyClock(), $registry);
    }

    private function steadyClock(): MonotonicClock
    {
        $clock = $this->createStub(MonotonicClock::class);
        $clock->method('now')->willReturn(1000.0);
        return $clock;
    }

    public function testCountsOnlyRegularUntrackedFilesAndSkipsOutputTemp(): void
    {
        $root = $this->createTemporaryDirectory('trash-preview');
        mkdir($root . '/Season');
        mkdir($root . '/.tmp');
        mkdir($root . '/.trash');
        file_put_contents($root . '/.trash/old.mkv', 'trashed');
        file_put_contents($root . '/.trash/old.mkv.trashed', 'archived');
        file_put_contents($root . '/Season/Tracked.mkv', 'media');
        file_put_contents($root . '/Season/cover.jpg', 'cover');
        file_put_contents($root . '/.tmp/staging.mkv', 'temporary');
        $trackedPath = $root . '/Season/Tracked.mkv';
        $tracked = [DIRECTORY_SEPARATOR === '\\' ? strtoupper(str_replace('/', '\\', $trackedPath)) : $trackedPath];

        $result = $this->counter($this->scope($tracked))->count([$root]);

        self::assertTrue($result->isSuccess());
        self::assertSame(['checked' => true, 'count' => 1, 'complete' => true], $result->getValue());
    }

    public function testShareGuardSkipsTheDiskWalk(): void
    {
        $root = $this->createTemporaryDirectory('trash-preview');
        file_put_contents($root . '/cover.jpg', 'cover');

        $result = $this->counter($this->scope(), false)->count([$root]);

        self::assertTrue($result->isSuccess());
        self::assertSame(['checked' => false, 'count' => 0, 'complete' => false], $result->getValue());
    }

    public function testTrackedCountLimitSkipsTheDiskWalk(): void
    {
        $root = $this->createTemporaryDirectory('trash-preview');
        $paths = array_fill(0, SettingsRegistry::TRASH_PREVIEW_DISK_CHECK_MAX_TRACKED + 1, $root . '/tracked.mkv');

        $result = $this->counter($this->scope($paths))->count([$root]);

        self::assertTrue($result->isSuccess());
        self::assertSame(['checked' => false, 'count' => 0, 'complete' => false], $result->getValue());
    }

    public function testDeadlineReturnsAnIncompleteLowerBound(): void
    {
        $root = $this->createTemporaryDirectory('trash-preview');
        file_put_contents($root . '/cover.jpg', 'cover');
        $clock = $this->createStub(MonotonicClock::class);
        $calls = 0;
        $clock->method('now')->willReturnCallback(static function () use (&$calls): float {
            $calls++;
            return $calls < 4 ? 1000.0 : 1002.0;
        });

        $result = $this->counter($this->scope(), true, $clock)->count([$root]);

        self::assertTrue($result->isSuccess());
        self::assertSame(['checked' => true, 'count' => 0, 'complete' => false], $result->getValue());
    }

    public function testEntryCapReturnsAnIncompleteLowerBound(): void
    {
        $root = $this->createTemporaryDirectory('trash-preview');
        for ($i = 0; $i <= SettingsRegistry::TRASH_PREVIEW_DISK_CHECK_MAX_ENTRIES; $i++) {
            file_put_contents($root . '/file-' . $i . '.nfo', '');
        }

        $result = $this->counter($this->scope())->count([$root]);

        self::assertTrue($result->isSuccess());
        self::assertSame(['checked' => true, 'count' => SettingsRegistry::TRASH_PREVIEW_DISK_CHECK_MAX_ENTRIES, 'complete' => false], $result->getValue());
    }

    public function testFollowsDirectorySymlinks(): void
    {
        $root = $this->createTemporaryDirectory('trash-preview');
        $outside = $this->createTemporaryDirectory('trash-preview-outside');
        file_put_contents($outside . '/outside.nfo', 'outside');
        if (!@symlink($outside, $root . '/linked')) {
            self::markTestSkipped('Directory symlinks are unavailable on this host.');
        }

        $result = $this->counter($this->scope())->count([$root]);

        self::assertTrue($result->isSuccess());
        self::assertSame(['checked' => true, 'count' => 1, 'complete' => true], $result->getValue());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('directoryLinkKinds')]
    public function testCountsUntrackedFilesUnderALinkAndUnderALinkedSelectionRoot(string $kind): void
    {
        $root = $this->createTemporaryDirectory('untracked-links');
        $outside = $this->createTemporaryDirectory('untracked-target');
        file_put_contents($outside . '/episode.mkv', 'video');
        file_put_contents($outside . '/poster.jpg', 'cover');
        $this->createDirectoryLink($kind, $outside, $root . '/linked');
        $counter = $this->counter($this->scope([$root . '/linked/episode.mkv']));

        foreach ([[$root], [$root . '/linked']] as $selection) {
            $result = $counter->count($selection);
            self::assertTrue($result->isSuccess());
            self::assertSame(['checked' => true, 'count' => 1, 'complete' => true], $result->getValue());
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('directoryLinkKinds')]
    public function testPrunesALinkIntoAnotherLibraryOrWorkFolder(string $kind): void
    {
        $root = $this->createTemporaryDirectory('untracked-library');
        $other = $this->createTemporaryDirectory('untracked-owned');
        file_put_contents($other . '/episode.mkv', 'video');
        $this->createDirectoryLink($kind, $other, $root . '/linked');
        foreach (\App\Config\Model\LibraryKind::cases() as $libraryKind) {
            $libraries = [new \App\Config\Model\Library('other', 'Other', '', [
                new \App\Config\Model\LibraryPath($other, 'movie', 1, null, false),
            ], $libraryKind)];
            $counter = $this->counter($this->scope(), libraries: $libraries);
            foreach ([[$root], [$root . '/linked']] as $selection) {
                self::assertSame(['checked' => true, 'count' => 0, 'complete' => true], $counter->count($selection)->getValue());
            }
        }
    }

    /** A library root that is a link holds its target, so a second link into it is the walk's to prune too. */
    #[\PHPUnit\Framework\Attributes\DataProvider('directoryLinkKinds')]
    public function testPrunesALinkIntoALibraryWhoseRootIsALink(string $kind): void
    {
        $base = $this->createTemporaryDirectory('untracked-linked-root');
        mkdir($base . '/real/Show', 0777, true);
        file_put_contents($base . '/real/Show/episode.mkv', 'video');
        file_put_contents($base . '/real/poster.jpg', 'cover');
        $library = $base . '/library';
        $this->createDirectoryLink($kind, $base . '/real', $library);
        $this->createDirectoryLink($kind, $base . '/real/Show', $base . '/real/Alias');
        $libraries = [new \App\Config\Model\Library('tv', 'TV', '', [
            new \App\Config\Model\LibraryPath($library, 'tv', 1, null, false),
        ])];

        $result = $this->counter($this->scope([$library . '/Show/episode.mkv']), libraries: $libraries)->count([$library]);

        self::assertTrue($result->isSuccess());
        self::assertSame(['checked' => true, 'count' => 1, 'complete' => true], $result->getValue());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('directoryLinkKinds')]
    public function testLoopsAndDuplicateTargetsAreCountedOnce(string $kind): void
    {
        $root = $this->createTemporaryDirectory('untracked-loop');
        $outside = $this->createTemporaryDirectory('untracked-target');
        file_put_contents($root . '/poster.jpg', 'cover');
        file_put_contents($outside . '/extra.nfo', 'extra');
        $this->createDirectoryLink($kind, $root, $root . '/loop');
        $this->createDirectoryLink($kind, $outside, $root . '/first');
        $this->createDirectoryLink($kind, $outside, $root . '/second');

        self::assertSame(['checked' => true, 'count' => 2, 'complete' => true], $this->counter($this->scope())->count([$root])->getValue());
    }

    public function testADanglingLinkMakesTheCountIncomplete(): void
    {
        $root = $this->createTemporaryDirectory('untracked-dangling');
        mkdir($root . '/missing');
        $this->createDirectoryLink('symlink', $root . '/missing', $root . '/linked');
        rmdir($root . '/missing');

        self::assertSame(['checked' => true, 'count' => 0, 'complete' => false], $this->counter($this->scope())->count([$root])->getValue());
    }

    public function testAMissingRootIsAWarningNotAnError(): void
    {
        $root = $this->createTemporaryDirectory('trash-preview') . '/gone';

        $result = $this->counter($this->scope())->count([$root]);

        self::assertTrue($result->isFailure());
        self::assertSame(LogLevel::Warning, $result->getLogLevel());
    }

    public function testAnUnreadableSubdirectoryMakesTheCountIncomplete(): void
    {
        $root = $this->createTemporaryDirectory('trash-preview');
        mkdir($root . '/locked');
        file_put_contents($root . '/locked/inside.nfo', 'inside');
        file_put_contents($root . '/cover.jpg', 'cover');
        chmod($root . '/locked', 0);
        $handle = @opendir($root . '/locked');
        if ($handle !== false) {
            closedir($handle);
            chmod($root . '/locked', 0755);
            self::markTestSkipped('This host can still open a directory with mode 0.');
        }

        $result = $this->counter($this->scope())->count([$root]);
        chmod($root . '/locked', 0755);

        self::assertTrue($result->isSuccess());
        self::assertSame(['checked' => true, 'count' => 1, 'complete' => false], $result->getValue());
    }
}

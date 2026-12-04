<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Cli;

use App\Config\Cli\RunOptions;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Tasks\Cli\CliTargetPathResolver;
use PHPUnit\Framework\TestCase;

final class CliTargetPathResolverTest extends TestCase
{
    public function testFromConfigReturnsDirsWhenDirectoriesPresent(): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn([
            '/media/shows',
            '/media/movies',
        ]);
        $runOptions->method('getFiles')->willReturn([]);

        $paths = CliTargetPathResolver::fromRunOptions($runOptions);

        $this->assertSame(['/media/shows', '/media/movies'], $paths);
    }

    public function testFromConfigTrimsAndFiltersEmptyDirs(): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn([
            '  /media/shows  ',
            '',
            '  ',
            '/media/movies',
        ]);
        $runOptions->method('getFiles')->willReturn([]);

        $paths = CliTargetPathResolver::fromRunOptions($runOptions);

        $this->assertSame(['/media/shows', '/media/movies'], $paths);
    }

    public function testFromConfigFallsBackToFileParentDirsWhenNoDirectories(): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('getFiles')->willReturn([
            '/media/shows/show1/S01E01.mkv',
            '/media/movies/movie1.mp4',
        ]);

        $paths = CliTargetPathResolver::fromRunOptions($runOptions);

        $this->assertSame(
            ['/media/shows/show1', '/media/movies'],
            $paths,
        );
    }

    public function testFromConfigDeduplicatesFileParentDirs(): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('getFiles')->willReturn([
            '/media/shows/show1/S01E01.mkv',
            '/media/shows/show1/S01E02.mkv',
        ]);

        $paths = CliTargetPathResolver::fromRunOptions($runOptions);

        $this->assertSame(['/media/shows/show1'], $paths);
    }

    public function testFromConfigReturnsEmptyWhenBothEmpty(): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('getFiles')->willReturn([]);

        $paths = CliTargetPathResolver::fromRunOptions($runOptions);

        $this->assertSame([], $paths);
    }

    /**
 * The parent dirs come back as a LIST. array_unique() preserves the key of the
 * first occurrence, so a repeat anywhere but the end leaves a hole - and a
 * hole in a "string[]" reaches the job's target_paths as an object in JSON.
 * The existing dedupe test cannot see it: its duplicate is at index 1, whose
 * removal leaves 0 and nothing else.
 */
    public function testFileParentDirsComeBackAsAListEvenWhenADuplicateLeavesAHole(): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('getFiles')->willReturn([
            '/media/shows/show1/S01E01.mkv',
            '/media/shows/show1/S01E02.mkv',
            '/media/movies/movie1.mp4',
        ]);

        $paths = CliTargetPathResolver::fromRunOptions($runOptions);

        self::assertSame([0, 1], array_keys($paths));
        self::assertSame(['/media/shows/show1', '/media/movies'], $paths);
    }

    /**
 * A file path is trimmed BEFORE dirname() sees it - dirname() does not trim,
 * so ' /media/shows/a.mkv' would resolve to ' /media/shows', a directory that
 * does not exist.
 */
    public function testAFilePathIsTrimmedBeforeItsParentIsTaken(): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('getFiles')->willReturn(['  /media/shows/a.mkv  ']);

        $paths = CliTargetPathResolver::fromRunOptions($runOptions);

        self::assertSame(['/media/shows'], $paths);
    }

    public function testDirsOnlyReturnsAListWhenABlankSitsInTheMiddle(): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn(['/media/shows', '   ', '/media/movies']);

        $paths = CliTargetPathResolver::dirsOnly($runOptions);

        self::assertSame([0, 1], array_keys($paths));
        self::assertSame(['/media/shows', '/media/movies'], $paths);
    }

    public function testFromRunOptionsReturnsAListWhenABlankSitsInTheMiddle(): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn(['/media/shows', '   ', '/media/movies']);
        $runOptions->method('getFiles')->willReturn([]);

        $paths = CliTargetPathResolver::fromRunOptions($runOptions);

        self::assertSame([0, 1], array_keys($paths));
    }

    public function testDirsOnlyReturnsDirs(): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn(['/media/shows']);

        $paths = CliTargetPathResolver::dirsOnly($runOptions);

        $this->assertSame(['/media/shows'], $paths);
    }

    public function testDirsOnlyReturnsEmptyWhenNoDirs(): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn([]);

        $paths = CliTargetPathResolver::dirsOnly($runOptions);

        $this->assertSame([], $paths);
    }

    public function testDirsOnlyTrimsAndFiltersEmpty(): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn([
            '  /media/shows  ',
            '',
        ]);

        $paths = CliTargetPathResolver::dirsOnly($runOptions);

        $this->assertSame(['/media/shows'], $paths);
    }

    /**
     * A run over every library records each library's folders, so its scope reads by
     * library name rather than "Scope not recorded".
     */
    public function testARunOverEveryLibraryRecordsTheLibraryFolders(): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('getFiles')->willReturn([]);
        $runOptions->method('isRunAll')->willReturn(true);

        $libraries = [
            new Library('tv', 'TV', '', [self::path('/media/tv'), self::path('/media/tv-lq')]),
            new Library('movies', 'Movies', '', [self::path('/media/movies'), self::path('/media/tv')]),
        ];

        self::assertSame(['/media/tv', '/media/tv-lq', '/media/movies'], CliTargetPathResolver::recordedScope($runOptions, $libraries));
    }

    /** Named folders win, and a run with no target and no run-all flag records none. */
    public function testRecordedScopeKeepsNamedFoldersAndRecordsNothingWithoutRunAll(): void
    {
        $libraries = [new Library('tv', 'TV', '', [self::path('/media/tv')])];

        $named = self::createStub(RunOptions::class);
        $named->method('getDirectories')->willReturn(['/media/tv/Show']);
        $named->method('isRunAll')->willReturn(true);
        self::assertSame(['/media/tv/Show'], CliTargetPathResolver::recordedScope($named, $libraries));

        $none = self::createStub(RunOptions::class);
        $none->method('getDirectories')->willReturn([]);
        $none->method('getFiles')->willReturn([]);
        $none->method('isRunAll')->willReturn(false);
        self::assertSame([], CliTargetPathResolver::recordedScope($none, $libraries));
    }

    private static function path(string $path): LibraryPath
    {
        return new LibraryPath($path, 'series', 1, null, false);
    }
}

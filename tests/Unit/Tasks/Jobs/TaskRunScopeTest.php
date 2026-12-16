<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskRunScope;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** Run scopes retain their target paths while names resolve against current libraries. */
final class TaskRunScopeTest extends TestCase
{
    use AssertsResults;

    public function testLibraryRootsUseOneLibraryNameAndSubfoldersKeepTheirRelativePath(): void
    {
        $libraries = [new Library('tv', 'TV Shows', '', [
            new LibraryPath('/tv', 'series', 1, null, false),
            new LibraryPath('/tv-hq', 'series', 1, null, false),
        ])];
        self::assertSame('TV Shows', TaskRunScope::summary(self::job(['/tv', '/tv-hq']), $libraries));
        self::assertSame('TV Shows / Show / Season 01', TaskRunScope::summary(self::job(['/tv/Show/Season 01']), $libraries));
        self::assertSame('/tv-extra', TaskRunScope::summary(self::job(['/tv-extra']), $libraries));
    }

    /**
     * A library on a share is matched with its two leading slashes, in either spelling, so a
     * run over a folder in it reads as the library's name and the folders below, and a share
     * path outside every library is shown whole, as Settings shows it, which on Windows is with
     * backslashes.
     */
    public function testAFolderOnAShareReadsAsItsLibraryAndTheFoldersBelow(): void
    {
        $libraries = [new Library('films', 'Films', '', [new LibraryPath('//host/share/Movies', 'movie', 1, null, false)])];

        self::assertSame('Films / Some Film', TaskRunScope::summary(self::job(['//host/share/Movies/Some Film']), $libraries));
        self::assertSame('Films / Some Film', TaskRunScope::summary(self::job(['\\\\host\\share\\Movies\\Some Film']), $libraries));
        self::assertSame(\App\Core\Utils\PathNormalizer::forDisplay('//host/share/Other'), TaskRunScope::summary(self::job(['//host/share/Other']), $libraries));
    }

    public function testLongestLibraryPathOwnsTheLabel(): void
    {
        $libraries = [
            new Library('tv', 'TV Shows', '', [new LibraryPath('/media', 'series', 1, null, false)]),
            new Library('anime', 'Anime', '', [new LibraryPath('/media/anime', 'series', 1, null, false)]),
        ];
        self::assertSame('Anime / Show', TaskRunScope::summary(self::job(['/media/anime/Show']), $libraries));
    }

    public function testMissingPathsUseTheStoredSummaryOrAnExplicitUnknownScope(): void
    {
        self::assertSame('Scope not recorded', TaskRunScope::summary(self::job([]), []));
        $job = self::assertSucceeded(TaskJob::fromRow(['target_summary' => 'Selected files']));
        self::assertSame('Selected files', TaskRunScope::summary($job, []));
    }

    public function testSeveralPathsReadAsTheFirstAndHowManyMore(): void
    {
        $libraries = [
            new Library('tv', 'TV Shows', '', [new LibraryPath('/tv', 'series', 1, null, false)]),
            new Library('anime', 'Anime', '', [new LibraryPath('/anime', 'series', 1, null, false)]),
            new Library('films', 'Movies', '', [new LibraryPath('/films', 'movies', 1, null, false)]),
        ];
        self::assertSame('TV Shows and 2 more libraries', TaskRunScope::summary(self::job(['/tv', '/anime', '/films/']), $libraries));
        self::assertSame('TV Shows and 1 more library', TaskRunScope::summary(self::job(['/tv', '/anime']), $libraries));
        self::assertSame('TV Shows / Show and 1 more', TaskRunScope::summary(self::job(['/tv/Show', '/films/Movie']), $libraries));
        self::assertSame('TV Shows and 1 more', TaskRunScope::summary(self::job(['/tv', '/elsewhere']), $libraries));
        self::assertSame(['TV Shows', '/elsewhere'], TaskRunScope::labels(self::job(['/tv', '/elsewhere', '/tv/']), $libraries));
    }

    public function testScopeEqualityIgnoresPathOrderDuplicatesAndTrailingSlashes(): void
    {
        $left = self::job(['/tv/', '/anime', '/tv']);
        $right = self::job(['/anime/', '/tv']);
        self::assertTrue(TaskRunScope::sameTaskAndScope($left, $right));
        self::assertFalse(TaskRunScope::sameTaskAndScope($left, self::job(['/tv'])));
        self::assertFalse(TaskRunScope::sameTaskAndScope($left, self::job(['/tv', '/anime'], 'other')));
        self::assertFalse(TaskRunScope::sameTaskAndScope(self::job([]), self::job([])));
    }

    /** @param list<string> $paths */
    private static function job(array $paths, string $taskKey = 'finder'): TaskJob
    {
        $row = ['task_key' => $taskKey];
        $encoded = \App\Core\Utils\Json::encodeValue($paths);
        self::assertNotNull($encoded);
        $row['target_paths_json'] = $encoded;
        return self::assertSucceeded(TaskJob::fromRow($row));
    }
}

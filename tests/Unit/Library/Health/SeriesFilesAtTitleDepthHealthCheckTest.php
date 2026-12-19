<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Health;

use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Core\Health\HealthSeverity;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Health\SeriesFilesAtTitleDepthHealthCheck;
use App\Library\Libraries\TitleFolderEvidenceRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\KeptValuesOnATemporaryDatabase;
use Tests\Support\Health\AssertsNotChecked;

/**
 * A Series path whose episode files sit where its series folders belong is named with an example
 * file and the fix, a movie path or a path of no kind is never asked about, a path without
 * such files or a failed read reports nothing, and the counts are stored once for every worker
 * until a write leaves them stale, when the process that wrote counts them again.
 */
final class SeriesFilesAtTitleDepthHealthCheckTest extends TestCase
{
    use AssertsNotChecked;

    use KeptValuesOnATemporaryDatabase;

    /** One Series path is named with its count, its first file, and a link to edit it. */
    public function testOneSeriesPathIsNamedWithAnExample(): void
    {
        $issues = $this->check(
            [self::path('/media/TV', 'series'), self::path('/media/Movies', 'movie'), self::path('/media/Home Videos', 'unknown')],
            ['/media/TV' => ['count' => 3, 'first' => '/media/TV/Example S01E01.mkv']],
        )->issues();

        self::assertCount(1, $issues);
        self::assertSame(SeriesFilesAtTitleDepthHealthCheck::KEY, $issues[0]->key);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertSame('/media/TV holds 3 episode files where its series folders belong', $issues[0]->title);
        self::assertSame(
            NameMark::fromStars('Tabularr makes a title of each folder where a *Series* path keeps its series, so an episode file that sits there')
            . ' instead of inside a series folder becomes a title of its own, with no series and no episodes.'
            . ' /media/TV holds 3 such files, such as Example S01E01.mkv.'
            . ' Move each file into a folder named for its series. When the path keeps its series at another depth,'
            . ' edit the library path on the ' . NameMark::of(SettingsPath::Libraries->value) . NameMark::fromStars(' page and choose that depth for its *Series Folders*.'),
            $issues[0]->message,
        );
        self::assertSame('/settings/libraries?title_depth=%2Fmedia%2FTV', $issues[0]->actionUrl);
        self::assertSame('Edit Path', $issues[0]->actionLabel);
        self::assertTrue($issues[0]->dismissable);
        self::assertSame('/media/tv=3', strtolower($issues[0]->fingerprint));
    }

    /** Two Series paths are counted, and one file reads in the singular. */
    public function testTwoSeriesPathsAreCounted(): void
    {
        $issues = $this->check(
            [self::path('/media/TV', 'series'), self::path('/media/Anime', 'series')],
            [
                '/media/TV' => ['count' => 1, 'first' => '/media/TV/Example/Season 01/S01E01.mkv'],
                '/media/Anime' => ['count' => 2, 'first' => '/media/Anime/Other S01E01.mkv'],
            ],
        )->issues();

        self::assertCount(1, $issues);
        self::assertSame('2 Series paths hold episode files where their series folders belong', $issues[0]->title);
        self::assertStringContainsString(' /media/TV holds 1 such file, Example/Season 01/S01E01.mkv.', $issues[0]->message);
        self::assertStringContainsString(' /media/Anime holds 2 such files, such as Other S01E01.mkv.', $issues[0]->message);
        self::assertSame('/settings/libraries', $issues[0]->actionUrl);
        self::assertSame('Review Library Paths', $issues[0]->actionLabel);
    }

    /** A Series path without such files reports nothing. */
    public function testNoFileReportsNothing(): void
    {
        self::assertSame([], $this->check([self::path('/media/TV', 'series')], ['/media/TV' => ['count' => 0, 'first' => '']])->issues());
    }

    /** A path whose read failed keeps Settings, Status from saying that no problem was detected. */
    public function testAFailedReadIsNotChecked(): void
    {
        self::assertNotChecked($this->check([self::path('/media/TV', 'series')], [])->issues(), SeriesFilesAtTitleDepthHealthCheck::KEY);
    }

    /**
     * Every page asks the health checks, so each path's count is read from the store until a
     * write leaves it stale, and then counted again.
     */
    public function testEachPathIsCountedOnceUntilTheDatabaseChanges(): void
    {
        $check = $this->check(
            [self::path('/media/TV', 'series'), self::path('/media/Anime', 'series')],
            ['/media/TV' => ['count' => 3, 'first' => '/media/TV/Example S01E01.mkv'], '/media/Anime' => ['count' => 0, 'first' => '']],
            $asked,
        );

        self::assertCount(1, $check->issues());
        self::assertCount(1, $check->issues());
        self::assertSame(2, $asked, 'The second page reads each count from the store.');

        $this->commitElsewhere();
        self::assertCount(1, $check->issues());
        self::assertSame(4, $asked, 'A write counts both paths again.');
    }

    /**
     * Every page asks, so the counts of every path are stored as one value, which one look at the
     * store answers: a library of twelve Series paths asks the store as often as one of a single
     * path.
     */
    public function testAPageAsksTheStoreAsOftenForManyPathsAsForOne(): void
    {
        $asks = function (int $paths): int {
            $list = [];
            $reads = [];
            for ($i = 1; $i <= $paths; $i++) {
                $list[] = self::path('/media/TV' . $i, 'series');
                $reads['/media/TV' . $i] = ['count' => 0, 'first' => ''];
            }
            $check = $this->check($list, $reads);
            $check->issues();
            $before = $this->keptCounts()->asks;
            $check->issues();
            $asked = $this->keptCounts()->asks - $before;
            $this->closeKeptValues();

            return $asked;
        };

        self::assertSame(1, $asks(1));
        self::assertSame(1, $asks(12));
    }

    /**
     * The process that wrote the tables the counts read asks the check to count them again, and
     * it reads every path, so the next page shows the new count without counting.
     */
    public function testARefreshCountsEveryPathAgainAfterAWrite(): void
    {
        $check = $this->check(
            [self::path('/media/TV', 'series'), self::path('/media/Anime', 'series')],
            ['/media/TV' => ['count' => 3, 'first' => '/media/TV/Example S01E01.mkv'], '/media/Anime' => ['count' => 0, 'first' => '']],
            $asked,
        );
        $check->issues();
        $this->commitElsewhere();

        $check->refreshSharedCounts();
        self::assertSame(4, $asked, 'The refresh read both paths again.');
        self::assertCount(1, $check->issues());
        self::assertSame(4, $asked, 'The page after the refresh read the stored counts.');
    }

    protected function tearDown(): void
    {
        $this->closeKeptValues();
    }

    private static function path(string $path, string $mediaType): LibraryPath
    {
        return new LibraryPath($path, $mediaType, 1, null, false);
    }

    /**
     * @param list<LibraryPath> $paths
     * @param array<string, array{count: int, first: string}> $reads the answer per path; a path not named fails
     * @param-out int $asked how many times the check asked the repository, which rises as it asks
     */
    private function check(array $paths, array $reads, ?int &$asked = null): SeriesFilesAtTitleDepthHealthCheck
    {
        $registry = self::createStub(LibraryRegistry::class);
        $registry->method('getLibraries')->willReturn([new Library('tv', 'TV', '', $paths)]);
        $repository = self::createStub(TitleFolderEvidenceRepository::class);
        $asked = 0;
        $repository->method('titlesThatAreVideoFiles')->willReturnCallback(
            static function (string $path) use ($reads, &$asked): Result {
                $asked++;

                return isset($reads[$path])
                    ? Result::successWithArray($reads[$path])
                    : Result::databaseFailure('The database did not answer.');
            },
        );

        return new SeriesFilesAtTitleDepthHealthCheck($registry, $repository, self::createStub(ResultHandler::class), $this->keptValues());
    }
}

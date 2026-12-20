<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Health;

use App\Core\Health\HealthSeverity;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaManager\Health\UnplacedAlbumsHealthCheck;
use App\MediaManager\Models\MediaManagerPathConnection;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\KeptValuesOnATemporaryDatabase;
use Tests\Support\Health\AssertsNotChecked;

/**
 * The warning for albums no media manager pass has answered.
 *
 * It sums every path a connection covers, names each connection, says what fixes it, and
 * stays quiet when every album is answered or the count fails, and the counts of every path are
 * stored as one value for every worker until a write leaves it stale, when the process that wrote
 * counts them again.
 */
final class UnplacedAlbumsHealthCheckTest extends TestCase
{
    use AssertsNotChecked;

    use KeptValuesOnATemporaryDatabase;

    public function testSumsEachConnectionsPathsAndNamesTheFix(): void
    {
        $issues = $this->check([
            '/music/a' => [5, 'Lidarr Main', Result::successWithInt(3)],
            '/music/b' => [5, 'Lidarr Main', Result::successWithInt(1)],
            '/music/c' => [7, 'Lidarr 4K', Result::successWithInt(0)],
        ])->issues();

        self::assertCount(1, $issues);
        self::assertSame(UnplacedAlbumsHealthCheck::KEY, $issues[0]->key);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertSame('4 albums are not matched to Lidarr Main yet', $issues[0]->title);
        self::assertStringContainsString('The next scan looks them up again.', $issues[0]->message);
        self::assertSame('5', $issues[0]->fingerprint);
        self::assertTrue($issues[0]->dismissable);
        self::assertTrue($issues[0]->hasAction());
    }

    public function testNamesEveryAffectedConnectionAndSingularizesOneAlbum(): void
    {
        $issues = $this->check([
            '/music/a' => [7, 'Lidarr 4K', Result::successWithInt(0)],
            '/music/b' => [5, 'Lidarr Main', Result::successWithInt(1)],
        ])->issues();
        self::assertSame('1 album is not matched to Lidarr Main yet', $issues[0]->title);

        $issues = $this->check([
            '/music/a' => [7, 'Lidarr 4K', Result::successWithInt(2)],
            '/music/b' => [5, 'Lidarr Main', Result::successWithInt(1)],
        ])->issues();
        self::assertSame('3 albums are not matched to Lidarr Main and Lidarr 4K yet', $issues[0]->title);
        self::assertSame('5,7', $issues[0]->fingerprint);
    }

    public function testQuietWhenEveryAlbumIsAnswered(): void
    {
        self::assertSame([], $this->check([
            '/music/a' => [5, 'Lidarr Main', Result::successWithInt(0)],
        ])->issues());
        self::assertSame([], $this->check([])->issues());
    }

    /**
     * A count that fails keeps Settings, Status from saying that no problem was detected, and a
     * path that did count still raises its warning beside the row that says what was not checked.
     */
    public function testACountThatFailsIsNotChecked(): void
    {
        self::assertNotChecked($this->check([
            '/music/a' => [5, 'Lidarr Main', Result::successWithInt(0)],
            '/music/b' => [5, 'Lidarr Main', Result::databaseFailure('locked', LogLevel::Debug)],
        ])->issues(), UnplacedAlbumsHealthCheck::KEY);

        $issues = $this->check([
            '/music/a' => [5, 'Lidarr Main', Result::successWithInt(2)],
            '/music/b' => [7, 'Lidarr 4K', Result::databaseFailure('locked', LogLevel::Debug)],
        ])->issues();
        self::assertSame([UnplacedAlbumsHealthCheck::KEY, UnplacedAlbumsHealthCheck::KEY . '.not_checked'], array_map(static fn(\App\Core\Health\HealthIssue $issue): string => $issue->key, $issues));
    }

    /**
     * Every page asks the health checks, so each path's count is read from the store until a
     * write leaves it stale, and then counted again.
     */
    public function testEachPathIsCountedOnceUntilTheDatabaseChanges(): void
    {
        $check = $this->check([
            '/music/a' => [5, 'Lidarr Main', Result::successWithInt(3)],
            '/music/b' => [7, 'Lidarr 4K', Result::successWithInt(1)],
        ], $asked);

        self::assertCount(1, $check->issues());
        self::assertCount(1, $check->issues());
        self::assertSame(2, $asked, 'The second page reads each count from the store.');

        $this->commitElsewhere();
        self::assertCount(1, $check->issues());
        self::assertSame(4, $asked, 'A write counts both paths again.');
    }

    /**
     * Every page asks, so the counts of every path are stored as one value, which one read of the
     * store answers: a library of sixty paths over two media managers asks the store as often as one
     * of a single path.
     */
    public function testAPageAsksTheStoreAsOftenForManyPathsAsForOne(): void
    {
        $asks = function (int $paths): int {
            $list = [];
            for ($i = 1; $i <= $paths; $i++) {
                $list['/music/' . $i] = $i % 2 === 0 ? [5, 'Lidarr Main', Result::successWithInt(1)] : [7, 'Lidarr 4K', Result::successWithInt(0)];
            }
            $check = $this->check($list);
            $check->issues();
            $before = $this->keptCounts()->asks;
            $check->issues();

            return $this->keptCounts()->asks - $before;
        };

        self::assertSame(1, $asks(1));
        self::assertSame(1, $asks(60));
    }

    /**
     * One path bound to two media managers is counted for each, and the stored value keeps the two
     * counts apart.
     */
    public function testOnePathOfTwoMediaManagersIsCountedForEach(): void
    {
        $repository = self::createStub(MediaManagerSatelliteRepository::class);
        $repository->method('getLibraryPathConnections')->willReturn(Result::successWithArray([
            new MediaManagerPathConnection('/music/a', 5, 'key5', 'Lidarr Main', 'lidarr', 'localhost', 8686, false, '', 'k', 'music'),
            new MediaManagerPathConnection('/music/a', 7, 'key7', 'Lidarr 4K', 'lidarr', 'localhost', 8687, false, '', 'k', 'music'),
        ]));
        $repository->method('countUnansweredAlbumTitles')->willReturnCallback(static fn(string $path, int $id): Result => Result::successWithInt($id === 5 ? 0 : 2));
        $check = new UnplacedAlbumsHealthCheck($repository, new ResultHandler(self::createStub(LoggerInterface::class)), $this->keptValues());

        foreach ([$check->issues(), $check->issues()] as $issues) {
            self::assertSame('2 albums are not matched to Lidarr 4K yet', $issues[0]->title);
            self::assertSame('7', $issues[0]->fingerprint);
        }
    }

    /** A count that fails is never stored, so the next page counts the paths again. */
    public function testACountThatFailsIsNeverStored(): void
    {
        $check = $this->check([
            '/music/a' => [5, 'Lidarr Main', Result::successWithInt(2)],
            '/music/b' => [7, 'Lidarr 4K', Result::databaseFailure('locked', LogLevel::Debug)],
        ], $asked);
        $check->issues();
        $first = $asked;
        $check->issues();

        self::assertSame(2, $first, 'Each path is counted once, the failed one included.');
        self::assertSame(4, $asked, 'The second page counts both again.');
    }

    protected function tearDown(): void
    {
        $this->closeKeptValues();
    }

    /** Library paths of the media managers that do not read keep Settings, Status from saying that every album is matched. */
    public function testLibraryPathsThatDoNotReadAreNotChecked(): void
    {
        $repository = self::createStub(MediaManagerSatelliteRepository::class);
        $repository->method('getLibraryPathConnections')->willReturn(Result::databaseFailure('locked', LogLevel::Debug));

        self::assertNotChecked(
            new UnplacedAlbumsHealthCheck($repository, new ResultHandler(self::createStub(LoggerInterface::class)), $this->keptValues())->issues(),
            UnplacedAlbumsHealthCheck::KEY,
        );
    }

    /**
     * @param array<string, array{0: int, 1: string, 2: Result<int>}> $paths
     * @param-out int $asked how many times the check asked the repository, which rises as it asks
     */
    private function check(array $paths, ?int &$asked = null): UnplacedAlbumsHealthCheck
    {
        $repository = self::createStub(MediaManagerSatelliteRepository::class);
        $connections = [];
        foreach ($paths as $path => [$id, $name]) {
            $connections[] = new MediaManagerPathConnection($path, $id, 'key' . $id, $name, 'lidarr', 'localhost', 8686, false, '', 'k', 'music');
        }
        $repository->method('getLibraryPathConnections')->willReturn(Result::successWithArray($connections));
        $asked = 0;
        $repository->method('countUnansweredAlbumTitles')->willReturnCallback(
            static function (string $path) use ($paths, &$asked): Result {
                $asked++;

                return $paths[$path][2];
            },
        );

        return new UnplacedAlbumsHealthCheck($repository, new ResultHandler(self::createStub(LoggerInterface::class)), $this->keptValues());
    }
}

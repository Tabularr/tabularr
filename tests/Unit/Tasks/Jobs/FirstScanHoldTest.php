<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryFirstScans;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\FirstScanHold;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\User\Convert\ConvertToMkv;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\FirstScanHoldFactory;
use Tests\Support\Tasks\TaskKeys;

/**
 * A scan nobody asked for, a schedule's among them, reads no library path whose first scan has
 * not started, and any other scan, or a path whose first scan a person's scan is running, goes
 * ahead.
 */
final class FirstScanHoldTest extends TestCase
{
    private const array MOVIES = ['library_id' => 1, 'name' => 'Movies', 'path' => '/media/Movies'];

    /** @return iterable<string, array{string, bool}> */
    public static function sources(): iterable
    {
        yield 'the folder watcher' => ['watch', true];
        yield 'Get Recent Changes from Managers and Servers' => ['recent-changes', true];
        yield 'a Sonarr trigger' => ['sonarr', true];
        yield 'a Radarr trigger' => ['radarr', true];
        yield 'a Lidarr trigger' => ['lidarr', true];
        yield 'a Bazarr trigger' => ['bazarr', true];
        yield 'a script trigger' => ['script', false];
        yield 'a person' => ['manual', false];
        yield 'a schedule' => ['schedule', true];
        yield 'a schedule making up a missed run' => ['schedule-catchup', true];
        yield 'Run Now on a schedule' => ['schedule-manual', false];
        yield 'the API' => ['api', false];
    }

    #[DataProvider('sources')]
    public function testOnlyTheScansNobodyAskedForAreHeld(string $source, bool $held): void
    {
        $kept = $this->hold([self::MOVIES])->foldersToScan(['/media/Movies/Film (2020)', '/media/Series/Show'], $source);

        self::assertSame($held ? ['/media/Series/Show'] : ['/media/Movies/Film (2020)', '/media/Series/Show'], $kept);
    }

    public function testAFolderThatHoldsALibraryPathIsHeldAndOneThatSharesItsNamePrefixIsNot(): void
    {
        $kept = $this->hold([self::MOVIES])->foldersToScan(['/media', '/media/Movies Extra/Film', '/media/Movies'], 'watch');

        self::assertSame(['/media/Movies Extra/Film'], $kept);
    }

    public function testAPathWhoseFirstScanAPersonIsRunningIsNotHeld(): void
    {
        $person = $this->job(TaskKeys::scan('scan'), [], 'manual', ['library_ids' => [1]]);

        self::assertSame(['/media/Movies/Film'], $this->hold([self::MOVIES], [$person])->foldersToScan(['/media/Movies/Film'], 'watch'));
        self::assertSame([], $this->hold([self::MOVIES], [$person])->notStartedPaths()->getValue());
    }

    /** A watch scan, a scan of another library, and a task that is not a scan start nothing. */
    public function testAScanNobodyAskedForOrOfAnotherLibraryStartsNothing(): void
    {
        $jobs = [
            $this->job(TaskKeys::scan('scan'), ['/media/Movies/Film'], 'watch'),
            $this->job(TaskKeys::scan('scan'), ['/media/Series'], 'manual'),
            $this->job(TaskKeys::scan('scan'), [], 'manual', ['library_ids' => [2]]),
            $this->job(TaskKeys::of(ConvertToMkv::class), ['/media/Movies'], 'manual'),
        ];

        self::assertSame([self::MOVIES], $this->hold([self::MOVIES], $jobs)->notStartedPaths()->getValue());
        self::assertSame([], $this->hold([self::MOVIES], $jobs)->foldersToScan(['/media/Movies/Film'], 'watch'));
    }

    /**
     * A person's first scan queued behind more than 200 runs of the watcher still starts the
     * path, because the hold reads every active job that can start a first scan and not only the
     * newest 200 of all. It reads none of the runs the watcher queued, which the double refuses.
     */
    public function testAPersonsScanQueuedBehindTwoHundredOtherRunsStartsTheFirstScan(): void
    {
        $jobs = [];
        for ($watch = 0; $watch < 250; $watch++) {
            $jobs[] = $this->job(TaskKeys::scan('scan'), ['/media/Series/Show ' . $watch], 'watch');
        }
        $jobs[] = $this->job(TaskKeys::scan('scan'), [], 'manual', ['library_ids' => [1]]);

        self::assertSame([], $this->hold([self::MOVIES], $jobs)->notStartedPaths()->getValue());
        self::assertSame(['/media/Movies/Film'], $this->hold([self::MOVIES], $jobs)->foldersToScan(['/media/Movies/Film'], 'watch'));
    }

    public function testAPersonsScanOfEveryLibraryStartsTheFirstScan(): void
    {
        $all = $this->job(TaskKeys::scan('scan'), [], 'manual');

        self::assertSame([], $this->hold([self::MOVIES], [$all])->notStartedPaths()->getValue());
    }

    /** A schedule's scan waits for the first scan, so one that is queued or running starts none. */
    #[DataProvider('scheduledRuns')]
    public function testASchedulesScanStartsNoFirstScan(string $source): void
    {
        $jobs = [$this->job(TaskKeys::scan('scan'), [], $source), $this->job(TaskKeys::scan('scan'), ['/media/Movies'], $source)];

        self::assertSame([self::MOVIES], $this->hold([self::MOVIES], $jobs)->notStartedPaths()->getValue());
    }

    /** @return iterable<string, array{string}> */
    public static function scheduledRuns(): iterable
    {
        yield 'a due run' => ['schedule'];
        yield 'a missed run made up' => ['schedule-catchup'];
    }

    public function testRunNowOnAScheduleStartsTheFirstScan(): void
    {
        $runNow = $this->job(TaskKeys::scan('scan'), ['/media/Movies'], 'schedule-manual');

        self::assertSame([], $this->hold([self::MOVIES], [$runNow])->notStartedPaths()->getValue());
    }

    public function testAFailedReadHoldsNothing(): void
    {
        $firstScans = self::createStub(LibraryFirstScans::class);
        $firstScans->method('notStartedPaths')->willReturn(Result::databaseFailure('The database is locked.'));

        self::assertSame(['/media/Movies/Film'], $this->hold([], [], $firstScans)->foldersToScan(['/media/Movies/Film'], 'watch'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function sourceNames(): iterable
    {
        yield 'the folder watcher' => ['watch', 'The folder watcher queued no scan of 1 folder, because the first scan of Movies has not started.'];
        yield 'Get Recent Changes from Managers and Servers' => ['recent-changes', 'Get Recent Changes from Managers and Servers queued no scan of 1 folder, because the first scan of Movies has not started.'];
        yield 'a Sonarr trigger' => ['sonarr', 'A trigger from Sonarr queued no scan of 1 folder, because the first scan of Movies has not started.'];
        yield 'a Bazarr trigger' => ['bazarr', 'A trigger from Bazarr queued no scan of 1 folder, because the first scan of Movies has not started.'];
        yield 'a schedule' => ['schedule', 'A schedule queued no scan of 1 folder, because the first scan of Movies has not started.'];
        yield 'a schedule making up a missed run' => ['schedule-catchup', 'A schedule queued no scan of 1 folder, because the first scan of Movies has not started.'];
    }

    #[DataProvider('sourceNames')]
    public function testTheLogLineNamesTheSourceAndTheLibrary(string $source, string $line): void
    {
        $firstScans = self::createStub(LibraryFirstScans::class);
        $firstScans->method('notStartedPaths')->willReturn(Result::successWithArray([self::MOVIES]));
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('listActiveJobsNotTriggeredBy')->willReturn(Result::successWithArray([]));
        $logger = new SpyLogger();

        (new FirstScanHold($firstScans, $jobs, new TaskRegistry(), new ResultHandler($logger), $logger))->foldersToScan(['/media/Movies/Film'], $source);

        self::assertSame([$line], $logger->messagesAt(LogLevel::Verbose));
    }

    public function testTheHeldMessageNamesTheLibrary(): void
    {
        self::assertSame(
            NameMark::fromStars('No scan was queued, because the first scan of Movies has not started. Start it on the *Media Table* or on the *Libraries* page in *Settings*.'),
            $this->hold([self::MOVIES])->heldMessage(['/media/Movies/Film/film.mkv']),
        );
    }

    public function testTheHeldMessageOfAScheduleNamesItsTaskAndTheButton(): void
    {
        self::assertSame(
            NameMark::fromStars('Skipped a scheduled run of Library Scan, because the first scan of Movies has not started. A scheduled scan waits until you press *Start First Scan* on the *Media Table* or on the *Libraries* page in *Settings*.'),
            $this->hold([self::MOVIES])->heldMessage(['/media/Movies'], 'schedule', 'Library Scan'),
        );
    }

    public function testTheHeldLibrariesAreThoseTheFoldersReach(): void
    {
        $music = ['library_id' => 2, 'name' => 'Music', 'path' => '/media/Music'];

        self::assertSame([['id' => 1, 'name' => 'Movies']], $this->hold([self::MOVIES, $music])->heldLibraries(['/media/Movies', '/media/Series']));
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function leftOutLines(): iterable
    {
        $after = ' A scheduled scan reads a library only after its first scan has started, and you start that with the Start First Scan button on the Media Table or on the Libraries page in Settings.';
        yield 'one library' => [['Movies'], 'This scheduled scan left out the Movies library, because its first scan has not started.' . $after];
        yield 'two libraries' => [['Movies', 'Music'], 'This scheduled scan left out the Movies and Music libraries, because their first scans have not started.' . $after];
    }

    /** @param list<string> $names */
    #[DataProvider('leftOutLines')]
    public function testTheTaskLogLineNamesEachLibraryLeftOutAndSaysWhy(array $names, string $line): void
    {
        self::assertSame($line, FirstScanHold::leftOutLine($names));
    }

    /**
     * @param list<array{library_id: int, name: string, path: string}> $notStarted
     * @param list<TaskJob> $active
     */
    private function hold(array $notStarted, array $active = [], ?LibraryFirstScans $firstScans = null): FirstScanHold
    {
        if ($firstScans === null) {
            $firstScans = self::createStub(LibraryFirstScans::class);
            $firstScans->method('notStartedPaths')->willReturn(Result::successWithArray($notStarted));
        }

        return FirstScanHoldFactory::over($firstScans, $active);
    }

    /**
     * @param list<string> $targets
     * @param array<string, mixed> $options
     */
    private function job(string $taskKey, array $targets, string $source, array $options = []): TaskJob
    {
        return new TaskJob(7, $taskKey, 'running', 0, $targets, $source, null, null, 0, 0, 0, 0, 0, $options, [], null, null, null, 'now', null, null, 'now', 'now');
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduling;

use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryFirstScans;
use App\Library\Libraries\LibraryRepository;
use App\Scheduling\Models\Schedule;
use App\Scheduling\ScanScheduleSkips;
use App\Scheduling\ScheduleRepository;
use App\Scheduling\ScheduleSeeder;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\TaskKeys;

/** Verifies the deep scan window independently of cadence mode. */
final class ScanScheduleSkipsTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    /** @return iterable<string, array{string, bool, bool}> */
    public static function deepStates(): iterable
    {
        yield 'inside' => ['2026-07-10 05:00:00', true, true];
        yield 'boundary' => ['2026-07-10 12:00:00', true, true];
        yield 'outside' => ['2026-07-10 12:00:01', true, false];
        yield 'disabled' => ['2026-07-10 05:00:00', false, false];
        yield 'past' => ['2026-07-08 05:00:00', true, false];
    }

    /** Scan & Update skips when the enabled deep schedule is due within the next 24 hours. */
    #[DataProvider('deepStates')]
    public function testDeepRunWindow(string $due, bool $enabled, bool $skip): void
    {
        $schedules = self::createStub(ScheduleRepository::class);
        $deep = self::assertSucceeded(Schedule::fromRow(['kind' => 'system', 'system_key' => 'deep-scan-and-update', 'next_due_at' => $due]));
        $schedules->method('listEnabled')->willReturn(Result::successWithArray($enabled ? [$deep] : []));
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $service = self::skips($schedules, $jobs);
        $reason = $service->reasonFor(self::assertSucceeded(Schedule::fromRow(['kind' => 'system', 'system_key' => 'scan-and-update'])), new DateTimeImmutable('2026-07-09 12:00:00 UTC'));
        self::assertTrue($reason->isSuccess());
        self::assertSame($skip, $reason->getValue() !== '');
    }

    /** @return iterable<string, array{string, string, list<string>, string}> */
    public static function automaticScans(): iterable
    {
        foreach (['scan-and-update', 'deep-scan-and-update'] as $systemKey) {
            yield $systemKey . ', a watch scan of one title folder' => [$systemKey, 'scan', ['/s/Shows/Alpha Show (2020)'], ''];
            yield $systemKey . ', a Library Scan of every library' => [$systemKey, 'scan', [], ''];
            yield $systemKey . ', a Deep Scan & Update of every library path' => [$systemKey, 'deep-scan-and-update', ['/m/Movies', '/s/Shows'], 'Skipped while Deep Scan & Update job #7 covers its folders.'];
        }
        yield 'scan-and-update, a Scan & Update of every library' => ['scan-and-update', 'scan-and-update', [], 'Skipped while Scan & Update job #7 covers its folders.'];
        yield 'deep-scan-and-update, a Scan & Update of every library' => ['deep-scan-and-update', 'scan-and-update', [], ''];
        yield 'deep-scan-and-update, a Deep Scan & Update of one library' => ['deep-scan-and-update', 'deep-scan-and-update', ['/m/Movies'], ''];
        yield 'scan-and-update, a Deep Scan & Update of one library' => ['scan-and-update', 'deep-scan-and-update', ['/m/Movies'], ''];
    }

    /**
     * A Scan & Update that waits for its start time has no card anywhere, but it still runs, so a
     * schedule it covers is skipped as it always was: what this reads is unchanged.
     */
    public function testAScanThatWaitsForItsStartTimeStillCoversTheSchedule(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 7, 'task_key' => TaskKeys::scan('scan-and-update'), 'status' => 'queued', 'not_before' => DbClock::fromTimestamp(time() + 3600),
            'target_paths_json' => '[]', 'options_json' => json_encode(['scan_gates' => 'scan-and-update']),
        ]));
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('listActiveJobs')->willReturn(Result::successWithArray([$job]));
        $jobs->method('countActiveByTaskKey')->willReturnCallback(static fn(string $taskKey): Result => Result::successWithInt($taskKey === $job->taskKey ? 1 : 0));
        $schedules = self::createStub(ScheduleRepository::class);
        $schedules->method('listEnabled')->willReturn(Result::successWithArray([]));
        $schedule = self::assertSucceeded(Schedule::fromRow([
            'kind' => 'system', 'system_key' => 'scan-and-update', 'task_key' => TaskKeys::scan('scan-and-update'),
            'options_json' => json_encode(['scan_gates' => 'scan-and-update']), 'target_paths_json' => '[]', 'interval_mode' => 'automatic',
        ]));

        $reason = self::skips($schedules, $jobs)->reasonFor($schedule, new DateTimeImmutable('2026-11-21 03:00:00 UTC'));

        self::assertSame('Skipped while Scan & Update job #7 covers its folders.', self::assertSucceeded($reason));
    }

    /**
     * An automatic Scan & Update or Deep Scan & Update waits only for a scan at its level or
     * higher whose folders cover all of its own, as a fixed-time one does. A watch scan of one
     * folder, a scan of every library at a lower level, or a Deep Scan & Update of one library
     * lets it queue behind.
     *
     * @param list<string> $jobTargets
     */
    #[DataProvider('automaticScans')]
    public function testAnAutomaticScheduleWaitsOnlyForAScanThatCoversItsFolders(string $systemKey, string $jobPreset, array $jobTargets, string $expected): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 7, 'task_key' => TaskKeys::scan($jobPreset), 'status' => 'running',
            'target_paths_json' => json_encode($jobTargets), 'options_json' => json_encode(['scan_gates' => $jobPreset]),
        ]));
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('listActiveJobs')->willReturn(Result::successWithArray([$job]));
        $jobs->method('countActiveByTaskKey')->willReturnCallback(static fn(string $taskKey): Result => Result::successWithInt($taskKey === $job->taskKey ? 1 : 0));
        $schedules = self::createStub(ScheduleRepository::class);
        $schedules->method('listEnabled')->willReturn(Result::successWithArray([]));
        $schedule = self::assertSucceeded(Schedule::fromRow([
            'kind' => 'system', 'system_key' => $systemKey, 'task_key' => TaskKeys::scan($systemKey),
            'options_json' => json_encode(['scan_gates' => $systemKey]), 'target_paths_json' => '[]', 'interval_mode' => 'automatic',
        ]));

        $reason = self::skips($schedules, $jobs)->reasonFor($schedule, new DateTimeImmutable('2026-11-21 03:00:00 UTC'));

        self::assertSame($expected, self::assertSucceeded($reason));
    }

    /** Verifies that unrelated and invalid schedule rows leave routine scans eligible. */
    public function testUnrelatedRowsDoNotSupersedeARoutineScan(): void
    {
        $rows = [];
        foreach ([['user', 'deep-scan-and-update', '2026-07-09 13:00:00'], ['system', 'library-scan', '2026-07-09 13:00:00'], ['system', 'deep-scan-and-update', 'invalid']] as [$kind, $key, $due]) {
            $rows[] = self::assertSucceeded(Schedule::fromRow(['kind' => $kind, 'system_key' => $key, 'next_due_at' => $due]));
        }
        $schedules = self::createStub(ScheduleRepository::class);
        $schedules->method('listEnabled')->willReturn(Result::successWithArray($rows));
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $service = self::skips($schedules, $jobs);
        $result = $service->reasonFor(self::assertSucceeded(Schedule::fromRow(['kind' => 'system', 'system_key' => 'scan-and-update'])), new DateTimeImmutable('2026-07-09 12:00:00 UTC'));
        self::assertTrue($result->isSuccess());
        self::assertSame('', $result->getValue());
    }

    /** Verifies that the deep-scan window includes the current instant. */
    public function testADeepScanDueNowSupersedesTheRoutineScan(): void
    {
        $this->testDeepRunWindow('2026-07-09 12:00:00', true, true);
    }

    /** @return iterable<string, array{string, string, list<string>, string, list<string>, bool}> */
    public static function activeScans(): iterable
    {
        yield 'a manual scan of the same folder holds back a fixed-time scan' => ['library-scan', 'scan', ['T:\\qbittorrent\\Shows'], '{}', ['T:/qbittorrent/Shows'], true];
        yield 'a queued scan of every library' => ['library-scan', 'scan', [], '{"scan_gates":"scan"}', [], true];
        yield 'a scan of a folder that holds the target' => ['library-scan', 'scan', ['/m'], '{}', ['/m/Movies'], true];
        yield 'a scan of one title folder inside the target' => ['library-scan', 'scan', ['/m/Movies/Ten'], '{}', ['/m/Movies'], false];
        yield 'a scan of one of the target folders' => ['library-scan', 'scan', ['/m/Movies'], '{}', ['/m/Movies', '/s/Shows'], false];
        yield 'a scan of every target folder' => ['library-scan', 'scan', ['/s/Shows', '/m/Movies'], '{}', ['/m/Movies', '/s/Shows'], true];
        yield 'a scan of one library under a schedule of every library' => ['library-scan', 'scan', ['/m/Movies'], '{}', [], false];
        yield 'a scan of every library path under a schedule of every library' => ['library-scan', 'scan', ['/m/Movies', '/s/Shows'], '{}', [], true];
        yield 'a scan of another folder' => ['library-scan', 'scan', ['/s/Shows'], '{}', ['/m/Movies'], false];
        yield 'a higher level holds back a lower one' => ['library-scan', 'deep-scan-and-update', ['/m'], '{}', ['/m'], true];
        yield 'a lower level does not hold back a higher one' => ['scan-and-update', 'scan', ['/m'], '{}', ['/m'], false];
        yield 'a Deep Scan & Update of one library under Scan & Update of every library' => ['scan-and-update', 'deep-scan-and-update', ['/m/Movies'], '{}', [], false];
        yield 'a Deep Scan & Update of one title folder under Scan & Update of its library' => ['scan-and-update', 'deep-scan-and-update', ['/m/Movies/Ten'], '{}', ['/m/Movies'], false];
        yield 'a Deep Scan & Update of every library under Scan & Update of every library' => ['scan-and-update', 'deep-scan-and-update', [], '{}', [], true];
        yield 'a Deep Scan & Update of every library path under Scan & Update of one library' => ['scan-and-update', 'deep-scan-and-update', ['/m/Movies', '/s/Shows'], '{}', ['/m/Movies'], true];
        yield 'an update from one source is no scan level' => ['library-scan', 'scan', ['/m'], '{"scan_gates":"force-populate-plex"}', ['/m'], false];
        yield 'a scan of one library by its id under a schedule of every library' => ['library-scan', 'scan', [], '{"library_ids":[1]}', [], false];
        yield 'a scan of every library by their ids' => ['library-scan', 'scan', [], '{"library_ids":"1,2"}', [], true];
        yield 'a scan by id of the library that holds the target' => ['library-scan', 'scan', [], '{"library_ids":[1]}', ['/m/Movies/Ten'], true];
        yield 'a scan by id of a library with no live folder' => ['library-scan', 'scan', [], '{"library_ids":[9]}', ['/m/Movies'], false];
    }

    /**
     * A scheduled scan is skipped while a scan at its level or higher is active or queued over
     * all of its folders, in either interval mode, and the skip names the job. A schedule with no
     * folders is every library path, `/m/Movies` and `/s/Shows` here. A scan that names its
     * libraries by id reads their paths, as the scan task does. The system Scan & Update follows
     * the same rule for a Deep Scan & Update, so one of a single library holds nothing back.
     *
     * @param list<string> $jobTargets
     * @param list<string> $scheduleTargets
     */
    #[DataProvider('activeScans')]
    public function testAScanAtItsLevelOrHigherOverItsFoldersSkipsTheScheduledScan(string $systemKey, string $jobPreset, array $jobTargets, string $jobOptions, array $scheduleTargets, bool $skip): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 2, 'task_key' => TaskKeys::scan($jobPreset), 'status' => 'running',
            'target_paths_json' => json_encode($jobTargets), 'options_json' => $jobOptions,
        ]));
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('listActiveJobs')->willReturn(Result::successWithArray([$job]));
        $jobs->method('countActiveByTaskKey')->willReturnCallback(static fn(string $taskKey): Result => Result::successWithInt($taskKey === $job->taskKey ? 1 : 0));
        $schedules = self::createStub(ScheduleRepository::class);
        $schedules->method('listEnabled')->willReturn(Result::successWithArray([]));
        $preset = ['library-scan' => 'scan', 'scan-and-update' => 'scan-and-update'][$systemKey];
        $schedule = self::assertSucceeded(Schedule::fromRow([
            'kind' => 'system', 'system_key' => $systemKey, 'task_key' => TaskKeys::scan($preset),
            'options_json' => json_encode(['scan_gates' => $preset]), 'target_paths_json' => json_encode($scheduleTargets), 'interval_mode' => 'fixed',
        ]));

        $reason = self::skips($schedules, $jobs)->reasonFor($schedule, new DateTimeImmutable('2026-11-20 02:00:00 UTC'));

        self::assertTrue($reason->isSuccess());
        self::assertSame($skip ? 'Skipped while ' . ['scan' => 'Library Scan', 'deep-scan-and-update' => 'Deep Scan & Update'][$jobPreset] . ' job #2 covers its folders.' : '', $reason->getValue());
    }

    /**
     * While a library's first scan is under way, no scheduled scan runs, whatever its level or
     * folders. A scan of a library whose first scan is done holds back nothing beyond the
     * level rule.
     */
    public function testNoScheduledScanRunsWhileALibrarysFirstScanIsUnderWay(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 2, 'task_key' => TaskKeys::scan('scan'), 'status' => 'running',
            'target_paths_json' => json_encode(['T:\\qbittorrent\\Shows']), 'options_json' => '{}',
        ]));
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('listActiveJobs')->willReturn(Result::successWithArray([$job]));
        $jobs->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $schedules = self::createStub(ScheduleRepository::class);
        $schedules->method('listEnabled')->willReturn(Result::successWithArray([]));
        $deep = self::assertSucceeded(Schedule::fromRow([
            'kind' => 'system', 'system_key' => 'deep-scan-and-update', 'task_key' => TaskKeys::scan('deep-scan-and-update'),
            'options_json' => '{}', 'target_paths_json' => json_encode(['/m']),
        ]));
        $now = new DateTimeImmutable('2026-11-20 02:00:00 UTC');

        $pending = self::skips($schedules, $jobs, [['name' => 'Shows', 'path' => 'T:/qbittorrent/Shows']]);
        self::assertSame('Skipped while the first scan of Shows is under way, job #2.', self::assertSucceeded($pending->reasonFor($deep, $now)));
        $done = self::skips($schedules, $jobs, [['name' => 'Movies', 'path' => '/m']]);
        self::assertSame('', self::assertSucceeded($done->reasonFor($deep, $now)), 'the unfinished library is not the one being scanned');
    }

    /**
     * A scan that names its libraries by id is not the first scan of another library, and a
     * scan of the unstamped library by its id is.
     */
    public function testAScanOfOtherLibrariesByIdIsNoFirstScan(): void
    {
        $schedules = self::createStub(ScheduleRepository::class);
        $schedules->method('listEnabled')->willReturn(Result::successWithArray([]));
        $deep = self::assertSucceeded(Schedule::fromRow([
            'kind' => 'system', 'system_key' => 'deep-scan-and-update', 'task_key' => TaskKeys::scan('deep-scan-and-update'),
            'options_json' => '{}', 'target_paths_json' => json_encode(['/m/Movies']),
        ]));
        $now = new DateTimeImmutable('2026-11-20 02:00:00 UTC');
        $reasons = [];
        foreach ([1, 2] as $libraryId) {
            $job = self::assertSucceeded(TaskJob::fromRow([
                'id' => 4, 'task_key' => TaskKeys::scan('scan'), 'status' => 'running',
                'target_paths_json' => '[]', 'options_json' => json_encode(['library_ids' => [$libraryId]]),
            ]));
            $jobs = self::createStub(TaskJobRepository::class);
            $jobs->method('listActiveJobs')->willReturn(Result::successWithArray([$job]));
            $reasons[] = self::assertSucceeded(self::skips($schedules, $jobs, [['name' => 'Shows', 'path' => '/s/Shows']])->reasonFor($deep, $now));
        }

        self::assertSame(['', 'Skipped while the first scan of Shows is under way, job #4.'], $reasons);
    }

    /** @return iterable<string, array{StubConnectionRegistry, string}> */
    public static function providerConnections(): iterable
    {
        yield 'none' => [StubConnectionRegistry::empty(), 'Skipped because no metadata provider connection is enabled.'];
        yield 'a disabled one' => [
            StubConnectionRegistry::of([StubConnectionRegistry::connection('themoviedb', apiKey: '', enabled: false)]),
            'Skipped because no metadata provider connection is enabled.',
        ];
        yield 'an enabled one with no key' => [
            StubConnectionRegistry::of([StubConnectionRegistry::connection('themoviedb', apiKey: '')]),
            'Skipped because the connection "Themoviedb" has no API key.',
        ];
        yield 'a media server with no key' => [
            StubConnectionRegistry::of([StubConnectionRegistry::connection('plex', apiKey: '')]),
            'Skipped because no metadata provider connection is enabled.',
        ];
        yield 'an enabled one with a key' => [StubConnectionRegistry::withTypes('themoviedb'), ''];
    }

    /** The refresh of the metadata providers names an enabled connection that only lacks its key. */
    #[DataProvider('providerConnections')]
    public function testTheProviderRefreshSaysWhyItHasNoConnection(StubConnectionRegistry $connections, string $sentence): void
    {
        $service = self::skips(self::createStub(ScheduleRepository::class), self::createStub(TaskJobRepository::class), availability: $connections->providers());
        $refresh = self::assertSucceeded(Schedule::fromRow(['kind' => 'system', 'system_key' => ScheduleSeeder::METADATA_PROVIDER_REFRESH]));

        self::assertSame($sentence, self::assertSucceeded($service->reasonFor($refresh, new DateTimeImmutable('2026-07-09 12:00:00 UTC'))));
    }

    /**
     * The service under test. A jobs stub lists no active job unless the test says otherwise,
     * no library path waits for its first scan unless `$unstamped` names one, and the library
     * paths are `/m/Movies` of library 1 and `/s/Shows` of library 2.
     *
     * @param list<array{name: string, path: string}> $unstamped
     */
    private static function skips(ScheduleRepository $schedules, TaskJobRepository $jobs, array $unstamped = [], ?ProviderAvailability $availability = null): ScanScheduleSkips
    {
        if ($jobs instanceof \PHPUnit\Framework\MockObject\Stub) {
            $jobs->method('listActiveJobs')->willReturn(Result::successWithArray([]));
        }
        $firstScans = self::createStub(LibraryFirstScans::class);
        $firstScans->method('unstampedPaths')->willReturn(Result::successWithArray($unstamped));
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listActivePaths')->willReturnCallback(static function (?array $ids = null): Result {
            $paths = [1 => '/m/Movies', 2 => '/s/Shows'];
            $found = [];
            foreach ($ids ?? array_keys($paths) as $id) {
                if (is_int($id) && isset($paths[$id])) {
                    $found[] = $paths[$id];
                }
            }

            return Result::successWithArray($found);
        });

        return new ScanScheduleSkips($schedules, $jobs, new ResultHandler(self::createStub(LoggerInterface::class)), new TaskRegistry(), $availability ?? new ProviderAvailability(self::createStub(ConnectionRegistry::class)), $firstScans, $libraries);
    }

    /** A failed read of the active jobs is a database failure, never a run. */
    public function testAnActiveJobReadFailurePropagates(): void
    {
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('listActiveJobs')->willReturn(Result::databaseFailure('Active jobs unavailable.'));
        $schedule = self::assertSucceeded(Schedule::fromRow([
            'kind' => 'system', 'system_key' => 'deep-scan-and-update', 'task_key' => TaskKeys::scan('deep-scan-and-update'),
            'options_json' => '{}', 'interval_mode' => 'automatic',
        ]));
        $result = self::skips(self::createStub(ScheduleRepository::class), $jobs)->reasonFor($schedule, new DateTimeImmutable('2026-07-09 12:00:00 UTC'));
        self::assertTrue($result->isDatabaseFailure());
    }
}

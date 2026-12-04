<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduling;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Scheduling\Models\ScheduleCadence;
use App\Scheduling\ScheduleRepository;
use App\Scheduling\TitleTagSyncSchedules;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\SyncTitleTagsSystemTask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * Each connection's own tag sync schedule is one system row keyed by its connection id,
 * which the tag sync settings create, rename, retime and delete, and which Settings,
 * Schedules retimes and pauses like any system row.
 */
final class TitleTagSyncSchedulesTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    private SqliteConnection $db;

    private ScheduleRepository $repository;

    private TitleTagSyncSchedules $schedules;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();
        $this->repository = new ScheduleRepository($mainDatabase, new SqliteRunnerFactory(), $logger, resultHandler: new \App\Core\Utils\ResultHandler($logger), );
        $this->schedules = new TitleTagSyncSchedules($this->repository, new TaskRegistry(), \Tests\Support\Clock\ZonedScheduleClock::in());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testKeepAddsARowThatRunsTheReconcileForItsConnectionAlone(): void
    {
        $kept = $this->schedules->keep(4, 'Sonarr Main', 360);

        self::assertTrue($kept->isSuccess(), $kept->getMessage());
        $row = $this->repository->getBySystemKey('title-tag-sync:4');
        self::assertTrue($row->isSuccess(), $row->getMessage());
        $schedule = $row->getValue();
        self::assertSame('Sync Title Tags: Sonarr Main', $schedule->scheduleName);
        self::assertTrue($schedule->isSystem());
        self::assertSame(TaskKeys::of(SyncTitleTagsSystemTask::class), $schedule->taskKey);
        self::assertSame(['connection_ids' => [4]], $schedule->options);
        self::assertSame('Every 6 hours', $schedule->cadence()->describe());
        self::assertTrue($schedule->enabled);
    }

    public function testTwoConnectionsOfOneAppHaveTwoRows(): void
    {
        self::assertTrue($this->schedules->keep(1, 'Sonarr Main', 60)->isSuccess());
        self::assertTrue($this->schedules->keep(2, 'Sonarr Anime', 1440)->isSuccess());

        $intervals = $this->schedules->intervals();

        self::assertTrue($intervals->isSuccess(), $intervals->getMessage());
        self::assertSame([1 => 60, 2 => 1440], $intervals->getValue());
    }

    public function testKeepRenamesAndRetimesAnExistingRowButLeavesItsPauseAlone(): void
    {
        self::assertTrue($this->schedules->keep(4, 'Sonarr Main', 360)->isSuccess());
        $id = $this->repository->getBySystemKey('title-tag-sync:4')->getValue()->id;
        self::assertTrue($this->repository->setEnabled($id, false)->isSuccess());

        self::assertTrue($this->schedules->keep(4, 'Sonarr Renamed', 90)->isSuccess());

        $schedule = $this->repository->getBySystemKey('title-tag-sync:4')->getValue();
        self::assertSame($id, $schedule->id);
        self::assertSame('Sync Title Tags: Sonarr Renamed', $schedule->scheduleName);
        self::assertSame(90, $schedule->cadence()->totalMinutes());
        self::assertFalse($schedule->enabled);
    }

    public function testAnUnchangedIntervalKeepsTheAnchorSetOnTheSchedulesPage(): void
    {
        self::assertTrue($this->schedules->keep(4, 'Sonarr Main', 1440)->isSuccess());
        $schedule = $this->repository->getBySystemKey('title-tag-sync:4')->getValue();
        self::assertTrue($this->repository->updateSystemCadence(
            $schedule->id,
            new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, '03:30'),
            true,
            '2026-09-28 03:30:00',
        )->isSuccess());

        self::assertTrue($this->schedules->keep(4, 'Sonarr Main', 1440)->isSuccess());

        $kept = $this->repository->getBySystemKey('title-tag-sync:4')->getValue();
        self::assertSame('03:30', $kept->anchorTime);
        self::assertSame('2026-09-28 03:30:00', $kept->nextDueAt);
    }

    public function testRemoveDeletesOnlyThatConnectionsRow(): void
    {
        self::assertTrue($this->schedules->keep(1, 'Sonarr Main', 60)->isSuccess());
        self::assertTrue($this->schedules->keep(2, 'Sonarr Anime', 60)->isSuccess());

        self::assertTrue($this->schedules->remove(1)->isSuccess());
        self::assertTrue($this->schedules->remove(9)->isSuccess());

        self::assertSame([2 => 60], $this->schedules->intervals()->getValue());
    }

    public function testTheSeedersRowsAreNotTagSyncSchedules(): void
    {
        self::assertTrue($this->repository->insertSystemSchedule(
            'title-tag-reconcile',
            'Reconcile Title Tags',
            TaskKeys::of(SyncTitleTagsSystemTask::class),
            [],
            new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, '04:00'),
            '2026-09-28 04:00:00',
        )->isSuccess());

        self::assertSame([], $this->schedules->intervals()->getValue());
        self::assertFalse(TitleTagSyncSchedules::owns('title-tag-reconcile'));
        self::assertFalse(TitleTagSyncSchedules::owns(null));
        self::assertTrue(TitleTagSyncSchedules::owns('title-tag-sync:4'));
        self::assertSame(4, TitleTagSyncSchedules::connectionIdOf('title-tag-sync:4'));
        self::assertSame(0, TitleTagSyncSchedules::connectionIdOf('title-tag-reconcile'));
        self::assertSame(0, TitleTagSyncSchedules::connectionIdOf(null));
    }

    /** @return iterable<string, array{int, string}> */
    public static function cadences(): iterable
    {
        yield 'minutes' => [90, 'Every 90 minutes'];
        yield 'hours' => [120, 'Every 2 hours'];
        yield 'a day' => [1440, 'Daily'];
        yield 'days' => [2880, 'Every 2 days'];
    }

    #[DataProvider('cadences')]
    public function testAnIntervalIsWrittenInTheLargestUnitItDividesInto(int $minutes, string $described): void
    {
        $cadence = TitleTagSyncSchedules::cadenceFor($minutes);

        self::assertSame($described, $cadence->describe());
        self::assertSame($minutes, $cadence->totalMinutes());
    }

    /** Verifies minimum cadence and exact large-unit conversions. */
    public function testCadenceNormalizationClampsAndPreservesLargeWholeUnits(): void
    {
        foreach ([0 => [1, 'minutes'], 1 => [1, 'minutes'], 3540 => [59, 'hours'], 2072160 => [1439, 'days']] as $minutes => [$value, $unit]) {
            $cadence = TitleTagSyncSchedules::cadenceFor($minutes, '03:15');
            self::assertSame([$value, $unit, '03:15'], [$cadence->intervalValue, $cadence->intervalUnit, $cadence->anchorTime]);
        }
        self::assertSame(0, TitleTagSyncSchedules::connectionIdOf('title-tag-sync:-1'));
    }


    /** @return iterable<string, array{string}> */
    public static function repositoryRefusals(): iterable
    {
        foreach (['read', 'insert', 'rename', 'cadence', 'remove', 'intervals'] as $operation) {
            yield $operation => [$operation];
        }
    }

    /** Verifies that failed tag-sync schedule writes remain failures. */
    #[\PHPUnit\Framework\Attributes\DataProvider('repositoryRefusals')]
    public function testRepositoryRefusalsPropagate(string $operation): void
    {
        $repository = self::createStub(\App\Scheduling\ScheduleRepository::class);
        $failure = \App\Core\Models\Result::databaseFailure('Schedule operation refused.');
        $schedule = self::assertSucceeded(\App\Scheduling\Models\Schedule::fromRow(['id' => 4, 'schedule_name' => $operation === 'rename' ? 'Old name' : 'Sync Title Tags: Connection', 'kind' => 'system', 'system_key' => 'title-tag-sync:4', 'interval_value' => 1, 'interval_unit' => 'hours', 'enabled' => 1]));
        $read = $operation === 'read' ? $failure : ($operation === 'insert' ? \App\Core\Models\Result::fileNotFoundFailure('No row.') : \App\Core\Models\Result::successWithObject($schedule));
        $repository->method('getBySystemKey')->willReturn($read);
        $repository->method('insertSystemSchedule')->willReturn($failure);
        $repository->method('renameSystemSchedule')->willReturn($failure);
        $repository->method('updateSystemCadence')->willReturn($failure);
        $repository->method('deleteSystemScheduleByKey')->willReturn($failure);
        $repository->method('listBySystemKeyPrefix')->willReturn($failure);
        $schedules = new TitleTagSyncSchedules($repository, new TaskRegistry(), \Tests\Support\Clock\ZonedScheduleClock::in());
        $result = match ($operation) {
            'remove' => $schedules->remove(4),
            'intervals' => $schedules->intervals(),
            default => $schedules->keep(4, 'Connection', $operation === 'cadence' ? 90 : 60),
        };
        self::assertTrue($result->isDatabaseFailure());
        self::assertSame('Schedule operation refused.', $result->getMessage());
    }

}

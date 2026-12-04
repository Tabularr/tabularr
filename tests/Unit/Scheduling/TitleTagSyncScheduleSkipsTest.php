<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduling;

use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Scheduling\Models\ScheduleCadence;
use App\Scheduling\ScheduleRepository;
use App\Scheduling\TitleTagSyncSchedules;
use App\Scheduling\TitleTagSyncScheduleSkips;
use App\Tasks\System\BackUpDatabaseSystemTask;
use App\Tasks\System\SyncTitleTagsSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/** Why a connection's own tag sync schedule is skipped, over the real schema. */
final class TitleTagSyncScheduleSkipsTest extends TestCase
{
    private SqliteConnection $db;
    private ScheduleRepository $schedules;
    private TitleTagSyncScheduleSkips $skips;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $this->schedules = new ScheduleRepository($main, $factory, $logger, resultHandler: new \App\Core\Utils\ResultHandler($logger), );
        $this->skips = new TitleTagSyncScheduleSkips(
            $this->schedules,
            new ConnectionRepository($main, $factory, $logger, self::createStub(ConnectionTypeChangePurge::class), new \App\Connections\Registry\ConnectionDataClearRepository($main, $logger, $factory)),
        );
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type, enabled, deleted_at) VALUES
            (1, 'sa', 'Sonarr A', 'sonarr', 1, NULL),
            (2, 'sb', 'Sonarr B', 'sonarr', 0, NULL),
            (3, 'pb', 'Plex B', 'plex', 1, '2026-09-28 18:17:30'),
            (4, 'pc', 'Plex C', 'plex', 0, '2026-09-28 18:17:30')"));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testADisabledOrDeletedConnectionSkipsItsRowAndAnEnabledOneDoesNot(): void
    {
        $running = $this->row(1);
        $disabled = $this->row(2);
        $deleted = $this->row(3);
        $both = $this->row(4);
        $gone = $this->row(9);

        $reasons = $this->skips->reasons();

        self::assertTrue($reasons->isSuccess(), $reasons->getMessage());
        self::assertArrayNotHasKey($running, $reasons->getValue());
        self::assertSame('Skipped while Sonarr B is disabled.', $reasons->getValue()[$disabled]);
        self::assertSame('Skipped while Plex B is deleted.', $reasons->getValue()[$deleted]);
        self::assertSame('Skipped while Plex C is deleted.', $reasons->getValue()[$both], 'deleted says more than disabled');
        self::assertSame('Skipped while its connection is deleted.', $reasons->getValue()[$gone], 'a row whose connection row is gone');
    }

    public function testOneRowGetsItsOwnSentenceAndAnotherRowNone(): void
    {
        $disabled = $this->row(2);
        $running = $this->row(1);

        self::assertSame('Skipped while Sonarr B is disabled.', $this->skips->reasonFor($this->schedules->getById($disabled)->getValue())->getValue());
        self::assertSame('', $this->skips->reasonFor($this->schedules->getById($running)->getValue())->getValue());
    }

    public function testARowThisDoesNotOwnIsNeverSkippedHere(): void
    {
        $id = $this->schedules->insertSystemSchedule('database-backup', 'Back Up Database', TaskKeys::of(BackUpDatabaseSystemTask::class), [], new ScheduleCadence(3, ScheduleCadence::UNIT_DAYS, '01:00'), '2026-09-29 01:00:00')->getValue();
        self::assertTrue($this->db->exec('DROP TABLE connections'), 'a query would now fail');

        $reason = $this->skips->reasonFor($this->schedules->getById($id)->getValue());

        self::assertTrue($reason->isSuccess(), $reason->getMessage());
        self::assertSame('', $reason->getValue());
    }

    public function testNoTagSyncRowReadsNoConnection(): void
    {
        self::assertTrue($this->db->exec('DROP TABLE connections'));

        self::assertSame([], $this->skips->reasons()->getValue());
    }

    private function row(int $connectionId): int
    {
        return $this->schedules->insertSystemSchedule(
            TitleTagSyncSchedules::keyFor($connectionId),
            'Sync Title Tags: ' . $connectionId,
            TaskKeys::of(SyncTitleTagsSystemTask::class),
            ['connection_ids' => [$connectionId]],
            new ScheduleCadence(30, ScheduleCadence::UNIT_MINUTES),
            '2026-09-28 19:00:00',
        )->getValue();
    }
}

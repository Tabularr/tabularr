<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Model\MetadataSource;
use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Merge\MediaTitleOwedMerges;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\Merge\ScanOwedMergeRepository;
use App\Library\Owed\OwedWorkLedger;
use App\Library\Statistics\FileAddedDatesOwed;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Housekeeping\NfoRowSweeper;
use App\Tasks\System\RebuildFileAddedDatesSystemTask;
use App\Tasks\System\RebuildTitleMetadataSystemTask;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\SystemTaskLines;
use Tests\Support\Tasks\TaskKeys;

/**
 * Rebuild File Added Dates gives the files of a media server turned on or off, or deleted, their
 * File Added date again from the media servers in use, and Rebuild Title Metadata dates no file.
 *
 * Files 1, 7000, and 12000 lie in three ranges of file IDs. Plex (1) dates each of them, and
 * Jellyfin (2) dates each earlier than Plex, so turning Jellyfin off moves every file to the date
 * Plex gives.
 */
final class RebuildFileAddedDatesSystemTaskTest extends LibraryMutationDatabaseTest
{
    /** @var list<array{string, int, string}> */
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex', 'Plex', 'plex'), (2, 'jellyfin', 'Jellyfin', 'jellyfin')");
        foreach ([1, 7000, 12000] as $id) {
            $this->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                VALUES ({$id}, '/m/{$id}.mkv', '{$id}.mkv', 'mkv', 1, 0, 'now')");
        }
        $this->exec("INSERT INTO mediaserver_files (id, media_file_id, connection_id, service, remote_file_id, remote_added_at, created_at, updated_at) VALUES
            (1, 1, 1, 'plex', 'p1', '2025-01-01 00:00:00', 'now', 'now'),
            (2, 7000, 1, 'plex', 'p2', '2025-01-15 00:00:00', 'now', 'now'),
            (3, 12000, 1, 'plex', 'p3', '2025-02-01 00:00:00', 'now', 'now'),
            (4, 1, 2, 'jellyfin', 'j1', '2023-01-01 00:00:00', 'now', 'now'),
            (5, 7000, 2, 'jellyfin', 'j2', '2023-02-01 00:00:00', 'now', 'now'),
            (6, 12000, 2, 'jellyfin', 'j3', '2023-03-01 00:00:00', 'now', 'now')");
    }

    public function testTheFilesOfAServerTurnedOffAreDatedByTheServersInUse(): void
    {
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 2');
        self::assertNotSame($this->fresh(), $this->stored());

        $result = $this->runTask(self::reporter(static fn(): bool => false));

        self::assertSame(NameMark::fromStars('3 *File Added* dates changed.'), self::closingLine($result));
        self::assertSame($this->fresh(), $this->stored());
        self::assertSame([], $this->owed());
        self::assertSame('running', $this->events[0][0]);
        self::assertSame('Giving the files of the media servers turned on or off their File Added date again.', $this->events[0][2]);
        self::assertSame(['running', 99, 'The File Added date of 3 files changed so far.'], $this->lastEvent());
    }

    /** A run stopped halfway leaves its place, and the next run goes on from there and finishes. */
    public function testARunStoppedHalfwayGoesOnFromItsPlaceInTheNextRun(): void
    {
        $this->exec("UPDATE connections SET deleted_at = 'now' WHERE id = 2");
        $stopped = $this->runTask(self::reporter(static fn(): bool => true));

        self::assertTrue($stopped->isNoOp(), $stopped->getMessage());
        self::assertSame([2 => SettingsRegistry::FILE_ADDED_DATES_IDS_PER_BATCH], $this->owed(), 'The place is the end of the first range.');
        self::assertSame(['canceled', 100, NameMark::fromStars('*Rebuild File Added Dates* was stopped after the File Added date of 1 file changed, and the next run goes on from there.')], $this->lastEvent());
        self::assertNotSame($this->fresh(), $this->stored(), 'The files past the place keep their date until a run reaches them.');

        $finished = $this->runTask(self::reporter(static fn(): bool => false));

        self::assertSame(NameMark::fromStars('2 *File Added* dates changed.'), self::closingLine($finished));
        self::assertSame($this->fresh(), $this->stored());
        self::assertSame([], $this->owed());
    }

    /**
     * A run that reaches its Time Limit Per Run ends as Canceled, with a line that says how many
     * dates it changed and that the next run goes on, and the next run finishes from its place.
     */
    public function testARunStoppedByItsTimeLimitIsCanceledAndSaysWhatItChanged(): void
    {
        $this->exec("UPDATE connections SET deleted_at = 'now' WHERE id = 2");
        $clock = new SettableMonotonicClock();
        $deadline = new TaskDeadline($clock);
        $deadline->beginSystemRun(1800);

        $stopped = $this->runTask(self::reporter(static function () use ($clock): bool {
            $clock->advance(1800);

            return false;
        }), $deadline);

        self::assertTrue($stopped->isSuccess(), $stopped->getMessage());
        $outcome = $stopped->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(JobLifecycle::Canceled->value, $outcome->terminalStatus());
        self::assertSame(NameMark::fromStars('*Rebuild File Added Dates* stopped at its time limit of 30 minutes after the File Added date of 1 file changed, and the next run goes on from there.'), $outcome->terminalMessage());
        self::assertSame([2 => SettingsRegistry::FILE_ADDED_DATES_IDS_PER_BATCH], $this->owed(), 'The place is the end of the first range.');

        $finished = $this->runTask(self::reporter(static fn(): bool => false));

        self::assertSame(NameMark::fromStars('2 *File Added* dates changed.'), self::closingLine($finished));
        self::assertSame([], $this->owed());
    }

    /** A server changed again while a run passes its files is dated from its first file under the last change. */
    public function testAServerChangedAgainAfterAStoppedRunIsDatedFromItsFirstFile(): void
    {
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 2');
        self::assertTrue($this->runTask(self::reporter(static fn(): bool => true))->isNoOp());
        $this->exec('UPDATE connections SET enabled = 1 WHERE id = 2');
        self::assertSame([2 => 0], $this->owed());

        self::assertTrue($this->runTask(self::reporter(static fn(): bool => false))->isSuccess());

        self::assertSame($this->fresh(), $this->stored());
        self::assertSame($this->epoch('2023-01-01'), $this->stored()[1]);
    }

    /** Plex is never the earliest here, so turning it off leaves every date as it was, and the run says so. */
    public function testARunWhoseFilesKeepTheirDatesSaysSo(): void
    {
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 1');
        $before = $this->stored();

        $result = $this->runTask(self::reporter(static fn(): bool => false));

        self::assertSame('Every file of the media servers turned on or off kept its File Added date. No changes needed.', self::closingLine($result));
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertFalse($outcome->notable());
        self::assertSame($before, $this->stored());
        self::assertSame([], $this->owed());
    }

    public function testARunWithNoFileWaitingSaysSoAndChangesNothing(): void
    {
        $before = $this->stored();

        $result = $this->runTask(self::reporter(static fn(): bool => false));

        self::assertSame('No file was waiting for its File Added date, so none changed. No changes needed.', self::closingLine($result));
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertFalse($outcome->notable());
        self::assertSame($before, $this->stored());
        self::assertSame([], $this->events);
    }

    /**
     * A person's run of Rebuild Title Metadata over every title merges and dates no file, so the files
     * of a server turned off keep their date and their place in the record until Rebuild File Added
     * Dates runs.
     */
    public function testAWholeRebuildTitleMetadataRunDatesNoFile(): void
    {
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 2');
        $before = $this->stored();
        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeAll')->willReturn(Result::successWithInt(0));
        $precedence = self::createStub(MetadataSourcePrecedence::class);
        $precedence->method('resolve')->willReturn([MetadataSource::from('plex')]);
        $debts = self::createStub(ScanOwedMergeRepository::class);
        $debts->method('findAbandoned')->willReturn(Result::successWithArray([]));
        $sweeper = self::createStub(NfoRowSweeper::class);
        $sweeper->method('run')->willReturn(Result::successWithInt(0));
        $owed = self::createStub(MediaTitleOwedMerges::class);
        $owed->method('repay')->willReturn(Result::successWithInt(0));
        $rebuild = new RebuildTitleMetadataSystemTask($merge, $precedence, self::createStub(LoggerInterface::class), $debts, self::createStub(MercurePublisher::class), new ResultHandler(self::createStub(LoggerInterface::class)), $sweeper, $owed);

        $result = $rebuild->execute(new TaskExecutionContext(12, TaskKeys::of(RebuildTitleMetadataSystemTask::class), [], [], null), self::reporter(static fn(): bool => false));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($before, $this->stored());
        self::assertSame([2 => 0], $this->owed());
    }

    /** @return array{string, int, string} */
    private function lastEvent(): array
    {
        self::assertNotSame([], $this->events);

        return $this->events[count($this->events) - 1];
    }

    /** @param \Closure(): bool $cancel */
    private function reporter(\Closure $cancel): TaskProgressReporter
    {
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('isCancelRequested')->willReturnCallback($cancel);
        $reporter->method('emit')->willReturnCallback(function (string $status, int $percent, string $message): void {
            $this->events[] = [$status, $percent, $message];
        });

        return $reporter;
    }

    /** @return Result<mixed> */
    private function runTask(TaskProgressReporter $reporter, ?TaskDeadline $deadline = null): Result
    {
        $this->events = [];
        $task = new RebuildFileAddedDatesSystemTask(
            new FileAddedDatesOwed($this->main, $this->factory, self::createStub(LoggerInterface::class), new SettableMonotonicClock(), new OwedWorkLedger($this->main, self::createStub(LoggerInterface::class), $this->factory)),
            $deadline ?? new TaskDeadline(new SettableMonotonicClock()),
        );

        $checked = $task->execute(new TaskExecutionContext(13, TaskKeys::of(RebuildFileAddedDatesSystemTask::class), [], [], null), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($checked);

        return $checked;
    }

    /** @param Result<mixed> $result */
    private static function closingLine(Result $result): string
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);

        return $outcome->terminalMessage();
    }

    /** @return array<int, int> */
    private function stored(): array
    {
        return $this->pairs('SELECT media_file_id, added_at FROM media_file_server_added_dates ORDER BY media_file_id');
    }

    /**
     * Each file's date worked out from the rows of the media servers in use, written out apart
     * from the app's own SQL.
     *
     * @return array<int, int>
     */
    private function fresh(): array
    {
        return $this->pairs("SELECT msf.media_file_id, MIN(CAST(strftime('%s', msf.remote_added_at) AS INTEGER)) FROM mediaserver_files msf
            JOIN connections c ON c.id = msf.connection_id AND c.enabled = 1 AND c.deleted_at IS NULL
            WHERE msf.remote_added_at >= '1990-01-01' GROUP BY msf.media_file_id ORDER BY msf.media_file_id");
    }

    /** @return array<int, int> */
    private function owed(): array
    {
        return $this->pairs('SELECT connection_id, after_file_id FROM owed_file_dates ORDER BY connection_id');
    }

    /** @return array<int, int> */
    private function pairs(string $sql): array
    {
        $pairs = [];
        foreach ($this->rows($sql) as $row) {
            $values = array_values($row);
            $pairs[RowCast::int($values[0])] = RowCast::int($values[1]);
        }

        return $pairs;
    }

    private function epoch(string $date): int
    {
        return RowCast::int($this->db->querySingle("SELECT CAST(strftime('%s', '{$date}') AS INTEGER)"));
    }
}

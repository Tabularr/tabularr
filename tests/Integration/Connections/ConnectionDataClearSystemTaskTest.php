<?php

declare(strict_types=1);

namespace Tests\Integration\Connections;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionDataClearReason;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MediaTitleOwedMerges;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\System\ConnectionDataClearSystemTask;
use Closure;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\ClearsConnectionData;
use Tests\Support\SystemTaskLines;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;
use Tests\Support\Tasks\TaskKeys;

/** Clear Connection Data empties every owed connection, merges the titles after, and leaves the rest owed when it stops. */
final class ConnectionDataClearSystemTaskTest extends TestCase
{
    use ClearsConnectionData;
    use CreatesMigratedJobDatabase;

    /** @var list<string> the connections config.json still holds */
    private array $configured = [];

    /** @var list<array{int, string}> each progress emit, with its percent and message */
    private array $emits = [];

    protected function setUp(): void
    {
        $this->createJobDatabase();
        $this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex_a', 'Plex A', 'plex'), (2, 'plex_b', 'Plex B', 'plex'), (3, 'plex_c', 'Plex C', 'plex')");
        foreach ([10, 11] as $title) {
            $this->db->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$title}, '/tv/{$title}', 'series', '2026', '2026')");
            foreach ([1, 2, 3] as $connection) {
                $this->db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at) VALUES ({$title}, {$connection}, 'plex', 'r{$title}', '2026', '2026')");
            }
        }
        $this->db->enableExceptions(false);
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    public function testItClearsEveryOwedConnectionThenMergesTheTitles(): void
    {
        $this->delete(1);
        $this->owe(2, ConnectionDataClearReason::Cleared);
        $this->configured = ['plex_b'];
        $cache = $this->createMock(VersionedCache::class);
        $cache->expects(self::once())->method('bump')->with(CacheNamespace::FIELD_POPULATION)->willReturn(Result::success());
        $result = $this->runTask($this->merges(function (): Result {
            self::assertSame([3], $this->connectionsLeft(), 'The merge runs after the deletes.');

            return Result::successWithInt(2);
        }), cache: $cache);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertTrue($outcome->notable);
        self::assertMatchesRegularExpression('/^Cleared Plex A and Plex B\. The space returns to the disk after Optimize/', NameMark::plain($outcome->message));
        self::assertSame([], $this->owedClears($this->library, $this->logger));
        self::assertSame([3], $this->connectionsLeft());
        $messages = array_column($this->emits, 1);
        self::assertContains('Deleting the data of Plex A.', $messages);
        self::assertContains('Clearing the data of Plex B.', $messages);
        self::assertContains('Merged 2 titles that lost a source.', $messages);
        self::assertLessThanOrEqual(85, max([0, ...array_column($this->emits, 0)]));
    }

    public function testNothingOwedSaysSoAndMergesNothing(): void
    {
        $merges = $this->createMock(MediaTitleOwedMerges::class);
        $merges->expects(self::never())->method('repay');
        $outcome = $this->runTask($merges)->getValue();

        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertFalse($outcome->notable);
        self::assertSame('No connection data is owed a clear.', $outcome->message);
    }

    /** A connection deleted while the run works is cleared by the same run. */
    public function testAConnectionOwedMeanwhileIsClearedToo(): void
    {
        $this->delete(1);
        $result = $this->runTask($this->merges(), onEmit: function (string $message): void {
            if (str_starts_with($message, 'Deleting the data of Plex A: ')) {
                $this->delete(2);
            }
        });

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([3], $this->connectionsLeft());
    }

    public function testACanceledRunLeavesTheRestOwedAndTheNextRunFinishes(): void
    {
        $this->owe(1, ConnectionDataClearReason::Deleted);
        $this->owe(2, ConnectionDataClearReason::Deleted);
        $canceled = false;
        $result = $this->runTask($this->merges(), canceled: static function () use (&$canceled): bool {
            return $canceled;
        }, onEmit: static function (string $message) use (&$canceled): void {
            $canceled = $canceled || str_contains($message, 'Plex A: ');
        });

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['Plex A', 'Plex B'], array_column($this->owedClears($this->library, $this->logger), 'name'));
        self::assertContains(2, $this->connectionsLeft());

        self::assertTrue($this->runTask($this->merges())->isSuccess());
        self::assertSame([], $this->owedClears($this->library, $this->logger));
        self::assertSame([3], $this->connectionsLeft());
    }

    /** A cancel ends the run before the merges, which the next run repays. */
    public function testACanceledRunMergesNothingAndSaysItStopped(): void
    {
        $this->owe(1, ConnectionDataClearReason::Cleared);
        $merges = $this->createMock(MediaTitleOwedMerges::class);
        $merges->expects(self::never())->method('repay');
        $canceled = false;
        $result = $this->runTask($merges, canceled: static function () use (&$canceled): bool {
            return $canceled;
        }, onEmit: static function (string $message) use (&$canceled): void {
            $canceled = $canceled || str_contains($message, 'Plex A: ');
        });

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('Stopped before it finished. The next run clears the rest.', $outcome->message);
        self::assertMatchesRegularExpression('/^[\d,]+ rows? deleted\.$/', $outcome->count?->sentence() ?? '');
    }

    /** config.json is written after the database, so a deletion it still holds may be taken back. */
    public function testADeletionConfigHasNotTakenYetIsLeftAlone(): void
    {
        $this->delete(1);
        $this->configured = ['plex_a'];
        $outcome = $this->runTask($this->merges())->getValue();

        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('No connection data is owed a clear.', $outcome->message);
        self::assertSame([1, 2, 3], $this->connectionsLeft());
        self::assertCount(1, $this->owedClears($this->library, $this->logger));

        $this->configured = [];
        self::assertTrue($this->runTask($this->merges())->isSuccess());
        self::assertSame([2, 3], $this->connectionsLeft());
    }

    /** The other owed clears are done all the same, and the run fails. */
    public function testAFailedClearHoldsBackNoOtherOne(): void
    {
        $this->owe(1, ConnectionDataClearReason::Cleared);
        $this->owe(2, ConnectionDataClearReason::Cleared);
        $this->db->exec("CREATE TRIGGER refuse BEFORE DELETE ON mediaserver_titles WHEN old.connection_id = 1 BEGIN SELECT RAISE(ABORT, 'refused'); END");
        $result = $this->runTask($this->merges());

        self::assertTrue($result->isFailure());
        self::assertSame([1, 3], $this->connectionsLeft());
        self::assertSame(['Plex A'], array_column($this->owedClears($this->library, $this->logger), 'name'));
    }

    public function testAFailedClearOrMergeFailsTheRun(): void
    {
        $this->owe(1, ConnectionDataClearReason::Deleted);
        self::assertTrue($this->runTask($this->merges(static fn(): Result => Result::databaseFailure('The merge failed.')))->isFailure());
        self::assertSame([], $this->owedClears($this->library, $this->logger), 'The titles it emptied stay owed on their own.');

        $this->owe(2, ConnectionDataClearReason::Deleted);
        $this->db->exec('ALTER TABLE mediaserver_titles RENAME TO gone');
        self::assertTrue($this->runTask($this->merges())->isFailure());
        self::assertCount(1, $this->owedClears($this->library, $this->logger));
    }

    private function delete(int $connectionId): void
    {
        self::assertTrue($this->db->exec("UPDATE connections SET deleted_at = '2026' WHERE id = " . $connectionId));
        $this->owe($connectionId, ConnectionDataClearReason::Deleted);
    }

    private function owe(int $connectionId, ConnectionDataClearReason $reason): void
    {
        self::assertTrue($this->clearRepository($this->library, $this->logger)->owe($connectionId, $reason)->isSuccess());
    }

    private function merges(?Closure $repay = null): MediaTitleOwedMerges
    {
        $merges = self::createStub(MediaTitleOwedMerges::class);
        $merges->method('repay')->willReturnCallback(static function (?callable $onChunk = null) use ($repay): mixed {
            if ($onChunk !== null) {
                $onChunk(2);
            }

            return $repay === null ? Result::successWithInt(2) : $repay();
        });

        return $merges;
    }

    /** @return Result<\App\Tasks\Execution\Models\TaskOutcome|null> */
    private function runTask(MediaTitleOwedMerges $merges, ?VersionedCache $cache = null, ?Closure $canceled = null, ?Closure $onEmit = null): Result
    {
        if ($cache === null) {
            $cache = self::createStub(VersionedCache::class);
            $cache->method('bump')->willReturn(Result::success());
        }
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('isCancelRequested')->willReturnCallback($canceled ?? static fn(): bool => false);
        $reporter->method('emit')->willReturnCallback(function (string $status, int $percent, string $message) use ($onEmit): void {
            $this->emits[] = [$percent, $message];
            if ($onEmit !== null) {
                $onEmit($message);
            }
        });
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturnCallback(fn(?string $id): ?Connection => in_array($id, $this->configured, true)
            ? new Connection((string) $id, (string) $id, 'plex', true, 'fixture.invalid', 1234, false, '', 'key', '')
            : null);
        $task = new ConnectionDataClearSystemTask(
            $this->clearRepository($this->library, $this->logger),
            $this->dataClears($this->library, $this->logger),
            $registry,
            $merges,
            $cache,
            new ResultHandler($this->logger),
        );
        $context = new TaskExecutionContext(1, TaskKeys::of(ConnectionDataClearSystemTask::class), [], [], null);
        self::assertTrue($task->validate($context)->isSuccess());

        $checked = $task->execute($context, $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($checked);

        return $checked;
    }

    /** @return list<int> the connections that still hold titles */
    private function connectionsLeft(): array
    {
        $found = [];
        $rows = $this->db->query('SELECT DISTINCT connection_id FROM mediaserver_titles ORDER BY 1');
        self::assertNotFalse($rows);
        while (is_array($row = $rows->fetchArray(SQLITE3_NUM))) {
            self::assertIsInt($row[0]);
            $found[] = $row[0];
        }

        return $found;
    }
}

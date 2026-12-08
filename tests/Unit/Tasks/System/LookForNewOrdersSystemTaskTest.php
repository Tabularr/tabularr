<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Connections\Registry\ConnectionChange;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\EpisodeOrders\ShowRefresh;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderFetch;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\System\LookForNewOrdersSystemTask;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\EpisodeOrderDatabaseTest;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\TaskKeys;

/**
 * Look for New Orders runs as a job: it fetches each series' orders from TMDB and TVDB, asks Plex to refresh the
 * series only while the connection allows it, forgets what the dialog read of each series either
 * way, and reports one progress line for each series.
 */
final class LookForNewOrdersSystemTaskTest extends EpisodeOrderDatabaseTest
{
    /** @var list<int> the series whose orders were fetched again */
    private array $fetched = [];

    /** @var list<string> the progress lines the job reported */
    private array $lines = [];

    public function testItFetchesTheOrdersAndAsksPlexToRefreshOnlyWhileTheConnectionAllowsIt(): void
    {
        $this->keepARead();
        $ran = $this->runWith([1]);

        self::assertTrue($ran->isSuccess());
        self::assertSame('Tabularr fetched the orders of 1 series from TMDB and TVDB again. Tabularr did not ask Plex to refresh the series, because Allow Setting Episode Orders is off in its connection.', $ran->getMessage());
        self::assertSame([1], $this->fetched);
        self::assertSame([], $this->orders->asked, 'Without the permission Plex is not asked to refresh.');
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_order_reads'), 'The series is read again either way.');
        self::assertSame(['Looking for new orders of 1 of 1 series…'], $this->lines);

        $this->allowed = [ConnectionChange::EpisodeOrders];
        $this->keepARead();
        $ran = $this->runWith([1]);
        self::assertTrue($ran->isSuccess());
        self::assertStringStartsWith('Tabularr fetched the orders of 1 series from TMDB and TVDB again. Tabularr asked Plex to refresh 1 series.', $ran->getMessage());
        self::assertSame(['refresh 900'], $this->orders->asked);
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_order_reads'));
        $outcome = $ran->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
    }

    public function testASeriesNoServerHoldsSaysSoOnceAndTheOthersGoOn(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders];
        $ran = $this->runWith([1, 77, 78]);
        self::assertTrue($ran->isSuccess());

        self::assertSame(['refresh 900'], $this->orders->asked);
        self::assertSame(1, substr_count($ran->getMessage(), 'does not hold this series.'), 'A problem is named once, however many series it stopped.');
        self::assertSame(['Looking for new orders of 1 of 3 series…', 'Looking for new orders of 2 of 3 series…', 'Looking for new orders of 3 of 3 series…'], $this->lines);
    }

    public function testTheClosingSentenceSaysWhatBecameOfTheRefresh(): void
    {
        self::assertStringContainsString('Tabularr asked Plex to refresh 2 series.', LookForNewOrdersSystemTask::sentence(0, 2, true, []));
        self::assertSame('Plex did not take the request to refresh the series. Plex did not answer.', LookForNewOrdersSystemTask::sentence(0, 0, true, ['Plex did not answer.']));
        self::assertSame('Tabularr did not ask Plex to refresh the series, because Allow Setting Episode Orders is off in its connection.', LookForNewOrdersSystemTask::sentence(0, 0, false, []));
        self::assertStringStartsWith('Tabularr fetched the orders of 2 series from TMDB again.', LookForNewOrdersSystemTask::sentence(2, 0, true, [], ['TMDB']), 'A series that only TMDB holds names TMDB alone.');
    }

    public function testNoSeriesIsRefused(): void
    {
        self::assertSame('No series was chosen.', $this->runWith([])->getMessage());
    }

    /** Keeps a read of the first series, as the dialog does when it reads it from Plex. */
    private function keepARead(): void
    {
        $this->exec("INSERT OR REPLACE INTO runtime.mediaserver_order_reads (connection_id, media_title_id, server_id, fingerprint, remote_ids, read_at, shows_json, episodes_json)
            VALUES (2, 1, 'server', 'print', '900', 1, '[]', '{}')");
    }

    /**
     * @param list<int> $titleIds
     * @return Result<mixed>
     */
    private function runWith(array $titleIds): Result
    {
        $this->orders->asked = [];
        $this->lines = [];
        $fetch = self::createStub(EpisodeOrderFetch::class);
        $fetch->method('available')->willReturn(true);
        $fetch->method('fetch')->willReturnCallback(function (int $titleId): Result {
            $this->fetched[] = $titleId;

            return Result::successWithArray(['TMDB', 'TVDB'], 'Fetched.');
        });
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(function (string $status, int $percent, string $message): void {
            $this->lines[] = $message;
        });
        $task = new LookForNewOrdersSystemTask(
            $this->orderServers(),
            StubConnectionRegistry::of([$this->connection()]),
            $this->connectionRows(),
            $fetch,
            new ShowRefresh($this->orderServers(), $this->targets(), $this->planner(), $this->connectionRows(), $this->kept()),
            new TaskDeadline(new SettableMonotonicClock()),
            new ResultHandler($this->logger),
        );

        return $task->execute(new TaskExecutionContext(9, TaskKeys::of(LookForNewOrdersSystemTask::class), ['connection_ids' => [2], 'series' => $titleIds], [], null), $reporter);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Config;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionOutage;
use App\Connections\Registry\ConnectionReach;
use App\Connections\Registry\ConnectionsNotRead;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\EpisodeOrders\ShowRefresh;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderFetch;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\System\LookForNewOrdersSystemTask;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Clock\UnbrokenTimes;
use Tests\Support\Connections\ConnectionReaches;
use Tests\Support\EpisodeOrderDatabaseTest;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\SystemTaskLines;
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

    /** The kind of failure TMDB answers every request with, or null while it answers. */
    private ?ConnectionFailure $tmdbDown = null;

    /** How many series TMDB was asked about. */
    private int $tmdbAsked = 0;

    public function testItFetchesTheOrdersAndAsksPlexToRefreshOnlyWhileTheConnectionAllowsIt(): void
    {
        $this->keepARead();
        $ran = $this->runWith([1]);

        self::assertTrue($ran->isSuccess());
        self::assertSame('The orders came from TMDB and TVDB. Tabularr did not ask Plex for a metadata refresh of the show, because Allow Setting Episode Orders is off in its connection. 1 series fetched again.', $ran->getMessage());
        self::assertSame([1], $this->fetched);
        self::assertSame([], $this->orders->asked, 'Without the permission Plex is not asked to refresh.');
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_order_reads'), 'The series is read again either way.');
        self::assertSame(['Looking for new orders of 1 of 1 series…'], $this->lines);

        $this->allowed = [ConnectionChange::EpisodeOrders];
        $this->keepARead();
        $ran = $this->runWith([1]);
        self::assertTrue($ran->isSuccess());
        self::assertStringStartsWith('The orders came from TMDB and TVDB. Tabularr asked Plex for a metadata refresh of one show.', $ran->getMessage());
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
        self::assertStringContainsString('Plex does not hold 2 of the 3 shows.', $ran->getMessage(), 'The shows the server does not hold are counted once, never named as "this series".');
        self::assertStringNotContainsString('this series', $ran->getMessage());
        self::assertSame(['Looking for new orders of 1 of 3 series…', 'Looking for new orders of 2 of 3 series…', 'Looking for new orders of 3 of 3 series…'], $this->lines);
    }

    public function testTheShowsTheServerDoesNotHoldAreCounted(): void
    {
        self::assertSame('Plex does not hold the show.', LookForNewOrdersSystemTask::notHeld('Plex', 1, 1));
        self::assertSame('Plex holds none of the 4 shows.', LookForNewOrdersSystemTask::notHeld('Plex', 4, 4));
        self::assertSame('Jellyfin does not hold 1 of the 3 shows.', LookForNewOrdersSystemTask::notHeld('Jellyfin', 1, 3));
    }

    public function testTheClosingSentenceSaysWhatBecameOfTheRefresh(): void
    {
        self::assertStringContainsString('Tabularr asked Plex for a metadata refresh of 2 shows.', LookForNewOrdersSystemTask::sentence('Plex', 0, 2, true, []));
        self::assertSame('Plex did not take the request for a metadata refresh of the show. Plex did not answer.', LookForNewOrdersSystemTask::sentence('Plex', 0, 0, true, ['Plex did not answer.']));
        self::assertSame('Tabularr did not ask Plex for a metadata refresh of the show, because Allow Setting Episode Orders is off in its connection.', LookForNewOrdersSystemTask::sentence('Plex', 0, 0, false, []));
        self::assertStringStartsWith('The orders came from TMDB.', LookForNewOrdersSystemTask::sentence('Plex', 2, 0, true, [], ['TMDB']), 'A series that only TMDB holds names TMDB alone.');
    }

    /**
     * A run on a Jellyfin or Emby connection asks that server to refresh the series, so the sentence
     * names it and its own Read Again button, never Plex (guest 1091, 2026-12-08, where a Jellyfin run
     * said it asked Plex).
     */
    public function testTheClosingSentenceNamesTheServerTheRunAsked(): void
    {
        self::assertSame(
            'Tabularr asked Jellyfin for a metadata refresh of 4 shows. Jellyfin takes a few seconds for each one, so an order it adds after that shows when you press Read Again from Jellyfin or open the dialog again.',
            LookForNewOrdersSystemTask::sentence('Jellyfin', 0, 4, true, []),
        );
        self::assertSame('Tabularr did not ask Emby for a metadata refresh of the show, because Allow Setting Episode Orders is off in its connection.', LookForNewOrdersSystemTask::sentence('Emby', 0, 0, false, []));
    }

    /**
     * A run over several series names the series a problem is about, because "this series" says
     * nothing in a sentence about many (guest 1091, 2026-12-08: "Jellyfin matched this series to
     * nothing" in a run of five).
     */
    public function testAProblemNamesItsSeries(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders];
        $this->orders->away = true;

        $ran = $this->runWith([1]);

        self::assertTrue($ran->isSuccess());
        self::assertStringEndsWith(' Some Show: Plex did not answer. 1 series fetched again.', $ran->getMessage());
    }

    /**
     * With TMDB and Plex down, the message opens with one sentence that names both and says why,
     * neither is asked again for the series after the first, TVDB's orders are still fetched, and the
     * run ends Completed with errors rather than naming Plex once for each series.
     */
    public function testTwoConnectionsThatDoNotAnswerAreNamedFirstTogether(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders];
        $this->tmdbDown = ConnectionFailure::Refused;
        $this->orders->away = true;
        $this->orders->awayAs = ConnectionFailure::Refused;
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (79, 'Other Show', '/tv/Other Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, guid, created_at, updated_at) VALUES (79, 2, 'plex', '901', 'plex://show/other', '" . self::NOW . "', '" . self::NOW . "')");

        $ran = $this->runWith([1, 79]);

        self::assertTrue($ran->isSuccess());
        $outcome = $ran->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(
            [
                'completed_with_errors',
                'TMDB and Plex did not answer, so Tabularr did not look for new orders there. '
                . 'Nothing is accepting connections at api.themoviedb.org or 127.0.0.1:32400. '
                . 'The orders came from TVDB. 2 series fetched again.',
            ],
            [$outcome->terminalStatus(), $outcome->terminalMessage()],
        );
        self::assertSame(1, $this->tmdbAsked, 'TMDB is not asked again after it did not answer.');
    }

    /** A connection the monitor holds unavailable is not asked, and the message says since when and why. */
    public function testAServerTheMonitorHoldsUnavailableIsLeftOut(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders];
        $reach = ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), self::createStub(Config::class), [
            'plex-1' => new ConnectionOutage('2026-12-09 15:14:00', 'Plex did not answer at 127.0.0.1:32400; nothing is accepting connections there.'),
        ]);

        $ran = $this->runWith([1], $reach);

        self::assertTrue($ran->isSuccess());
        $outcome = $ran->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(
            [
                'completed_with_errors',
                UnbrokenTimes::in('Plex was left out, so Tabularr did not look for new orders there, because it has been unavailable since 2026-12-09 15:14:00. ')
                . 'Plex did not answer at 127.0.0.1:32400; nothing is accepting connections there. '
                . 'The orders came from TMDB and TVDB. 1 series fetched again.',
            ],
            [$outcome->terminalStatus(), $outcome->terminalMessage()],
        );
        self::assertSame([], $this->orders->asked, 'Plex is not asked.');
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
    private function runWith(array $titleIds, ?ConnectionReach $reach = null): Result
    {
        $this->orders->asked = [];
        $this->lines = [];
        $tmdb = new Connection('tmdb', 'TMDB', 'tmdb', true, 'api.themoviedb.org', 0, true, '', 'key', '');
        $tvdb = new Connection('tvdb', 'TVDB', 'tvdb', true, 'api4.thetvdb.com', 0, true, '', 'key', '');
        $fetch = self::createStub(EpisodeOrderFetch::class);
        $fetch->method('available')->willReturn(true);
        $fetch->method('connectionFor')->willReturnCallback(static fn(ExternalIdScheme $scheme): Connection => $scheme === ExternalIdScheme::Tmdb ? $tmdb : $tvdb);
        // As the real fetch does, a provider that did not answer goes into the run's list once and is not asked again.
        $fetch->method('fetch')->willReturnCallback(function (int $titleId, ?ConnectionsNotRead $notRead = null) use ($tmdb): Result {
            $this->fetched[] = $titleId;
            if ($this->tmdbDown === null) {
                return Result::successWithArray(['TMDB', 'TVDB'], 'Fetched.');
            }
            if ($notRead?->has('TMDB') !== true) {
                $this->tmdbAsked++;
                $notRead?->failed($tmdb, $this->tmdbDown);
            }

            return Result::successWithArray(['TVDB'], 'Fetched.');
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
            $reach ?? ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), self::createStub(Config::class)),
        );

        $checked = $task->execute(new TaskExecutionContext(9, TaskKeys::of(LookForNewOrdersSystemTask::class), ['connection_ids' => [2], 'series' => $titleIds], [], null), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($checked);

        return $checked;
    }
}

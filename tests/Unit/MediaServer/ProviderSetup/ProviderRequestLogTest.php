<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\ProviderSetup;

use App\Config\SettingsRegistry;
use App\Core\Database\Schema\RuntimeSchema;
use App\MediaServer\ProviderSetup\ProviderRequest;
use App\MediaServer\ProviderSetup\ProviderRequestLog;
use App\MediaServer\ProviderSetup\ProviderRequestOutcome;
use App\MediaServer\ProviderSetup\ProviderRequestRow;
use Tests\Support\LibraryMutationDatabaseTest;

/** The requests kept for the Recent Requests list: newest first, filtered, capped, and kept seven days. */
final class ProviderRequestLogTest extends LibraryMutationDatabaseTest
{
    private int $now = 1_800_000_000;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        foreach ([...RuntimeSchema::plexProviderRequestStatements(), ...RuntimeSchema::plexProviderCallerStatements()] as $sql) {
            self::assertTrue($this->db->exec($sql));
        }
    }

    public function testAPageIsNewestFirstAndFilteredByServerAndOutcome(): void
    {
        $this->keep('attic', 'Attic', ProviderRequestOutcome::Answered);
        $this->keep('den', 'Den', ProviderRequestOutcome::NotFound);
        $this->keep('attic', 'Attic Renamed', ProviderRequestOutcome::RateLimited);

        self::assertSame(['Attic Renamed', 'Den', 'Attic'], $this->servers('', null));
        self::assertSame(['Attic Renamed', 'Attic'], $this->servers('attic', null));
        self::assertSame(['Den'], $this->servers('', ProviderRequestOutcome::NotFound));
        self::assertSame(['attic' => 'Attic Renamed', 'den' => 'Den'], $this->log()->servers()->getValue(), 'A server is named by the newest name it gave.');
        self::assertSame(3, $this->log()->page('', null, 2, 1)->getValue()['total'], 'The total counts every row the filter keeps.');
        self::assertSame(['Den'], array_map(static fn(ProviderRequestRow $row): string => $row->server, $this->log()->page('', null, 2, 1)->getValue()['rows']));
    }

    /**
     * A match for a file of several episodes names every one of them, as the media table does. A row
     * kept before the episodes were kept names the one it holds.
     */
    public function testEveryEpisodeOfTheFilePlexAskedAboutIsNamed(): void
    {
        foreach ([[[2, 18]], [[2, 18], [2, 19]], [[2, 18], [2, 20]], [[1, 24], [2, 1]]] as $episodes) {
            $request = new ProviderRequest('attic', 'Attic');
            [$request->season, $request->episode] = $episodes[0];
            $request->fileEpisodes = $episodes;
            self::assertTrue($this->log()->record($request)->isSuccess());
        }
        self::assertTrue($this->db->exec("INSERT INTO runtime.mediaserver_provider_requests (asked_at, server_id, server, kind, season, episode, outcome) VALUES (1, 'attic', 'Attic', 'match_episode', 3, 4, 'answered')"));

        self::assertSame(
            ['S03E04', 'S01E24, S02E01', 'S02E18, E20', 'S02E18-E19', 'S02E18'],
            array_map(static fn(ProviderRequestRow $row): string => $row->item(), $this->log()->page('', null, 1, 100)->getValue()['rows']),
        );
    }

    /**
     * A caller can name itself anew with every request, so the Server filter lists only the servers
     * that asked last, however many names the rows hold.
     */
    public function testTheServerFilterListsOnlyTheServersThatAskedLast(): void
    {
        $this->keep('attic', 'Attic', ProviderRequestOutcome::Answered);
        foreach (range(1, ProviderRequestLog::SERVERS_LISTED + 30) as $n) {
            $this->keep('made-up-' . $n, 'Made Up ' . $n, ProviderRequestOutcome::NotFound);
        }
        $this->keep('den', 'Den', ProviderRequestOutcome::Answered);

        $servers = $this->log()->servers()->getValue();
        self::assertCount(ProviderRequestLog::SERVERS_LISTED, $servers);
        self::assertArrayHasKey('den', $servers);
        self::assertArrayHasKey('made-up-' . (ProviderRequestLog::SERVERS_LISTED + 30), $servers);
        self::assertArrayNotHasKey('attic', $servers, 'The server that asked longest ago gives way.');
        self::assertArrayNotHasKey('made-up-1', $servers);
    }

    public function testOnlyTheNewestAreKeptPastTheCap(): void
    {
        foreach (range(1, 5) as $n) {
            self::assertTrue($this->log()->record(new ProviderRequest('s', 'S ' . $n), 3)->isSuccess());
        }

        self::assertSame(['S 5', 'S 4', 'S 3'], $this->servers('', null));
    }

    /**
     * Another caller that asks without end pushes out only its own rows, so the rows of a Plex that
     * Tabularr has a connection to stay, and each caller keeps the newest of its own up to the cap.
     */
    public function testEachCallerKeepsItsOwnNewestRows(): void
    {
        foreach (range(1, 3) as $n) {
            self::assertTrue($this->log()->record(new ProviderRequest('attic', 'Attic ' . $n, 'lab-plex'), 2)->isSuccess());
        }
        foreach (range(1, 20) as $n) {
            self::assertTrue($this->log()->record(new ProviderRequest('made-up-' . $n, 'Made Up ' . $n), 2)->isSuccess());
        }
        self::assertTrue($this->log()->record(new ProviderRequest('den', 'Den 1', 'den-plex'), 2)->isSuccess());

        self::assertSame(['Den 1', 'Made Up 20', 'Made Up 19', 'Attic 3', 'Attic 2'], $this->servers('', null));
    }

    /**
     * The Server filter picks the rows of one connected Plex, or of every other caller, and the
     * names it lists for the other callers leave out the connected ones, whose rows the connection
     * already names.
     */
    public function testTheRowsOfAConnectedPlexAreFoundApartFromOtherCallers(): void
    {
        self::assertTrue($this->log()->record(new ProviderRequest('attic', 'Attic', 'lab-plex'))->isSuccess());
        self::assertTrue($this->log()->record(new ProviderRequest('attic', 'Claims To Be Attic'))->isSuccess());
        self::assertTrue($this->log()->record(new ProviderRequest('made-up', 'Made Up'))->isSuccess());

        self::assertSame(['Attic'], $this->servers('', null, 'lab-plex'));
        self::assertSame(['Made Up', 'Claims To Be Attic'], $this->servers('', null, ''));
        self::assertSame(['Claims To Be Attic'], $this->servers('attic', null, ''));
        self::assertSame(['attic' => 'Claims To Be Attic', 'made-up' => 'Made Up'], $this->log()->servers()->getValue());
        self::assertSame(['lab-plex', '', ''], array_map(static fn(ProviderRequestRow $row): string => $row->connection, array_reverse($this->log()->page('', null, 1, 10)->getValue()['rows'])));
    }

    public function testRequestsOlderThanSevenDaysArePruned(): void
    {
        $this->keep('a', 'Eight Days Ago', ProviderRequestOutcome::Answered);
        $this->now += 86_400;
        $this->keep('a', 'Seven Days Ago', ProviderRequestOutcome::Answered);
        $this->now += SettingsRegistry::PLEX_PROVIDER_REQUEST_DAYS * 86_400;

        self::assertSame(1, $this->log()->prune()->getValue());
        self::assertSame(['Seven Days Ago'], $this->servers('', null));
    }

    /** The Last Asked row counts the kept days' requests by server and outcome, less pictures and extras. */
    public function testTheRecentOutcomesCountEachServersRequestsOfTheKeptDaysLessPicturesAndExtras(): void
    {
        $this->keep('attic', 'Attic', ProviderRequestOutcome::Answered);
        $this->now += 2 * 86_400;
        $this->keep('attic', 'Attic', ProviderRequestOutcome::NotFound);
        $this->keep('attic', 'Attic', ProviderRequestOutcome::NotFound);
        $this->keep('attic', 'Attic', ProviderRequestOutcome::NothingToAdd);
        $this->keep('den', 'Den', ProviderRequestOutcome::NotSure);
        $this->now += (SettingsRegistry::PLEX_PROVIDER_REQUEST_DAYS - 1) * 86_400;

        self::assertSame(
            ['attic' => ['not_found' => 2], 'den' => ['not_sure' => 1]],
            $this->log()->recentOutcomes()->getValue(),
            'The answered request is older than the kept days, and pictures and extras are never counted.',
        );
    }

    /**
     * A connected Plex's requests are counted under its connection, apart from other callers' requests
     * that give the same ID, because anyone who has the address can give any ID, and the Last Asked
     * line of a connected Plex speaks of the requests that came from its address alone.
     */
    public function testTheRecentOutcomesOfAConnectedPlexAreCountedApartFromOtherCallersThatGiveItsId(): void
    {
        $this->keep('attic', 'Attic', ProviderRequestOutcome::Answered, 'lab-plex');
        $this->keep('attic', 'Claims To Be Attic', ProviderRequestOutcome::NotFound);
        $this->keep('attic', 'Claims To Be Attic', ProviderRequestOutcome::NotFound);
        $this->keep('cellar', 'Cellar', ProviderRequestOutcome::NotFound, 'lab-plex');

        $outcomes = $this->log()->recentOutcomes()->getValue();
        ksort($outcomes);

        self::assertSame(['attic' => ['not_found' => 2], 'connection:lab-plex:attic' => ['answered' => 1], 'connection:lab-plex:cellar' => ['not_found' => 1]], $outcomes);
        self::assertSame('connection:lab-plex:cellar', ProviderRequestLog::caller('lab-plex', 'cellar'));
        self::assertSame('cellar', ProviderRequestLog::caller('', 'cellar'));
    }

    private function keep(string $id, string $name, ProviderRequestOutcome $outcome, string $connection = ''): void
    {
        $request = new ProviderRequest($id, $name, $connection);
        $request->outcome = $outcome;
        self::assertTrue($this->log()->record($request)->isSuccess());
    }

    /** @return list<string> */
    private function servers(string $serverId, ?ProviderRequestOutcome $outcome, ?string $connection = null): array
    {
        $page = $this->log()->page($serverId, $outcome, 1, 100, $connection);
        self::assertTrue($page->isSuccess(), $page->getMessage());

        return array_map(static fn(ProviderRequestRow $row): string => $row->server, $page->getValue()['rows']);
    }

    private function log(): ProviderRequestLog
    {
        return new ProviderRequestLog($this->main, $this->factory, $this->logger, fn(): int => $this->now);
    }
}

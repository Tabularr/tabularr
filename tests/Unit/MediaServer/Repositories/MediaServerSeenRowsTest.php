<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Repositories;

use App\MediaServer\MediaServerService;
use App\MediaServer\Repositories\MediaServerSeenRows;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\MediaServerSatelliteDatabase;

/**
 * A repeat pass writes no satellite row whose values match, records it as seen instead, and
 * its sweep keeps every row it saw. A pass whose record is gone sweeps nothing.
 */
final class MediaServerSeenRowsTest extends TestCase
{
    use AssertsResults;
    use MediaServerSatelliteDatabase;

    private const string FIRST = '2026-07-10 00:00:00';
    private const string REPEAT = '2026-07-11 00:00:00';

    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex-1', 'Plex', 'plex')");
        $this->seedTitleChain(1, '/lib/Show', '/lib/Show/e01.mkv');
    }

    /** An unchanged title, volume and entry keep their stamp, and the sweep of the repeat pass keeps them. */
    public function testARepeatPassWritesNoUnchangedRowAndItsSweepKeepsThem(): void
    {
        $this->writeShow(self::FIRST);
        self::assertSucceeded($this->sweeps()->openSeenRows(1, self::REPEAT));

        self::assertSame([0, 0, 0], $this->writeShow(self::REPEAT));

        self::assertSame(3, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE updated_at = '" . self::FIRST . "'")
            + $this->rowCount("SELECT COUNT(*) FROM mediaserver_volumes WHERE updated_at = '" . self::FIRST . "'")
            + $this->rowCount("SELECT COUNT(*) FROM mediaserver_entries WHERE updated_at = '" . self::FIRST . "'"));
        self::assertFalse($this->sweeps()->hasStaleRows(1, self::REPEAT, '3'));
        self::assertSame([], $this->sweeps()->titleIdsWithStaleRows(1, self::REPEAT, ['3']));
        self::assertSame(0, self::assertSucceeded($this->sweeps()->sweepStale(1, self::REPEAT, ['3'])));
        self::assertSame(0, self::assertSucceeded($this->sweeps()->sweepStaleForTitleLibraries(1, self::REPEAT, [['media_title_id' => 1, 'remote_library_id' => '3']])));
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_entries'));
    }

    /** A changed value writes the row and stamps the repeat pass, and a row the pass did not see is swept. */
    public function testAChangedRowIsWrittenAndAnUnseenRowIsSwept(): void
    {
        $this->writeShow(self::FIRST);
        self::assertSucceeded($this->sweeps()->openSeenRows(1, self::REPEAT));

        self::assertSame(1, self::assertSucceeded($this->titles()->upsertTitle(1, MediaServerService::from('plex'), 1, ['remote_id' => '100', 'remote_library_id' => '3', 'title' => 'Renamed'], self::REPEAT)));
        self::assertSame(self::REPEAT, $this->scalar("SELECT updated_at FROM mediaserver_titles WHERE remote_id = '100'"));

        self::assertTrue($this->sweeps()->hasStaleRows(1, self::REPEAT, '3'));
        self::assertSame(2, self::assertSucceeded($this->sweeps()->sweepStale(1, self::REPEAT, ['3'])), 'the volume and the entry were not listed');
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles'));
    }

    /**
     * A reopened connection drops the record with its TEMP table. Every unchanged row would then
     * look stale, so the sweeps refuse, the baseline check answers stale and nothing is deleted.
     */
    public function testASweepWhoseRecordIsGoneDeletesNothing(): void
    {
        $this->writeShow(self::FIRST);
        self::assertSucceeded($this->sweeps()->openSeenRows(1, self::REPEAT));
        $this->writeShow(self::REPEAT);
        self::assertTrue($this->db()->exec('DROP TABLE ' . MediaServerSeenRows::TABLE));

        $swept = $this->sweeps()->sweepStale(1, self::REPEAT, ['3']);
        self::assertTrue($swept->isFailure());
        self::assertStringContainsString('nothing is swept', $swept->getMessage());
        self::assertTrue($this->sweeps()->sweepStaleForTitleLibraries(1, self::REPEAT, [['media_title_id' => 1, 'remote_library_id' => '3']])->isFailure());
        self::assertTrue($this->sweeps()->hasStaleRows(1, self::REPEAT, '3'));
        self::assertSame([], $this->sweeps()->titleIdsWithStaleRows(1, self::REPEAT, ['3']));
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_entries'));
    }

    /** A pass never opened, or opened for another run or connection, sweeps nothing. */
    public function testOnlyThePassThatOpenedItsRecordSweeps(): void
    {
        $this->writeShow(self::FIRST);
        self::assertTrue($this->sweeps()->sweepStale(1, self::REPEAT, ['3'])->isFailure());
        self::assertSucceeded($this->sweeps()->openSeenRows(2, self::REPEAT));
        self::assertSucceeded($this->sweeps()->openSeenRows(1, self::FIRST));
        self::assertTrue($this->sweeps()->sweepStale(1, self::REPEAT, ['3'])->isFailure());
        self::assertSame(3, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles') + $this->rowCount('SELECT COUNT(*) FROM mediaserver_volumes') + $this->rowCount('SELECT COUNT(*) FROM mediaserver_entries'));
    }

    /**
     * A finished pass forgets its marker and its volume, entry and file rows, and keeps its title
     * rows for the owed read. The rows the first pass wrote are in the record under its own
     * marker, which only that pass forgets.
     */
    public function testForgettingAPassKeepsOnlyItsTitleRows(): void
    {
        $this->writeShow(self::FIRST);
        self::assertSame(3, $this->rowCount('SELECT COUNT(*) FROM ' . MediaServerSeenRows::TABLE . " WHERE seen_at = '" . self::FIRST . "'"), 'the rows a pass writes are in its record');
        self::assertSucceeded($this->sweeps()->openSeenRows(1, self::REPEAT));
        $this->writeShow(self::REPEAT);
        self::assertSame(4, $this->rowCount('SELECT COUNT(*) FROM ' . MediaServerSeenRows::TABLE . " WHERE seen_at = '" . self::REPEAT . "'"));

        self::assertSucceeded($this->sweeps()->forgetSeenRows(1, self::REPEAT));

        self::assertSame(
            [['row_table' => 'mediaserver_titles', 'remote_key' => '100', 'seen_at' => self::REPEAT]],
            array_values(array_filter($this->seenRows(), static fn(array $row): bool => $row['seen_at'] === self::REPEAT)),
        );
        self::assertSame(3, $this->rowCount('SELECT COUNT(*) FROM ' . MediaServerSeenRows::TABLE . " WHERE seen_at = '" . self::FIRST . "'"), 'the first pass keeps its record');
        self::assertTrue($this->sweeps()->sweepStale(1, self::REPEAT, ['3'])->isFailure(), 'a forgotten pass sweeps nothing');
    }

    /** The guarded enrichment and marker updates write only a differing value. */
    public function testTheEnrichmentAndMarkerUpdatesWriteOnlyADifference(): void
    {
        $this->writeShow(self::FIRST);
        $enrichment = ['rating_imdb' => 7.5, 'rating_tmdb' => null, 'rating_rt_critic' => 90, 'rating_rt_audience' => null, 'genres' => ['Drama'], 'labels' => ['Kids'], 'collections' => []];
        $this->titles()->updateTitleEnrichment(1, '100', $enrichment, '2026-07-12 00:00:00');
        $this->titles()->updateTitleEnrichment(1, '100', $enrichment, '2026-07-13 00:00:00');
        self::assertSame('2026-07-12 00:00:00', $this->scalar("SELECT updated_at FROM mediaserver_titles WHERE remote_id = '100'"));
        $this->titles()->updateTitleEnrichment(1, '100', ['labels' => ['Kids', 'HBO']] + $enrichment, '2026-07-14 00:00:00');
        self::assertSame('2026-07-14 00:00:00', $this->scalar("SELECT updated_at FROM mediaserver_titles WHERE remote_id = '100'"));

        $this->entries()->updateEntryMarkers(1, '102', true, false, '2026-07-12 00:00:00');
        $this->entries()->updateEntryMarkers(1, '102', true, false, '2026-07-13 00:00:00');
        self::assertSame('2026-07-12 00:00:00', $this->scalar("SELECT updated_at FROM mediaserver_entries WHERE remote_id = '102'"));
    }

    /**
     * Writes the show's title, volume and entry rows in library 3.
     *
     * @return list<int> the rows each upsert changed
     */
    private function writeShow(string $at): array
    {
        $volume = (int) $this->db()->querySingle('SELECT id FROM media_volumes WHERE media_title_id = 1');
        $entry = (int) $this->db()->querySingle('SELECT id FROM media_entries WHERE media_title_id = 1');
        $plex = MediaServerService::from('plex');

        return [
            self::assertSucceeded($this->titles()->upsertTitle(1, $plex, 1, ['remote_id' => '100', 'remote_library_id' => '3', 'title' => 'Show', 'labels' => ['Kids']], $at)),
            self::assertSucceeded($this->volumes()->upsertVolume(1, $plex, $volume, ['remote_id' => '101', 'remote_library_id' => '3', 'title' => 'Season 1', 'summary' => 'The first season.'], $at)),
            self::assertSucceeded($this->entries()->upsertEntry(1, $plex, $entry, ['remote_id' => '102', 'remote_library_id' => '3', 'title' => 'Pilot', 'rating_audience' => 8.1], $at)),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function seenRows(): array
    {
        $result = $this->db()->query('SELECT row_table, remote_key, seen_at FROM ' . MediaServerSeenRows::TABLE . ' ORDER BY row_table, remote_key');
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }
}

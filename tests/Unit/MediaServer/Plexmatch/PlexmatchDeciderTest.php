<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Plexmatch;

use App\MediaServer\Plexmatch\PlexmatchDecision;
use App\MediaServer\Plexmatch\PlexmatchLine;
use App\MediaServer\Plexmatch\PlexmatchPlace;
use App\MediaServer\Plexmatch\PlexmatchRefusal;
use App\MediaServer\Plexmatch\PlexmatchSeries;
use App\MediaServer\Plexmatch\PlexmatchShow;
use Tests\Support\Database\EpisodeMapRows;
use Tests\Support\PlexmatchDatabaseTest;

/** Which series gets a file, and in whose numbers. */
final class PlexmatchDeciderTest extends PlexmatchDatabaseTest
{
    public function testASeriesNoListedOrderFitsIsPlannedInTheOrderPlexShowsItIn(): void
    {
        $decision = $this->decide();

        self::assertNull($decision->refusal);
        self::assertSame(['tmdbAiring', 'The Movie Database (Aired)'], [$decision->order, $decision->orderName]);
        self::assertSame(['ep: S01E03: Season 02/S02E01.mkv', 'ep: S01E04: Season 02/S02E02.mkv'], self::lines($decision));
        self::assertSame(2, $decision->plan?->right);
    }

    public function testAGroupTheSeriesIsSetToGivesItsOwnNumbers(): void
    {
        $this->order('alternate', 'g1', [[5, 1, '41'], [5, 2, '42'], [5, 3, '43'], [5, 4, '44']], 0, 4);
        $this->plex->order = 'tmdbGroup-g1';
        $this->plex->orders[] = ['id' => 'tmdbGroup-g1', 'name' => 'The Movie Database (Story)', 'tmdb' => 'g1'];

        $decision = $this->decide();

        self::assertSame('tmdbGroup-g1', $decision->order);
        self::assertSame(['ep: S05E01: Season 01/S01E01.mkv', 'ep: S05E02: Season 01/S01E02.mkv', 'ep: S05E03: Season 02/S02E01.mkv', 'ep: S05E04: Season 02/S02E02.mkv'], self::lines($decision));
    }

    public function testASeriesNoPlexLibraryHoldsGetsNone(): void
    {
        $this->plex->holds = false;
        self::assertSame(PlexmatchRefusal::NotInPlex, $this->decide()->refusal);

        $this->plex->holds = true;
        $this->exec('UPDATE mediaserver_titles SET matched_another_work = 1');
        self::assertSame(PlexmatchRefusal::NotInPlex, $this->decide()->refusal, 'An item that is another work is not the series.');
    }

    public function testALibraryThatReadsNfoFilesGetsNone(): void
    {
        $this->plex->readsNfo = true;

        self::assertSame(PlexmatchRefusal::ReadsNfo, $this->decide()->refusal);
    }

    public function testTheOrderInUseThatFitsNeedsNoFile(): void
    {
        $this->exec('UPDATE metadataprovider_episode_orders SET at_number = 4, at_another = 0');

        $decision = $this->decide();

        self::assertSame([PlexmatchRefusal::OrderFits, 'The Movie Database (Aired)'], [$decision->refusal, $decision->orderName]);
    }

    /**
     * EPISODE-MATCHING-WRONG-FILE-DIALOG: where the order Plex shows the series in has every file at
     * its own number and Plex still shows files of it as the wrong episode, Plex lists those episodes
     * at other numbers than TMDB does, so no order Plex lists places them right. The series then gets
     * lines for exactly those files, at the numbers Plex's own listing has their episodes at, as A
     * Million Little Things got none while Plex showed two of its files swapped.
     */
    public function testFilesPlexShowsWrongInAnOrderThatFitsGetLinesAtPlexsOwnNumbers(): void
    {
        $this->exec('UPDATE metadataprovider_episode_orders SET at_number = 4, at_another = 0');
        foreach ([201, 202] as $entry) {
            $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_id, shown_episode, created_at, updated_at) VALUES ({$entry}, 2, 'plex', 'e{$entry}', 'another', '" . self::NOW . "', '" . self::NOW . "')");
        }
        $this->shownWrongPlaces = ['Season 02/S02E01.mkv' => [2, 2], 'Season 02/S02E02.mkv' => [2, 1]];

        $decision = $this->decide();

        self::assertNull($decision->refusal);
        self::assertSame(['ep: S02E02: Season 02/S02E01.mkv', 'ep: S02E01: Season 02/S02E02.mkv'], self::lines($decision), 'Only the two files Plex shows wrong get a line.');
        self::assertSame(['tmdbAiring', 2], [$decision->order, $decision->plan?->right]);

        $this->shownWrongPlaces = [];
        self::assertSame(PlexmatchRefusal::NoLines, $this->decide()->refusal, 'Where Plex lists the episodes at no number Tabularr can tell, nothing is written.');

        $this->exec('DELETE FROM mediaserver_entries');
        self::assertSame(PlexmatchRefusal::OrderFits, $this->decide()->refusal, 'Plex shows every file right, so no file is needed.');
    }

    /** The task counts the files Plex shows wrong as the series' card does, so it never skips what the card offers it for. */
    public function testTheSecondOfTwoFilesPlexMergedCountsAsShownWrong(): void
    {
        $this->exec('UPDATE metadataprovider_episode_orders SET at_number = 4, at_another = 0');
        $this->exec("UPDATE metadataprovider_entry_matches SET proofs_json = '[\"Name\",\"Date\",\"Number\"]'");
        foreach ([101 => 41, 102 => 42, 201 => 43] as $entry => $tmdbId) {
            $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_id, volume_number, entry_number, guid, title, tmdb_id, created_at, updated_at) SELECT {$entry}, 2, 'plex', 'e{$entry}', v.number, e.number, 'plex://{$entry}', 'An episode', {$tmdbId}, '" . self::NOW . "', '" . self::NOW . "' FROM media_entries e JOIN media_volumes v ON v.id = e.media_volume_id WHERE e.id = {$entry}");
        }
        foreach ([101 => 'e101', 102 => 'e102', 201 => 'e201', 202 => 'e201'] as $file => $remoteId) {
            $this->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_id, remote_file_id, created_at, updated_at) VALUES ({$file}, 2, 'plex', '{$remoteId}', 'f{$file}', '" . self::NOW . "', '" . self::NOW . "')");
        }
        $this->shownWrongPlaces = ['Season 02/S02E02.mkv' => [2, 2]];

        $decision = $this->decide();

        self::assertNull($decision->refusal, 'The task writes what the card offers.');
        self::assertSame(['Season 02/S02E02.mkv'], array_map(static fn(PlexmatchLine $line): string => $line->path, $decision->plan->lines ?? []));
    }

    /**
     * Claims audit 2026-12-12, findings 1 and 10: where Plex shows no file wrong in an order that has
     * every file at its own number, the result says every file is at its own number only where a
     * match proves each file's episode, as the In Plex cell says All correct. A file Sure by its
     * number alone, or by that and a server's ID, is not known, and so is one with no match.
     */
    public function testEveryFileIsAtItsOwnNumberOnlyWhereAMatchProvesEachFilesEpisode(): void
    {
        $this->exec('UPDATE metadataprovider_episode_orders SET at_number = 4, at_another = 0');
        foreach ([101 => 41, 102 => 42, 201 => 43, 202 => 44] as $entry => $tmdbId) {
            $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_id, guid, tmdb_id, created_at, updated_at) VALUES ({$entry}, 2, 'plex', 'e{$entry}', 'plex://episode/{$entry}', {$tmdbId}, '" . self::NOW . "', '" . self::NOW . "')");
        }

        self::assertSame(PlexmatchRefusal::NotKnown, $this->decide()->refusal, 'The matches carry no proof.');

        $this->exec("UPDATE metadataprovider_entry_matches SET proofs_json = '[\"Server ID\",\"Number\"]'");
        self::assertSame(PlexmatchRefusal::NotKnown, $this->decide()->refusal, 'A server ID and the number are what Plex read itself.');

        $this->exec("UPDATE metadataprovider_entry_matches SET proofs_json = '[\"Name\",\"Number\"]' WHERE media_entry_id <> 202");
        self::assertSame(PlexmatchRefusal::NotKnown, $this->decide()->refusal, 'One file is still known by its number alone.');

        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'person', proofs_json = NULL WHERE media_entry_id = 202");
        self::assertSame(PlexmatchRefusal::OrderFits, $this->decide()->refusal, 'A name or a person proves each file.');

        $this->exec("UPDATE mediaserver_entries SET tmdb_id = NULL");
        self::assertSame(PlexmatchRefusal::NotKnown, $this->decide()->refusal, 'Plex holds no episode ID of the series, so it tells nothing of which episode it shows.');
    }

    /**
     * Every file is at its own number only where Plex shows each one by the ID a proved match names,
     * as the In Plex cell counts it: Plex that shows only TVDB's episode IDs, while only TMDB's
     * matches are proved, or another TMDB episode for one file, shows nothing Tabularr compared.
     */
    public function testEveryFileIsAtItsOwnNumberOnlyWherePlexShowsTheIdAProvedMatchNames(): void
    {
        $this->exec('UPDATE metadataprovider_episode_orders SET at_number = 4, at_another = 0');
        $this->exec("UPDATE metadataprovider_entry_matches SET proofs_json = '[\"Name\",\"Number\"]'");
        foreach ([101 => 41, 102 => 42, 201 => 43, 202 => 44] as $entry => $tmdbId) {
            $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_id, guid, tmdb_id, created_at, updated_at) VALUES ({$entry}, 2, 'plex', 'e{$entry}', 'plex://episode/{$entry}', {$tmdbId}, '" . self::NOW . "', '" . self::NOW . "')");
        }
        self::assertSame(PlexmatchRefusal::OrderFits, $this->decide()->refusal, 'The control: Plex shows each file by the TMDB ID its proved match names.');

        $this->exec('UPDATE mediaserver_entries SET tmdb_id = 9000 WHERE media_entry_id = 202');
        self::assertSame(PlexmatchRefusal::NotKnown, $this->decide()->refusal, 'Plex shows another TMDB episode for one file without a name that says which.');

        $this->exec('UPDATE mediaserver_entries SET tvdb_id = 7000 + media_entry_id, tmdb_id = NULL');
        self::assertSame(PlexmatchRefusal::NotKnown, $this->decide()->refusal, 'Plex shows only TVDB IDs, and no TVDB match is proved.');
    }

    public function testASeriesThatFitsAiredNeedsNoStoredOrder(): void
    {
        $this->exec('DELETE FROM metadataprovider_episode_orders');
        $this->exec(EpisodeMapRows::set(['episodes_fit' => 1]));

        self::assertSame(PlexmatchRefusal::OrderFits, $this->decide()->refusal);
    }

    /**
     * m507a item 6: where Plex lists another order that has every file at its own number, the
     * series was skipped with "Set that order on the series in Plex instead". It gets the hints of
     * the order Plex shows it in, as a series whose files fit no listed order does.
     */
    public function testAnotherListedOrderThatFitsLeavesTheHintsOfTheOrderPlexShows(): void
    {
        $this->order('alternate', 'g1', [[1, 1, '41'], [1, 2, '42'], [2, 1, '43'], [2, 2, '44']], 4, 0);
        $this->plex->orders[] = ['id' => 'tmdbGroup-g1', 'name' => 'The Movie Database (Seasons)', 'tmdb' => 'g1'];
        $decision = $this->decide();

        self::assertNull($decision->refusal);
        self::assertSame(['tmdbAiring', 'The Movie Database (Aired)'], [$decision->order, $decision->orderName]);
        self::assertSame(['ep: S01E03: Season 02/S02E01.mkv', 'ep: S01E04: Season 02/S02E02.mkv'], self::lines($decision));
    }

    /**
     * m507a item 6: TheTVDB's Aired order of a series that ended, which Plex lists, still names
     * Deprecated, and has every file at its number, kept the series from its hints. The series gets
     * the hints of the order Plex shows it in whether it ended or goes on.
     */
    public function testATheTvdbOrderPlexListsThatFitsLeavesTheHintsOfTheOrderPlexShows(): void
    {
        $this->plex->orders[] = ['id' => 'tvdbAiring', 'name' => 'Deprecated - TheTVDB (Aired)', 'tmdb' => ''];
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, episode_order, episodes_fetched_at, created_at, updated_at)
            VALUES (1, 4, 'thetvdb', '20', 'source_id', '" . self::NOW . "', 'aired', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec(EpisodeMapRows::set(['episodes_fit' => 1], 'media_title_id = 1 AND connection_id = 4'));
        self::assertNull($this->decide()->refusal, 'A series that goes on.');

        $this->exec("UPDATE media_title_details SET status = 'ended'");
        $decision = $this->decide();
        self::assertNull($decision->refusal, 'A series that ended.');
        self::assertSame('tmdbAiring', $decision->order);
    }

    public function testTheTvdbsOrderPlexShowsTheSeriesInFitsWhereItHasEveryFile(): void
    {
        $this->plex->order = 'tvdbAiring';
        $this->plex->orders[] = ['id' => 'tvdbAiring', 'name' => 'TheTVDB (Aired)', 'tmdb' => ''];
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, episode_order, episodes_fetched_at, created_at, updated_at)
            VALUES (1, 4, 'thetvdb', '20', 'source_id', '" . self::NOW . "', 'aired', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec(EpisodeMapRows::set(['episodes_fit' => 1], 'media_title_id = 1 AND connection_id = 4'));
        $this->exec("UPDATE media_title_details SET status = 'ended'");

        self::assertSame(PlexmatchRefusal::OrderFits, $this->decide()->refusal, 'Plex already shows every file right, so the series needs no file.');
    }

    public function testASeriesInTheTvdbsOrderGetsNone(): void
    {
        $this->plex->defaultOrder = 'aired';
        $this->plex->orders[] = ['id' => 'aired', 'name' => 'TheTVDB', 'tmdb' => ''];
        self::assertSame([PlexmatchRefusal::NotTmdbOrder, 'TheTVDB'], [$this->decide()->refusal, $this->decide()->orderName]);

        $this->plex->order = 'tmdbAiring';
        self::assertNull($this->decide()->refusal, 'The series\' own order stands over its library\'s.');
    }

    public function testTwoLibrariesInDifferentOrdersGetNone(): void
    {
        [$place] = self::assertSucceeded($this->places()->of(1))['places'];
        $other = new PlexmatchPlace($place->connection, $place->baseUrl, $place->reader, $place->library, new PlexmatchShow('901', '7', 'tmdbGroup-g1', []), 'tmdbGroup-g1', 'G', 'g1');

        self::assertSame(PlexmatchRefusal::OrdersDiffer, self::assertSucceeded($this->decider()->decide($this->series(), [$place, $other]))->refusal);
    }

    public function testAListedOrderThatWasNotCountedGivesNone(): void
    {
        $this->plex->orders[] = ['id' => 'tmdbGroup-g9', 'name' => 'The Movie Database (New)', 'tmdb' => 'g9'];
        self::assertSame(PlexmatchRefusal::OrdersUnread, $this->decide()->refusal);

        $this->plex->orders = [];
        $this->exec('UPDATE metadataprovider_episode_orders SET at_number = NULL');
        self::assertSame(PlexmatchRefusal::OrdersUnread, $this->decide()->refusal);
    }

    public function testASeriesWhoseFilesAllGetNoneIsSaid(): void
    {
        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'review'");

        $decision = $this->decide();

        self::assertSame([PlexmatchRefusal::NoLines, 4], [$decision->refusal, $decision->plan?->unsure]);
    }

    public function testNoServerIsAskedForAPlanInAnOrderKnownBefore(): void
    {
        $this->plex->answers = false;

        $decision = self::assertSucceeded($this->decider()->planFor($this->series(), 'tmdbAiring', 'aired'));

        self::assertSame(['ep: S01E03: Season 02/S02E01.mkv', 'ep: S01E04: Season 02/S02E02.mkv'], self::lines($decision));
        self::assertSame(PlexmatchRefusal::OrdersUnread, self::assertSucceeded($this->decider()->planFor($this->series(), 'tmdbGroup-x', 'x'))->refusal);
    }

    public function testAMovieIsNoSeries(): void
    {
        $this->exec("UPDATE media_titles SET kind = 'movie'");

        self::assertNull(self::assertSucceeded($this->decider()->seriesAt($this->folder)));
    }

    private function series(): PlexmatchSeries
    {
        $series = self::assertSucceeded($this->decider()->seriesAt($this->folder));
        self::assertInstanceOf(PlexmatchSeries::class, $series);

        return $series;
    }

    private function decide(): PlexmatchDecision
    {
        $places = self::assertSucceeded($this->places()->of(1))['places'];

        return self::assertSucceeded($this->decider()->decide($this->series(), $places));
    }

    /** @return list<string> */
    private static function lines(PlexmatchDecision $decision): array
    {
        return array_map(static fn(PlexmatchLine $line): string => $line->text(), $decision->plan->lines ?? []);
    }
}

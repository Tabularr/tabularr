<?php

declare(strict_types=1);

namespace Tests\Unit\Library\EpisodeGuard;

use App\Config\Config;
use App\Core\Database\TitleSearch;
use App\Core\Utils\RowCast;
use App\Library\EpisodeGuard\EpisodeGuard;
use App\Library\EpisodeGuard\ShownEpisodeKind;
use App\Library\EpisodeGuard\ShownEpisodeRepository;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\MediaServer\RenamedSeriesReadsFactory;

/**
 * The guard against the real schema: which rows it marks, when a mark goes, and what hiding and
 * announcing keep.
 *
 * Plex shows S01E01 right, S01E02 as another episode, and S01E03 with no match.
 */
final class EpisodeGuardTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-24 12:00:00';

    /** @var list<int> The servers a timed read can confirm a change on. */
    private array $confirming = [2];

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr'), (2, 'plex-2', 'Plex', 'plex'), (3, 'tmdb-3', 'TMDB', 'themoviedb')");
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Some Show', '/tv/Some Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (11, 1, 1, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, guid, tmdb_id, created_at, updated_at) VALUES (1, 2, 'plex', '7', '70', 'plex://show/1', 10, '" . self::NOW . "', '" . self::NOW . "')");
        foreach ([1 => ['The Amber Gate', '2024-01-01'], 2 => ['Salt and Copper', '2024-01-08'], 3 => ['A Quiet Harbor', '2024-01-15'], 4 => ['Landfall', '2024-01-22']] as $number => [$name, $date]) {
            $id = 100 + $number;
            $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$id}, 11, 1, {$number}, '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, title, release_date, created_at, updated_at) VALUES ({$id}, 1, 'sonarr', '{$name}', '{$date}', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, air_date, fetched_at, created_at, updated_at)
                VALUES (1, 3, 'themoviedb', 1, {$number}, '{$number}', '{$name}', '{$date}', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, joined, proofs_json, created_at, updated_at) VALUES ({$id}, 'themoviedb', 'sure', '{$number}', 1, '[\"Name\",\"Date\"]', '" . self::NOW . "', '" . self::NOW . "')");
        }
        $this->server(101, "'plex://episode/1'", 'The Amber Gate', "'2024-01-01'", '1');
        $this->server(102, "'plex://episode/4'", 'Landfall', "'2024-01-22'", '4');
        $this->server(103, "'local://9'", 'Episode 3', 'NULL', 'NULL');
    }

    public function testAnotherEpisodeAndNoMatchAreMarkedOnceAndTheRightOneIsNot(): void
    {
        self::assertSame(2, $this->check());
        self::assertSame(0, $this->check(), 'A mark that stands is not written again.');
        self::assertSame([101 => null, 102 => 'another', 103 => 'unmatched'], $this->marks());
        self::assertSame(['another' => 1, 'unmatched' => 1], $this->repository()->counts()->getValue());

        $row = $this->repository()->page([ShownEpisodeKind::Another], -1, 0)->getValue()[0];
        self::assertSame(['Some Show', 'S01E02', 'Salt and Copper', 'Landfall', 'Plex'], [$row->title, $row->numberLabel(), $row->holds, $row->shows, $row->connectionName]);
    }

    /**
     * A file Sonarr numbers as S01E01 whose own name names "Landfall" holds Landfall, so Plex,
     * which shows it as Sonarr's "The Amber Gate", shows it wrong once the match says Sonarr
     * differs, and Sonarr's name and date no longer count as the file's.
     */
    public function testAServerThatShowsSonarrsEpisodeShowsItWrongWhereTheFilesNameNamesAnother(): void
    {
        $this->exec("UPDATE metadataprovider_entry_matches SET provider_id = '4' WHERE media_entry_id = 101");
        self::assertSame(2, $this->check());
        self::assertNull($this->marks()[101], 'Sonarr\'s name is the one Plex shows.');

        $this->exec("UPDATE metadataprovider_entry_matches SET proofs_json = '[\"Sonarr Differs\"]' WHERE media_entry_id = 101");
        self::assertSame(1, $this->check());
        self::assertSame([101 => 'another', 102 => 'another', 103 => 'unmatched'], $this->marks());
    }

    /**
     * On Disk names the episode Tabularr matched the file to, which for a special, or a file whose
     * own name names another episode than Sonarr's at its number, is not the episode at its number:
     * a row that named Sonarr's episode there would say the file holds what the server shows.
     */
    public function testOnDiskNamesTheMatchedEpisodeAndNotTheOneAtTheFilesNumber(): void
    {
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (10, 1, 0, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec('UPDATE media_entries SET media_volume_id = 10 WHERE id = 102');
        $this->exec("UPDATE mediamanager_entries SET title = 'Harbor Lights' WHERE media_entry_id = 102");
        $this->exec("UPDATE metadataprovider_entry_matches SET provider_id = '4', proofs_json = '[\"Sonarr Differs\"]' WHERE media_entry_id = 101");
        $this->exec("UPDATE mediaserver_entries SET title = 'The Amber Gate', originally_available_at = '2024-01-01', tmdb_id = 1 WHERE media_entry_id = 101");

        $this->check(specials: true);

        $holds = array_column(array_map(static fn($row): array => [$row->numberLabel(), $row->holds], $this->repository()->page([ShownEpisodeKind::Another], -1, 0)->getValue()), 1, 0);
        self::assertSame(['S00E02' => 'Salt and Copper', 'S01E01' => 'Landfall'], $holds);
    }

    public function testAMarkGoesWhenTheServerAgrees(): void
    {
        $this->check();
        $this->exec("UPDATE mediaserver_entries SET title = 'Salt and Copper', originally_available_at = '2024-01-08', tmdb_id = 2 WHERE media_entry_id = 102");

        self::assertSame(1, $this->check());
        self::assertSame([101 => null, 102 => null, 103 => 'unmatched'], $this->marks());
    }

    public function testAMarkGoesWhenTheEpisodeBecomesASpecialOrTheItemAnotherWork(): void
    {
        $this->check();
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (10, 1, 0, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec('UPDATE media_entries SET media_volume_id = 10 WHERE id = 102');
        self::assertSame(1, $this->check());
        self::assertNull($this->marks()[102]);

        $this->exec('UPDATE mediaserver_titles SET matched_another_work = 1');
        self::assertSame(1, $this->check());
        self::assertNull($this->marks()[103]);
    }

    /**
     * EPISODE-MATCHING-DIALOG-ROWS 1: while Mark Specials Shown Wrong is on, a special whose match is
     * sure is judged as a regular episode is, so Plex, which shows the special "Salt and Copper" as
     * "Landfall", shows it wrong, lists it, and counts it apart on the card. While it is off a special
     * is never marked, and a mark set while it was on goes.
     */
    public function testASureSpecialAServerShowsAsAnotherIsMarkedOnlyWhileSpecialsAreJudged(): void
    {
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (10, 1, 0, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec('UPDATE media_entries SET media_volume_id = 10 WHERE id = 102');

        $this->check();
        self::assertNull($this->marks()[102], 'Off judges no special.');

        self::assertSame(1, $this->check(specials: true));
        self::assertSame([101 => null, 102 => 'another', 103 => 'unmatched'], $this->marks());
        self::assertSame(['Salt and Copper', 'Landfall'], array_map(static fn($row): array => [$row->holds, $row->shows], $this->repository()->page([ShownEpisodeKind::Another], -1, 0)->getValue())[0]);
        $this->putEveryEpisodeOnDisk();
        self::assertSame(1, $this->repository()->seriesOnServers([1])->getValue()[1][0]['specials']);
        self::assertSame(2, $this->repository()->assignEvents(ShownEpisodeKind::cases(), '9999-12-31 00:00:00', static fn(): string => 'event-1')->getValue(), 'The special and the regular episode get an event.');
        self::assertSame([['eventId' => 'event-1', 'another' => 1, 'unmatched' => 1]], array_map(static fn(array $one): array => array_intersect_key($one, array_flip(['eventId', 'another', 'unmatched'])), $this->repository()->unannounced(ShownEpisodeKind::cases())->getValue()), 'The event counts the special among the files shown as another episode.');

        self::assertSame(1, $this->check());
        self::assertNull($this->marks()[102], 'Turning it off takes the mark off at the next check.');
    }

    /**
     * A special is judged only on a match Tabularr is sure of, so a special that waits for review
     * while its own name names an episode is not, and a special a server matched to nothing is never
     * unmatched, because which special the server shows is not known.
     */
    public function testASpecialIsJudgedOnlyOnASureMatchAndIsNeverUnmatched(): void
    {
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (10, 1, 0, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec('UPDATE media_entries SET media_volume_id = 10 WHERE id IN (102, 103)');
        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'review', joined = 0, proofs_json = '[\"Name\"]' WHERE media_entry_id = 102");

        self::assertSame(0, $this->check(specials: true));
        self::assertSame([101 => null, 102 => null, 103 => null], $this->marks());
    }

    /** The series a change of the setting judges again are those that hold a special a media server shows. */
    public function testTheSeriesJudgedAgainAreThoseWithASpecialOnAServer(): void
    {
        self::assertSame([], $this->repository()->seriesWithSpecialsShown()->getValue());

        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (10, 1, 0, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec('UPDATE media_entries SET media_volume_id = 10 WHERE id = 104');
        self::assertSame([], $this->repository()->seriesWithSpecialsShown()->getValue(), 'No server shows S00E04.');

        $this->exec('UPDATE media_entries SET media_volume_id = 10 WHERE id = 102');
        self::assertSame([1], $this->repository()->seriesWithSpecialsShown()->getValue());
    }

    public function testAShowHeldTwiceInOneLibraryIsJudgedByBothItems(): void
    {
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, guid, created_at, updated_at) VALUES (1, 2, 'plex', '7', '71', 'local://5', '" . self::NOW . "', '" . self::NOW . "')");
        $this->check();

        self::assertNull($this->marks()[103], 'Which of the two items the file is under is not known.');
    }

    public function testAMarkAnotherMergeChangedSinceItWasReadIsLeft(): void
    {
        $this->check();

        self::assertSame(0, $this->repository()->mark([1 => ['from' => ShownEpisodeKind::Unmatched, 'to' => ShownEpisodeKind::Another]])->getValue());
        self::assertSame([101 => null, 102 => 'another', 103 => 'unmatched'], $this->marks());
    }

    public function testAFileNoMapIsSureOfIsNotMarked(): void
    {
        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'review', proofs_json = '[\"Number\"]'");

        self::assertSame(0, $this->check());
    }

    /**
     * Two copies of "Salt and Copper" both name that episode, so neither match is sure and neither
     * joins the merge. Plex, which shows the copy as "Landfall", still shows it wrong, because the
     * file's own name names the episode it holds. A name that something refutes judges nothing.
     */
    public function testAFileWhoseNameNamesAnEpisodeAnotherFileHoldsIsJudgedByThatEpisode(): void
    {
        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'review', joined = 0, proofs_json = '[\"Name\"]'");
        self::assertSame(2, $this->check());
        self::assertSame([101 => null, 102 => 'another', 103 => 'unmatched'], $this->marks());

        $this->exec("UPDATE metadataprovider_entry_matches SET proofs_json = '[\"Name\",\"Conflict\"]' WHERE media_entry_id = 102");
        self::assertSame(1, $this->check());
        self::assertNull($this->marks()[102]);

        $this->exec("UPDATE metadataprovider_entry_matches SET proofs_json = '[\"Similar Name\"]' WHERE media_entry_id = 102");
        self::assertSame(0, $this->check(), 'A name that is only alike does not say which episode a file waiting for review holds.');
    }

    public function testAnItemThatMatchedAnotherWorkOrAnUnmatchedShowIsNotMarked(): void
    {
        $this->exec('UPDATE mediaserver_titles SET matched_another_work = 1');
        self::assertSame(0, $this->check());

        $this->exec("UPDATE mediaserver_titles SET matched_another_work = 0, guid = 'local://1', tmdb_id = NULL");
        $this->check();
        self::assertNull($this->marks()[103], 'A library of personal files matches no episode.');
    }

    public function testARowOfBeforeTheServersIdsWereKeptIsNoUnmatchedFile(): void
    {
        $this->exec("UPDATE mediaserver_entries SET guid = 'plex://episode/3', title = 'Episode 3', tmdb_id = NULL");
        self::assertSame(0, $this->check());

        $this->exec('UPDATE mediaserver_entries SET guid = NULL');
        self::assertSame(0, $this->check(), 'The server gives no id to any episode, so one with none says nothing.');

        $this->exec('UPDATE mediaserver_entries SET tmdb_id = 1 WHERE media_entry_id = 101');
        $this->check();
        self::assertSame('unmatched', $this->marks()[103]);
    }

    public function testAHiddenFileIsLeftOutUntilTheMarkChangesAndAnAnnouncedOneIsNotNamedAgain(): void
    {
        $this->check();
        $repository = $this->repository();
        $kinds = ShownEpisodeKind::cases();
        $id = static fn(string $id): \Closure => static fn(): string => $id;
        self::assertSame(0, $repository->assignEvents($kinds, '2020-01-01 00:00:00', $id('A'))->getValue(), 'A file marked since waits.');
        $later = '2199-01-01 00:00:00';
        self::assertSame([], $repository->unannounced($kinds)->getValue(), 'No event names them.');
        self::assertSame(2, $repository->assignEvents($kinds, $later, $id('A'))->getValue());
        self::assertSame(0, $repository->assignEvents($kinds, $later, $id('B'))->getValue(), 'Another process gave them an event.');
        self::assertSame([['eventId' => 'A', 'server' => 'Plex', 'another' => 1, 'unmatched' => 1, 'titles' => 1]], $repository->unannounced($kinds)->getValue(), 'A process that ended raises the same event.');
        self::assertCount(2, $repository->page($kinds, -1, 0, eventId: 'A')->getValue());
        self::assertSame(2, $repository->announced([ShownEpisodeKind::Another], 'A')->getValue());
        self::assertSame(0, $repository->announced([ShownEpisodeKind::Another], 'A')->getValue(), 'Another process named it.');
        self::assertSame([], $repository->unannounced($kinds)->getValue());
        self::assertSame(1, $repository->assignEvents($kinds, $later, $id('B'))->getValue(), 'The kind that was off is for a later event.');
        self::assertSame([['eventId' => 'B', 'server' => 'Plex', 'another' => 0, 'unmatched' => 1, 'titles' => 1]], $repository->unannounced($kinds)->getValue());

        self::assertSame(0, $repository->hide([], null, 1)->getValue(), 'A kind that is off is not hidden.');
        self::assertSame(2, $repository->hide($kinds, null, 1)->getValue());
        self::assertSame([], $repository->counts()->getValue());

        $this->exec("UPDATE mediaserver_entries SET guid = 'plex://episode/1', title = 'The Amber Gate', originally_available_at = '2024-01-01', tmdb_id = 1 WHERE media_entry_id = 103");
        $this->check();
        self::assertSame(['another' => 1], $repository->counts()->getValue(), 'It shows something else now.');
        self::assertSame([], $repository->unannounced($kinds)->getValue(), 'What it showed before is in no event any longer.');
        self::assertSame(1, $repository->assignEvents($kinds, $later, $id('C'))->getValue());
    }

    /**
     * Hidden on Metadata Matches lists the files a person hid, which no other view lists, with the
     * name of the file each media server row plays, and Unhide lists a file under its kind again.
     */
    public function testAHiddenFileIsListedUnderHiddenWithItsNameUntilItIsUnhidden(): void
    {
        $this->check();
        $repository = $this->repository();
        $kinds = ShownEpisodeKind::cases();
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (503, 1, 'media', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (603, 503, '/tv/Some Show/Season 01/Some Show - S01E03 - A Quiet Harbor [WEBDL-1080p].mkv', 'Some Show - S01E03 - A Quiet Harbor [WEBDL-1080p].mkv', 'mkv', 1, 1, '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_id, remote_file_id, created_at, updated_at) VALUES (603, 2, 'plex', '103', '9003', '" . self::NOW . "', '" . self::NOW . "')");
        $rowId = RowCast::int($this->rows('SELECT id FROM mediaserver_entries WHERE media_entry_id = 103')[0]['id'] ?? null);

        self::assertCount(0, $repository->page($kinds, -1, 0, hidden: true)->getValue(), 'Nothing is hidden yet.');
        self::assertSame(1, $repository->hide($kinds, $rowId, null)->getValue());

        self::assertSame(['another' => 1], $repository->counts()->getValue());
        self::assertSame(['unmatched' => 1], $repository->counts(hidden: true)->getValue());
        $hidden = $repository->page($kinds, -1, 0, hidden: true)->getValue();
        self::assertCount(1, $hidden);
        self::assertSame([$rowId, 'S01E03', 'Some Show - S01E03 - A Quiet Harbor [WEBDL-1080p].mkv'], [$hidden[0]->rowId, $hidden[0]->numberLabel(), $hidden[0]->fileName]);
        self::assertSame('', $repository->page([ShownEpisodeKind::Another], -1, 0)->getValue()[0]->fileName, 'A row no file of the server names has no file name.');
        self::assertSame([], $repository->page([ShownEpisodeKind::Another], -1, 0, hidden: true)->getValue(), 'A kind that is off is not listed.');
        self::assertSame([], $repository->counts(search: self::search('Other'), hidden: true)->getValue(), 'A search keeps the files of the series that hold its text.');

        self::assertSame(1, $repository->unhide($rowId)->getValue());
        self::assertSame(0, $repository->unhide($rowId)->getValue(), 'A file that is not hidden is left.');
        self::assertSame([], $repository->counts(hidden: true)->getValue());
        self::assertSame(['another' => 1, 'unmatched' => 1], $repository->counts()->getValue(), 'It is listed under its kind again.');
    }

    /** A server that is off, gone, or turned on and not read since is in no count, and its marks stand. */
    public function testAServerThatIsOffCountsNowhereAndKeepsItsMarks(): void
    {
        $this->check();
        $repository = $this->repository();
        $kinds = ShownEpisodeKind::cases();
        $later = '2199-01-01 00:00:00';
        self::assertSame(2, $repository->assignEvents($kinds, $later, static fn(): string => 'A')->getValue());
        self::assertSame(2, $repository->announced($kinds, 'A')->getValue());
        $marks = $this->rows('SELECT media_entry_id, shown_episode, shown_episode_since, shown_episode_notified_at FROM mediaserver_entries ORDER BY media_entry_id');

        foreach (['enabled = 0', "enabled = 1, deleted_at = '2026-11-24 12:00:00'", "deleted_at = NULL, episodes_unread_since = '2026-11-24 13:00:00'"] as $state) {
            $this->exec('UPDATE connections SET ' . $state . ' WHERE id = 2');
            self::assertSame([], $repository->counts()->getValue(), $state);
            self::assertSame([], $repository->counts(1)->getValue(), $state);
            self::assertSame([], $repository->page($kinds, -1, 0)->getValue(), $state);
            self::assertSame([], $repository->unannounced($kinds)->getValue(), $state);
            self::assertSame(0, $repository->hide($kinds, null, 1)->getValue(), $state);
            $this->exec("UPDATE mediaserver_entries SET title = 'A Quiet Harbor', tmdb_id = 3 WHERE media_entry_id = 103");
            self::assertSame(0, $this->check(), 'What it showed before it was off is not judged: ' . $state);
            $this->exec("UPDATE mediaserver_entries SET title = 'Episode 3', tmdb_id = NULL WHERE media_entry_id = 103");
        }
        self::assertSame($marks, $this->rows('SELECT media_entry_id, shown_episode, shown_episode_since, shown_episode_notified_at FROM mediaserver_entries ORDER BY media_entry_id'));
        $this->exec('UPDATE mediaserver_entries SET shown_episode_notified_at = NULL');
        self::assertSame(0, $repository->assignEvents($kinds, $later, static fn(): string => 'B')->getValue(), 'Nothing of it is for an event.');
    }

    /**
     * The overview of Metadata Matches names each media server that is judged with the episodes of
     * series it shows, from its own count of each series' episodes, and the files it shows wrong
     * of the kinds given, a hidden file counted, because Hide chooses only what the lists name, and
     * a movie library left out.
     */
    public function testEachServerCountsTheEpisodesItShowsAndTheFilesItShowsWrong(): void
    {
        $this->check();
        $now = self::NOW;
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (5, 'jellyfin-5', 'Jellyfin', 'jellyfin'), (6, 'emby-6', 'Emby', 'emby')");
        $this->exec("UPDATE mediaserver_titles SET library_type = 'series', leaf_count = 4 WHERE connection_id = 2");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, leaf_count, created_at, updated_at) VALUES
            (1, 5, 'jellyfin', 'tv', 'j1', 'series', 3, '{$now}', '{$now}'),
            (1, 5, 'jellyfin', 'films', 'j2', 'movie', 1, '{$now}', '{$now}'),
            (1, 6, 'emby', 'tv', 'e1', 'series', 9, '{$now}', '{$now}')");
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 6');
        $repository = $this->repository();

        self::assertSame([
            ['connectionId' => 5, 'name' => 'Jellyfin', 'shown' => 3, 'wrong' => 0],
            ['connectionId' => 2, 'name' => 'Plex', 'shown' => 4, 'wrong' => 2],
        ], $repository->servers(ShownEpisodeKind::cases())->getValue(), 'Emby is off, so it counts nowhere.');
        self::assertSame(1, $repository->servers([ShownEpisodeKind::Another])->getValue()[1]['wrong']);

        self::assertSame(1, $repository->hide([ShownEpisodeKind::Unmatched], null, 1)->getValue());
        self::assertSame(2, $repository->servers(ShownEpisodeKind::cases())->getValue()[1]['wrong'], 'A file a person hid is still one the server shows wrong (review 542, F8).');
    }

    /**
     * Each server that shows a series counts its files of that series and the ones it shows wrong
     * by kind, for a card's season table: every kind, whatever Settings turns on, a file a person
     * hid as what the server shows, because Settings and Hide choose only what the lists and the
     * notifications name, an episode a server holds in two libraries once, and a server that is off
     * nowhere.
     */
    public function testEachServerOfASeriesCountsItsFilesAndTheOnesItShowsWrong(): void
    {
        $this->check();
        $now = self::NOW;
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (5, 'jellyfin-5', 'Jellyfin', 'jellyfin'), (6, 'emby-6', 'Emby', 'emby')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) VALUES (1, 5, 'jellyfin', 'tv', 'j1', '{$now}', '{$now}')");
        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, guid, title, tmdb_id, volume_number, entry_number, shown_episode, created_at, updated_at) VALUES
            (101, 5, 'jellyfin', 'tv', 'j101', NULL, 'The Amber Gate', NULL, 1, 1, NULL, '{$now}', '{$now}'),
            (102, 5, 'jellyfin', 'tv', 'j102', NULL, 'Landfall', 4, 1, 2, 'another', '{$now}', '{$now}'),
            (101, 6, 'emby', 'tv', 'e101', NULL, 'The Amber Gate', NULL, 1, 1, NULL, '{$now}', '{$now}'),
            (102, 2, 'plex', '8', 'p102', 'plex://episode/4', 'Landfall', 4, 1, 4, 'another', '{$now}', '{$now}')");
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 6');
        $repository = $this->repository();

        $this->putEveryEpisodeOnDisk();
        self::assertSame([1 => [
            ['connectionId' => 5, 'key' => 'jellyfin-5', 'name' => 'Jellyfin', 'service' => 'jellyfin', 'files' => 2, 'another' => 1, 'unmatched' => 0, 'specials' => 0, 'unknown' => 1, 'notHeld' => 2],
            ['connectionId' => 2, 'key' => 'plex-2', 'name' => 'Plex', 'service' => 'plex', 'files' => 3, 'another' => 1, 'unmatched' => 1, 'specials' => 0, 'unknown' => 0, 'notHeld' => 1],
        ]], $repository->seriesOnServers([1, 2])->getValue(), 'Emby is off, series 2 no server holds, and Jellyfin gives the file it does not show wrong no ID, so that one is not known.');
        self::assertSame(1, $repository->hide([ShownEpisodeKind::Unmatched], null, 1)->getValue());
        self::assertSame(['files' => 3, 'another' => 1, 'unmatched' => 1], array_intersect_key(
            $repository->seriesOnServers([1])->getValue()[1][1],
            ['files' => 0, 'another' => 0, 'unmatched' => 0],
        ), 'A hidden file is still shown wrong by the server, so it is still counted wrong.');
        self::assertSame([], $repository->seriesOnServers([])->getValue());
    }

    /**
     * 519 13: a server that shows each file of a series by its file name, with no episode ID for
     * any file of the series, tells nothing of which episode it shows, so every file it shows is one
     * Tabularr cannot tell, and its cell never says All correct. Emby, Jellyfin, and Plex are counted
     * alike. A server that holds an ID for one file of the series is judged by the wrong episode
     * guard, which marks its files with no ID as shown with no episode, and its one ID names no
     * episode a proved match names, so that file is not known.
     */
    public function testAServerThatShowsEveryFileByItsNameAloneCountsThemNotKnown(): void
    {
        $now = self::NOW;
        $this->exec('DELETE FROM mediaserver_entries');
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (5, 'jellyfin-5', 'Jellyfin', 'jellyfin'), (6, 'emby-6', 'Emby', 'emby')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, tvdb_id, created_at, updated_at) VALUES
            (1, 5, 'jellyfin', 'tv', 'j1', 20, '{$now}', '{$now}'), (1, 6, 'emby', 'tv', 'e1', 20, '{$now}', '{$now}')");
        foreach ([101, 102, 103] as $entryId) {
            $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, guid, title, created_at, updated_at) VALUES
                ({$entryId}, 6, 'emby', 'tv', 'e{$entryId}', '323168-{$entryId}', 'Some Show - S01E0" . ($entryId - 100) . "', '{$now}', '{$now}'),
                ({$entryId}, 2, 'plex', '7', 'p{$entryId}', 'com.plexapp.agents.none://{$entryId}', 'Episode " . ($entryId - 100) . "', '{$now}', '{$now}'),
                ({$entryId}, 5, 'jellyfin', 'tv', 'j{$entryId}', NULL, 'Episode " . ($entryId - 100) . "', '{$now}', '{$now}')");
        }
        $this->exec("UPDATE mediaserver_entries SET tvdb_id = 7 WHERE remote_id = 'j101'");
        $this->check();

        $this->putEveryEpisodeOnDisk();
        $servers = array_column($this->repository()->seriesOnServers([1])->getValue()[1], null, 'name');

        self::assertSame(['Emby' => 3, 'Jellyfin' => 1, 'Plex' => 3], array_map(static fn(array $server): int => $server['unknown'], $servers));
        self::assertSame([], $this->rows('SELECT id FROM mediaserver_entries WHERE shown_episode IS NOT NULL AND connection_id IN (2, 6)'), 'The guard still marks none of the files shown by name alone.');
    }

    /**
     * COMPARE-EPISODES-EVERY-SERVER-AND-ROWS 3: a server is counted for a series only where it holds
     * that series, in a series row of its own that matched no other work, because the season table's
     * column and Compare Episodes' panel of a server read that row, and the card must not name a
     * server neither of them has. A server that matched the series to another work, or that holds
     * episodes of it under no series row, is not counted, however it shows those files.
     */
    public function testOnlyAServerThatHoldsTheSeriesItselfIsCounted(): void
    {
        $this->check();
        $now = self::NOW;
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (5, 'jellyfin-5', 'Jellyfin', 'jellyfin'), (6, 'emby-6', 'Emby', 'emby')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, matched_another_work, created_at, updated_at) VALUES (1, 5, 'jellyfin', 'tv', 'j1', 1, '{$now}', '{$now}')");
        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, shown_episode, created_at, updated_at) VALUES
            (101, 5, 'jellyfin', 'tv', 'j101', 'another', '{$now}', '{$now}'),
            (102, 6, 'emby', 'tv', 'e102', 'another', '{$now}', '{$now}')");

        self::assertSame(['Plex'], array_column($this->repository()->seriesOnServers([1])->getValue()[1] ?? [], 'name'));
    }

    /**
     * A special a server holds is left out of its files, because the season table of Episode
     * Matching counts the files on disk without the specials, and a server's panel names the same
     * count.
     */
    public function testAServerOfASeriesLeavesItsSpecialsOutOfItsFiles(): void
    {
        $this->check();
        $now = self::NOW;
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (10, 1, 0, '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (105, 10, 1, 1, '{$now}', '{$now}')");
        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) VALUES (105, 2, 'plex', '8', 'p105', '{$now}', '{$now}')");

        $this->putEveryEpisodeOnDisk();
        self::assertSame(3, $this->repository()->seriesOnServers([1])->getValue()[1][0]['files']);
    }

    /**
     * EPISODE-MATCHING-DIALOG-ROWS 6: the specials a server shows as the wrong episode are counted
     * apart from its files, so a card can say that no order puts them right, and a server whose only wrong
     * files are specials still names the series. A hidden one still counts, because the server
     * still shows it wrong, and Hide chooses only what the lists and the notifications name.
     */
    public function testAServerCountsTheSpecialsItShowsWrongApart(): void
    {
        $this->check();
        $now = self::NOW;
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (5, 'jellyfin-5', 'Jellyfin', 'jellyfin')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) VALUES (1, 5, 'jellyfin', 'tv', 'j1', '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (10, 1, 0, '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (105, 10, 1, 1, '{$now}', '{$now}'), (106, 10, 1, 2, '{$now}', '{$now}')");
        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, shown_episode, created_at, updated_at) VALUES
            (105, 2, 'plex', '8', 'p105', 'another', '{$now}', '{$now}'),
            (106, 2, 'plex', '8', 'p106', 'another', '{$now}', '{$now}'),
            (105, 5, 'jellyfin', 'tv', 'j105', 'another', '{$now}', '{$now}')");
        $this->putEveryEpisodeOnDisk();
        $servers = $this->repository()->seriesOnServers([1])->getValue()[1];

        self::assertSame(['Jellyfin' => [0, 0, 1], 'Plex' => [3, 1, 2]], array_column(array_map(static fn(array $one): array => [$one['name'], [$one['files'], $one['another'], $one['specials']]], $servers), 1, 0));
        $this->exec("UPDATE mediaserver_entries SET shown_episode_hidden_at = '{$now}' WHERE remote_id = 'p106'");
        self::assertSame(2, $this->repository()->seriesOnServers([1])->getValue()[1][1]['specials']);
    }

    /**
     * A server that holds only the specials of a series, and shows none of them wrong, still names
     * the series with no file counted, because Tabularr read it, so the card says what it shows
     * rather than Not read yet.
     */
    public function testAServerThatHoldsOnlySpecialsShownRightNamesTheSeries(): void
    {
        $this->check();
        $now = self::NOW;
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (5, 'jellyfin-5', 'Jellyfin', 'jellyfin')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) VALUES (1, 5, 'jellyfin', 'tv', 'j1', '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (10, 1, 0, '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (105, 10, 1, 1, '{$now}', '{$now}')");
        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) VALUES (105, 5, 'jellyfin', 'tv', 'j105', '{$now}', '{$now}')");
        $servers = $this->repository()->seriesOnServers([1])->getValue()[1];

        self::assertSame([0, 0, 0, 0], array_values(array_intersect_key($servers[0], array_flip(['files', 'another', 'unmatched', 'specials']))));
        self::assertSame('Jellyfin', $servers[0]['name']);
    }

    /** A search keeps and counts the files of the series whose name, year, or folder name holds its text. */
    public function testASearchKeepsTheFilesOfTheSeriesThatHoldItsText(): void
    {
        $this->check();
        $this->exec("UPDATE media_titles SET release_year = 2019 WHERE id = 1");
        $repository = $this->repository();
        $kinds = ShownEpisodeKind::cases();
        $search = self::search(...);

        foreach (['some', 'SHOW', '2019', 'some show'] as $text) {
            self::assertCount(2, $repository->page($kinds, -1, 0, search: $search($text))->getValue(), $text);
            self::assertSame(['another' => 1, 'unmatched' => 1], $repository->counts(search: $search($text))->getValue(), $text);
            self::assertSame(['another' => 1, 'unmatched' => 1], $repository->counts(1, $search($text))->getValue(), $text . ', of the one series');
        }
        foreach (['tv', 'landfall', '%', 'other show'] as $text) {
            self::assertSame([], $repository->page($kinds, -1, 0, search: $search($text))->getValue(), $text . ': the episode, the server path, and a wildcard are not the series.');
            self::assertSame([], $repository->counts(search: $search($text))->getValue(), $text);
        }
    }

    private static function search(string $text): TitleSearch
    {
        $search = TitleSearch::of($text);
        self::assertNotNull($search);

        return $search;
    }

    private function server(int $entryId, string $guid, string $title, string $date, string $tmdbId): void
    {
        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, guid, title, originally_available_at, tmdb_id, created_at, updated_at)
            VALUES ({$entryId}, 2, 'plex', '7', '{$entryId}', {$guid}, '{$title}', {$date}, {$tmdbId}, '" . self::NOW . "', '" . self::NOW . "')");
    }

    /**
     * EPISODE-MATCHING-CARD-FOLLOWS-A-RENAME, 2026-12-22: a merge between a rename and the next read
     * of Plex judged the new episodes by what Plex showed of the old names, so the series moved to
     * Wrong Order for minutes. While a read of the renamed file is owed the marks stay as they were
     * before the rename, one set since goes, and the end of the reads judges the series.
     */
    public function testARenamedFileAwaitedOnTheServerMovesNoMarkUntilTheReadsEnd(): void
    {
        self::assertSame(2, $this->check());
        $this->exec("UPDATE mediaserver_entries SET shown_episode_since = '2026-11-24 11:00:00' WHERE media_entry_id = 102");
        $this->exec("UPDATE mediaserver_entries SET shown_episode_since = '2026-11-24 12:00:05' WHERE media_entry_id = 103");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (101, 1, 'media', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at, deleted_reason) VALUES (7, 101, '/tv/old.mkv', 'old.mkv', 'mkv', 1, 1, '2026-11-01 00:00:00', '" . self::NOW . "', 'renamed')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (8, 101, '/tv/new.mkv', 'new.mkv', 'mkv', 1, 1, '" . self::NOW . "')");
        $this->exec("INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, attempts, due_at, written_at, written_seq) VALUES ('media-server-read', '2', 8, '/tv/Some Show', '{\"app_change\":1,\"remote_library_id\":null}', 0, '2026-11-24 12:01:00', '" . self::NOW . "', 1)");
        // The rename put the file on the episode Plex shows wrong by its old name.
        $this->exec("UPDATE mediaserver_entries SET guid = 'plex://episode/4', title = 'Landfall', originally_available_at = '2024-01-22', tmdb_id = 4 WHERE media_entry_id = 101");

        self::assertSame(1, $this->check());
        self::assertSame([101 => null, 102 => 'another', 103 => null], $this->marks(), 'The new file is not marked, the mark from before the rename stays, and the one set since goes.');

        // MEDIA-SERVER-MATCHING-KEEPS-ITS-MARKS-WHILE-A-SERVER-IS-OFF: neither a read the server did not answer nor the end of the wait moves a mark.
        $this->exec("UPDATE scan_owed_work_items SET detail = json_set(detail, '$.unanswered', 1)");
        self::assertSame(0, $this->check(), 'The server gave no answer.');
        $this->exec("UPDATE scan_owed_work_items SET reason = 'media-server-unanswered', due_at = NULL");
        self::assertSame(0, $this->check(), 'Tabularr stopped asking it.');
        $this->exec("UPDATE mediaserver_entries SET shown_episode = 'unmatched', shown_episode_since = '2026-11-24 12:00:05' WHERE media_entry_id = 103");
        self::assertSame(1, $this->check());
        self::assertSame([101 => null, 102 => 'another', 103 => null], $this->marks(), 'A mark set since the rename from the old read goes.');

        // The person turned the server's library scans off after the rename and it does not watch its folders, so no
        // read is planned for it and its cell counts, and the list and the notifications follow the cell.
        $this->confirming = [];
        self::assertSame(2, $this->check(), 'A server Tabularr waits for no more is judged by what it showed last.');
        self::assertSame([101 => 'another', 102 => 'another', 103 => 'unmatched'], $this->marks());
        $this->confirming = [2];
        $this->exec("UPDATE mediaserver_entries SET shown_episode = NULL, shown_episode_since = NULL WHERE media_entry_id IN (101, 103)");
        self::assertSame(0, $this->check(), 'It is awaited again.');

        $this->exec('DELETE FROM scan_owed_work_items');
        self::assertSame(2, $this->check(), 'Once no read is owed, a file Plex still shows wrong is said to be wrong.');
        self::assertSame([101 => 'another', 102 => 'another', 103 => 'unmatched'], $this->marks());
    }

    /** Gives each episode of the library that has none a file on disk. */
    private function putEveryEpisodeOnDisk(): void
    {
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) SELECT id, media_title_id, 'media', '" . self::NOW . "', '" . self::NOW . "' FROM media_entries WHERE id NOT IN (SELECT media_entry_id FROM media_entry_items)");
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) SELECT id, id, media_title_id, 1, '" . self::NOW . "' FROM media_entries WHERE id NOT IN (SELECT media_entry_id FROM media_entry_items)");
        $this->exec("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            SELECT id, '/tv/' || id || '.mkv', id || '.mkv', 'mkv', 1, 1, '" . self::NOW . "' FROM media_items WHERE id NOT IN (SELECT media_item_id FROM media_files WHERE media_item_id IS NOT NULL)");
    }

    private function check(bool $specials = false): int
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturnCallback(static fn(string $key): bool => $key === EpisodeGuard::SPECIALS_SETTING && $specials);
        $checked = (new EpisodeGuard($this->repository(), $config, RenamedSeriesReadsFactory::confirmingOn($this->main, $this->logger, $this->factory, $this->confirming)))->check([1]);
        self::assertTrue($checked->isSuccess(), $checked->getMessage());

        return $checked->getValue();
    }

    /** @return array<int, string|null> */
    private function marks(): array
    {
        $marks = [];
        foreach ($this->rows('SELECT media_entry_id, shown_episode FROM mediaserver_entries ORDER BY media_entry_id') as $row) {
            $marks[RowCast::int($row['media_entry_id'] ?? null)] = RowCast::nullableString($row['shown_episode'] ?? null);
        }

        return $marks;
    }

    private function repository(): ShownEpisodeRepository
    {
        $titles = self::createStub(MetadataProviderTitles::class);
        $titles->method('idScheme')->willReturn(ExternalIdScheme::Tmdb);

        return new ShownEpisodeRepository($this->main, $this->logger, $this->factory, new MetadataProviderTitlesRegistry(['themoviedb' => $titles]));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Library\EpisodeGuard;

use App\Config\Config;
use App\Core\Database\Changes\SharedCounts;
use App\Library\EpisodeGuard\EpisodeGuard;
use App\Library\EpisodeGuard\ShownEpisodeKind;
use App\Library\EpisodeGuard\ShownEpisodeRepository;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\EpisodeServerShows;
use App\Web\Services\MediaRowEnricher;
use App\Web\Services\WrongEpisodeReview;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * A media server's cell on an Episode Matching card says All correct only when every file on disk
 * has a proved episode that the server shows right, so a file Tabularr cannot tell counts as not
 * known, never as right. The four tests of the claims audit of 2026-12-12 prove that a file whose
 * match waits for review, a kind turned off in Settings, and a file a person hid never make the
 * cell All correct, and the rest prove that a file Sure by its own episode number alone, or by that
 * number and a server's ID, is not known either, while a file Sure by its name, or one a person
 * set, is known.
 *
 * Plex shows S01E01 and S01E04 right, S01E02 as Landfall (another episode), and S01E03 with no match.
 */
final class ServerCellAllCorrectTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-24 12:00:00';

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
            $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, joined, proofs_json, created_at, updated_at)
                VALUES ({$id}, 'themoviedb', 'sure', '{$number}', 1, '[\"Name\",\"Date\",\"Number\"]', '" . self::NOW . "', '" . self::NOW . "')");
        }
        foreach ([101, 102, 103, 104] as $id) {
            $this->file($id, 'S01E0' . ($id - 100) . '.mkv');
        }
        $this->server(101, "'plex://episode/1'", 'The Amber Gate', "'2024-01-01'", '1');
        $this->server(102, "'plex://episode/4'", 'Landfall', "'2024-01-22'", '4');
        $this->server(103, "'local://9'", 'Episode 3', 'NULL', 'NULL');
        $this->server(104, "'plex://episode/4b'", 'Landfall', "'2024-01-22'", '4');
    }

    public function testTheBaselineCellCountsTheTwoWrongFiles(): void
    {
        self::assertSame(['1 wrong', '1 not matched'], $this->cell(), 'The control: with every match sure by a name and a date, the cell names both wrong files and nothing else.');
    }

    /**
     * Tabularr does not know which episode a file holds while its match waits for review, so the
     * guard judges no file, and the cell counts every one of them as not known rather than right,
     * except the one Plex itself says it matched to nothing.
     */
    public function testAFileWhoseEpisodeTabularrDoesNotKnowIsNotCountedRight(): void
    {
        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'review', proofs_json = '[\"Number\"]'");

        self::assertSame(['1 not matched', '3 not known'], $this->cell(), 'Tabularr cannot tell which episode any of the four files holds, so the cell says Not known, never All correct.');
    }

    /** Settings, Metadata turns the lists and notifications of a kind off, never the cell's count of it. */
    public function testAKindTurnedOffInSettingsDoesNotMakeTheCellAllCorrect(): void
    {
        $this->showRight(102);
        self::assertSame(['1 not matched'], $this->cell(), 'Plex shows only S01E03 wrong, with no match.');

        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturn(false);
        $review = new WrongEpisodeReview($this->repository(), self::createStub(MediaRowEnricher::class), $config, self::createStub(SharedCounts::class));
        self::assertSame([], $review->kinds(), 'Both kinds are off in Settings.');
        $row = $review->seriesOnServers([1])->getValue()[1][0];
        self::assertSame(['1 not matched'], self::plain(EpisodeOrderReviewRow::shownCell(EpisodeServerShows::of($row, false, 'Plex'), 'plex-2', 'Plex')['values']), 'Plex shows S01E03 with no match, which is not every file right, whatever Settings lists.');
    }

    /** Media Server Matching's Hide takes a file off the lists, and the cell still counts it. */
    public function testAFileAPersonHidStillCountsAsWrongInTheCell(): void
    {
        $this->check();
        self::assertSame(2, $this->repository()->hide(ShownEpisodeKind::cases(), null, 1)->getValue(), 'Both files Plex shows wrong are hidden.');

        self::assertSame(['1 wrong', '1 not matched'], $this->cell(), 'Hiding a file from a list does not make Plex show it right.');
    }

    /**
     * A file Sure by its own episode number alone is known only by the number in its file name,
     * which is what the server read too, so a server that shows it at that number only agrees with
     * the file name, and the cell says not known.
     */
    public function testAFileSureByItsNumberAloneIsNotKnownWhereTheServerShowsItAtThatNumber(): void
    {
        $this->showEveryFileRight();
        self::assertSame([EpisodeOrderReviewRow::ALL_CORRECT], $this->cell(), 'The control: every file is proved by a name and a date.');

        $this->exec("UPDATE metadataprovider_entry_matches SET proofs_json = '[\"Number\"]' WHERE media_entry_id = 103");
        self::assertSame(['1 not known'], $this->cell());
    }

    /** A server's ID and the number are both read from the file name, so together they prove nothing either. */
    public function testAFileSureByAServersIdAndItsNumberIsNotKnown(): void
    {
        $this->showEveryFileRight();
        $this->exec("UPDATE metadataprovider_entry_matches SET proofs_json = '[\"Server ID\",\"Number\"]'");

        self::assertSame(['4 not known'], $this->cell());
    }

    /** A name, a similar name, a date, or a converted ID proves the episode, so the cell can say All correct. */
    public function testAFileSureByItsNameIsKnown(): void
    {
        $this->showEveryFileRight();
        foreach (['["Name","Number"]', '["Similar Name","Number"]', '["Date","Number"]', '["Converted ID","Number"]'] as $proofs) {
            $this->exec("UPDATE metadataprovider_entry_matches SET proofs_json = '{$proofs}'");
            self::assertSame([EpisodeOrderReviewRow::ALL_CORRECT], $this->cell(), $proofs . ' proves the episode.');
        }
    }

    /** A person's answer proves the episode, whatever else the match rests on. */
    public function testAFileAPersonSetIsKnown(): void
    {
        $this->showEveryFileRight();
        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'person', proofs_json = '[\"Number\"]'");

        self::assertSame([EpisodeOrderReviewRow::ALL_CORRECT], $this->cell());
    }

    /**
     * Plex shows each file by TVDB's episode ID alone, and every TVDB match waits for a person while
     * TMDB's are sure by a date. Nothing compared what Plex shows with a proved episode, because
     * Plex names no TMDB episode and no TVDB episode is known, so no file is counted right.
     */
    public function testAFileShownByAnIdOfAProviderWhoseMatchWaitsIsNotKnown(): void
    {
        $this->showEveryFileRight();
        $this->exec('UPDATE mediaserver_entries SET tvdb_id = 900 + media_entry_id, tmdb_id = NULL, title = \'Episode \' || (media_entry_id - 100), originally_available_at = NULL');
        $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, joined, proofs_json, created_at, updated_at)
            SELECT id, 'thetvdb', 'review', CAST(900 + id AS TEXT), 1, '[\"Server ID\",\"Number\"]', '" . self::NOW . "', '" . self::NOW . "' FROM media_entries");

        self::assertSame(['4 not known'], $this->cell(), 'Plex shows only TVDB IDs, whose matches wait for a person, so Tabularr cannot tell whether Plex shows any file right.');
    }

    /**
     * Plex shows S01E03 as another TMDB episode under a title that names no episode, so the guard
     * cannot call it wrong, and nothing says it is right either.
     */
    public function testAFileShownAsAnotherIdOfItsProvedProviderUnderNoTitleIsNotKnown(): void
    {
        $this->showEveryFileRight();
        $this->exec("UPDATE mediaserver_entries SET tmdb_id = 77, title = 'Episode 3', originally_available_at = NULL WHERE media_entry_id = 103");

        self::assertSame(['1 not known'], $this->cell(), 'Plex names TMDB episode 77 for a file proved to hold episode 3, so the cell cannot count it right.');
    }

    /** Plex holds S01E03 under a GUID of its own with no provider's ID, so it tells nothing Tabularr can compare. */
    public function testAFileTheServerHoldsWithNoProvidersIdIsNotKnown(): void
    {
        $this->showEveryFileRight();
        $this->exec('UPDATE mediaserver_entries SET tmdb_id = NULL WHERE media_entry_id = 103');

        self::assertSame(['1 not known'], $this->cell(), 'Plex names no provider\'s episode for S01E03, while it does for the other files.');
    }

    /** Sonarr's placement of a file it manages proves the episode, so the cell can say All correct. */
    public function testAFileSureBySonarrsPlacementIsKnown(): void
    {
        $this->showEveryFileRight();
        $this->exec("UPDATE metadataprovider_entry_matches SET proofs_json = '[\"Sonarr\",\"Number\"]'");

        self::assertSame([EpisodeOrderReviewRow::ALL_CORRECT], $this->cell());
    }

    /**
     * Plex shows S01E03 under a TMDB ID no match of Tabularr names, with the title Sonarr gives the
     * episode. Where Sonarr does not list the file nothing compared what Plex shows, so it is not
     * known, and where Sonarr lists it, it is the episode Sonarr has it on, so Plex shows it right.
     */
    public function testAFileSonarrManagesShownUnderAnUnlinkedIdWithSonarrsTitleIsRight(): void
    {
        $this->showEveryFileRight();
        $this->exec("UPDATE mediaserver_entries SET tmdb_id = 77, title = 'a quiet harbor' WHERE media_entry_id = 103");
        self::assertSame(['1 not known'], $this->cell(), 'Sonarr does not list the file.');

        $this->exec("UPDATE media_files SET file_path = '/tv/Some Show/S01E03 - Landfall.mkv', filename = 'S01E03 - Landfall.mkv' WHERE id = 103");
        $this->exec("INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES (103, 1, 'sonarr', '3', '" . self::NOW . "', '" . self::NOW . "')");

        self::assertSame([EpisodeOrderReviewRow::ALL_CORRECT], $this->cell(), 'Sonarr lists the file, and Plex shows Sonarr\'s title.');

        $this->exec("UPDATE mediaserver_entries SET title = 'Landfall' WHERE media_entry_id = 103");
        self::assertSame(['1 not known'], $this->cell(), 'Plex shows another title under an ID nothing links.');
    }

    /**
     * A server that shows a file Sonarr manages under no TMDB or TVDB ID at all, with the title Sonarr
     * gives the episode, shows it right, as the dialog of the files a server shows wrong judges it
     * through {@see \App\Library\EpisodeGuard\HeldEpisode::whyNotKnown()}, so the cell drawn from a
     * sync says what that dialog lists. Lab Jellyfin's cell read "1 not known" for such a file while
     * its dialog listed the file as the right episode.
     */
    public function testAFileSonarrManagesShownUnderNoProviderIdWithSonarrsTitleIsRight(): void
    {
        $this->showEveryFileRight();
        $this->exec("UPDATE media_files SET file_path = '/tv/Some Show/S01E03 - A Quiet Harbor.mkv', filename = 'S01E03 - A Quiet Harbor.mkv' WHERE id = 103");
        $this->exec("INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES (103, 1, 'sonarr', '3', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("UPDATE mediaserver_entries SET tmdb_id = NULL, tvdb_id = NULL, title = 'A Quiet Harbor' WHERE media_entry_id = 103");

        self::assertSame([EpisodeOrderReviewRow::ALL_CORRECT], $this->cell(), 'Sonarr lists the file, and the server shows Sonarr\'s title under no ID.');

        $this->exec("UPDATE mediaserver_entries SET title = 'Landfall' WHERE media_entry_id = 103");
        self::assertSame(['1 not known'], $this->cell(), 'The server shows another title under no ID.');
    }

    /**
     * Sonarr has the file named S01E03 on S01E04, Landfall, as where it kept a release's own file name.
     * A server reads the file name, so it shows the file as S01E03, A Quiet Harbor, which is Sonarr's
     * title at the number of the name and not the title of the episode the file holds. The cell never
     * counts that as right: it is wrong where the server names the other episode by its ID, and not
     * known where the server gives no ID.
     */
    public function testAServerThatShowsTheEpisodeOfTheFileNameIsNotRightWhereSonarrHasTheFileOnAnother(): void
    {
        $this->showEveryFileRight();
        $this->exec("INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES (103, 1, 'sonarr', '3', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec('UPDATE mediamanager_entries SET remote_file_id = 3 WHERE media_entry_id = 104');
        $this->exec("UPDATE metadataprovider_entry_matches SET provider_id = '4', proofs_json = '[\"Converted ID\",\"Sonarr\"]' WHERE media_entry_id = 103");

        self::assertSame(['1 wrong'], $this->cell(), 'Plex names TMDB episode 3 for a file Sonarr has on episode 4.');

        $this->exec('UPDATE mediaserver_entries SET tmdb_id = NULL WHERE media_entry_id = 103');
        self::assertSame(['1 not known'], $this->cell(), 'The server gives only the title of the episode the file name numbers.');

        $this->exec("UPDATE mediaserver_entries SET title = 'Landfall' WHERE media_entry_id = 103");
        self::assertSame([EpisodeOrderReviewRow::ALL_CORRECT], $this->cell(), 'The server shows the title of the episode Sonarr has the file on.');
    }

    /**
     * Jellyfin and Emby show a file of two episodes as one item, which a sync keeps on the first of them.
     * The server holds the file, so its second episode is not missing, and the one item cannot show both
     * episodes right, so the file is not known once, as the dialog of the cell lists it.
     */
    public function testAFileOfTwoEpisodesTheServerShowsAsOneIsNotKnownOnceAndNotMissing(): void
    {
        $this->showEveryFileRight();
        $this->exec('DELETE FROM mediaserver_entries WHERE media_entry_id = 104');
        $this->exec('DELETE FROM mediaserver_files WHERE media_file_id = 104');
        self::assertSame(['1 missing'], $this->cell(), 'The control: the server holds no episode of S01E04.');

        $this->makeDouble();
        self::assertSame(['1 not known'], $this->cell());
    }

    /**
     * A sync keeps the file of an item it can put on no one episode, as of a file of two episodes that the
     * server numbers as neither. The server holds that file, so it is not missing, and what it shows is not known.
     */
    public function testAFileTheServerHoldsUnderNoEpisodeASyncKeptIsNotKnownAndNotMissing(): void
    {
        $this->showEveryFileRight();
        $this->exec('DELETE FROM mediaserver_entries WHERE media_entry_id = 104');
        $this->exec('DELETE FROM mediaserver_files WHERE media_file_id = 104');
        self::assertSame(['1 missing'], $this->cell(), 'The control: the server does not hold the file.');

        $this->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_library_id, remote_id, remote_file_id, created_at, updated_at) VALUES (104, 2, 'plex', '7', '104', '9104', '" . self::NOW . "', '" . self::NOW . "')");
        self::assertSame(['1 not known'], $this->cell());
        self::assertSame(4, $this->counted()['files']);
    }

    /**
     * Sonarr has a file on a special while its name numbers a regular episode, and a server numbers it by its
     * name, so the server shows it outside the specials. The dialog lists it there, so the cell counts it (lab
     * guest 1346, 2026-12-15, Foster's on Emby: 15 not known in the cell and 16 in the dialog).
     */
    public function testASpecialTheServerShowsAsARegularEpisodeCounts(): void
    {
        $this->showEveryFileRight();
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (10, 1, 0, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec('UPDATE media_entries SET media_volume_id = 10 WHERE id = 104');
        $this->exec("UPDATE mediaserver_entries SET guid = 'plex://episode/9', title = 'Some.Show.S01E04', tmdb_id = NULL, originally_available_at = NULL, volume_number = 1, entry_number = 4 WHERE media_entry_id = 104");
        self::assertSame(['1 not known'], $this->cell());

        $this->exec('UPDATE mediaserver_entries SET volume_number = 0 WHERE media_entry_id = 104');
        self::assertSame([EpisodeOrderReviewRow::ALL_CORRECT], $this->cell(), 'A special the server shows in the specials counts nowhere.');
    }

    /** Plex shows a file of two episodes as two items and names the file on the first, and the cell counts the file once. */
    public function testAFileOfTwoEpisodesPlexShowsAsTwoCountsOnceByTheWorst(): void
    {
        $this->showEveryFileRight();
        $this->makeDouble();
        self::assertSame(3, $this->counted()['files'], 'S01E03 and S01E04 are one file.');
        self::assertSame([EpisodeOrderReviewRow::ALL_CORRECT], $this->cell());

        $this->exec("UPDATE mediaserver_entries SET title = 'Landfall', tmdb_id = 4, originally_available_at = '2024-01-22' WHERE media_entry_id = 103");
        self::assertSame(['1 wrong'], $this->cell(), 'Plex shows the first of the two episodes as the second.');
        $this->exec("UPDATE mediaserver_entries SET guid = 'local://4', title = 'Episode 4', tmdb_id = NULL, originally_available_at = NULL WHERE media_entry_id = 104");
        self::assertSame(['1 wrong'], $this->cell(), 'One file is never counted twice.');
    }

    /** Plex shows two versions of an episode as one item with two files, and the cell counts both files. */
    public function testTwoFilesOfOneEpisodeCountAsTwoOnPlex(): void
    {
        $this->secondVersion('103');
        self::assertSame(['1 wrong', '2 not matched'], $this->cell(), 'Plex matched S01E03 to nothing, which is two files.');

        $this->showEveryFileRight();
        self::assertSame([EpisodeOrderReviewRow::ALL_CORRECT], $this->cell());
        self::assertSame(5, $this->counted()['files']);
    }

    /** Jellyfin and Emby show two files of an episode as two items, and each file counts by its own. */
    public function testTwoFilesOfOneEpisodeCountEachByItsOwnItem(): void
    {
        $this->showEveryFileRight();
        $this->secondVersion('1103');
        self::assertSame(['1 missing'], $this->cell(), 'The server holds no item of the second file yet.');

        $this->server(103, "'plex://episode/9'", 'Episode 3', 'NULL', 'NULL', '1103');
        self::assertSame(['1 not known'], $this->cell(), 'The item of the second file tells nothing, and the first one is right.');
        self::assertSame(5, $this->counted()['files']);
    }

    /** A file the server lists at a path that is no longer on disk is no file, as the dialog counts it. */
    public function testAnItemWhoseFileIsGoneCountsAsNoFile(): void
    {
        $this->showEveryFileRight();
        $this->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "', deleted_reason = 'missing' WHERE id = 104");

        self::assertSame(3, $this->counted()['files']);
        self::assertSame([EpisodeOrderReviewRow::ALL_CORRECT], $this->cell());
    }

    /**
     * Sonarr has a copy named S01E03 on S01E04 beside the file it has on S01E03. The matches of S01E03
     * are of the file Sonarr has there, so a server that shows the copy as S01E03 shows it wrong.
     */
    public function testACopySonarrHasOnAnotherEpisodeIsJudgedByThatEpisode(): void
    {
        $this->showEveryFileRight();
        $this->secondVersion('1103');
        $this->exec('UPDATE mediamanager_entries SET remote_file_id = 33 WHERE media_entry_id = 103');
        $this->exec('UPDATE mediamanager_entries SET remote_file_id = 44 WHERE media_entry_id = 104');
        $this->exec("INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES (103, 1, 'sonarr', '33', '" . self::NOW . "', '" . self::NOW . "'), (203, 1, 'sonarr', '44', '" . self::NOW . "', '" . self::NOW . "')");
        $this->server(103, "'plex://episode/3b'", 'A Quiet Harbor', "'2024-01-15'", '3', '1103');
        self::assertSame(['1 wrong'], $this->cell(), 'The server shows the copy as the episode its file name numbers.');

        $this->exec("UPDATE mediaserver_entries SET title = 'Landfall', tmdb_id = 4, originally_available_at = '2024-01-22' WHERE remote_id = '1103'");
        self::assertSame([EpisodeOrderReviewRow::ALL_CORRECT], $this->cell(), 'The server shows the copy as the episode Sonarr has it on.');
    }

    /** Gives S01E03 a second file, which the server's item `$remoteId` names. */
    private function secondVersion(string $remoteId): void
    {
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES (203, 103, '/tv/Some Show/S01E03 - 2160p.mkv', 'S01E03 - 2160p.mkv', 'mkv', 1, 1, '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_library_id, remote_id, remote_file_id, created_at, updated_at) VALUES (203, 2, 'plex', '7', '{$remoteId}', '9203', '" . self::NOW . "', '" . self::NOW . "')");
    }

    /** Puts S01E03 and S01E04 in one file. */
    private function makeDouble(): void
    {
        $this->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "', deleted_reason = 'missing' WHERE id = 104");
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (104, 103, 1, 2, '" . self::NOW . "')");
    }

    private function file(int $id, string $name): void
    {
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$id}, 1, 'media', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$id}, {$id}, 1, 1, '" . self::NOW . "')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES ({$id}, {$id}, '/tv/Some Show/{$name}', '{$name}', 'mkv', 1, 1, '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_library_id, remote_id, remote_file_id, created_at, updated_at) VALUES ({$id}, 2, 'plex', '7', '{$id}', '9{$id}', '" . self::NOW . "', '" . self::NOW . "')");
    }

    /** @return array{files: int, ...} What the sync's count holds. */
    private function counted(): array
    {
        $this->check();

        return $this->repository()->seriesOnServers([1])->getValue()[1][0];
    }

    /**
     * A server shows an episode's whole title, so a title that is only the start of Sonarr's, as
     * "A Quiet" of "A Quiet Harbor" or "Day 1" of "Day 10", names another episode and proves nothing,
     * and a placeholder such as "Episode 3" says only a number, which proves nothing either. Neither
     * makes the cell All correct for a file Sonarr manages that Plex shows under an ID nothing links.
     */
    public function testAServerTitleThatOnlyStartsSonarrsOrIsAPlaceholderIsNotKnown(): void
    {
        $this->showEveryFileRight();
        $this->exec("INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES (103, 1, 'sonarr', '3', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("UPDATE mediaserver_entries SET tmdb_id = 77, title = 'A Quiet' WHERE media_entry_id = 103");
        self::assertSame(['1 not known'], $this->cell(), 'Plex shows a title that only starts Sonarr\'s.');

        $this->exec("UPDATE mediamanager_entries SET title = 'Episode 3' WHERE media_entry_id = 103");
        $this->exec("UPDATE mediaserver_entries SET title = 'Episode 3' WHERE media_entry_id = 103");
        self::assertSame(['1 not known'], $this->cell(), 'Plex and Sonarr both give only a placeholder.');

        $this->exec("UPDATE mediamanager_entries SET title = 'A Quiet Harbor' WHERE media_entry_id = 103");
        $this->exec("UPDATE mediaserver_entries SET title = 'A Quiet Harbor!' WHERE media_entry_id = 103");
        self::assertSame([EpisodeOrderReviewRow::ALL_CORRECT], $this->cell(), 'Plex shows Sonarr\'s title, its punctuation aside.');
    }

    /** @return list<string> What the In Plex cell says, each value with a plain space. */
    private function cell(): array
    {
        $this->check();
        $row = $this->repository()->seriesOnServers([1])->getValue()[1][0];

        return self::plain(EpisodeOrderReviewRow::shownCell(EpisodeServerShows::of($row, false, 'Plex'), 'plex-2', 'Plex')['values']);
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private static function plain(array $values): array
    {
        return array_map(static fn(string $value): string => str_replace("\u{00A0}", ' ', $value), $values);
    }

    private function showEveryFileRight(): void
    {
        $this->showRight(102);
        $this->showRight(103);
    }

    private function showRight(int $entryId): void
    {
        $number = $entryId - 100;
        $this->exec("UPDATE mediaserver_entries SET guid = 'plex://episode/{$number}', title = (SELECT title FROM mediamanager_entries WHERE media_entry_id = {$entryId}),
            originally_available_at = (SELECT release_date FROM mediamanager_entries WHERE media_entry_id = {$entryId}), tmdb_id = {$number} WHERE media_entry_id = {$entryId}");
    }

    private function server(int $entryId, string $guid, string $title, string $date, string $tmdbId, string $remoteId = ''): void
    {
        $remoteId = $remoteId === '' ? (string) $entryId : $remoteId;
        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, guid, title, originally_available_at, tmdb_id, created_at, updated_at)
            VALUES ({$entryId}, 2, 'plex', '7', '{$remoteId}', {$guid}, '{$title}', {$date}, {$tmdbId}, '" . self::NOW . "', '" . self::NOW . "')");
    }

    private function check(): void
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturn(false);
        $checked = (new EpisodeGuard($this->repository(), $config, \Tests\Support\MediaServer\RenamedSeriesReadsFactory::confirmingOn($this->main, $this->logger, $this->factory)))->check([1]);
        self::assertTrue($checked->isSuccess(), $checked->getMessage());
    }

    private function repository(): ShownEpisodeRepository
    {
        $tmdb = self::createStub(MetadataProviderTitles::class);
        $tmdb->method('idScheme')->willReturn(ExternalIdScheme::Tmdb);
        $tvdb = self::createStub(MetadataProviderTitles::class);
        $tvdb->method('idScheme')->willReturn(ExternalIdScheme::Tvdb);

        return new ShownEpisodeRepository($this->main, $this->logger, $this->factory, new MetadataProviderTitlesRegistry(['themoviedb' => $tmdb, 'thetvdb' => $tvdb]));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Library\EpisodeGuard;

use App\Library\EpisodeGuard\HeldEpisode;
use App\Library\EpisodeGuard\HeldEpisodeRepository;
use App\Library\EpisodeGuard\HeldEpisodesRead;
use App\Library\EpisodeGuard\ShownEpisode;
use App\Library\EpisodeGuard\ShownEpisodeKind;
use App\Library\EpisodeGuard\ShownEpisodeRepository;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlan;
use App\MediaServer\EpisodeOrders\OrderResult;
use App\MediaServer\EpisodeOrders\OrderTarget;
use App\MediaServer\EpisodeOrders\PlannedEpisode;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ShownAs;
use App\MediaServer\EpisodeOrders\ShowOrder;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\Web\Presenters\OrderPreview;
use Tests\Support\EpisodeOrderDatabaseTest;

/**
 * 523-FIX-ORDER-PREVIEW-STAYS-RIGHT: what Set Episode Order reads a file to hold, and the result it
 * draws from it, on a series shaped like Happy Endings (2011). Its files carry the Blu-ray order's
 * numbers, so the file S01E02 is named "Bo Fight" where Sonarr numbers The Quicksand Girlfriend,
 * and Bo Fight and The Quicksand Girlfriend aired on nights of two episodes. The window reads a
 * file by the wrong episode guard's rules, so a result never calls a file right where the episode
 * Plex will show is another one than the file holds, and the files it calls wrong afterward are
 * the files the guard counts once the order is set.
 */
final class HeldEpisodeRepositoryTest extends EpisodeOrderDatabaseTest
{
    private const string BLU_RAY = 'tmdbGroup-5df158d13520e80012193b07';

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([['T2', 1, 2, 'The Quicksand Girlfriend', '2011-04-13'], ['T10', 1, 10, 'Bo Fight', '2011-05-18'], ['T11', 1, 11, 'Barefoot Pedaler', '2011-05-18']] as [$id, $season, $number, $name, $date]) {
            $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, air_date, fetched_at, created_at, updated_at)
                VALUES (1, 0, 'themoviedb', {$season}, {$number}, '{$id}', '{$name}', '{$date}', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        }
        $this->exec("UPDATE mediamanager_entries SET title = 'The Quicksand Girlfriend', release_date = '2011-04-13' WHERE media_entry_id = 1020");
        // Each test says whether Sonarr manages its file, because that decides which episode the file holds.
        $this->exec('DELETE FROM mediamanager_files');
        $this->orders->offered = [new ShowOrder('tvdbAiring', 'Deprecated - TheTVDB (Aired)'), new ShowOrder(self::BLU_RAY, 'The Movie Database (Blu-ray Order)')];
        $this->orders->order = 'tvdbAiring';
        $this->orders->lists[self::BLU_RAY] = ['S01E01' => 'plex://a', 'S01E02' => 'plex://bo', 'S02E01' => 'plex://c', 'S02E02' => 'plex://e'];
        $this->orders->titles = ['plex://b' => 'The Quicksand Girlfriend', 'plex://bo' => 'Bo Fight'];
        $shown = $this->orders->shown['900'];
        $shown[1] = new ServerEpisode('5102', 1, 2, 'plex://b', 'The Quicksand Girlfriend', '2011-04-13', ['tmdb' => ['T2']], ['/data/Some Show/S01E02.mkv']);
        $this->orders->shown['900'] = array_values($shown);
    }

    public function testAFileWhoseOwnNameOverrulesSonarrHoldsTheEpisodeTheMapNames(): void
    {
        $this->knows('T10', '["Name","Sonarr Differs"]');

        $held = self::assertSucceeded($this->repository()->atPaths(['/tv/Some Show/S01E02.mkv']))['/tv/Some Show/S01E02.mkv'][0];

        self::assertSame('Bo Fight', $held->name, 'File Holds names the episode the map is sure of, not the one Sonarr numbers.');
        self::assertSame(['Bo Fight'], $held->names, "Sonarr's name is another episode's, so it is no proof.");
        self::assertSame(['2011-05-18'], $held->dates);
        self::assertTrue($held->titleNamed);
        self::assertTrue($held->isSeriesName('Barefoot Pedaler'));
        self::assertFalse($held->isSeriesName('Tiefes Wasser'), 'A name of no episode of the series may be one in another language.');
    }

    /**
     * Before the fix the window read Sonarr's name beside the map's, so The Quicksand Girlfriend agreed
     * by name now and Bo Fight by its ID afterward, and the file stayed right while File Holds and Will
     * Show named different episodes.
     */
    public function testTheEpisodeAFileHoldsBecomesRightWhereSonarrNamesAnother(): void
    {
        $this->knows('T10', '["Name","Sonarr Differs"]');
        $this->orders->listed['plex://bo'] = ['date' => '2011-05-18', 'ids' => ['tmdb' => ['T10']]];

        $file = $this->fileTwo($this->plan());

        self::assertSame('Bo Fight', $file->held?->name);
        self::assertSame('Bo Fight', $file->then?->title);
        self::assertSame(ShownAs::Another, $file->shownNow, 'Plex shows The Quicksand Girlfriend for a file that holds Bo Fight.');
        self::assertSame(OrderResult::BecomesRight, $file->result);
    }

    /**
     * The listing has Bo Fight at the file's number under an ID the file's own episode has, on the
     * night the file's episode aired too, so neither the ID nor the date tells them apart: the name of
     * another episode of the series leaves the file not known rather than right.
     */
    public function testAnIdThatAgreesBesideTheNameOfAnotherEpisodeIsNoProof(): void
    {
        $this->knows('T2', '["Server ID","Name","Date","Place","Number"]');
        $this->orders->listed['plex://bo'] = ['date' => '2011-04-13', 'ids' => ['tmdb' => ['T2']]];

        $file = $this->fileTwo($this->plan());

        self::assertSame('The Quicksand Girlfriend', $file->held?->name);
        self::assertSame('Bo Fight', $file->then?->title);
        self::assertSame(ShownAs::Right, $file->shownNow);
        self::assertNotContains($file->result, [OrderResult::StaysRight, OrderResult::BecomesRight], 'Will Show names another episode than File Holds.');
        self::assertSame(OrderResult::Unknown, $file->result);
    }

    public function testTheFilesTheWindowCallsWrongAfterwardAreTheFilesTheGuardCountsOnceItIsSet(): void
    {
        $this->knows('T2', '["Server ID","Name","Date","Place","Number"]');
        $this->orders->listed['plex://bo'] = ['date' => '2011-05-18', 'ids' => ['tmdb' => ['T10']]];
        $plan = $this->plan();
        self::assertSame(OrderResult::BecomesWrong, $this->fileTwo($plan)->result);
        $server = $this->orderServers()->create($this->connection());
        self::assertNotNull($server);
        self::assertSucceeded($server->orders->setOrder($server->connection, $server->baseUrl, $plan->shows[0], self::BLU_RAY));
        $shownAfter = $this->orders->shown['900'][1];
        $this->exec("UPDATE connections SET enabled = 1 WHERE id = 2");
        $this->exec("UPDATE mediaserver_entries SET title = '" . $shownAfter->title . "', tmdb_id = '" . $shownAfter->ids['tmdb'][0] . "', originally_available_at = '" . $shownAfter->date . "', guid = '" . $shownAfter->guid . "' WHERE media_entry_id = 1020");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, guid, tmdb_id, created_at, updated_at) VALUES (1, 2, 'plex', '901', 'plex://show/1', 1, '" . self::NOW . "', '" . self::NOW . "')");

        $guard = array_filter(
            self::assertSucceeded($this->guard()->suspects([1], false)),
            static fn(ShownEpisode $episode): bool => $episode->kind() === ShownEpisodeKind::Another,
        );
        $target = new OrderTarget(1, 'Some Show', ['900']);
        $shownNow = self::assertSucceeded($this->planner()->shownNow($server, $target, self::assertSucceeded($this->planner()->shows($server, $target))));

        self::assertSame(1, $plan->notRight(), 'The window counts one file wrong afterward.');
        self::assertCount($plan->notRight(), $guard, 'The guard counts the same files once the order is set.');
        self::assertSame($plan->notRight(), $shownNow->files(OrderPreview::shownWrong(...)), "A server's cell counts the same files from the read after the change.");
    }

    /**
     * The file S01E02 is named "Bo Fight", Sonarr does not list it, and Sonarr has The Quicksand
     * Girlfriend at its number. Nothing but the file's name speaks for either episode, so until a
     * person chooses its episode the map leaves the match for review and nothing calls the file right
     * or wrong: File Holds names the episode the file's name gives, never two joined with "or", Shows
     * Now and Will Show are Not known, and the guard counts no wrong episode for it.
     */
    public function testAFileSonarrDoesNotManageNamedForAnotherEpisodeIsNotKnownUntilAPersonChooses(): void
    {
        $this->knows('T10', '["Name","Sonarr Differs"]', 'review');
        $this->orders->listed['plex://bo'] = ['date' => '2011-05-18', 'ids' => ['tmdb' => ['T10']]];

        $file = $this->fileTwo($this->plan());

        self::assertSame('Bo Fight', $file->held?->name, "File Holds names the episode the file's name gives.");
        self::assertFalse($file->held->managed);
        self::assertSame(['Bo Fight'], $file->held->disputed);
        self::assertSame(ShownAs::Unknown, $file->shownNow);
        self::assertSame(ShownAs::Unknown, $file->shownThen);
        self::assertSame(OrderResult::Unknown, $file->result);
    }

    /**
     * The same file where Sonarr lists it: it holds The Quicksand Girlfriend, the episode Sonarr has it
     * on, whose title File Holds shows, so Plex set to the Blu-ray order, which shows Bo Fight at its
     * number, shows the wrong episode, and the window says so before the set.
     */
    public function testAFileSonarrManagesHoldsSonarrsEpisodeAndTheBluRayOrderShowsItWrong(): void
    {
        $this->listInSonarr();
        $this->knows('T2', '["Name","Date","Sonarr"]');
        $this->orders->listed['plex://bo'] = ['date' => '2011-05-18', 'ids' => ['tmdb' => ['T10']]];

        $file = $this->fileTwo($this->plan());

        self::assertSame('The Quicksand Girlfriend', $file->held?->name);
        self::assertTrue($file->held->managed);
        self::assertSame([], $file->held->disputed);
        self::assertSame(ShownAs::Right, $file->shownNow, 'Plex shows The Quicksand Girlfriend now.');
        self::assertSame(ShownAs::Another, $file->shownThen, 'The Blu-ray order shows Bo Fight for it.');
        self::assertSame(OrderResult::BecomesWrong, $file->result);
    }

    /**
     * A file Sonarr manages that a server shows under an ID no match of Tabularr names is right where
     * the server's episode title is Sonarr's, case, punctuation, and spacing aside, while a file Sonarr
     * does not manage stays not known there. A server shows whole titles, so one that is only the start
     * of Sonarr's proves nothing.
     */
    public function testAServerThatShowsAFileSonarrManagesUnderAnUnlinkedIdWithSonarrsTitleShowsItRight(): void
    {
        $this->knows('T2', '["Name","Date","Sonarr"]');
        $unmanaged = $this->fileTwo($this->plan())->held;
        self::assertNotNull($unmanaged);
        self::assertSame(HeldEpisode::UNCOMPARED, $unmanaged->whyNotKnown(['tmdb' => ['T9']], 'The Quicksand Girlfriend'), 'Sonarr does not list the file.');

        $this->listInSonarr();
        $held = $this->fileTwo($this->plan())->held;

        self::assertNotNull($held);
        self::assertNull($held->whyNotKnown(['tmdb' => ['T9']], 'The Quicksand Girlfriend'));
        self::assertNull($held->whyNotKnown(['tvdb' => ['901']], 'the quicksand girlfriend!'));
        self::assertSame(HeldEpisode::UNCOMPARED, $held->whyNotKnown(['tmdb' => ['T9']], 'The Quicksand Girl...'), 'A server title that only starts Sonarr\'s proves nothing.');
        self::assertSame(HeldEpisode::UNCOMPARED, $held->whyNotKnown(['tmdb' => ['T9']], 'Bo Fight'));
    }

    /**
     * A file Tabularr knows by its name, which a server shows under another TMDB episode or only under
     * a provider Tabularr holds no match of, is not known there, because nothing compares what the
     * server shows with what Tabularr knows. The dialog gives that reason, and never says that the
     * file's match waits for a person, which it does not.
     */
    public function testAFileKnownByItsNameThatAServerShowsUnderAnIdNoMatchNamesIsNotCompared(): void
    {
        $this->knows('T2', '["Name"]');

        $held = $this->fileTwo($this->plan())->held;

        self::assertNotNull($held);
        self::assertNull($held->whyNotKnown(['tmdb' => ['T2']]), 'The server shows the episode the proved match names.');
        self::assertSame(HeldEpisode::UNCOMPARED, $held->whyNotKnown(['tmdb' => ['T9']]), 'The server shows another TMDB episode.');
        self::assertSame(HeldEpisode::UNCOMPARED, $held->whyNotKnown(['tvdb' => ['901']]), 'Tabularr holds no TVDB match of the file.');
    }

    /** A file whose only match waits for a person is not known on any server for that reason. */
    public function testAFileWhoseMatchWaitsForAPersonIsNotKnownForThatReason(): void
    {
        $this->knows('T2', '["Name"]', 'review');

        $held = $this->fileTwo($this->plan())->held;

        self::assertNotNull($held);
        self::assertSame(HeldEpisode::TO_CHECK, $held->whyNotKnown(['tmdb' => ['T2']]));
        self::assertSame(HeldEpisode::TO_CHECK, $held->whyNotKnown(['tvdb' => ['901']]));
    }

    public function testTheGuardCountsNoWrongEpisodeForAFileNoPersonDecidedYet(): void
    {
        $this->knows('T10', '["Name","Sonarr Differs"]', 'review');
        $this->plexShowsSonarrsEpisode();

        $kinds = array_map(static fn(ShownEpisode $episode): ?ShownEpisodeKind => $episode->kind(), self::assertSucceeded($this->guard()->suspects([1], false)));

        self::assertNotContains(ShownEpisodeKind::Another, $kinds, 'Plex shows the episode Sonarr has the file under, which may be the one it holds.');
    }

    /** Once a person decided that the file holds Bo Fight, the file is known again, and Plex shows another episode for it. */
    public function testAPersonsAnswerDecidesAFileNamedForAnotherEpisodeThanSonarrs(): void
    {
        $this->knows('T10', '["Name","Sonarr Differs"]', 'person');
        $this->plexShowsSonarrsEpisode();
        $this->orders->listed['plex://bo'] = ['date' => '2011-05-18', 'ids' => ['tmdb' => ['T10']]];

        $file = $this->fileTwo($this->plan());
        $kinds = array_map(static fn(ShownEpisode $episode): ?ShownEpisodeKind => $episode->kind(), self::assertSucceeded($this->guard()->suspects([1], false)));

        self::assertSame('Bo Fight', $file->held?->name);
        self::assertSame([], $file->held->disputed);
        self::assertSame(OrderResult::BecomesRight, $file->result);
        self::assertContains(ShownEpisodeKind::Another, $kinds);
    }

    public function testANameSpelledOtherwiseIsTheSameEpisode(): void
    {
        $this->knows('T2', '["Server ID","Name","Date","Place","Number"]');
        $this->exec("UPDATE metadataprovider_entries SET name = 'Your Couples Friends & Neighbors' WHERE provider_id = 'T2'");
        $this->exec("UPDATE mediamanager_entries SET title = 'Your Couples Friends & Neighbors' WHERE media_entry_id = 1020");
        $this->orders->titles['plex://bo'] = 'Your Couples Friends and Neighbours';
        $this->orders->listed['plex://bo'] = ['date' => '2011-04-20', 'ids' => ['tmdb' => ['T2']]];

        self::assertSame(ShownAs::Right, $this->fileTwo($this->plan())->shownThen, 'Neighbors and Neighbours, & and and, name one episode.');
    }

    /**
     * 562-LONG-SERIES-CARD-SPEED: a file of two episodes holds both, named and dated in the order the
     * providers number them whatever order the match lists them in, and each of its ids counts.
     */
    public function testAFileOfTwoEpisodesHoldsBothInTheProvidersOrder(): void
    {
        $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, provider_ids_json, proofs_json, joined, created_at, updated_at)
            VALUES (1020, 'themoviedb', 'sure', 'T11', '[\"T11\",\"T10\"]', '[\"Name\",\"Sonarr Differs\"]', 1, '" . self::NOW . "', '" . self::NOW . "')");

        $held = self::assertSucceeded($this->repository()->atPaths(['/tv/Some Show/S01E02.mkv']))['/tv/Some Show/S01E02.mkv'][0];

        self::assertSame(['Bo Fight', 'Barefoot Pedaler'], $held->names);
        self::assertSame(['2011-05-18'], $held->dates);
        self::assertSame(['tmdb' => ['T11', 'T10']], $held->ids);
    }

    /** A match of an episode the providers no longer list keeps its id, with no name or date. */
    public function testAMatchOfAnEpisodeTheProvidersNoLongerListKeepsItsId(): void
    {
        $this->knows('T99', '["Name","Sonarr Differs"]');

        $held = self::assertSucceeded($this->repository()->atPaths(['/tv/Some Show/S01E02.mkv']))['/tv/Some Show/S01E02.mkv'][0];

        self::assertSame([[], [], ['tmdb' => ['T99']]], [$held->names, $held->dates, $held->ids]);
    }

    /**
     * 562-LONG-SERIES-CARD-SPEED: a card counts what each media server shows of its series from the
     * server's kept read, and reads the episodes the series' files hold once, though the server shows
     * the series in two libraries and a second server counts it too, because each read of a long
     * series cost as much as the card. What each server shows stays what it was.
     */
    public function testACardReadsTheEpisodesItsSeriesFilesHoldOnceForEveryLibraryAndServer(): void
    {
        $this->knows('T2', '["Server ID","Name","Date","Place","Number"]');
        $this->orders->items = ['900' => '1', '901' => '2'];
        $this->orders->shown['901'] = [$this->shows('5301', 1, 1, 'plex://a', 'S01E01.mkv')];
        $server = $this->orderServers()->create($this->connection());
        self::assertNotNull($server);
        $target = new OrderTarget(1, 'Some Show', ['900', '901']);
        $shows = self::assertSucceeded($this->planner()->shows($server, $target));
        self::assertCount(2, $shows);
        $alone = self::assertSucceeded($this->planner()->shownNow($server, $target, $shows));

        $read = new HeldEpisodesRead();
        [$plans, $runs] = $this->db->countingStatements(fn(): array => [
            self::assertSucceeded($this->planner()->shownNow($server, $target, $shows, $read)),
            self::assertSucceeded($this->planner()->shownNow($server, $target, $shows, $read)),
        ]);

        $known = array_sum(array_filter($runs, static fn(string $sql): bool => str_contains($sql, ':known_name'), ARRAY_FILTER_USE_KEY));
        self::assertSame(1, $known, 'The known episodes of the series are read once for both libraries and both servers.');
        self::assertEquals([$alone, $alone], $plans);
    }

    /** Sonarr lists the file S01E02 on the episode at its number, on a connection that is in use. */
    private function listInSonarr(): void
    {
        $this->exec("UPDATE connections SET enabled = 1 WHERE id = 2");
        $this->exec("INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at)
            SELECT id, 2, 'sonarr', '1020', '" . self::NOW . "', '" . self::NOW . "' FROM media_files WHERE file_path = '/tv/Some Show/S01E02.mkv'");
    }

    /**
     * Sonarr has the file named S01E02 on S02E01, as where it kept a release's own file name, so the
     * dialog of what a server shows wrong names the file by Sonarr's title of S02E01 and compares what
     * the server shows with it, as the server's cell does.
     */
    public function testAFileSonarrHasOnAnotherEpisodeThanItsNameNumbersHoldsThatEpisode(): void
    {
        $this->exec("INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES (102, 2, 'sonarr', '5102', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("UPDATE mediamanager_entries SET remote_file_id = 5102, release_date = '2011-05-18' WHERE media_entry_id = 2010");

        $held = self::assertSucceeded($this->repository()->atPaths(['/tv/Some Show/S01E02.mkv']))['/tv/Some Show/S01E02.mkv'][0];

        self::assertSame(['Three', 'Three', ['2011-05-18']], [$held->name, $held->sonarrName, $held->dates]);
        self::assertSame('', $held->whyNotKnown([], 'The Quicksand Girlfriend'), 'A server that shows the title at the number of the file name proves nothing, and it shows no ID to compare.');
        self::assertNull($held->whyNotKnown([], 'Three'));
    }

    /**
     * Two files named S01E02 share its entry, and Sonarr has one on S01E02 and the other on S02E01, so
     * each is named by Sonarr's own episode of it, and only the first is proved by the match of S01E02.
     */
    public function testEachOfTwoFilesOfOneEpisodeHoldsTheEpisodeSonarrHasItOn(): void
    {
        $this->knows('T2', '["Name"]');
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            SELECT 902, media_item_id, '/tv/Some Show/copy.S01E02.mkv', 'copy.S01E02.mkv', 'mkv', 1, 1, created_at FROM media_files WHERE id = 102");
        $this->exec("INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES (102, 2, 'sonarr', '5102', '" . self::NOW . "', '" . self::NOW . "'), (902, 2, 'sonarr', '5902', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec('UPDATE mediamanager_entries SET remote_file_id = 5102 WHERE media_entry_id = 1020');
        $this->exec('UPDATE mediamanager_entries SET remote_file_id = 5902 WHERE media_entry_id = 2010');

        $held = self::assertSucceeded($this->repository()->ofTitle(1));
        $own = $held['/tv/Some Show/S01E02.mkv'][0];
        $copy = $held['/tv/Some Show/copy.S01E02.mkv'][0];

        self::assertSame(['The Quicksand Girlfriend', 'Three'], [$own->sonarrName, $copy->sonarrName]);
        self::assertNull($own->whyNotKnown(['tmdb' => ['T2']], ''));
        self::assertNotNull($copy->whyNotKnown(['tmdb' => ['T2']], 'The Quicksand Girlfriend'), 'The match is of the other file.');
    }

    /**
     * A subtitle file beside a video is a file of the episode too and holds none, so the dialog of what a
     * server shows wrong never says the server holds no episode of it (lab guest 1325, Frasier's 24 .srt).
     */
    public function testASubtitleFileHoldsNoEpisode(): void
    {
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            SELECT 903, media_item_id, '/tv/Some Show/S01E02.en.srt', 'S01E02.en.srt', 'srt', 1, 1, created_at FROM media_files WHERE id = 102");

        $held = self::assertSucceeded($this->repository()->ofTitle(1));

        self::assertArrayHasKey('/tv/Some Show/S01E02.mkv', $held);
        self::assertArrayNotHasKey('/tv/Some Show/S01E02.en.srt', $held);
    }

    private function knows(string $providerId, string $proofs, string $state = 'sure'): void
    {
        $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, provider_ids_json, proofs_json, joined, created_at, updated_at)
            VALUES (1020, 'themoviedb', '{$state}', '{$providerId}', '[\"{$providerId}\"]', '{$proofs}', 1, '" . self::NOW . "', '" . self::NOW . "')");
    }

    /** Plex shows the file S01E02 as The Quicksand Girlfriend, the episode Sonarr has it under. */
    private function plexShowsSonarrsEpisode(): void
    {
        $this->exec("UPDATE connections SET enabled = 1 WHERE id = 2");
        $this->exec("UPDATE mediaserver_entries SET title = 'The Quicksand Girlfriend', tmdb_id = 'T2', originally_available_at = '2011-04-13', guid = 'plex://b' WHERE media_entry_id = 1020");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, guid, tmdb_id, created_at, updated_at) VALUES (1, 2, 'plex', '901', 'plex://show/1', 1, '" . self::NOW . "', '" . self::NOW . "')");
    }

    private function plan(): EpisodeOrderPlan
    {
        $server = $this->orderServers()->create($this->connection());
        self::assertNotNull($server);
        $target = new OrderTarget(1, 'Some Show', ['900']);
        $shows = self::assertSucceeded($this->planner()->shows($server, $target));

        return self::assertSucceeded($this->planner()->plan($server, $target, $shows, self::BLU_RAY));
    }

    private function fileTwo(EpisodeOrderPlan $plan): PlannedEpisode
    {
        $file = array_find($plan->of(), static fn(PlannedEpisode $episode): bool => $episode->now->remoteId === '5102');
        self::assertNotNull($file);

        return $file;
    }

    private function repository(): HeldEpisodeRepository
    {
        return new HeldEpisodeRepository($this->main, $this->logger, $this->factory, $this->providerTitles());
    }

    private function guard(): ShownEpisodeRepository
    {
        return new ShownEpisodeRepository($this->main, $this->logger, $this->factory, $this->providerTitles());
    }

    protected function providerTitles(): MetadataProviderTitlesRegistry
    {
        $tmdb = self::createStub(MetadataProviderTitles::class);
        $tmdb->method('idScheme')->willReturn(ExternalIdScheme::Tmdb);

        return new MetadataProviderTitlesRegistry(['themoviedb' => $tmdb]);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Integration\MediaManager;

use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\SonarrEpisodeClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrSyncService;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Utils\RowCast;
use App\MediaManager\MediaManagerSyncStats;
use App\MediaManager\SonarrFilePlacer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Library\EpisodeLibraryTest;
use Tests\Support\Library\StandInSonarr;
use Tests\Support\Logging\SpyLogger;

/**
 * A file is on the episode Sonarr has it on, whatever its name says, as soon as a sync has read it there, and
 * it stays there. A file Sonarr does not have, or has not read since a person renamed it, goes by its name.
 *
 * The scans and the syncs run over the application's container, with a Sonarr that answers from this process.
 */
#[CoversClass(SonarrFilePlacer::class)]
final class SonarrPlacedFilesTest extends EpisodeLibraryTest
{
    private const string GUEST = 'Goedam.S01E02.Bluray-1080p.mkv';

    private ?StandInSonarr $sonarr = null;
    private int $connection = 1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr'), (2, 'sonarr-2', 'Sonarr 4K', 'sonarr'), (3, 'plex-1', 'Plex', 'plex')");
        $this->season();
    }

    #[\Override]
    protected function definitions(): array
    {
        $this->sonarr = new StandInSonarr($this->series . '/Goedam (2020)', [
            'S00E01' => 'Making Of', 'S01E01' => 'Nightmare', 'S01E02' => 'Destination', 'S01E03' => 'Special Guest', 'S01E04' => 'Birth', 'S01E05' => 'Crack', 'S2020E03' => 'Daily',
        ]);
        $contexts = self::createStub(ServarrContextProcessor::class);
        $contexts->method('create')->willReturnCallback($this->context(...));
        $http = self::createStub(HttpClient::class);
        $answer = function (string $url): array {
            [$status, $body] = $this->sonarr()->answer($url);

            return ['ok' => $status === 200, 'status' => $status, 'body' => $body, 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json', 'headers' => []];
        };
        $http->method('get')->willReturnCallback($answer);
        $http->method('getToStream')->willReturnCallback(static function (string $url, mixed $sink) use ($answer): array {
            self::assertIsResource($sink);
            $result = $answer($url);
            fwrite($sink, $result['body']);

            return ['body' => ''] + $result;
        });

        return [ServarrContextProcessor::class => $contexts, HttpClient::class => $http];
    }

    public function testASyncPutsAFileOnTheEpisodeSonarrHasItOnWhateverItsNameSays(): void
    {
        $this->add(self::GUEST, 'guest');
        $this->scan();
        self::assertSame([self::GUEST => ['S01E02']], $this->places(), 'A scan alone has only the name to go by.');

        $this->has(self::GUEST, ['S01E03']);
        $stats = $this->sync();

        self::assertSame([self::GUEST => ['S01E03']], $this->places());
        self::assertContains('S01E02', $this->episodes(), 'The episode the file leaves keeps its row.');
        self::assertContains($this->entry('S01E02'), $stats->changedRows()->entryIds(), 'The series is matched again by the episode the file left.');
        self::assertContains($this->entry('S01E03'), $stats->changedRows()->entryIds());
    }

    public function testItAsksSonarrNothingMoreThanTheSyncDoes(): void
    {
        $this->add(self::GUEST, 'guest');
        $this->scan();
        $this->has(self::GUEST, ['S01E02']);
        $this->sync();
        $this->sonarr()->asked = [];
        $this->sync();
        $plain = count($this->sonarr()->asked);
        $this->has(self::GUEST, ['S01E03']);
        $this->sonarr()->asked = [];

        $this->sync();

        self::assertCount($plain, $this->sonarr()->asked);
    }

    public function testASecondSyncAndASecondScanMoveNothing(): void
    {
        $this->add(self::GUEST, 'guest');
        $this->scan();
        $this->has(self::GUEST, ['S01E03']);
        $this->sync();
        $item = $this->item(self::GUEST);
        $before = $this->rows('SELECT * FROM media_entry_items ORDER BY media_item_id, position');

        $stats = $this->sync();
        $this->scan();
        $this->scan(files: [$this->season . '/' . self::GUEST]);

        self::assertSame([], $stats->changedRows()->entryIds());
        self::assertSame($item, $this->item(self::GUEST));
        self::assertSame($before, $this->rows('SELECT * FROM media_entry_items ORDER BY media_item_id, position'));
    }

    public function testAFileOfTwoEpisodesIsOnBoth(): void
    {
        $this->add(self::GUEST, 'two episodes');
        $this->scan();
        $this->has(self::GUEST, ['S01E03', 'S01E04']);
        $this->sync();
        self::assertSame([self::GUEST => ['S01E03', 'S01E04']], $this->places());

        $this->has(self::GUEST, ['S01E04']);
        $this->sync();
        self::assertSame([self::GUEST => ['S01E04']], $this->places());
    }

    /** Sonarr has each on an episode of its own, though both names say S01E02. */
    public function testOneOfTwoFilesNamedForAnEpisodeMovesAndTheOtherStays(): void
    {
        $this->add('Goedam - S01E02 - Destination.mkv', 'destination');
        $this->add(self::GUEST, 'guest');
        $this->scan();
        $this->answer('S01E02', 'destination');
        $this->has('Goedam - S01E02 - Destination.mkv', ['S01E02']);
        $this->has(self::GUEST, ['S01E03']);

        $this->sync();

        self::assertSame(['Goedam - S01E02 - Destination.mkv' => ['S01E02'], self::GUEST => ['S01E03']], $this->places());
        self::assertSame(['S01E02' => 'destination'], $this->answers(), 'The match a person chose stays with the file that stayed.');
    }

    /** A copy Sonarr does not have stays where it is, and the file Sonarr has takes its own line to the episode, because two files are never versions of one line. */
    public function testAFileTakesItsOwnLineToAnEpisodeAnotherFileHolds(): void
    {
        $this->add('Goedam - S01E03 - Special Guest.mkv', 'a copy');
        $this->add(self::GUEST, 'guest');
        $this->scan();
        $this->has(self::GUEST, ['S01E03']);

        $this->sync();

        self::assertSame(['Goedam - S01E03 - Special Guest.mkv' => ['S01E03'], self::GUEST => ['S01E03']], $this->places());
        self::assertNotSame($this->item('Goedam - S01E03 - Special Guest.mkv'), $this->item(self::GUEST));
    }

    public function testTwoFilesOnEachOthersEpisodesSwapAndTakeTheirChosenMatchesAlong(): void
    {
        $this->add('Goedam - S01E02.mkv', 'guest');
        $this->add('Goedam - S01E03.mkv', 'destination');
        $this->scan();
        $this->answer('S01E02', 'guest');
        $this->answer('S01E03', 'destination');
        $this->has('Goedam - S01E02.mkv', ['S01E03']);
        $this->has('Goedam - S01E03.mkv', ['S01E02']);

        $this->sync();

        self::assertSame(['Goedam - S01E02.mkv' => ['S01E03'], 'Goedam - S01E03.mkv' => ['S01E02']], $this->places());
        self::assertSame(['S01E02' => 'destination', 'S01E03' => 'guest'], $this->answers());
        $this->sync();
        self::assertSame(['Goedam - S01E02.mkv' => ['S01E03'], 'Goedam - S01E03.mkv' => ['S01E02']], $this->places());
    }

    public function testASpecialIsOnTheSpecialSonarrHasItOn(): void
    {
        $this->add(self::GUEST, 'making of');
        $this->scan();
        $this->has(self::GUEST, ['S00E01']);
        $this->sync();

        self::assertSame([self::GUEST => ['S00E01']], $this->places());
    }

    public function testTheSubtitlesOfTheFileGoAlongAlsoWhenTheirNamesHoldTheOldNumber(): void
    {
        $this->add('Goedam - S01E02 - Destination.mkv', 'destination');
        $this->add('Goedam - S01E02 - Destination.en.srt', 'of destination');
        $this->add(self::GUEST, 'guest');
        $this->add('Goedam.S01E02.Bluray-1080p.en.srt', 'of the guest');
        $this->scan();
        $this->has('Goedam - S01E02 - Destination.mkv', ['S01E02']);
        $this->has(self::GUEST, ['S01E03']);
        $this->sync();
        $expected = [
            'Goedam - S01E02 - Destination.en.srt' => ['S01E02'],
            'Goedam - S01E02 - Destination.mkv'    => ['S01E02'],
            'Goedam.S01E02.Bluray-1080p.en.srt'    => ['S01E03'],
            self::GUEST                            => ['S01E03'],
        ];
        self::assertSame($expected, $this->places());

        // One that arrives later rides the video of its name, not the episode its number gives.
        $this->add('Goedam.S01E02.Bluray-1080p.ko.srt', 'korean');
        $this->add('Goedam - S01E02 - Destination.ko.srt', 'korean destination');
        $this->scan();
        self::assertSame(['S01E03'], $this->places()['Goedam.S01E02.Bluray-1080p.ko.srt']);
        self::assertSame(['S01E02'], $this->places()['Goedam - S01E02 - Destination.ko.srt']);
    }

    /** A subtitle that names only the episode belongs to the one video of that number in its folder. */
    public function testASubtitleOfTheNumberAloneGoesWithTheOnlyVideoOfThatNumber(): void
    {
        $this->add(self::GUEST, 'guest');
        $this->scan();
        $this->has(self::GUEST, ['S01E03']);
        $this->sync();

        $this->add('Goedam.S01E02.en.srt', 'english');
        $this->add('Subs/Goedam.S01E02.Bluray-1080p.ko.srt', 'korean');
        $this->scan();

        self::assertSame([['S01E03'], ['S01E03']], [$this->places()['Goedam.S01E02.en.srt'], $this->places()['Goedam.S01E02.Bluray-1080p.ko.srt']]);
    }

    public function testAFileThatReplacesItAtItsPathStaysOnTheEpisode(): void
    {
        $this->add(self::GUEST, 'guest');
        $this->scan();
        $this->has(self::GUEST, ['S01E03']);
        $this->sync();
        $item = $this->item(self::GUEST);

        $this->add(self::GUEST, 'a better version of the guest');
        $this->scan();
        self::assertSame([self::GUEST => ['S01E03']], $this->places(), 'It never goes to the episode of its name and back.');
        self::assertSame($item, $this->item(self::GUEST), 'Its history goes on.');

        // Sonarr still lists the size of the version before.
        $this->sync();
        self::assertSame([self::GUEST => ['S01E03']], $this->places());

        $this->has(self::GUEST, ['S01E04']);
        $this->sync();
        self::assertSame([self::GUEST => ['S01E04']], $this->places(), 'Sonarr says otherwise.');
    }

    /** A person's rename counts until Sonarr has read the file again, and an old record never puts it back. */
    public function testAFileRenamedOutsideSonarrGoesByItsNewNameUntilSonarrHasReadItAgain(): void
    {
        $this->add(self::GUEST, 'guest');
        $this->scan();
        $this->has(self::GUEST, ['S01E03']);
        $this->sync();

        $this->move(self::GUEST, 'Goedam - S01E04.mkv');
        $this->scan();
        $this->sync();
        self::assertSame(['Goedam - S01E04.mkv' => ['S01E04']], $this->places());

        $this->sonarr()->forget($this->season . '/' . self::GUEST);
        $this->has('Goedam - S01E04.mkv', ['S01E05']);
        $this->sync();
        self::assertSame(['Goedam - S01E04.mkv' => ['S01E05']], $this->places());
    }

    /** Each path still holds a file Sonarr lists, and its record is of the file that was there before. */
    public function testTwoFilesWhoseNamesAPersonSwappedGoByTheirNewNames(): void
    {
        $this->add('Goedam S01E02.mkv', 'the special guest');
        $this->add('Goedam S01E03.mkv', 'destination');
        $this->scan();
        $this->has('Goedam S01E02.mkv', ['S01E03']);
        $this->has('Goedam S01E03.mkv', ['S01E02']);
        $this->sync();
        self::assertSame(['Goedam S01E02.mkv' => ['S01E03'], 'Goedam S01E03.mkv' => ['S01E02']], $this->places());

        $this->move('Goedam S01E02.mkv', 'between.tmp');
        $this->move('Goedam S01E03.mkv', 'Goedam S01E02.mkv');
        $this->move('between.tmp', 'Goedam S01E03.mkv');
        $this->scan();
        $byName = ['Goedam S01E02.mkv' => ['S01E02'], 'Goedam S01E03.mkv' => ['S01E03']];
        self::assertSame($byName, $this->places());
        $this->sync();
        self::assertSame($byName, $this->places(), 'The old records put neither back.');

        $this->has('Goedam S01E02.mkv', ['S01E02']);
        $this->has('Goedam S01E03.mkv', ['S01E03']);
        $this->sync();
        self::assertSame($byName, $this->places());
    }

    public function testAFileSonarrDoesNotHaveAndASonarrThatDoesNotAnswerMoveNothing(): void
    {
        $this->add(self::GUEST, 'guest');
        $this->add('Goedam - S01E05.mkv', 'not in Sonarr');
        $this->scan();
        $this->has(self::GUEST, ['S01E03']);
        $this->sync();
        $places = ['Goedam - S01E05.mkv' => ['S01E05'], self::GUEST => ['S01E03']];
        self::assertSame($places, $this->places());

        $this->has(self::GUEST, ['S01E04']);
        $this->sonarr()->down = true;
        $this->sync();
        self::assertSame($places, $this->places());

        $this->sonarr()->down = false;
        $this->sonarr()->forget($this->season . '/' . self::GUEST);
        $this->sync();
        self::assertSame($places, $this->places(), 'A file Sonarr let go of stays where it is.');
    }

    /** A connection that is off gives no episode, though its rows stay. */
    public function testASonarrThatIsOffMovesNothing(): void
    {
        $this->add(self::GUEST, 'guest');
        $this->scan();
        $this->has(self::GUEST, ['S01E03']);
        $this->db()->exec('UPDATE connections SET enabled = 0 WHERE id = 1');
        $this->sync();

        self::assertSame([self::GUEST => ['S01E02']], $this->places());
    }

    /** A library folder has one Sonarr, so of two that hold the series that one decides, and what the other said moves nothing. */
    public function testOfTwoSonarrsTheOneOfTheLibraryFolderDecides(): void
    {
        $this->add(self::GUEST, 'guest');
        $this->scan();
        $this->has(self::GUEST, ['S01E03']);
        $this->sync();
        $this->connection = 2;
        $this->has(self::GUEST, ['S01E04']);
        foreach (['the folder was given the other Sonarr', 'a second sync'] as $when) {
            $this->sync();
            self::assertSame([self::GUEST => ['S01E04']], $this->places(), $when);
        }
    }

    /** A daily file named by its air date holds no number Tabularr reads. */
    public function testAFileWhoseNameHoldsNoNumberIsOnTheEpisodeSonarrHasItOn(): void
    {
        $this->add('Goedam.2020.12.04.Guest.mkv', 'daily');
        $this->add('Goedam.2020.12.04.Guest.en.srt', 'english');
        $this->add('Goedam.2020.12.05.Guest.mkv', 'two days');
        $this->scan();
        self::assertSame(['S00E00'], $this->places()['Goedam.2020.12.04.Guest.mkv'], 'The file is on no episode.');

        $this->has('Goedam.2020.12.04.Guest.mkv', ['S2020E03']);
        $this->has('Goedam.2020.12.05.Guest.mkv', ['S01E04', 'S01E05']);
        $this->sync();

        $expected = ['Goedam.2020.12.04.Guest.en.srt' => ['S2020E03'], 'Goedam.2020.12.04.Guest.mkv' => ['S2020E03'], 'Goedam.2020.12.05.Guest.mkv' => ['S01E04', 'S01E05']];
        self::assertSame($expected, $this->places());
        $this->sync();
        $this->scan();
        self::assertSame($expected, $this->places());
    }

    /** What the media servers show of a file goes along, so a cell shows it before the server is read again. */
    public function testWhatAMediaServerShowsOfTheFileGoesAlong(): void
    {
        $this->add('Goedam - S01E02 - Destination.mkv', 'destination');
        $this->add(self::GUEST, 'guest');
        $this->add('Goedam - S01E05.mkv', 'nightmare');
        $this->scan();
        $this->serverShows('Goedam - S01E05.mkv', 'S01E05', 'alone');
        $this->serverShows('Goedam - S01E02 - Destination.mkv', 'S01E02', 'both');
        $this->serverShows(self::GUEST, null, 'both');
        $this->has('Goedam - S01E02 - Destination.mkv', ['S01E02']);
        $this->has(self::GUEST, ['S01E03']);
        $this->has('Goedam - S01E05.mkv', ['S01E01']);

        $this->sync();

        self::assertSame([
            ['remote_id' => 'alone', 'media_entry_id' => $this->entry('S01E01')],
            ['remote_id' => 'both', 'media_entry_id' => $this->entry('S01E02')],
        ], $this->rows('SELECT remote_id, media_entry_id FROM mediaserver_entries ORDER BY remote_id'), 'The row of two files stays with the one that stayed.');
    }

    /** What an NFO file says is of the episode its video is on, so the file that says S01E03 speaks for it now. */
    public function testWhatTheNfoFileBesideTheVideoSaysGoesToItsEpisode(): void
    {
        $this->add(self::GUEST, 'guest');
        $this->scan();
        $nfo = $this->season . '/Goedam.S01E02.Bluray-1080p.nfo';
        $this->db()->exec("INSERT INTO nfo_files (id, file_path, role_kind, media_title_id, file_size, file_mtime, state_kind, read_owed, created_at, updated_at) VALUES (1, '{$nfo}', 'episode', 1, 1, 1, 'read', 0, 'n', 'n')");
        $this->db()->exec("INSERT INTO nfo_entries (nfo_file_id, position, media_title_id, numbers_fit, volume_number, entry_number, title, created_at, updated_at) VALUES (1, 1, 1, 0, 1, 3, 'Special Guest', 'n', 'n')");
        $this->has(self::GUEST, ['S01E03']);
        $this->sync();

        self::assertSame([['media_entry_id' => $this->entry('S01E03'), 'numbers_fit' => 1, 'is_winner' => 1]], $this->rows('SELECT media_entry_id, numbers_fit, is_winner FROM nfo_entries'));
    }

    /** A person marks a subtitle checked against its video, and a file that leaves another copy of its episode keeps its line and the checks on it. */
    public function testTheSubtitleChecksOfAFileThatLeavesAnotherCopyGoAlong(): void
    {
        $this->add('Goedam - S01E02 - Destination.mkv', 'destination');
        $this->add(self::GUEST, 'guest');
        $this->scan();
        $from = $this->item(self::GUEST);
        $this->db()->exec("INSERT INTO media_subtitle_checks (media_item_id, subtitle_kind, subtitle_hash, video_edge_hash, video_size, check_kind, checked_at)
            SELECT media_item_id, 'track', filename, edge_hash, file_size, 'person', 'n' FROM media_files");
        $this->has('Goedam - S01E02 - Destination.mkv', ['S01E02']);
        $this->has(self::GUEST, ['S01E03']);
        $this->sync();

        self::assertSame($from, $this->item(self::GUEST));
        self::assertNotSame($from, $this->item('Goedam - S01E02 - Destination.mkv'));
        self::assertSame([['subtitle_hash' => self::GUEST]], $this->rows('SELECT subtitle_hash FROM media_subtitle_checks WHERE media_item_id = ' . $this->item(self::GUEST)));
    }

    /** The bytes of a file a person renamed and Tabularr then rewrote are new at every path, and the record is still of the file before both. */
    public function testAFileRenamedOutsideSonarrAndThenRewrittenGoesByItsNewNameUntilSonarrHasReadItAgain(): void
    {
        $this->swappedOutsideSonarr();
        $this->add('Goedam S01E02.mkv', 'destination with a track removed');
        $this->scan();
        $this->sync();

        $byName = ['Goedam S01E02.mkv' => ['S01E02'], 'Goedam S01E03.mkv' => ['S01E03']];
        self::assertSame($byName, $this->places(), 'The record of the special guest puts the rewritten file nowhere.');

        $this->add('Goedam S01E02.mkv', 'destination with a track removed and its subtitles cleaned');
        $this->scan();
        $this->sync();
        self::assertSame($byName, $this->places(), 'A second rewrite changes nothing of it.');

        $this->has('Goedam S01E02.mkv', ['S01E04']);
        $this->sync();
        self::assertSame(['S01E04'], $this->places()['Goedam S01E02.mkv'], 'Sonarr has read it again.');
    }

    public function testAFileRewrittenAndThenRenamedOutsideSonarrGoesByItsNewName(): void
    {
        $this->add('Goedam S01E02.mkv', 'the special guest');
        $this->add('Goedam S01E03.mkv', 'destination');
        $this->scan();
        $this->has('Goedam S01E02.mkv', ['S01E03']);
        $this->has('Goedam S01E03.mkv', ['S01E02']);
        $this->sync();
        $this->add('Goedam S01E03.mkv', 'destination with a track removed');
        $this->scan();
        $this->sync();
        self::assertSame(['S01E02'], $this->places()['Goedam S01E03.mkv'], 'A rewrite alone keeps it where Sonarr has it.');

        $this->swap();
        $this->scan();
        $this->sync();

        self::assertSame(['Goedam S01E02.mkv' => ['S01E02'], 'Goedam S01E03.mkv' => ['S01E03']], $this->places());
    }

    /** Sonarr has read the swapped files, and then Tabularr rewrites one, so the record is of the file that is there. */
    public function testAFileRewrittenAfterSonarrReadItsNewPathStaysWhereSonarrHasIt(): void
    {
        $this->swappedOutsideSonarr();
        $this->has('Goedam S01E02.mkv', ['S01E04']);
        $this->has('Goedam S01E03.mkv', ['S01E05']);
        $this->add('Goedam S01E02.mkv', 'destination with a track removed');
        $this->scan();
        $this->sync();

        self::assertSame(['Goedam S01E02.mkv' => ['S01E04'], 'Goedam S01E03.mkv' => ['S01E05']], $this->places());
    }

    /** Two names swapped and swapped back, with Sonarr's read of the folder between the two. */
    public function testAFileRenamedBackAfterSonarrReadTheFolderGoesByItsName(): void
    {
        $this->swappedOutsideSonarr();
        $this->has('Goedam S01E02.mkv', ['S01E04']);
        $this->has('Goedam S01E03.mkv', ['S01E05']);
        $this->sync();
        $this->swap();
        $this->scan();
        $this->sync();

        self::assertSame(['Goedam S01E02.mkv' => ['S01E02'], 'Goedam S01E03.mkv' => ['S01E03']], $this->places());
    }

    public function testASyncBeforeTheScanOfARenameLeavesTheFilesWhereTheScanThenPutsThem(): void
    {
        $this->add('Goedam S01E02.mkv', 'the special guest');
        $this->add('Goedam S01E03.mkv', 'destination');
        $this->scan();
        $this->has('Goedam S01E02.mkv', ['S01E03']);
        $this->has('Goedam S01E03.mkv', ['S01E02']);
        $this->sync();
        $this->swap();
        // Sonarr reads the folder first and keeps each path on its episode.
        $this->has('Goedam S01E02.mkv', ['S01E03']);
        $this->has('Goedam S01E03.mkv', ['S01E02']);
        $this->sync();
        $this->scan();
        $this->sync();
        $expected = ['Goedam S01E02.mkv' => ['S01E03'], 'Goedam S01E03.mkv' => ['S01E02']];
        self::assertSame($expected, $this->places());
        $this->scan();
        $this->sync();
        self::assertSame($expected, $this->places());
    }

    public function testAnUpgradeOfTheSameSizeAtThePathStaysOnTheEpisode(): void
    {
        $this->add(self::GUEST, 'version one');
        $this->scan();
        $this->has(self::GUEST, ['S01E03']);
        $this->sync();
        $this->add(self::GUEST, 'version two');
        $this->scan();
        $this->sync();

        self::assertSame([self::GUEST => ['S01E03']], $this->places());
    }

    public function testAFileSonarrHasOnNoEpisodeStaysWhereItIs(): void
    {
        $this->add(self::GUEST, 'guest');
        $this->scan();
        $this->has(self::GUEST, ['S01E03']);
        $this->sync();
        $this->has(self::GUEST, []);
        $this->sync();
        $this->scan();

        self::assertSame([self::GUEST => ['S01E03']], $this->places());
    }

    /** Where Sonarr put the file is kept on the file, so nothing puts it back once Sonarr is off or gone. */
    public function testAFileStaysWhereSonarrPutItAfterSonarrIsOffOrRemoved(): void
    {
        $this->add(self::GUEST, 'guest');
        $this->scan();
        $this->has(self::GUEST, ['S01E03']);
        $this->sync();

        $this->db()->exec('UPDATE connections SET enabled = 0 WHERE id = 1');
        $this->add(self::GUEST, 'a better version of the guest');
        $this->scan();
        self::assertSame([self::GUEST => ['S01E03']], $this->places(), 'off');

        foreach (['mediamanager_files', 'mediamanager_entries', 'mediamanager_titles'] as $table) {
            $this->db()->exec('DELETE FROM ' . $table);
        }
        $this->add(self::GUEST, 'the best version of the guest there is');
        $this->scan();
        self::assertSame([self::GUEST => ['S01E03']], $this->places(), 'removed');
    }

    /** Of two versions of an episode, each with a version before it, only the one that leaves takes its own along. */
    public function testOnlyTheFilesOwnHistoryGoesAlong(): void
    {
        $this->add('Goedam - S01E02 - Destination.mkv', 'destination');
        $this->add(self::GUEST, 'guest');
        $this->scan();
        $this->add('Goedam - S01E02 - Destination.mkv', 'destination again');
        $this->add(self::GUEST, 'the guest again');
        $this->scan();
        $this->has('Goedam - S01E02 - Destination.mkv', ['S01E02']);
        $this->has(self::GUEST, ['S01E03']);
        $this->sync();

        $versions = fn(string $name): array => array_column($this->rows("SELECT file_size FROM media_files WHERE media_item_id = {$this->item($name)} ORDER BY id"), 'file_size');
        self::assertSame([strlen('guest'), strlen('the guest again')], $versions(self::GUEST));
        self::assertSame([strlen('destination'), strlen('destination again')], $versions('Goedam - S01E02 - Destination.mkv'));
    }

    /** A choice is of an episode, so a file of two that becomes one of them leaves the other's choice on the other. */
    public function testADoubleEpisodeThatBecomesASingleOneAndBackKeepsEachEpisodesChoice(): void
    {
        $this->add(self::GUEST, 'two episodes');
        $this->add('Goedam.S01E02.Bluray-1080p.en.srt', 'english');
        $this->scan();
        $this->has(self::GUEST, ['S01E03', 'S01E04']);
        $this->sync();
        $this->answer('S01E03', 'guest');
        $this->answer('S01E04', 'birth');
        $this->has(self::GUEST, ['S01E04']);
        $this->sync();
        self::assertSame([['S01E04'], ['S01E04']], [$this->places()[self::GUEST], $this->places()['Goedam.S01E02.Bluray-1080p.en.srt']]);
        self::assertSame(['S01E03' => 'guest', 'S01E04' => 'birth'], $this->answers());

        $this->has(self::GUEST, ['S01E03', 'S01E04']);
        $this->sync();
        self::assertSame([['S01E03', 'S01E04'], ['S01E03', 'S01E04']], [$this->places()[self::GUEST], $this->places()['Goedam.S01E02.Bluray-1080p.en.srt']]);
        self::assertSame(['S01E03' => 'guest', 'S01E04' => 'birth'], $this->answers());
    }

    /**
     * A name of two episodes says nothing a scan may set against Sonarr, which has the file on one of them, so no
     * library scan puts the file on the other, and no new link of an episode it left is kept.
     */
    #[DataProvider('namesOfTwoEpisodes')]
    public function testAFileNamedForTwoEpisodesStaysOnTheOneSonarrHasItOn(string $name): void
    {
        $this->add($name, 'two episodes by its name');
        $this->scan();
        self::assertSame([$name => ['S01E02', 'S01E03']], $this->places(), 'A new file goes by its name.');
        $this->has($name, ['S01E02']);
        $this->sync();
        $left = $this->rows('SELECT * FROM media_entry_item_spans ORDER BY media_item_id, media_entry_id');

        foreach ([[], [$this->season . '/' . $name], []] as $files) {
            $this->scan($files);
            self::assertSame([$name => ['S01E02']], $this->places(), 'After a scan.');
            $this->sync();
            self::assertSame([$name => ['S01E02']], $this->places(), 'After a read of Sonarr.');
        }

        self::assertSame($left, $this->rows('SELECT * FROM media_entry_item_spans ORDER BY media_item_id, media_entry_id'), 'No scan adds a link of an episode the file left.');
    }

    /** @return iterable<string, array{string}> */
    public static function namesOfTwoEpisodes(): iterable
    {
        yield 'Extend' => ['Goedam - S01E02-03.mkv'];
        yield 'Duplicate' => ['Goedam - S01E02.S01E03.mkv'];
        yield 'Repeat' => ['Goedam - S01E02E03.mkv'];
        yield 'Scene' => ['Goedam - S01E02-E03.mkv'];
        yield 'Duplicate with a hyphen' => ['Goedam - S01E02 - S01E03.mkv'];
    }

    /** Another copy of the same bytes did not leave its path, so nothing was renamed to the path of the file. */
    public function testAFileWhoseCopyStaysBesideItStaysOnTheEpisodeWhenItsTimeChanges(): void
    {
        $this->add(self::GUEST, 'the same bytes');
        $this->scan();
        $this->add('Goedam - S01E05 - Copy.mkv', 'the same bytes');
        $this->scan();
        $this->has(self::GUEST, ['S01E03']);
        $this->sync();

        $this->add(self::GUEST, 'the same bytes');
        $this->scan();

        self::assertSame(['Goedam - S01E05 - Copy.mkv' => ['S01E05'], self::GUEST => ['S01E03']], $this->places());
    }

    /** A share that went away and came back, with the file as it was. */
    public function testAFileThatWasMissingAndCameBackStaysOnTheEpisode(): void
    {
        $this->add(self::GUEST, 'guest');
        $this->add('Goedam - S01E05.mkv', 'crack');
        $this->scan();
        $this->has(self::GUEST, ['S01E03']);
        $this->sync();

        $path = $this->season . '/' . self::GUEST;
        $time = (int) filemtime($path);
        self::assertTrue(unlink($path));
        $this->scan();
        file_put_contents($path, 'guest');
        touch($path, $time);
        clearstatcache();
        $this->scan();

        self::assertSame(['S01E03'], $this->places()[self::GUEST]);
    }

    /** The file keeps its name and its bytes, so a new name of its folder says nothing about its episode. */
    public function testAFileWhoseTitleFolderIsRenamedStaysOnTheEpisode(): void
    {
        $this->add(self::GUEST, 'guest');
        $this->scan();
        $this->has(self::GUEST, ['S01E03']);
        $this->sync();

        self::assertTrue(rename($this->series . '/Goedam (2020)', $this->series . '/Goedam'));
        clearstatcache();
        $this->scan();

        self::assertSame([self::GUEST => ['S01E03']], $this->places());
    }

    /** A corrected title depth gives the file another title, and the file itself stays as it was. */
    public function testAFileThatACorrectedTitleDepthGivesAnotherTitleStaysOnTheEpisode(): void
    {
        $this->add(self::GUEST, 'guest');
        $this->add('Goedam.S01E02.Bluray-1080p.en.srt', 'english');
        $this->add('Goedam - S01E05.mkv', 'crack');
        $this->scan();
        $this->has(self::GUEST, ['S01E03']);
        $this->sync();

        $this->db()->exec("UPDATE media_titles SET title_path = '" . $this->series . "/Deeper/Goedam'");
        $this->scan();

        self::assertSame(['Goedam - S01E05.mkv' => ['S01E05'], 'Goedam.S01E02.Bluray-1080p.en.srt' => ['S01E03'], self::GUEST => ['S01E03']], $this->places());
        self::assertSame(2, $this->number('SELECT COUNT(*) FROM media_titles'), 'The files went to another title.');
    }

    /** Moved alone into another series, whose folder was there, the file is an episode of that series, so its name decides. */
    public function testAFileMovedAloneIntoAnotherSeriesGoesByItsName(): void
    {
        $this->add(self::GUEST, 'guest');
        $this->add('Goedam - S01E05.mkv', 'crack');
        $this->scan();
        $this->has(self::GUEST, ['S01E03']);
        $this->sync();

        mkdir($this->series . '/Haneul/Season 01', 0777, true);
        self::assertTrue(rename($this->season . '/' . self::GUEST, $this->series . '/Haneul/Season 01/' . self::GUEST));
        clearstatcache();
        $this->scan();

        self::assertSame(['S01E02'], $this->places()[self::GUEST]);
    }

    /**
     * Get Recent Changes can read a title moments after its import, before a library scan added the
     * file. The path mappings are right then, so nothing blames them, and the file gets its quality,
     * its custom formats, and its release group once the scan has added it.
     */
    public function testAFileNoScanHasAddedYetIsNotBlamedOnThePathMappingsAndGetsItsReleaseOnceAScanAddsIt(): void
    {
        $this->add('Goedam S01E01.mkv', 'the file the import replaced');
        $this->scan();
        unlink($this->season . '/Goedam S01E01.mkv');
        $this->add(self::GUEST, 'the import');
        $this->has(self::GUEST, ['S01E02']);

        $stats = $this->sync();

        self::assertSame([1, 0], [$stats->getFilesFetched(), $stats->getFilesMatched()]);
        self::assertSame([], $this->linesNaming(LogLevel::Warning, 'path mapping'));
        self::assertCount(1, $this->linesNaming(LogLevel::Debug, 'the files are on the disk where Tabularr looks for them'));

        $this->scan();
        $this->sync();
        self::assertSame(
            [['filename' => self::GUEST, 'quality_name' => 'Bluray-1080p', 'release_group' => 'STANDIN', 'custom_format' => 'Remaster']],
            $this->rows('SELECT mf.filename, m.quality_name, m.release_group, f.name AS custom_format FROM mediamanager_files m JOIN media_files mf ON mf.id = m.media_file_id
                LEFT JOIN mediamanager_file_custom_formats l ON l.mediamanager_file_id = m.id LEFT JOIN mediamanager_custom_formats f ON f.id = l.mediamanager_custom_format_id WHERE mf.deleted_at IS NULL'),
        );
    }

    /** A file that is not on the disk where the path mappings point is what a wrong path mapping looks like. */
    public function testAFileThatIsNotOnTheDiskAtItsMappedPathIsStillBlamedOnThePathMappings(): void
    {
        $this->add('Goedam S01E01.mkv', 'a file Sonarr does not list');
        $this->scan();
        $this->sonarr()->has($this->season . '/' . self::GUEST, 100, ['S01E02']);

        $this->sync();

        $warnings = $this->linesNaming(LogLevel::Warning, 'path mapping');
        self::assertCount(1, $warnings);
        self::assertStringStartsWith('None of 1 file record from Sonarr/Radarr/Lidarr matches a file in the library, and none of the files is on the disk where Tabularr looks for it. ', $warnings[0]);
    }

    /** @return list<string> */
    private function linesNaming(LogLevel $level, string $words): array
    {
        $logger = $this->container()->get(LoggerInterface::class);
        self::assertInstanceOf(SpyLogger::class, $logger);

        return array_values(array_filter($logger->messagesAt($level), static fn(string $line): bool => str_contains($line, $words)));
    }

    private function swappedOutsideSonarr(): void
    {
        $this->add('Goedam S01E02.mkv', 'the special guest');
        $this->add('Goedam S01E03.mkv', 'destination');
        $this->scan();
        $this->has('Goedam S01E02.mkv', ['S01E03']);
        $this->has('Goedam S01E03.mkv', ['S01E02']);
        $this->sync();
        $this->swap();
        $this->scan();
        $this->sync();
        self::assertSame(['Goedam S01E02.mkv' => ['S01E02'], 'Goedam S01E03.mkv' => ['S01E03']], $this->places());
    }

    private function swap(): void
    {
        $this->move('Goedam S01E02.mkv', 'between.tmp');
        $this->move('Goedam S01E03.mkv', 'Goedam S01E02.mkv');
        $this->move('between.tmp', 'Goedam S01E03.mkv');
    }

    private function sonarr(): StandInSonarr
    {
        self::assertNotNull($this->sonarr);

        return $this->sonarr;
    }

    private function context(): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);

        return new ServarrContext($meta, $this->series . '/Goedam (2020)', 'http://sonarr.fixture', 'fixture-token', $this->connection, 'Sonarr');
    }

    private function add(string $name, string $bytes): void
    {
        $this->write($this->season . '/' . $name, $bytes);
    }

    /** @param list<string> $episodes */
    private function has(string $name, array $episodes): void
    {
        clearstatcache();
        $this->sonarr()->has($this->season . '/' . $name, (int) filesize($this->season . '/' . $name), $episodes);
    }

    private function sync(): MediaManagerSyncStats
    {
        $service = $this->container()->get(ServarrSyncService::class);
        self::assertInstanceOf(ServarrSyncService::class, $service);
        // Each client keeps an answer for the process, which a later run of the app does not have.
        $files = $this->container()->get(ServarrFilesClient::class);
        self::assertInstanceOf(ServarrFilesClient::class, $files);
        $files->invalidate($this->context(), 7);
        $episodes = $this->container()->get(SonarrEpisodeClient::class);
        self::assertInstanceOf(SonarrEpisodeClient::class, $episodes);
        $episodes->invalidate($this->context(), 7);

        return $service->syncForce(onlyType: 'sonarr');
    }

    private function entry(string $episode): int
    {
        self::assertSame(2, sscanf($episode, 'S%dE%d', $season, $number));

        return $this->number("SELECT e.id FROM media_entries e JOIN media_volumes v ON v.id = e.media_volume_id WHERE v.number = {$season} AND e.number = {$number}");
    }

    private function serverShows(string $name, ?string $episode, string $remoteId): void
    {
        $this->db()->exec(sprintf("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_id, remote_file_id, created_at, updated_at) VALUES (%d, 3, 'plex', '%s', '%s', 'n', 'n')", $this->fileId($name), $remoteId, RowCast::string($name)));
        if ($episode !== null) {
            $this->db()->exec(sprintf("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_id, created_at, updated_at) VALUES (%d, 3, 'plex', '%s', 'n', 'n')", $this->entry($episode), $remoteId));
        }
    }
}

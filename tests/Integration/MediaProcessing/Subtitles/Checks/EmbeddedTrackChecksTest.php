<?php

declare(strict_types=1);

namespace Tests\Integration\MediaProcessing\Subtitles\Checks;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SubtitleLanguageFromName;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Files\DeleteReason;
use App\Library\Owed\OwedWorkLedger;
use App\Library\Scanner\EdgeHashProcessor;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\History\MediaInfoHistory;
use App\MediaInfo\History\MediaInfoSnapshot;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaProcessing\Subtitles\Checks\EmbeddedTrackChecks;
use App\MediaProcessing\Subtitles\Checks\ExistingSubtitlesListed;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleFilter;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSelection;
use App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use App\MediaProcessing\Subtitles\Checks\OwedTrackListingRepository;
use App\MediaProcessing\Subtitles\Checks\SubtitleArrival;
use App\MediaProcessing\Subtitles\Checks\SubtitleCheckKind;
use App\MediaProcessing\Subtitles\Checks\SubtitleCheckRepository;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaProcessing\Subtitles\Checks\SubtitleContentHash;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedSidecar;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedTrackFacts;
use App\MediaProcessing\Subtitles\Inventory\VideoChange;
use App\MediaProcessing\Subtitles\Inventory\VobSubLanguages;
use App\Tasks\Batch\Results\MediaMutationFact;
use App\Tasks\SubtitleChecks\TaskTrackCheckFollower;
use App\Tasks\User\Convert\Remux;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The subtitle tracks inside videos on the New Subtitles page, run through
 * {@see EmbeddedTrackChecks} and {@see SubtitleChecks} on a migrated database and real files: a
 * new video lists each track, a remux of Tabularr's keeps each track's check or its place on the
 * list, an embedded file brings its check into its track, a retime, a cut, or a video from
 * outside puts a checked track back, and a removed track leaves the list with its video.
 */
final class EmbeddedTrackChecksTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-11-28 10:00:00';

    /** List New Subtitles. */
    private bool $listing = true;

    /** List Embedded Subtitles, which most tests turn on, because it lists the tracks inside videos. */
    private bool $listEmbedded = true;

    /** Languages to List, which holds every language of the tests' videos unless a test narrows it. */
    private string $languages = 'en,fr,es,de';

    /** List Subtitles with No Language. */
    private bool $noLanguage = true;

    /** @var array<int, list<MediaInfoText>> The tracks MediaInfo read in each video a task made. */
    private array $read = [];

    private string $tempDir = '';
    private ?MainDatabase $mainDatabase = null;
    private int $itemId = 0;
    private int $libraryId = 0;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('embedded-track-checks');
        $this->runMigration();
        $this->itemId = $this->item();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    public function testANewVideoListsEachTrackByItsNumberWithOrWithoutALanguage(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');

        self::assertSame(3, self::assertSucceeded($this->tracks()->videoFound($video, self::pilot())));

        self::assertSame([[$video, 2, 'embedded', 'new', null], [$video, 3, 'embedded', 'new', null], [$video, 4, 'embedded', 'new', null]], $this->rows());
        self::assertSame(0, self::assertSucceeded($this->tracks()->videoFound($video, self::pilot())), 'A second read of the same video lists nothing again.');
    }

    public function testARemuxThatKeepsTheTimingKeepsEachTracksCheckAndPlace(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        self::assertSucceeded($this->tracks()->videoFound($video, self::pilot()));
        $this->markTrack($video, 3);

        $remuxed = $this->replaceAtPath($video, 'video one remuxed');
        $arrived = self::assertSucceeded($this->tracks()->videoRewritten($video, $remuxed, VideoChange::KeptTiming, self::pilot(), self::remuxedPilot(), new EmbeddedTrackFacts()));

        self::assertSame(3, $arrived);
        self::assertSame([[$remuxed, 2, 'embedded', 'new', null], [$remuxed, 3, 'embedded', 'new', 'checked'], [$remuxed, 4, 'embedded', 'new', null]], $this->liveRows());
        self::assertSame(2, $this->waiting());
    }

    public function testARemuxOfAVideoWhoseTracksTheListNeverHeldListsNothing(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');

        $remuxed = $this->replaceAtPath($video, 'video one remuxed');
        self::assertSucceeded($this->tracks()->videoRewritten($video, $remuxed, VideoChange::KeptTiming, self::pilot(), self::remuxedPilot(), new EmbeddedTrackFacts()));

        self::assertSame([], $this->rows(), 'An existing library starts with only the subtitles that arrive from now on.');
    }

    public function testAnEmbeddedCheckedFileBringsItsCheckIntoItsTrack(): void
    {
        $video = $this->video('Show - S01E02.mkv', 'video two');
        self::assertSucceeded($this->tracks()->videoFound($video, [self::text(2, 'en', 'English', null, '79')]));
        $german = $this->file('Show - S01E02.de.srt', "1\n00:00:01,000 --> 00:00:02,000\nEins\n");
        $arrival = self::assertSucceeded($this->checks()->subtitleArrived($german, NewSubtitleSource::Scan));
        self::assertInstanceOf(SubtitleArrival::class, $arrival);
        self::assertNotNull($arrival->newSubtitleId);
        self::assertSucceeded($this->checks()->markChecked([$arrival->newSubtitleId], SubtitleCheckKind::Marked));
        $hash = SubtitleContentHash::ofBytes("1\n00:00:01,000 --> 00:00:02,000\nEins\n");

        $muxed = $this->replaceAtPath($video, 'video two with German inside');
        $this->softDelete($german, DeleteReason::TRASHED);
        $facts = (new EmbeddedTrackFacts())->withSidecar(new EmbeddedSidecar($this->tempDir . '/Show - S01E02.de.srt', 'de', null, $hash));
        self::assertSucceeded($this->tracks()->videoRewritten(
            $video,
            $muxed,
            VideoChange::KeptTiming,
            [self::text(2, 'en', 'English', null, '79')],
            [self::text(2, 'en', 'English', 10, '79'), self::text(3, 'de', 'German', 1, '17')],
            $facts,
        ));

        self::assertSame([[$muxed, 2, 'embedded', 'new', null], [$muxed, 3, 'scan', 'new', 'checked']], $this->liveRows());
        self::assertSame('embedded', $this->lastCheckKind());
    }

    /** The check of a VobSub file with two languages moves into both of its tracks, each listed in its own language. */
    public function testACheckedVobSubFileBringsItsCheckIntoEachOfItsTracks(): void
    {
        $video = $this->video('Show - S01E02.mkv', 'video two');
        file_put_contents($this->tempDir . '/Show - S01E02.en.sub', 'pictures');
        $index = $this->file('Show - S01E02.en.idx', 'index');
        $arrival = self::assertSucceeded($this->checks()->subtitleArrived($index, NewSubtitleSource::Scan));
        self::assertSucceeded($this->checks()->markChecked([(int) $arrival->newSubtitleId], SubtitleCheckKind::Marked));
        $path = $this->tempDir . '/Show - S01E02.en.idx';
        $hash = self::assertSucceeded((new SubtitleContentHash())->ofFile($path));

        $muxed = $this->replaceAtPath($video, 'video two with pictures inside');
        $this->softDelete($index, DeleteReason::TRASHED);
        $facts = (new EmbeddedTrackFacts())
            ->withSidecar(new EmbeddedSidecar($path, 'en', null, $hash, true))
            ->withSidecar(new EmbeddedSidecar($path, 'fr', null, $hash, true));
        $tracks = array_map(static fn(int $order, string $language): MediaInfoText => new MediaInfoText(streamOrder: $order, uniqueId: '9' . $order, format: 'VobSub', codecId: 'S_VOBSUB', language: $language, languageNormalized: $language), [2, 3], ['en', 'fr']);
        self::assertSucceeded($this->tracks()->videoRewritten($video, $muxed, VideoChange::KeptTiming, [], $tracks, $facts));

        self::assertSame([[$muxed, 2, 'scan', 'new', 'checked'], [$muxed, 3, 'scan', 'new', 'checked']], $this->liveRows());
        self::assertSame('EN,FR', $this->db()->querySingle("SELECT group_concat(language) FROM (SELECT language FROM media_new_subtitles WHERE media_file_id = {$muxed} ORDER BY id)"));
    }

    /**
     * A retime is Tabularr's own work, whether a task run or a sync in Edit Subtitles asked for it,
     * so a checked track stays checked under its new content and a waiting one waits.
     */
    public function testARetimeKeepsTheStateOfEachTrack(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        self::assertSucceeded($this->tracks()->videoFound($video, self::pilot()));
        $this->markTrack($video, 2);
        $this->markTrack($video, 3);

        $synced = $this->replaceAtPath($video, 'video one synced');
        $facts = (new EmbeddedTrackFacts())->withRetimed('uid:1001')->withRetimed('uid:1002');
        self::assertSucceeded($this->tracks()->videoRewritten($video, $synced, VideoChange::KeptTiming, self::pilot(), self::pilot(), $facts));

        self::assertSame([[$synced, 2, 'embedded', 'new', 'checked'], [$synced, 3, 'embedded', 'new', 'checked'], [$synced, 4, 'embedded', 'new', null]], $this->liveRows());
        self::assertSame(['track:' . $synced . ':uid:1001', 'track:' . $synced . ':uid:1002', 'track:' . $video . ':uid:1003'], $this->keys(), 'A retimed track is new content, so its alerts are read again.');
    }

    public function testACutKeepsTheStateOfEachTrack(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        self::assertSucceeded($this->tracks()->videoFound($video, self::pilot()));
        $this->markTrack($video, 2);

        $cut = $this->replaceAtPath($video, 'video one, the intro cut');
        self::assertSucceeded($this->tracks()->videoRewritten($video, $cut, VideoChange::Cut, self::pilot(), self::remuxedPilot(), new EmbeddedTrackFacts()));

        self::assertSame([[$cut, 2, 'embedded', 'new', 'checked'], [$cut, 3, 'embedded', 'new', null], [$cut, 4, 'embedded', 'new', null]], $this->liveRows());
    }

    public function testARemovedTrackLeavesTheListWithItsVideo(): void
    {
        $video = $this->video('Show - S01E03.mkv', 'video three');
        self::assertSucceeded($this->tracks()->videoFound($video, [self::text(2, 'en', 'English', null, '31'), self::text(3, 'fr', 'Francais', null, '32')]));

        $edited = $this->replaceAtPath($video, 'video three without French');
        self::assertSucceeded($this->tracks()->videoRewritten($video, $edited, VideoChange::KeptTiming, [self::text(2, 'en', 'English', null, '31'), self::text(3, 'fr', 'Francais', null, '32')], [self::text(2, 'en', 'English', 10, '31')], new EmbeddedTrackFacts()));

        self::assertSame([[$edited, 2, 'embedded', 'new', null]], $this->liveRows());
        self::assertSame(1, $this->waiting());
    }

    public function testAVideoFromOutsidePutsTheTrackItsEarlierVideoHadCheckedBack(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        self::assertSucceeded($this->tracks()->videoFound($video, self::pilot()));
        $this->markTrack($video, 2);

        $upgrade = $this->replaceAtPath($video, 'another release of episode one');
        self::assertSucceeded($this->tracks()->videoFound($upgrade, [self::text(2, 'en', 'English', 612, '7'), self::text(3, 'es', 'Spanish', 600, '8')]));

        self::assertSame([[$upgrade, 2, 'embedded', 'video_changed', null], [$upgrade, 3, 'embedded', 'new', null]], $this->liveRows());
    }

    public function testWhileEmbeddedSubtitlesAreNotListedANewVideoListsNoTrack(): void
    {
        $this->listEmbedded = false;
        $video = $this->video('Show - S01E01.mkv', 'video one');

        self::assertSame(0, self::assertSucceeded($this->tracks()->videoFound($video, self::pilot())));

        self::assertSame([], $this->rows());
    }

    public function testWhileEmbeddedSubtitlesAreNotListedARemuxListsNothingAndANewTrackStaysOff(): void
    {
        $this->listEmbedded = false;
        $video = $this->video('Show - S01E01.mkv', 'video one');

        $remuxed = $this->replaceAtPath($video, 'video one remuxed');
        self::assertSucceeded($this->tracks()->videoRewritten($video, $remuxed, VideoChange::KeptTiming, self::pilot(), [...self::remuxedPilot(), self::text(5, 'de', 'German', 7, '9')], new EmbeddedTrackFacts()));

        self::assertSame([], $this->rows());
    }

    /** A timing change Tabularr makes adds no track the page never listed, as it adds no subtitle file. */
    public function testWhileEmbeddedSubtitlesAreNotListedARetimedTrackThePageNeverHeldStaysOff(): void
    {
        $this->listEmbedded = false;
        $video = $this->video('Show - S01E01.mkv', 'video one');

        $synced = $this->replaceAtPath($video, 'video one synced');
        $facts = (new EmbeddedTrackFacts())->withRetimed('uid:1001');
        self::assertSucceeded($this->tracks()->videoRewritten($video, $synced, VideoChange::KeptTiming, self::pilot(), self::pilot(), $facts));

        self::assertSame([], $this->liveRows());
    }

    /** While embedded subtitles are listed, a retimed track the page never held stays off too, and a held one keeps its state (testARetimeKeepsTheStateOfEachTrack). */
    public function testWhileEmbeddedSubtitlesAreListedARetimedTrackThePageNeverHeldStaysOff(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');

        $synced = $this->replaceAtPath($video, 'video one synced');
        $facts = (new EmbeddedTrackFacts())->withRetimed('uid:1001')->withRetimed('uid:1002');
        self::assertSucceeded($this->tracks()->videoRewritten($video, $synced, VideoChange::KeptTiming, self::pilot(), self::pilot(), $facts));

        self::assertSame([], $this->liveRows());
    }

    /** A cut lists no track the page never held, as after a split while the switch is off. */
    public function testWhileEmbeddedSubtitlesAreNotListedACutListsNoTrack(): void
    {
        $this->listEmbedded = false;
        $video = $this->video('Show - S01E01.mkv', 'video one');

        $cut = $this->replaceAtPath($video, 'video one, the intro cut');
        self::assertSucceeded($this->tracks()->videoRewritten($video, $cut, VideoChange::Cut, self::pilot(), self::remuxedPilot(), new EmbeddedTrackFacts()));

        self::assertSame([], $this->rows());
    }

    public function testWhileEmbeddedSubtitlesAreNotListedAnEmbeddedFileThatWaitsKeepsWaitingInItsTrack(): void
    {
        $this->listEmbedded = false;
        $video = $this->video('Show - S01E02.mkv', 'video two');
        $bytes = "1\n00:00:01,000 --> 00:00:02,000\nEins\n";
        $german = $this->file('Show - S01E02.de.srt', $bytes);
        self::assertSucceeded($this->checks()->subtitleArrived($german, NewSubtitleSource::Bazarr));

        $muxed = $this->replaceAtPath($video, 'video two with German inside');
        $this->softDelete($german, DeleteReason::TRASHED);
        $facts = (new EmbeddedTrackFacts())->withSidecar(new EmbeddedSidecar($this->tempDir . '/Show - S01E02.de.srt', 'de', null, SubtitleContentHash::ofBytes($bytes)));
        self::assertSucceeded($this->tracks()->videoRewritten(
            $video,
            $muxed,
            VideoChange::KeptTiming,
            [self::text(2, 'en', 'English', null, '79')],
            [self::text(2, 'en', 'English', 10, '79'), self::text(3, 'de', 'German', 1, '17')],
            $facts,
        ));

        self::assertSame([[$muxed, 3, 'bazarr', 'new', null]], $this->liveRows());
        self::assertSame(1, $this->waiting());
    }

    public function testARenamedVideoKeepsTheRowsOfItsTracks(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        self::assertSucceeded($this->tracks()->videoFound($video, self::pilot()));
        $this->markTrack($video, 2);
        $this->softDelete($video, DeleteReason::RENAMED);
        $renamed = $this->row($this->tempDir . '/Show - S01E01.mkv', strlen('video one'));

        self::assertSame(3, self::assertSucceeded($this->tracks()->videoMoved($video, $renamed)));

        self::assertSame([[$renamed, 2, 'embedded', 'new', 'checked'], [$renamed, 3, 'embedded', 'new', null], [$renamed, 4, 'embedded', 'new', null]], $this->liveRows());
    }

    public function testWhileNewSubtitlesAreNotListedTheTracksOnThePageKeepTheirRowsAndNoneJoins(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        self::assertSucceeded($this->tracks()->videoFound($video, self::pilot()));
        $this->markTrack($video, 3);
        $this->listing = false;
        $other = $this->video('Show - S01E02.mkv', 'video two');

        $synced = $this->replaceAtPath($video, 'video one synced');
        $facts = (new EmbeddedTrackFacts())->withRetimed('uid:1002');
        self::assertSucceeded($this->tracks()->videoRewritten($video, $synced, VideoChange::KeptTiming, self::pilot(), [...self::pilot(), self::text(5, 'de', 'German', 7, '9')], $facts));
        self::assertSame(0, self::assertSucceeded($this->tracks()->videoFound($other, [self::text(2, 'en', 'English', null, '5')])));

        self::assertSame([[$synced, 2, 'embedded', 'new', null], [$synced, 3, 'embedded', 'new', 'checked'], [$synced, 4, 'embedded', 'new', null]], $this->liveRows());
    }

    public function testListingALibraryListsItsTracksOnlyWhileEmbeddedSubtitlesAreListed(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        $this->storeTracks($video, "2, '1001', 'UTF-8', 'English', 'en', 'EN', NULL, 1, 0", "3, NULL, 'UTF-8', NULL, 'und', NULL, NULL, 0, 0");
        $this->listEmbedded = false;

        self::assertSame(0, $this->listLibrary()->listed());
        self::assertSame([], $this->rows());

        $this->listEmbedded = true;
        self::assertSame(2, $this->listLibrary()->listedTracks);
        self::assertSame(0, $this->listLibrary()->listed());
        self::assertSame([[$video, 2, 'library', 'new', null], [$video, 3, 'library', 'new', null]], $this->rows());
        self::assertSame(['track:' . $video . ':uid:1001', 'track:' . $video . ':order:3'], $this->keys());
    }

    public function testListingALibraryListsTheTracksInTheLanguagesToListAndSaysWhatItLeftOut(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        $this->storeTracks($video, "2, '1001', 'UTF-8', 'English', 'en', 'en', NULL, 1, 0", "3, '1002', 'UTF-8', 'Francais', 'fr', 'fr', NULL, 0, 0", "4, NULL, 'UTF-8', NULL, 'und', NULL, NULL, 0, 0");
        $this->languages = 'en';
        $this->noLanguage = false;

        $listed = $this->listLibrary();

        self::assertEquals(new ExistingSubtitlesListed('Series', 0, 1, 1, 1, 0), $listed);
        self::assertSame(NameMark::fromStars('1 embedded subtitle of Series is listed on the *New Subtitles* page. 1 subtitle in another language and 1 subtitle that names no language were left out.'), $listed->sentence());
        self::assertSame([[$video, 2, 'EN']], $this->languagesOfRows());
    }

    public function testATrackInALanguageTheSettingsLeaveOutGetsNoRowAndEachRowHoldsItsLanguage(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        $this->languages = 'en';

        self::assertSame(2, self::assertSucceeded($this->tracks()->videoFound($video, self::pilot())));

        self::assertSame([[$video, 2, 'EN'], [$video, 4, null]], $this->languagesOfRows(), 'The French track is left out, and the track with no language is listed.');
    }

    public function testAnIgnoredTrackStaysIgnoredWhenAVideoFromOutsideReplacesIt(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        self::assertSucceeded($this->tracks()->videoFound($video, self::pilot()));
        $id = RowCast::int($this->db()->querySingle('SELECT id FROM media_new_subtitles WHERE media_file_id = ' . $video . ' AND track_number = 2'));
        self::assertSame(1, self::assertSucceeded($this->checks()->ignore(NewSubtitleSelection::ids([$id]))));

        $upgrade = $this->replaceAtPath($video, 'another release of episode one');
        self::assertSucceeded($this->tracks()->videoFound($upgrade, [self::text(2, 'en', 'English', 612, '7')]));

        self::assertSame([[$upgrade, 2, 'embedded', 'new', null]], $this->liveRows());
        self::assertNotNull($this->db()->querySingle('SELECT ignored_at FROM media_new_subtitles WHERE id = ' . $id), 'The track moved to the new video and is still ignored.');
        self::assertSame(0, $this->waiting());
    }

    public function testAListedTrackKeepsTheKeyAScanGivesIt(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        $this->storeTracks($video, "2, '1001', 'UTF-8', 'English', 'en', 'EN', NULL, 1, 0");
        self::assertSucceeded($this->checks()->listLibrary($this->libraryId));

        self::assertSame(0, self::assertSucceeded($this->tracks()->videoFound($video, [self::text(2, 'en', 'English', null, '1001')])));
        self::assertSame(['track:' . $video . ':uid:1001'], $this->keys());
    }

    public function testAListingNamesEachTracksNumberTitleLanguageAndFlags(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        $this->storeTracks($video, "2, '1001', 'UTF-8', 'English SDH', 'en', 'EN', 'HI', 1, 0", "3, NULL, 'PGS', NULL, NULL, NULL, NULL, 0, 1");
        $subtitle = $this->file('Show - S01E01.en.srt', "1
00:00:01,000 --> 00:00:02,000
Hello
");
        self::assertSucceeded($this->checks()->listLibrary($this->libraryId));

        $listings = self::assertSucceeded($this->checks()->listings(NewSubtitleFilter::default(), 10, 0));
        $byFile = [];
        foreach ($listings as $listing) {
            $byFile[] = [$listing->mediaFileId, $listing->trackNumber, $listing->trackTitle, $listing->trackLanguage, $listing->trackServiceKind, $listing->trackDefault, $listing->trackForced];
        }

        self::assertSame([
            [$subtitle, null, null, null, null, false, false],
            [$video, 2, 'English SDH', 'EN', 'HI', true, false],
            [$video, 3, null, null, null, false, true],
        ], $byFile, 'The page orders a title\'s rows by file name, and a video\'s tracks by number.');
        $ids = array_map(static fn($listing): int => $listing->id, $listings);
        $again = self::assertSucceeded($this->checks()->listingsByIds($ids));
        self::assertSame([null, 'English SDH', null], array_map(static fn($listing): ?string => $listing->trackTitle, $again));
        self::assertSame(
            [null, 'embedded:' . $video . ':uid:1001', 'embedded:' . $video . ':order:3'],
            array_map(static fn($listing): ?string => $listing->sourceKey(), $listings),
            'Review opens Edit Subtitles on the track by the key Edit Subtitles gives it.',
        );
    }

    /** Whatever the switch says, a cut and a track a task added put no track on the page. */
    public function testWhileEmbeddedSubtitlesAreListedTabularrsOwnWorkListsNoTrack(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');

        $cut = $this->replaceAtPath($video, 'video one, the intro cut');
        self::assertSucceeded($this->tracks()->videoRewritten($video, $cut, VideoChange::Cut, self::pilot(), self::remuxedPilot(), new EmbeddedTrackFacts()));

        $added = $this->replaceAtPath($cut, 'video one with an SRT track beside its pictures');
        self::assertSucceeded($this->tracks()->videoRewritten($cut, $added, VideoChange::KeptTiming, self::pilot(), [...self::pilot(), self::text(5, 'en', 'English SRT', 7, '9')], new EmbeddedTrackFacts()));

        self::assertSame([], $this->rows());
    }

    /** A person's script task is outside Tabularr, so a track of the video it made arrives as one a scan finds, and a checked one waits again. */
    public function testAVideoAScriptMadeListsItsTracksAsAScanDoes(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        self::assertSucceeded($this->tracks()->videoFound($video, [self::text(2, 'en', 'English', 12, '1001')]));
        $this->markTrack($video, 2);

        $made = $this->replaceAtPath($video, 'video one from a script');
        $tracks = [self::text(2, 'en', 'English', 12, '1001'), self::text(3, 'fr', 'Francais', 12, '7')];
        self::assertSucceeded($this->tracks()->videoRewritten($video, $made, VideoChange::Outside, null, $tracks, new EmbeddedTrackFacts()));
        self::assertSame([[$made, 2, 'embedded', 'video_changed', null], [$made, 3, 'embedded', 'new', null]], $this->liveRows());

        $this->listEmbedded = false;
        $again = $this->replaceAtPath($made, 'video one from a script, with German');
        self::assertSucceeded($this->tracks()->videoRewritten($made, $again, VideoChange::Outside, null, [...$tracks, self::text(4, 'de', 'German', 12, '8')], new EmbeddedTrackFacts()));
        self::assertCount(2, $this->liveRows(), 'While List Embedded Subtitles is off, no track arrives.');
    }

    /** A joined track waits when the track of any part waits, and keeps the first part's check otherwise. */
    public function testAJoinedTrackWaitsWhenTheTrackOfALaterPartWaits(): void
    {
        $first = $this->video('Film - cd1.mkv', 'part one');
        $second = $this->video('Film - cd2.mkv', 'part two');
        self::assertSucceeded($this->tracks()->videoFound($first, array_slice(self::pilot(), 0, 2)));
        self::assertSucceeded($this->tracks()->videoFound($second, self::pilot()));
        $this->markTrack($first, 2);
        $this->markTrack($first, 3);
        $this->markTrack($second, 3);
        $this->softDelete($first, DeleteReason::JOINED);
        $this->softDelete($second, DeleteReason::JOINED);
        $joined = $this->video('Film.mkv', 'both parts');

        self::assertSucceeded($this->tracks()->videoRewritten($first, $joined, VideoChange::Cut, null, self::remuxedPilot(), new EmbeddedTrackFacts()));
        self::assertSame(3, self::assertSucceeded($this->tracks()->partJoined($second, $joined, self::remuxedPilot())));

        self::assertSame([[$joined, 2, 'embedded', 'new', null], [$joined, 3, 'embedded', 'new', 'checked'], [$joined, 4, 'embedded', 'new', null]], $this->liveRows());
    }

    /** While MediaInfo History keeps nothing, an embedded file that waits is found among the last tracks of the video. */
    public function testWithoutTheOldTracksAnEmbeddedFileKeepsItsStateInTheLastTrack(): void
    {
        $this->listEmbedded = false;
        $video = $this->video('Show - S01E02.mkv', 'video two');
        $bytes = "1\n00:00:01,000 --> 00:00:02,000\nEins\n";
        $german = $this->file('Show - S01E02.de.srt', $bytes);
        $this->db()->exec('UPDATE media_files SET library_id = ' . $this->libraryId);
        self::assertSame(1, $this->listLibrary()->listed(), 'A row listed from a whole library knows its content by its edges alone.');

        $muxed = $this->replaceAtPath($video, 'video two with German inside');
        $this->softDelete($german, DeleteReason::TRASHED);
        $facts = (new EmbeddedTrackFacts())->withSidecar(new EmbeddedSidecar($this->tempDir . '/Show - S01E02.de.srt', 'de', null, SubtitleContentHash::ofBytes($bytes)));
        self::assertSucceeded($this->tracks()->videoRewritten($video, $muxed, VideoChange::KeptTiming, null, [self::text(2, 'en', 'English', 10, '79'), self::text(3, 'de', 'German', 1, '17')], $facts));

        self::assertSame([[$muxed, 3, 'library', 'new', null]], $this->liveRows());
    }

    public function testWithoutTheOldTracksATrackAtTheSameNumberKeepsItsPlaceAndNothingNewIsListed(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        self::assertSucceeded($this->tracks()->videoFound($video, self::pilot()));
        $this->markTrack($video, 3);

        $remuxed = $this->replaceAtPath($video, 'video one remuxed');
        self::assertSucceeded($this->tracks()->videoRewritten($video, $remuxed, VideoChange::KeptTiming, null, [...self::remuxedPilot(), self::text(5, 'de', 'German', 7, '9')], new EmbeddedTrackFacts()));

        self::assertSame([[$remuxed, 2, 'embedded', 'new', null], [$remuxed, 3, 'embedded', 'new', 'checked'], [$remuxed, 4, 'embedded', 'new', null]], $this->liveRows());
    }

    /**
     * A scan gives a video a new row when only its modification time changed, as a media manager
     * that sets each file's date does, and the bytes a person checked the track on are the same.
     */
    public function testAVideoWhoseBytesDidNotChangeKeepsEachTracksCheckAndKey(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        self::assertSucceeded($this->tracks()->videoFound($video, self::pilot()));
        $this->markTrack($video, 3);
        $keys = $this->keys();

        $touched = $this->replaceAtPath($video, 'video one');
        self::assertTrue(self::assertSucceeded($this->tracks()->videoUnchanged($video, $touched)));

        self::assertSame([[$touched, 2, 'embedded', 'new', null], [$touched, 3, 'embedded', 'new', 'checked'], [$touched, 4, 'embedded', 'new', null]], $this->liveRows());
        self::assertSame($keys, $this->keys());
    }

    /** Other bytes of the same size are another video, whose tracks the scan reads once MediaInfo has. */
    public function testAVideoWithOtherBytesOfTheSameSizeIsNotUnchanged(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        self::assertSucceeded($this->tracks()->videoFound($video, self::pilot()));

        $replaced = $this->replaceAtPath($video, 'video 0ne');

        self::assertFalse(self::assertSucceeded($this->tracks()->videoUnchanged($video, $replaced)));
        self::assertSame([], $this->liveRows());
    }

    /** A video moved to another library or title folder gets another media item, and its tracks follow it there. */
    /**
     * A scan owed the listing of a video whose MediaInfo it had not read, and a task made a new file of
     * the video before a later scan read it. The tracks that arrived with the video are listed from the
     * new file, and the track the task added is not.
     */
    public function testAListingOwedFollowsTheVideoATaskMade(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        self::assertSucceeded($this->tracks()->oweListing([$video]));
        $rewritten = $this->replaceAtPath($video, 'video one with a blank forced track');
        $this->read[$rewritten] = [self::text(2, 'en', 'Forced', null, '9001'), self::text(3, 'en', 'English', 300, '1001'), self::text(4, 'fr', 'French', 300, '1002')];

        $this->follow(MediaMutationFact::contentReplaced($video, $rewritten), (new EmbeddedTrackFacts())->withAdded([0]));

        self::assertSame([[$rewritten, 3, 'embedded', 'new', null], [$rewritten, 4, 'embedded', 'new', null]], $this->liveRows());
        self::assertSame([], self::assertSucceeded($this->tracks()->takeOwedListings()), 'The listing is owed no more.');
    }

    /** Each part of a split holds the tracks that arrived with the video, so each is listed. */
    public function testAListingOwedFollowsEachPartOfASplit(): void
    {
        $video = $this->video('Show - S01E01-E02.mkv', 'video one');
        self::assertSucceeded($this->tracks()->oweListing([$video]));
        $parts = [$this->video('Show - S01E01.mkv', 'part one'), $this->video('Show - S01E02.mkv', 'part two')];
        $this->softDelete($video, DeleteReason::RENAMED);
        foreach ($parts as $part) {
            $this->read[$part] = [self::text(2, 'en', 'English', 300, '1001')];
        }

        $this->follow(MediaMutationFact::splitIntoIndependent($video, $parts), task: SplitMultiEpisodeFile::class);

        self::assertSame([[$parts[0], 2, 'embedded', 'new', null], [$parts[1], 2, 'embedded', 'new', null]], $this->liveRows());
    }

    /** A new file whose MediaInfo read failed stays owed, and the added track stays out of the later listing. */
    public function testANewVideoThatWasNotReadStaysOwedWithTheTracksTheTaskAdded(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        self::assertSucceeded($this->tracks()->oweListing([$video]));
        $rewritten = $this->replaceAtPath($video, 'video one with an embedded file');

        $this->follow(MediaMutationFact::contentReplaced($video, $rewritten), (new EmbeddedTrackFacts())->withSidecar(new EmbeddedSidecar('/Show.en.srt', 'en', null)));

        self::assertSame([], $this->liveRows());
        self::assertSame(2, self::assertSucceeded($this->tracks()->listOwed($rewritten, self::pilot())), 'The last of the three tracks is the file the task embedded.');
    }

    /** A renamed video takes the listing owed for it along. */
    public function testAListingOwedFollowsARename(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        self::assertSucceeded($this->tracks()->oweListing([$video]));
        $renamed = $this->video('Show - S01E01 - Pilot.mkv', 'video one');
        $this->softDelete($video, DeleteReason::RENAMED);

        self::assertSucceeded($this->tracks()->videoMoved($video, $renamed));

        self::assertSame([$renamed], array_keys(self::assertSucceeded($this->tracks()->takeOwedListings())));
    }

    /**
     * A video in the trash can come back, so a read of every file's MediaInfo leaves its listing owed. Its row
     * goes once nothing can bring the video back, which is when its copy left the trash or its record was purged.
     */
    #[DataProvider('endsOfAVideoInTheTrash')]
    public function testAListingOwedWaitsForAVideoInTheTrash(string $then, bool $staysOwed): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        self::assertSucceeded($this->tracks()->oweListing([$video]));
        $this->softDelete($video, DeleteReason::TRASHED);
        self::assertTrue($this->db()->exec("INSERT INTO media_file_trash_entries (media_file_id, trashed_path) VALUES ({$video}, '/trash/Show - S01E01.mkv')"));
        self::assertSame([], self::assertSucceeded($this->tracks()->takeOwedListings()), 'A video in the trash is not listed.');
        self::assertSame([], self::assertSucceeded($this->tracks()->takeOwedListings([$video])));

        self::assertTrue($this->db()->exec(str_replace('{id}', (string) $video, $then)));
        self::assertSame([], self::assertSucceeded($this->tracks()->takeOwedListings()));
        self::assertTrue($this->db()->exec('UPDATE media_files SET deleted_at = NULL, deleted_reason = NULL'));
        self::assertTrue($this->db()->exec("UPDATE media_file_trash_entries SET deleted_at = '" . self::NOW . "', deleted_reason = 'restored'"));

        self::assertSame($staysOwed ? [$video] : [], array_keys(self::assertSucceeded($this->tracks()->takeOwedListings())));
        self::assertSame(0, RowCast::int($this->db()->querySingle("SELECT COUNT(*) FROM scan_owed_work_items WHERE reason = '" . OwedWorkLedger::TRACK_LISTING . "'")));
    }

    /** @return array<string, array{0: string, 1: bool}> What happens to the video in the trash, and whether its listing is still owed then. */
    public static function endsOfAVideoInTheTrash(): array
    {
        return [
            'it stays there until its restore' => ['SELECT 1', true],
            'its copy leaves the trash' => ["UPDATE media_file_trash_entries SET deleted_at = '" . self::NOW . "', deleted_reason = 'expired' WHERE media_file_id = {id}", false],
            'its record is purged' => ['DELETE FROM media_files WHERE id = {id}', false],
        ];
    }

    public function testAVideoMovedToAnotherTitleKeepsTheRowsOfItsTracks(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        self::assertSucceeded($this->tracks()->videoFound($video, self::pilot()));
        $this->markTrack($video, 3);

        $this->softDelete($video, DeleteReason::MOVED);
        $this->db()->exec("INSERT INTO media_titles (title, title_path, kind, created_at, updated_at) VALUES ('Show', '" . $this->tempDir . "/other', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->db()->exec("INSERT INTO media_items (media_title_id, kind, created_at, updated_at) VALUES (" . $this->db()->lastInsertRowID() . ", 'media', '" . self::NOW . "', '" . self::NOW . "')");
        $this->itemId = $this->db()->lastInsertRowID();
        mkdir($this->tempDir . '/other');
        $moved = $this->video('other/Show - S01E01.mkv', 'video one');

        self::assertSame(3, self::assertSucceeded($this->tracks()->videoMoved($video, $moved)));
        self::assertSame([[$moved, 2, 'embedded', 'new', null], [$moved, 3, 'embedded', 'new', 'checked'], [$moved, 4, 'embedded', 'new', null]], $this->liveRows());
        self::assertSame(3, RowCast::int($this->db()->querySingle('SELECT count(*) FROM media_new_subtitles WHERE media_item_id = ' . $this->itemId)));

        $remuxed = $this->replaceAtPath($moved, 'video one remuxed');
        self::assertTrue($this->db()->exec('UPDATE media_new_subtitles SET media_item_id = 1'));
        self::assertSame(3, self::assertSucceeded($this->tracks()->videoRewritten($moved, $remuxed, VideoChange::KeptTiming, self::pilot(), self::remuxedPilot(), new EmbeddedTrackFacts())), 'A row that names an earlier media item is found by its video.');
    }

    /**
     * A split has no record of the old video's tracks, because the original goes to the trash
     * with no later version, so the cut is told from the task alone: each part takes the rows of
     * the original with their state, and a Restore of the original finds its own rows as they were.
     */
    public function testEachPartOfASplitTakesTheRowsOfTheOriginal(): void
    {
        $video = $this->video('Show - S01E01-E02.mkv', 'two episodes');
        self::assertSucceeded($this->tracks()->videoFound($video, self::pilot()));
        $this->markTrack($video, 3);

        $this->softDelete($video, DeleteReason::TRASHED);
        $first = $this->video('Show - S01E01.mkv', 'episode one');
        $second = $this->video('Show - S01E02.mkv', 'episode two');
        self::assertSucceeded($this->tracks()->videoRewritten($video, $first, VideoChange::Cut, null, self::remuxedPilot(), new EmbeddedTrackFacts(), true));
        self::assertSucceeded($this->tracks()->videoRewritten($video, $second, VideoChange::Cut, null, self::remuxedPilot(), new EmbeddedTrackFacts(), true));

        self::assertSame([
            [$first, 2, 'embedded', 'new', null], [$first, 3, 'embedded', 'new', 'checked'], [$first, 4, 'embedded', 'new', null],
            [$second, 2, 'embedded', 'new', null], [$second, 3, 'embedded', 'new', 'checked'], [$second, 4, 'embedded', 'new', null],
        ], $this->liveRows());
        self::assertSame(4, $this->waiting());
        self::assertTrue($this->db()->exec("UPDATE media_files SET deleted_at = NULL WHERE id = {$video}"));
        self::assertSame([[$video, 2, 'embedded', 'new', null], [$video, 3, 'embedded', 'new', 'checked'], [$video, 4, 'embedded', 'new', null]], array_slice($this->liveRows(), 0, 3));
    }

    /** While MediaInfo history keeps nothing, a retime is still told from what the task recorded, so the track takes a new key and keeps its check. */
    public function testARetimeWithoutTheOldTracksKeepsTheStateOfEachTrack(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        self::assertSucceeded($this->tracks()->videoFound($video, self::pilot()));
        $this->markTrack($video, 3);

        $retimed = $this->replaceAtPath($video, 'video one, French a second later');
        $facts = (new EmbeddedTrackFacts())->withRetimed('uid:1002');
        self::assertSucceeded($this->tracks()->videoRewritten($video, $retimed, VideoChange::KeptTiming, null, self::remuxedPilot(), $facts));

        self::assertSame([[$retimed, 2, 'embedded', 'new', null], [$retimed, 3, 'embedded', 'new', 'checked'], [$retimed, 4, 'embedded', 'new', null]], $this->liveRows());
        self::assertSame('track:' . $retimed . ':uid:1002', $this->keys()[1]);
    }

    /**
     * Without the old tracks, a row follows the track that holds its UID, so the check of a
     * removed track never passes to the track that took its number.
     */
    public function testWithoutTheOldTracksARemovedTracksCheckNeverPassesToTheTrackThatTookItsNumber(): void
    {
        $video = $this->video('Show - S01E01.mkv', 'video one');
        self::assertSucceeded($this->tracks()->videoFound($video, self::pilot()));
        $this->markTrack($video, 3);

        $without = $this->replaceAtPath($video, 'video one without French');
        self::assertSucceeded($this->tracks()->videoRewritten($video, $without, VideoChange::KeptTiming, null, [self::text(2, 'en', 'English', 10, '1001'), self::text(3, null, '', 8, '1003')], new EmbeddedTrackFacts()));

        self::assertSame([[$without, 2, 'embedded', 'new', null], [$without, 3, 'embedded', 'new', null]], $this->liveRows(), 'The track with no language, now number 3, keeps waiting, and the French check left with its track.');
    }

    /** A track with no UID, as in an MP4, follows by its number when the old tracks are unknown. */
    public function testWithoutTheOldTracksATrackWithNoUidFollowsByItsNumber(): void
    {
        $video = $this->video('Show - S01E01.mp4', 'video one');
        $tracks = [self::text(2, 'en', 'English', null, ''), self::text(3, 'fr', 'Francais', null, '')];
        self::assertSucceeded($this->tracks()->videoFound($video, $tracks));
        $this->markTrack($video, 3);

        $remuxed = $this->replaceAtPath($video, 'video one remuxed');
        self::assertSucceeded($this->tracks()->videoRewritten($video, $remuxed, VideoChange::KeptTiming, null, $tracks, new EmbeddedTrackFacts()));

        self::assertSame([[$remuxed, 2, 'embedded', 'new', null], [$remuxed, 3, 'embedded', 'new', 'checked']], $this->liveRows());
    }

    /** @param class-string $task */
    private function follow(MediaMutationFact $fact, EmbeddedTrackFacts $facts = new EmbeddedTrackFacts(), string $task = Remux::class): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $history = self::createStub(MediaInfoHistory::class);
        $history->method('find')->willReturn(Result::successWithNullableObject(null, MediaInfoSnapshot::class));
        $mediaInfo = self::createStub(MediaInfoRepository::class);
        $mediaInfo->method('findRecordByMediaFileId')->willReturnCallback(fn(int $id): Result => Result::successWithNullableObject(
            isset($this->read[$id]) ? new MediaInfoRecord(textTracks: $this->read[$id]) : null,
            MediaInfoRecord::class,
        ));
        (new TaskTrackCheckFollower($this->tracks(), $history, $mediaInfo, self::createStub(NewSubtitlesNotifier::class), new ResultHandler($logger)))
            ->follow($task, [$fact], [(int) $fact->sourceMediaFileId => $facts]);
    }

    /**
     * A track with no UID that kept its content while an edit removed the track before it goes back to
     * its own number in the restored video, and never to the track that has its later number there. It
     * is checked there only where a person checked it there.
     */
    #[DataProvider('versionsOfAVideo')]
    public function testARestoreGivesATrackWithNoUidItsOwnNumberAndOnlyItsOwnCheck(bool $checkedBefore, ?string $expected): void
    {
        $video = $this->video('Show - S01E01.mp4', 'video one');
        $english = self::text(2, 'en', 'English', null, '');
        self::assertSucceeded($this->tracks()->videoFound($video, [$english, self::text(3, 'fr', 'Francais', null, '')]));
        if ($checkedBefore) {
            $this->markTrack($video, 3);
        }
        $edited = $this->replaceAtPath($video, 'video one without English');
        self::assertSucceeded($this->tracks()->videoRewritten($video, $edited, VideoChange::KeptTiming, [$english, self::text(3, 'fr', 'Francais', null, '')], [self::text(2, 'fr', 'Francais', null, '')], new EmbeddedTrackFacts()));
        if (!$checkedBefore) {
            $this->markTrack($edited, 2);
        }
        $this->softDelete($edited, DeleteReason::ROLLED_BACK);
        $this->db()->exec("UPDATE media_files SET deleted_at = NULL, deleted_reason = NULL WHERE id = {$video}");

        self::assertSucceeded($this->tracks()->videoRestored($edited, $video, [$english, self::text(3, 'fr', 'Francais', null, '')]));

        self::assertSame([$video, 3, 'embedded', 'new', $expected], array_last($this->liveRows()));
    }

    /** @return array<string, array{0: bool, 1: string|null}> */
    public static function versionsOfAVideo(): array
    {
        return ['checked in the restored video' => [true, 'checked'], 'checked in the video it replaced' => [false, null]];
    }

    /**
     * A track with no UID that New Subtitles listed in an earlier video than the restored one, and that a
     * person checked in the restored one, is checked again once a restore undoes a retime of it, because
     * the check keeps the number the track has in the video it was made with. The track beside it, which
     * nobody checked there, waits, although it has the number the checked one had in the video before.
     */
    public function testACheckOfATrackWithNoUidComesBackWithTheVideoItWasMadeWith(): void
    {
        $french = static fn(int $number): MediaInfoText => self::text($number, 'fr', 'Francais', null, '');
        $german = static fn(int $number): MediaInfoText => self::text($number, 'de', 'Deutsch', null, '');
        $video = $this->video('Show - S01E01.mp4', 'video one');
        $english = self::text(2, 'en', 'English', null, '');
        self::assertSucceeded($this->tracks()->videoFound($video, [$english, $french(3), $german(4)]));
        // An edit removes English, so French is track 2 of the video a person checks it in, and German track 3.
        $edited = $this->replaceAtPath($video, 'video one without English');
        self::assertSucceeded($this->tracks()->videoRewritten($video, $edited, VideoChange::KeptTiming, [$english, $french(3), $german(4)], [$french(2), $german(3)], new EmbeddedTrackFacts()));
        $this->markTrack($edited, 2);
        // A task then retimes both, twice, and the check of French follows it.
        $retimed = $edited;
        foreach (['video one retimed', 'video one retimed again'] as $content) {
            $before = $retimed;
            $retimed = $this->replaceAtPath($before, $content);
            self::assertSucceeded($this->tracks()->videoRewritten($before, $retimed, VideoChange::Cut, [$french(2), $german(3)], [$french(2), $german(3)], new EmbeddedTrackFacts()));
        }
        self::assertSame([[$retimed, 2, 'embedded', 'new', 'checked'], [$retimed, 3, 'embedded', 'new', null]], $this->liveRows());

        $this->softDelete($retimed, DeleteReason::ROLLED_BACK);
        $this->db()->exec("UPDATE media_files SET deleted_at = NULL, deleted_reason = NULL WHERE id = {$edited}");
        self::assertSucceeded($this->tracks()->videoRestored($retimed, $edited, [$french(2), $german(3)]));

        self::assertSame([[$edited, 2, 'embedded', 'new', 'checked'], [$edited, 3, 'embedded', 'new', null]], $this->liveRows());
    }

    /** Stores the text tracks MediaInfo read in a video, as a scan stores them. */
    private function storeTracks(int $video, string ...$rows): void
    {
        foreach ($rows as $values) {
            self::assertTrue($this->db()->exec('INSERT INTO mediainfo_text_tracks (media_file_id, stream_order, unique_id, format, title, language, language_normalized, service_kind, "default", "forced") VALUES (' . $video . ', ' . $values . ')'));
        }
    }

    /** @return list<MediaInfoText> The pilot as ffmpeg made it on lab guest 569: two languages and a track with none. */
    private static function pilot(): array
    {
        return [self::text(2, 'en', 'English', null, '1001'), self::text(3, 'fr', 'Francais', null, '1002'), self::text(4, null, '', null, '1003')];
    }

    /** @return list<MediaInfoText> The pilot after Tabularr's Remux, which kept the UIDs and wrote line counts. */
    private static function remuxedPilot(): array
    {
        return [self::text(2, 'en', 'English', 10, '1001'), self::text(3, 'fr', 'Francais', 9, '1002'), self::text(4, null, '', 8, '1003')];
    }

    private static function text(int $streamOrder, ?string $language, string $title, ?int $elements, string $uid): MediaInfoText
    {
        return new MediaInfoText(
            streamOrder : $streamOrder,
            uniqueId    : $uid,
            format      : 'UTF-8',
            duration    : $elements === null ? 10.0 : 9.8,
            elementCount: $elements,
            title       : $title === '' ? null : $title,
            language    : $language,
            languageNormalized: $language,
        );
    }

    private function markTrack(int $video, int $trackNumber): void
    {
        $statement = $this->db()->prepare('SELECT id FROM media_new_subtitles WHERE media_file_id = :file AND track_number = :track');
        self::assertNotFalse($statement);
        $statement->bindValue(':file', $video, SQLITE3_INTEGER);
        $statement->bindValue(':track', $trackNumber, SQLITE3_INTEGER);
        $result = $statement->execute();
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);
        self::assertSame(1, self::assertSucceeded($this->checks()->markChecked([RowCast::int($row['id'] ?? null)], SubtitleCheckKind::Marked)));
    }

    private function waiting(): int
    {
        return RowCast::int(self::assertSucceeded($this->checks()->waitingCount()));
    }

    /** @return list<array{0: int, 1: int|null, 2: string, 3: string, 4: string|null}> Each row's file, track, source, reason, and whether it is checked. */
    private function rows(string $where = '1'): array
    {
        $rows = [];
        $result = $this->db()->query('SELECT n.media_file_id, n.track_number, n.source_kind, n.reason_kind, n.checked_at FROM media_new_subtitles n JOIN media_files f ON f.id = n.media_file_id WHERE ' . $where . ' ORDER BY n.media_file_id, n.track_number');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = [
                RowCast::int($row['media_file_id'] ?? null),
                RowCast::nullableInt($row['track_number'] ?? null),
                RowCast::string($row['source_kind'] ?? null),
                RowCast::string($row['reason_kind'] ?? null),
                RowCast::nullableString($row['checked_at'] ?? null) === null ? null : 'checked',
            ];
        }

        return $rows;
    }

    /** @return list<array{0: int, 1: int|null, 2: string, 3: string, 4: string|null}> The rows that name a live file. */
    private function liveRows(): array
    {
        return $this->rows('f.deleted_at IS NULL');
    }

    private function listLibrary(): ExistingSubtitlesListed
    {
        $listed = self::assertSucceeded($this->checks()->listLibrary($this->libraryId));
        self::assertInstanceOf(ExistingSubtitlesListed::class, $listed);

        return $listed;
    }

    /** @return list<array{int, int|null, string|null}> Each row's video, track number, and language. */
    private function languagesOfRows(): array
    {
        $rows = [];
        $result = $this->db()->query('SELECT media_file_id, track_number, language FROM media_new_subtitles ORDER BY media_file_id, track_number');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = [RowCast::int($row['media_file_id']), RowCast::nullableInt($row['track_number']), RowCast::nullableString($row['language'])];
        }

        return $rows;
    }

    /** @return list<string> Each track row's key, by its track number. */
    private function keys(): array
    {
        $keys = [];
        $result = $this->db()->query('SELECT subtitle_hash FROM media_new_subtitles WHERE track_number IS NOT NULL ORDER BY media_file_id, track_number');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $keys[] = RowCast::string($row['subtitle_hash'] ?? null);
        }

        return $keys;
    }

    private function lastCheckKind(): string
    {
        $result = $this->db()->querySingle('SELECT check_kind FROM media_subtitle_checks ORDER BY checked_at DESC, id DESC LIMIT 1');

        return RowCast::string($result);
    }

    private function tracks(): EmbeddedTrackChecks
    {
        return new EmbeddedTrackChecks($this->checks(), $this->owedListings());
    }

    private function owedListings(): OwedTrackListingRepository
    {
        $logger = self::createStub(LoggerInterface::class);

        return new OwedTrackListingRepository($this->mainDatabase(), $logger, new SqliteRunnerFactory(), new OwedWorkLedger($this->mainDatabase(), $logger, new SqliteRunnerFactory()));
    }

    private function checks(): SubtitleChecks
    {
        $logger = self::createStub(LoggerInterface::class);

        return new SubtitleChecks(
            new SubtitleCheckRepository($this->mainDatabase(), $logger, new SqliteRunnerFactory()),
            new SubtitleContentHash(),
            new EdgeHashProcessor($logger),
            $this->settings(),
            new ResultHandler($logger),
            new SubtitleLanguageFromName(new LanguageUtils(), new LanguageMatcher(new LanguageUtils())),
            new LanguageUtils(),
            new VobSubLanguages(new LanguageUtils()),
        );
    }

    private function settings(): Config
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturnCallback(fn(string $key): bool => match ($key) {
            SubtitleChecks::ENABLED_SETTING => $this->listing,
            SubtitleChecks::LIST_EMBEDDED_SETTING => $this->listEmbedded,
            SubtitleChecks::LIST_NO_LANGUAGE_SETTING => $this->noLanguage,
            default => false,
        });
        $config->method('settingString')->willReturnCallback(fn(string $key): string => $key === SubtitleChecks::LANGUAGES_SETTING ? $this->languages : '');

        return $config;
    }

    private function item(): int
    {
        $this->db()->exec("INSERT INTO media_titles (title, title_path, kind, created_at, updated_at) VALUES ('Show', '" . $this->tempDir . "', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $title = $this->db()->lastInsertRowID();
        $this->db()->exec("INSERT INTO libraries (name, kind) VALUES ('Series', 'library')");
        $this->libraryId = $this->db()->lastInsertRowID();
        $this->db()->exec("INSERT INTO media_items (media_title_id, kind, created_at, updated_at) VALUES ($title, 'media', '" . self::NOW . "', '" . self::NOW . "')");

        return $this->db()->lastInsertRowID();
    }

    private function video(string $name, string $bytes): int
    {
        return $this->file($name, $bytes);
    }

    /** Writes the file and its live `media_files` row, with its edge hash as a scan reads it. */
    private function file(string $name, string $bytes): int
    {
        $path = $this->tempDir . '/' . $name;
        self::assertNotFalse(file_put_contents($path, $bytes));

        return $this->row($path, strlen($bytes));
    }

    private function row(string $path, int $size): int
    {
        $edge = self::assertSucceeded((new EdgeHashProcessor(self::createStub(LoggerInterface::class)))->calculate($path));
        $statement = $this->db()->prepare(
            'INSERT INTO media_files (media_item_id, library_id, file_path, filename, file_extension, file_size, edge_hash, file_mtime, created_at)
             VALUES (:item, :library, :path, :name, :ext, :size, :edge, 1, :now)',
        );
        self::assertNotFalse($statement);
        $statement->bindValue(':item', $this->itemId, SQLITE3_INTEGER);
        $statement->bindValue(':library', $this->libraryId, SQLITE3_INTEGER);
        $statement->bindValue(':path', $path, SQLITE3_TEXT);
        $statement->bindValue(':name', basename($path), SQLITE3_TEXT);
        $statement->bindValue(':ext', pathinfo($path, PATHINFO_EXTENSION), SQLITE3_TEXT);
        $statement->bindValue(':size', $size, SQLITE3_INTEGER);
        $statement->bindValue(':edge', $edge, SQLITE3_BLOB);
        $statement->bindValue(':now', self::NOW, SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());

        return $this->db()->lastInsertRowID();
    }

    /** Writes new bytes at the file's path, and records the change as a task's install does. */
    private function replaceAtPath(int $mediaFileId, string $bytes): int
    {
        $path = RowCast::string($this->db()->querySingle('SELECT file_path FROM media_files WHERE id = ' . $mediaFileId));
        self::assertNotFalse(file_put_contents($path, $bytes));
        $this->softDelete($mediaFileId, DeleteReason::CHANGED);

        return $this->row($path, strlen($bytes));
    }

    private function softDelete(int $mediaFileId, string $reason): void
    {
        $statement = $this->db()->prepare('UPDATE media_files SET deleted_at = :now, deleted_reason = :reason WHERE id = :id');
        self::assertNotFalse($statement);
        $statement->bindValue(':now', self::NOW, SQLITE3_TEXT);
        $statement->bindValue(':reason', $reason, SQLITE3_TEXT);
        $statement->bindValue(':id', $mediaFileId, SQLITE3_INTEGER);
        self::assertNotFalse($statement->execute());
    }

    private function db(): SqliteConnection
    {
        return $this->mainDatabase()->getDb();
    }

    private function mainDatabase(): MainDatabase
    {
        if ($this->mainDatabase === null) {
            $config = self::createStub(Config::class);
            $config->method('getDbDir')->willReturn($this->tempDir);
            $this->mainDatabase = new MainDatabase(new SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        }

        return $this->mainDatabase;
    }

    private function runMigration(): void
    {
        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            $taskDb,
            $cacheDb,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
    }
}

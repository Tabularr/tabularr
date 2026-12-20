<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Inventory;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Inventory\EpisodeEvidenceParser;
use App\MediaProcessing\Subtitles\Inventory\MatchEvidenceKind;
use App\MediaProcessing\Subtitles\Inventory\MatchOutcome;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFolderLister;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryFactory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryRepository;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryService;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\UnmatchedSubtitle;
use App\MediaProcessing\Subtitles\Inventory\VideoMatcher;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\MediaProcessing\Subtitles\Inventory\VobSubLanguages;
use App\MediaProcessing\Subtitles\Inventory\WaitingVideoTrack;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\ProvidesDefaultExtensionGroups;
use Tests\Support\Subtitles\SeedsSubtitleLibrary;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The inventory end to end over a real schema and a real folder: a season of the mockup's
 * show on disk, its identity and stored tracks in the database.
 */
final class SubtitleInventoryServiceTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use ProvidesDefaultExtensionGroups;
    use SeedsSubtitleLibrary;

    private SqliteConnection $db;
    private string $show;
    private string $season;
    /** @var array<int, int> episode number to media_files id */
    private array $episodes = [];
    private int $seasonTwoVideo;
    private int $indexedSidecar;

    protected function setUp(): void
    {
        $root = $this->createTemporaryDirectory('subtitle-inventory');
        $this->db = $this->libraryDatabase($root . '/db')->getDb();
        $this->show = $root . '/Harbor Lights (2024)';
        $this->season = $this->show . '/Season 01';
        mkdir($this->season, 0777, true);
        mkdir($this->show . '/Season 02');

        $show = $this->seedShow($this->db, 'Harbor Lights', $this->show);
        $titles = [1 => 'Pilot Light', 'Low Water', "The Keeper's Log", 'The Tide Table', 'Fog Signal', 'Salt', 'Undertow', 'Landfall'];
        foreach ($titles as $number => $title) {
            $path = sprintf('%s/Harbor Lights - S01E%02d - %s.mkv', $this->season, $number, $title);
            touch($path);
            $this->episodes[$number] = $this->seedVideo($this->db, $show, $path, [$number], $title, size: 1000 + $number, mtime: 1_700_000_000 + $number);
        }
        $this->seasonTwoVideo = $this->seedVideo($this->db, [$show[0], $this->volumeOfSeasonTwo($show[0])], $this->show . '/Season 02/Harbor Lights - S02E05 - Tide Pools.mkv', [5], 'Tide Pools');
        touch($this->show . '/Season 02/Harbor Lights - S02E05 - Tide Pools.mkv');

        foreach ([
            'Harbor Lights - S01E01 - Pilot Light.en.srt',
            'Harbor Lights - S01E02 - Low Water.idx',
            'Harbor Lights - S01E02 - Low Water.sub',
            'Harbor Lights - S01E04 - The Tide Table.en.srt',
            'Harbor Lights - S01E04 - The Tide Table.en.forced.srt',
            'Harbor Lights - S01E04 - The Tide Table.fr.srt',
            'Harbor.Lights.S01E06.720p.eng.srt',
            'Harbor.Lights.S01E06E07.srt',
            'subs_final.srt',
            'Harbor Lights - S01E09 - Unindexed.mkv',
            'Harbor Lights - S01E09 - Unindexed.en.srt',
            'notes.txt',
        ] as $name) {
            touch($this->season . '/' . $name);
        }
        touch($this->show . '/Season 02/harbor lights ep 5.ass');

        // The index knows E01's sidecar, and a file of E05 that was deleted since.
        $this->indexedSidecar = $this->seedFile($this->db, $this->season . '/Harbor Lights - S01E01 - Pilot Light.en.srt');
        $this->seedFile($this->db, $this->season . '/Harbor Lights - S01E05 - Fog Signal.en.srt');

        $tideTable = $this->episodes[4];
        $this->seedRuntime($this->db, $tideTable, 3094.0);
        $this->seedTextTrack($this->db, $tideTable, ['stream_order' => 3, 'track_id' => 4, 'unique_id' => '444', 'format' => 'ASS', 'codec_id' => 'S_TEXT/ASS', 'element_count' => 590, 'title' => 'Latin American Spanish', 'language' => 'es-419', 'language_normalized' => 'ES']);
        $this->seedTextTrack($this->db, $tideTable, ['stream_order' => 2, 'track_id' => 3, 'unique_id' => '333', 'format' => 'UTF-8', 'codec_id' => 'S_TEXT/UTF8', 'element_count' => 611, 'title' => 'English', 'language' => 'en', 'language_normalized' => 'EN', 'default' => 1]);
        $this->seedTextTrack($this->db, $tideTable, ['stream_order' => 4, 'track_id' => 5, 'unique_id' => '555', 'format' => 'PGS', 'codec_id' => 'S_HDMV/PGS', 'element_count' => 1204, 'title' => 'English SDH', 'language' => 'en', 'language_normalized' => 'EN']);
        $this->seedTextTrack($this->db, $tideTable, ['stream_order' => 5, 'track_id' => 6, 'unique_id' => null, 'format' => 'UTF-8', 'element_count' => 31, 'title' => null, 'language' => 'und', 'forced' => 1]);
        $this->seedTextTrack($this->db, $tideTable, ['stream_order' => 6, 'track_id' => 7, 'unique_id' => '777', 'format' => 'UTF-8', 'element_count' => 600, 'title' => 'Director Commentary', 'language' => 'enm', 'service_kind' => 'HI']);
    }

    protected function tearDown(): void
    {
        $this->closeLibraryDatabases();
    }

    public function testAFolderScopeListsEveryVideoBelowItWithItsSources(): void
    {
        $inventory = $this->inventoryOfFolder();

        self::assertSame(9, count($inventory->videos));
        self::assertFalse($inventory->truncated);
        self::assertSame([], $inventory->unlistedFolders);
        self::assertSame(
            ['S01E01', 'S01E02', 'S01E03', 'S01E04', 'S01E05', 'S01E06', 'S01E07', 'S01E08', 'S02E05'],
            array_map(static fn(VideoSubtitles $video): string => $video->episodeCode(), $inventory->videos),
        );

        $tideTable = $this->video($inventory, 4);
        self::assertSame('The Tide Table', $tideTable->entryTitle);
        self::assertSame('Harbor Lights', $tideTable->titleName);
        self::assertSame(3094.0, $tideTable->runtimeSeconds);
        self::assertSame(1004, $tideTable->fingerprint->size);
    }

    public function testExternalFilesComeFirstThenEmbeddedTracksByStreamOrder(): void
    {
        $sources = $this->video($this->inventoryOfFolder(), 4)->sources;

        self::assertSame(
            ['.en.forced.srt', '.en.srt', '.fr.srt', 'English', 'Latin American Spanish', 'English SDH', '', 'Director Commentary'],
            array_map(static fn(SubtitleSource $source): string => $source->isExternal() ? $source->nameSuffix : $source->title, $sources),
        );
        self::assertSame(SubtitleOrigin::External, $sources[0]->origin);
        self::assertSame(SubtitleOrigin::Embedded, $sources[3]->origin);
    }

    /**
     * A track a run wrote into a copy of the video that waits in Staged Files is listed with the
     * video, before the video's own tracks, named by its row and its place in the copy, dated by the
     * copy, and taken for no track of the video in the library.
     */
    public function testATrackOfACopyThatWaitsInStagedFilesIsListedWithItsVideo(): void
    {
        $copy = $this->season . '/.tmp/Harbor Lights - S01E04 - The Tide Table.mkv';
        $waiting = new WaitingVideoTrack(41, $this->episodes[4], $this->season . '/Harbor Lights - S01E04 - The Tide Table.mkv', $copy, 1, 'Signs', 'eng', 'en', 'ass', false, true, new SourceFingerprint(2048, 1_700_000_100));

        $result = $this->service(waitingTracks: [$waiting])->forVideos([$this->episodes[4]]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $sources = $result->getValue()->videos[0]->sources;
        $track = $sources[3];
        self::assertSame('staged:' . $this->episodes[4] . ':41:track:1', $track->key());
        self::assertSame([SubtitleOrigin::Embedded, $copy, 41, 1, null, null], [$track->origin, $track->path, $track->stagedId, $track->stagedTrack, $track->uniqueId, $track->streamOrder]);
        self::assertSame([SubtitleFormat::Ass, 'Signs', 'en', true], [$track->format, $track->title, $track->languageCode, $track->default]);
        self::assertSame([2048, 1_700_000_100], [$track->fingerprint?->size, $track->fingerprint?->mtime]);
        self::assertTrue($track->isWaiting() && $track->isWaitingTrack());
        self::assertSame('English', $sources[4]->title, 'The video\'s own tracks follow the waiting copy\'s track.');
        self::assertSame($track, $result->getValue()->find('staged:' . $this->episodes[4] . ':41:track:1'));
    }

    public function testExternalFilesCarryTheirNameTagsAndEvidence(): void
    {
        $sources = $this->sourcesByName($this->video($this->inventoryOfFolder(), 4));

        $forced = $sources['.en.forced.srt'];
        self::assertTrue($forced->forced);
        self::assertSame('en', $forced->languageCode);
        self::assertSame(MatchEvidenceKind::ExactStem, $forced->evidence?->kind);
        self::assertSame($this->season . '/Harbor Lights - S01E04 - The Tide Table.en.forced.srt', $forced->path);
        self::assertNull($forced->cueCount);
        self::assertNull($forced->fingerprint);
        self::assertSame('fr', $sources['.fr.srt']->languageCode);
    }

    public function testEmbeddedTracksCarryTheirStoredProperties(): void
    {
        $sources = $this->sourcesByName($this->video($this->inventoryOfFolder(), 4));

        $english = $sources['English'];
        self::assertTrue($english->default);
        self::assertSame(611, $english->cueCount);
        self::assertSame(SubtitleFormat::Srt, $english->format);
        self::assertSame(2, $english->streamOrder);
        self::assertSame('embedded:' . $this->episodes[4] . ':uid:333', $english->key());
        self::assertTrue($english->fingerprint?->equals($this->video($this->inventoryOfFolder(), 4)->fingerprint));

        $latin = $sources['Latin American Spanish'];
        self::assertSame('es-419', $latin->language);
        self::assertSame('es', $latin->languageCode);
        self::assertSame(SubtitleFormat::Ass, $latin->format);

        $sdh = $sources['English SDH'];
        self::assertTrue($sdh->hearingImpaired);
        self::assertFalse($sdh->hearingImpairedFlag, 'Its title says SDH and MediaInfo reported no flag.');
        self::assertTrue($sdh->isImageBased());

        $untitled = $sources[''];
        self::assertSame('', $untitled->language);
        self::assertSame('', $untitled->languageCode);
        self::assertTrue($untitled->forced);
        self::assertSame('embedded:' . $this->episodes[4] . ':order:5', $untitled->key());
        self::assertTrue($untitled->hasFewCues($this->video($this->inventoryOfFolder(), 4)->runtimeSeconds));

        $commentary = $sources['Director Commentary'];
        self::assertTrue($commentary->commentary);
        self::assertTrue($commentary->hearingImpaired);
        self::assertTrue($commentary->hearingImpairedFlag, 'MediaInfo reported the flag as a service kind.');
        self::assertSame('enm', $commentary->languageCode);
    }

    public function testAFileNamedForTheEpisodeButNotTheVideoIsMatchedByItsCode(): void
    {
        $salt = $this->video($this->inventoryOfFolder(), 6);

        self::assertCount(1, $salt->sources);
        self::assertSame('Harbor.Lights.S01E06.720p.eng.srt', $salt->sources[0]->nameSuffix);
        self::assertSame(MatchEvidenceKind::SeasonEpisode, $salt->sources[0]->evidence?->kind);
        self::assertFalse($salt->sources[0]->evidence->followsVideoName());
        self::assertSame('en', $salt->sources[0]->languageCode);
    }

    public function testFilesNoVideoClaimsNeedAVideoWithAReason(): void
    {
        $unmatched = $this->inventoryOfFolder()->unmatched;

        self::assertSame(
            ['Harbor.Lights.S01E06E07.srt' => MatchOutcome::Ambiguous, 'subs_final.srt' => MatchOutcome::NoEvidence],
            array_combine(
                array_map(static fn(UnmatchedSubtitle $file): string => $file->fileName(), $unmatched),
                array_map(static fn(UnmatchedSubtitle $file): MatchOutcome => $file->match->outcome, $unmatched),
            ),
        );
        self::assertSame('The name holds 2 episodes, S01E06 and S01E07.', $unmatched[0]->match->reason);
    }

    public function testAFileOfAVideoOutsideTheScopeIsLeftOut(): void
    {
        $inventory = $this->inventoryOfFolder();
        $all = [];
        foreach ($inventory->videos as $video) {
            foreach ($video->sources as $source) {
                $all[] = $source->fileName;
            }
        }
        $all = [...$all, ...array_map(static fn(UnmatchedSubtitle $file): string => $file->fileName(), $inventory->unmatched)];

        self::assertNotContains('Harbor Lights - S01E09 - Unindexed.en.srt', $all);
        self::assertNotContains('notes.txt', $all);
    }

    public function testAVobSubPairIsOneSource(): void
    {
        $lowWater = $this->video($this->inventoryOfFolder(), 2);

        self::assertCount(1, $lowWater->sources);
        self::assertSame('.idx', $lowWater->sources[0]->nameSuffix);
        self::assertSame(SubtitleFormat::VobSub, $lowWater->sources[0]->format);
        self::assertTrue($lowWater->sources[0]->isImageBased());
    }

    /** A VobSub file with several languages carries each of them, and one with one language goes by its name. */
    public function testAVobSubFileWithSeveralLanguagesNamesEachOfThem(): void
    {
        $index = $this->season . '/Harbor Lights - S01E02 - Low Water.idx';
        file_put_contents($index, "id: en, index: 0\ntimestamp: 00:00:01:000, filepos: 000000000\n\nid: fr, index: 1\ntimestamp: 00:00:02:000, filepos: 000000800\n");
        $source = $this->video($this->inventoryOfFolder(), 2)->sources[0];
        self::assertSame(['en', 'fr'], $source->languageCodes());
        self::assertSame('English, French', $source->languageName(new LanguageUtils()));

        file_put_contents($index, "id: fr, index: 0\ntimestamp: 00:00:01:000, filepos: 000000000\n");
        $source = $this->video($this->inventoryOfFolder(), 2)->sources[0];
        self::assertSame([], $source->languageCodes(), 'Its name says no language.');
        self::assertSame('', $source->languageName(new LanguageUtils()));
    }

    public function testTheListingWinsOverTheIndex(): void
    {
        $inventory = $this->inventoryOfFolder();

        // E05's indexed sidecar is gone from disk, and E01's carries its index id.
        self::assertSame([], $this->video($inventory, 5)->sources);
        self::assertSame($this->indexedSidecar, $this->video($inventory, 1)->sources[0]->subtitleFileId);
        self::assertNull($this->sourcesByName($this->video($inventory, 4))['.en.srt']->subtitleFileId);
    }

    public function testAnEpisodeNumberAloneMatchesWithinItsOwnFolder(): void
    {
        // Two videos are episode 5, one per season, but each folder is matched on its own.
        $seasonTwo = $this->videoById($this->inventoryOfFolder(), $this->seasonTwoVideo);

        self::assertCount(1, $seasonTwo->sources);
        self::assertSame('ep 5 in the name', $seasonTwo->sources[0]->evidence?->label());
    }

    public function testASelectionListsOnlyItsVideosAndLeavesTheOthersFilesOut(): void
    {
        $result = $this->service()->forVideos([$this->episodes[4], 999_999]);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $inventory = $result->getValue();

        self::assertCount(1, $inventory->videos);
        self::assertSame(8, $inventory->sourceCount());
        // A file of an unselected video is not a file that needs a video.
        self::assertSame(
            ['Harbor.Lights.S01E06E07.srt', 'subs_final.srt'],
            array_map(static fn(UnmatchedSubtitle $file): string => $file->fileName(), $inventory->unmatched),
        );
    }

    public function testAScopeOverTheLimitIsCutAndMarked(): void
    {
        $result = $this->service()->forFolder($this->show, 3);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        self::assertCount(3, $result->getValue()->videos);
        self::assertTrue($result->getValue()->truncated);
    }

    public function testAnUnreachableFolderFallsBackToIndexedFilesByStem(): void
    {
        // Without a listing the videos outside the scope are unknown, so only a stem is trusted.
        $this->seedFile($this->db, $this->season . '/Harbor.Lights.S01E06.720p.eng.srt');
        $this->seedFile($this->db, $this->season . '/subs_final.srt');

        $result = $this->service(ProbeGuardFactory::skipping($this->season))->forFolder($this->season, 100);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $inventory = $result->getValue();

        self::assertSame([$this->season], $inventory->unlistedFolders);
        self::assertSame([], $inventory->unmatched);
        self::assertSame($this->season . '/Harbor Lights - S01E01 - Pilot Light.en.srt', $this->video($inventory, 1)->sources[0]->path);
        // Stale while the share is down, and said so through unlistedFolders.
        self::assertSame('.en.srt', $this->video($inventory, 5)->sources[0]->nameSuffix);
        self::assertSame(5, count($this->video($inventory, 4)->sources));
        self::assertSame([], $this->video($inventory, 6)->sources);
        self::assertNull($this->video($inventory, 1)->videoListed);
    }

    public function testAVideoGoneFromItsListedFolderIsMarkedNotListed(): void
    {
        unlink(sprintf('%s/Harbor Lights - S01E03 - %s.mkv', $this->season, "The Keeper's Log"));

        $inventory = $this->inventoryOfFolder();

        self::assertFalse($this->video($inventory, 3)->videoListed);
        self::assertTrue($this->video($inventory, 4)->videoListed);
    }

    /** A video of two seasons' episodes names both with their seasons, and its title joins theirs. */
    public function testAVideoOfTwoSeasonsNamesBothEpisodes(): void
    {
        $show = $this->seedShow($this->db, 'Loose', $this->show . '/Loose');
        $path = $this->show . '/Season 02/Loose.S01E24-S02E01.mkv';
        touch($path);
        $id = $this->seedVideo($this->db, $show, $path, [24, 1], 'End');
        $this->insert($this->db, 'media_volumes', ['media_title_id' => $show[0], 'number' => 22, 'created_at' => $this->seededAt, 'updated_at' => $this->seededAt]);
        $this->db->exec('UPDATE media_entries SET name = \'Start\', media_volume_id = ' . $this->db->lastInsertRowID() . ' WHERE number = 1 AND media_title_id = ' . $show[0]);

        $video = $this->videoById($this->inventoryOfFolder(), $id);

        self::assertStringEndsWith('E24, S22E01', $video->episodeCode());
        self::assertSame('End + Start', $video->entryTitle);
    }

    public function testAVideoWithoutAnEpisodeEntryReadsItsName(): void
    {
        $show = $this->seedShow($this->db, 'Loose', $this->show . '/Loose');
        $path = $this->show . '/Season 02/Loose.S03E07.mkv';
        touch($path);
        $id = $this->seedVideo($this->db, $show, $path, []);

        $video = $this->videoById($this->inventoryOfFolder(), $id);

        self::assertSame(3, $video->season);
        self::assertSame([7], $video->episodes);
        self::assertSame('', $video->entryTitle);
    }

    public function testADeletedOrNonVideoIdIsLeftOut(): void
    {
        $deleted = $this->seedFile($this->db, $this->season . '/Old.mkv', deletedAt: '2026-01-01 00:00:00');

        $result = $this->service()->forVideos([$deleted, $this->indexedSidecar]);

        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue()->videos);
    }

    private function inventoryOfFolder(): SubtitleInventory
    {
        $result = $this->service()->forFolder($this->show, 1000);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /** @param list<WaitingVideoTrack> $waitingTracks */
    private function service(?UnreachableRootGuard $guard = null, array $waitingTracks = []): SubtitleInventoryService
    {
        $logger = new SpyLogger();
        $parser = new EpisodeEvidenceParser();

        return new SubtitleInventoryService(
            new SubtitleInventoryRepository($this->openLibraryDatabase(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), resultHandler: new \App\Core\Utils\ResultHandler(self::createStub(LoggerInterface::class)), ),
            new SubtitleFolderLister($guard ?? ProbeGuardFactory::probesEverything(), $logger),
            new VideoMatcher($parser),
            $parser,
            new SubtitleNameParser(new LanguageUtils()),
            new SubtitleInventoryFactory(),
            $this->extensionGroups(),
            new ResultHandler($logger),
            $logger,
            new VobSubLanguages(new LanguageUtils()),
            new \Tests\Support\Subtitles\WaitingFiles(),
            new \Tests\Support\Subtitles\WaitingTracks($waitingTracks),
            \Tests\Support\Subtitles\ReplacedVideosFactory::over($this->openLibraryDatabase(), self::createStub(\App\Config\Config::class)),
        );
    }

    private function video(SubtitleInventory $inventory, int $episode): VideoSubtitles
    {
        return $this->videoById($inventory, $this->episodes[$episode]);
    }

    private function videoById(SubtitleInventory $inventory, int $id): VideoSubtitles
    {
        foreach ($inventory->videos as $video) {
            if ($video->videoId === $id) {
                return $video;
            }
        }
        self::fail('No video ' . $id . ' in the inventory.');
    }

    /** @return array<string, SubtitleSource> external files by suffix, tracks by title */
    private function sourcesByName(VideoSubtitles $video): array
    {
        $byName = [];
        foreach ($video->sources as $source) {
            $byName[$source->isExternal() ? $source->nameSuffix : $source->title] = $source;
        }

        return $byName;
    }

    private function volumeOfSeasonTwo(int $titleId): int
    {
        $this->insert($this->db, 'media_volumes', ['media_title_id' => $titleId, 'number' => 2, 'created_at' => $this->seededAt, 'updated_at' => $this->seededAt]);

        return (int) $this->db->lastInsertRowID();
    }
}

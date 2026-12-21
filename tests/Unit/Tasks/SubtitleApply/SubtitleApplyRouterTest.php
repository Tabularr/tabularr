<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\SubtitleApply;

use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Inventory\EpisodeEvidenceParser;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFolderLister;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryFactory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryRepository;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryService;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\MediaProcessing\Subtitles\Inventory\VideoMatcher;
use App\MediaProcessing\Subtitles\Inventory\VobSubLanguages;
use App\MediaProcessing\Subtitles\Inventory\WaitingVideoTrack;
use App\MediaProcessing\Subtitles\Naming\SubtitleNameConflict;
use App\Tasks\Plans\SubtitleEmbedPlan;
use App\Tasks\Plans\SubtitleFilePlan;
use App\Tasks\Plans\TrackEditPlan;
use App\Tasks\Plans\VideoSubtitlePlan;
use App\Tasks\SubtitleApply\SubtitleApplyAction;
use App\Tasks\SubtitleApply\SubtitleApplyGates;
use App\Tasks\SubtitleApply\SubtitleApplyRequest;
use App\Tasks\SubtitleApply\SubtitleApplyRouter;
use App\Tasks\SubtitleApply\SubtitleApplyRouting;
use App\Tasks\TrackEdit\TrackFlagEdit;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Manage\MoveToTrash;
use App\Tasks\User\Subtitles\CleanEmbeddedSubtitles;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\ConvertAssToSrt;
use App\Tasks\User\Subtitles\ConvertSubtitles;
use App\Tasks\User\Subtitles\EditSubtitleTracksInStagedFiles;
use App\Tasks\User\Subtitles\EmbedSubtitles;
use App\Tasks\User\Subtitles\ExtractSubtitles;
use App\Tasks\User\Subtitles\FixEmbeddedSubtitles;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use App\Tasks\User\Subtitles\RenameSubtitles;
use App\Tasks\User\Subtitles\SyncEmbeddedSubtitles;
use App\Tasks\User\Subtitles\SyncSubtitleFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\ProvidesDefaultExtensionGroups;
use Tests\Support\Subtitles\BuildsSubtitleApplyRouter;
use Tests\Support\Subtitles\SeedsSubtitleLibrary;
use Tests\Support\Subtitles\SubtitleFilePlanAdmissionFactory;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The apply router over a real schema, a real season folder and the real inventory, with
 * the task launch recorded rather than run.
 */
final class SubtitleApplyRouterTest extends TestCase
{
    use BuildsSubtitleApplyRouter;
    use AssertsResults;
    use CreatesTemporaryDirectories;
    use ProvidesDefaultExtensionGroups;
    use SeedsSubtitleLibrary;

    private string $season = '';
    private int $pilot = 0;
    private int $tideTable = 0;
    /** @var \Closure(string, int): int Adds a video of this extension and episode, and returns its ID. */
    private \Closure $addVideo;
    /** @var list<array<string, mixed>> */
    private array $launches = [];
    /** @var list<Result<mixed>> */
    private array $launchResults = [];
    /** @var list<WaitingVideoTrack> the tracks of copies that wait in Staged Files */
    private array $waitingTracks = [];

    protected function setUp(): void
    {
        $root = $this->createTemporaryDirectory('subtitle-apply-router');
        $db = $this->libraryDatabase($root . '/db')->getDb();
        $show = $root . '/Harbor Lights (2024)';
        $this->season = $show . '/Season 01';
        mkdir($this->season, 0777, true);

        $ids = $this->seedShow($db, 'Harbor Lights', $show);
        foreach ([1 => 'Pilot Light', 4 => 'The Tide Table'] as $number => $title) {
            $path = sprintf('%s/Harbor Lights - S01E%02d - %s.mkv', $this->season, $number, $title);
            touch($path);
            $id = $this->seedVideo($db, $ids, $path, [$number], $title, size: 5000 + $number, mtime: 1_790_000_000 + $number);
            $number === 1 ? $this->pilot = $id : $this->tideTable = $id;
        }
        $this->addVideo = function (string $extension, int $number) use ($db, $ids): int {
            $path = sprintf('%s/Harbor Lights - S01E%02d - Ebb.%s', $this->season, $number, $extension);
            touch($path);

            return $this->seedVideo($db, $ids, $path, [$number], 'Ebb', size: 5000 + $number, mtime: 1_790_000_000 + $number);
        };
        file_put_contents($this->season . '/Harbor Lights - S01E01 - Pilot Light.en.srt', "1\n00:00:01,000 --> 00:00:02,000\nHello.\n\n");
        file_put_contents($this->season . '/Harbor Lights - S01E01 - Pilot Light.fr.srt', "1\n00:00:01,000 --> 00:00:02,000\nBonjour.\n\n");
        file_put_contents($this->season . '/Harbor Lights - S01E04 - The Tide Table.en.ass', "[Script Info]\n");
        $this->seedTextTrack($db, $this->tideTable, ['stream_order' => 2, 'track_id' => 3, 'unique_id' => '333', 'format' => 'UTF-8', 'codec_id' => 'S_TEXT/UTF8', 'element_count' => 611, 'title' => 'English', 'language' => 'en', 'language_normalized' => 'EN']);
        $this->seedTextTrack($db, $this->tideTable, ['stream_order' => 3, 'track_id' => 4, 'unique_id' => '444', 'format' => 'ASS', 'codec_id' => 'S_TEXT/ASS', 'element_count' => 590, 'title' => 'Signs', 'language' => 'en', 'language_normalized' => 'EN']);
        $this->seedTextTrack($db, $this->tideTable, ['stream_order' => 4, 'track_id' => 5, 'unique_id' => '555', 'format' => 'PGS', 'codec_id' => 'S_HDMV/PGS', 'element_count' => 1204, 'title' => 'English SDH', 'language' => 'en', 'language_normalized' => 'EN']);
        $this->seedTextTrack($db, $this->tideTable, ['stream_order' => 5, 'track_id' => 6, 'unique_id' => '666', 'format' => 'WebVTT', 'codec_id' => 'S_TEXT/WEBVTT', 'element_count' => 100, 'title' => 'WebVTT', 'language' => 'en', 'language_normalized' => 'EN']);
    }

    protected function tearDown(): void
    {
        $this->closeLibraryDatabases();
    }

    public function testAMixedCleanSplitsByKindAndListsEveryRefusalWithItsReason(): void
    {
        $routing = $this->route(SubtitleApplyAction::Clean, [
            ['key' => $this->key($this->pilot, '.en.srt')],
            ['key' => $this->key($this->pilot, '.fr.srt')],
            ['key' => 'embedded:' . $this->tideTable . ':uid:333'],
            ['key' => 'embedded:' . $this->tideTable . ':uid:555'],
            ['key' => 'external:' . $this->pilot . ':' . $this->season . '/notes.srt'],
        ]);

        self::assertCount(2, $routing->routes);
        $route = $routing->routes[0];
        self::assertSame(TaskKeys::of(CleanSubtitleFiles::class), $route->taskKey);
        self::assertSame('Clean Subtitle Files', $route->taskLabel);
        self::assertSame([$this->key($this->pilot, '.en.srt')], $route->sourceKeys);
        self::assertSame(1, $route->targetCount);
        self::assertSame(TaskKeys::of(CleanEmbeddedSubtitles::class), $routing->routes[1]->taskKey);
        self::assertSame(['embedded:' . $this->tideTable . ':uid:333'], $routing->routes[1]->sourceKeys);
        self::assertSame([
            ['key' => $this->key($this->pilot, '.fr.srt'), 'reason' => 'This subtitle is French and its language is outside Subtitle Languages to Clean.'],
            ['key' => 'embedded:' . $this->tideTable . ':uid:555', 'reason' => SubtitleApplyGates::IMAGE_BASED],
            ['key' => 'external:' . $this->pilot . ':' . $this->season . '/notes.srt', 'reason' => SubtitleApplyRouter::REASON_NOT_LISTED],
        ], $routing->refused);
        self::assertSame([], $this->launches, 'Routing launches nothing.');
    }

    public function testTheRunsOptionsDecideTheGates(): void
    {
        $routing = $this->route(SubtitleApplyAction::Clean, [['key' => $this->key($this->pilot, '.fr.srt')]], ['cleaning_languages' => []]);

        self::assertSame([], $routing->refused);
        self::assertSame([$this->key($this->pilot, '.fr.srt')], $routing->routes[0]->sourceKeys);
    }

    public function testApplyLaunchesTheExternalTaskWithAPlanItsTaskAccepts(): void
    {
        $srt = $this->season . '/Harbor Lights - S01E01 - Pilot Light.en.srt';
        clearstatcache();

        $routing = $this->apply(SubtitleApplyAction::Clean, [
            ['key' => $this->key($this->pilot, '.en.srt'), 'line_overrides' => ['1000:abc' => 'keep']],
        ], ['purge_threshold' => 4, 'subtitle_languages' => ['en'], 'cleaning_languages' => ['en', 'eng', 'und']], [
            'ask_connections_to_rescan' => true,
            'rename_in_media_manager' => true,
        ]);

        self::assertTrue($routing->launchedAny());
        self::assertSame(['job_id' => 71, 'status' => 'starting'], $routing->routes[0]->job);
        self::assertCount(1, $this->launches);
        $launch = $this->launches[0];
        self::assertSame(TaskKeys::of(CleanSubtitleFiles::class), $launch['task_key']);
        self::assertSame('manual', $launch['trigger_source']);
        self::assertSame(
            ['purge_threshold' => 4, 'cleaning_languages' => ['en', 'eng', 'und'], 'skip_processed' => false, 'ask_connections_to_rescan' => true, 'rename_in_media_manager' => true],
            $launch['options'],
            'A key the task does not declare is left out, and an absent tick sends nothing.',
        );

        $plan = SubtitleFilePlan::fromArray($this->launched(0, 'plan'));
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $entry = $plan->getValue()->entries()[0];
        self::assertSame($this->pilot, $entry->videoId);
        self::assertSame(['1000:abc' => 'keep'], $entry->lineOverrides);
        self::assertTrue(
            SubtitleFilePlanAdmissionFactory::reader()->fingerprint($srt)->getValue()->equals($entry->fingerprint()),
            'An unpreviewed file is dated at the Apply.',
        );
    }

    public function testApplyKeepsTheFingerprintThePreviewShowed(): void
    {
        $routing = $this->apply(SubtitleApplyAction::Fix, [
            ['key' => $this->key($this->pilot, '.en.srt'), 'fingerprint' => ['size' => 12, 'mtime' => 1_700_000_123]],
        ]);

        self::assertSame(TaskKeys::of(FixSubtitleFiles::class), $this->launches[0]['task_key']);
        $plan = SubtitleFilePlan::fromArray($this->launched(0, 'plan'));
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        self::assertSame(12, $plan->getValue()->entries()[0]->fingerprintSize);
        self::assertSame(1_700_000_123, $plan->getValue()->entries()[0]->fingerprintMtime);
        self::assertSame([], $routing->refused);
    }

    /** Fix carries the cues a person edited and the changes a person left out into its plan. */
    public function testFixCarriesTheEditsAndTheChangesLeftOutIntoItsPlan(): void
    {
        $routing = $this->apply(SubtitleApplyAction::Fix, [
            ['key' => $this->key($this->pilot, '.en.srt'), 'cue_edits' => ['1000:abc' => 'Hello.'], 'undone_changes' => [['2000:def', '2500:ghi']]],
        ]);

        self::assertSame([], $routing->refused);
        $plan = SubtitleFilePlan::fromArray($this->launched(0, 'plan'));
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        self::assertSame(['1000:abc' => 'Hello.'], $plan->getValue()->entries()[0]->cueEdits);
        self::assertSame([['2000:def', '2500:ghi']], $plan->getValue()->entries()[0]->undoneChanges);
    }

    /** Only Fix leaves a change out, and only Clean and Fix take a cue edited by hand. */
    public function testAnEditOrAChangeLeftOutIsRefusedByAnActionThatDoesNotTakeIt(): void
    {
        $cleanUndone = $this->route(SubtitleApplyAction::Clean, [['key' => $this->key($this->pilot, '.en.srt'), 'undone_changes' => [['2000:def']]]]);
        $syncEdit = $this->route(SubtitleApplyAction::Sync, [['key' => $this->key($this->pilot, '.en.srt'), 'cue_edits' => ['1000:abc' => 'Hi.']]], ['offset_ms' => 1500]);

        self::assertSame(SubtitleApplyRouter::REASON_UNDONE_CHANGES, $cleanUndone->refused[0]['reason'] ?? '');
        self::assertSame(SubtitleApplyRouter::REASON_CUE_EDITS, $syncEdit->refused[0]['reason'] ?? '');
    }

    public function testFixRefusesLineChoicesAndFilesItsTaskDoesNotRead(): void
    {
        $routing = $this->route(SubtitleApplyAction::Fix, [
            ['key' => $this->key($this->pilot, '.en.srt'), 'line_overrides' => ['1000:abc' => 'keep']],
            ['key' => $this->key($this->tideTable, '.en.ass')],
        ]);

        self::assertSame([], $routing->routes);
        self::assertSame([
            ['key' => $this->key($this->pilot, '.en.srt'), 'reason' => SubtitleApplyRouter::REASON_LINE_CHOICES],
            ['key' => $this->key($this->tideTable, '.en.ass'), 'reason' => 'Fix Subtitle Files works on SRT and WebVTT files.'],
        ], $routing->refused);
    }

    public function testEmbeddedTracksOfOneVideoBecomeOneEntry(): void
    {
        $routing = $this->apply(SubtitleApplyAction::Clean, [
            ['key' => 'embedded:' . $this->tideTable . ':uid:444', 'line_overrides' => ['1000:abc' => 'remove']],
            ['key' => 'embedded:' . $this->tideTable . ':uid:333'],
            ['key' => $this->key($this->pilot, '.en.srt')],
        ]);

        self::assertSame([TaskKeys::of(CleanSubtitleFiles::class), TaskKeys::of(CleanEmbeddedSubtitles::class)], array_column($this->launches, 'task_key'));
        self::assertSame(['external', 'embedded'], array_map(static fn($route): string => $route->kind->value, $routing->routes));
        self::assertSame(1, $routing->routes[1]->targetCount);
        self::assertSame(['embedded:' . $this->tideTable . ':uid:444', 'embedded:' . $this->tideTable . ':uid:333'], $routing->routes[1]->sourceKeys);

        $plan = VideoSubtitlePlan::fromArray($this->launched(1, 'plan'));
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $entry = $plan->getValue()->entries()[0];
        self::assertSame($this->tideTable, $entry->videoId);
        self::assertSame(5004, $entry->fingerprintSize, 'An embedded source is dated by its video\'s stored size.');
        self::assertSame(1_790_000_004, $entry->fingerprintMtime);
        self::assertSame([2, 3], array_map(static fn($track): int => $track->streamOrder, $entry->tracks));
        self::assertSame(['333', '444'], array_map(static fn($track): ?string => $track->uniqueId, $entry->tracks));
        self::assertSame(['1000:abc' => 'remove'], $entry->tracks[1]->lineOverrides);
        self::assertArrayNotHasKey('purge_threshold', $this->launched(1, 'options'));
    }

    /** An embedded SRT track goes to Fix Embedded Subtitles, and an ASS track is refused with the format it lacks. */
    public function testAnEmbeddedFixRoutesSrtTracksToTheVideoTask(): void
    {
        $routing = $this->route(SubtitleApplyAction::Fix, [
            ['key' => 'embedded:' . $this->tideTable . ':uid:333'],
            ['key' => 'embedded:' . $this->tideTable . ':uid:444'],
        ]);

        self::assertSame([TaskKeys::of(FixEmbeddedSubtitles::class)], array_map(static fn($route): string => $route->taskKey, $routing->routes));
        self::assertSame(['embedded:' . $this->tideTable . ':uid:333'], $routing->routes[0]->sourceKeys);
        self::assertSame([
            ['key' => 'embedded:' . $this->tideTable . ':uid:444', 'reason' => 'Fix Embedded Subtitles works on SRT tracks.'],
        ], $routing->refused);
    }

    /**
     * Sync to Audio sends the lines a person kept in the step, as Keep choices of their numbers,
     * with each subtitle through the plan, and both Retime tasks apply them.
     */
    public function testSyncToAudioCarriesTheLinesAPersonKept(): void
    {
        $routing = $this->apply(SubtitleApplyAction::Sync, [
            ['key' => $this->key($this->pilot, '.en.srt'), 'line_overrides' => ['line:135' => 'keep']],
            ['key' => 'embedded:' . $this->tideTable . ':uid:333', 'line_overrides' => ['line:7' => 'keep']],
        ], ['sync_method' => 'speech']);

        self::assertSame([], $routing->refused);
        self::assertSame([TaskKeys::of(SyncSubtitleFiles::class), TaskKeys::of(SyncEmbeddedSubtitles::class)], array_column($this->launches, 'task_key'));
        $files = SubtitleFilePlan::fromArray($this->launched(0, 'plan'));
        self::assertTrue($files->isSuccess(), $files->getMessage());
        self::assertSame(['line:135' => 'keep'], $files->getValue()->entries()[0]->lineOverrides);
    }

    /**
     * Basic Sync moves every line, so it applies no choice of a line, and a sync against the audio
     * applies only choices of lines: Keep, and the Remove that Take Out sends while Keep Every Line
     * is on.
     */
    public function testASyncRefusesChoicesItDoesNotApply(): void
    {
        $routing = $this->route(SubtitleApplyAction::Sync, [
            ['key' => $this->key($this->pilot, '.en.srt'), 'line_overrides' => ['line:135' => 'keep']],
        ], ['offset_ms' => 1500]);
        $cueChoice = $this->route(SubtitleApplyAction::Sync, [
            ['key' => $this->key($this->pilot, '.en.srt'), 'line_overrides' => ['cue:135' => 'remove']],
        ], ['sync_method' => 'speech']);
        $takenOut = $this->route(SubtitleApplyAction::Sync, [
            ['key' => $this->key($this->pilot, '.en.srt'), 'line_overrides' => ['line:135' => 'remove']],
        ], ['sync_method' => 'speech']);

        self::assertSame(SubtitleApplyRouter::REASON_LINE_CHOICES, $routing->refused[0]['reason'] ?? '');
        self::assertSame(SubtitleApplyRouter::REASON_LINE_CHOICES, $cueChoice->refused[0]['reason'] ?? '');
        self::assertSame([], $takenOut->refused);
    }

    /** Basic Sync sends a file of any text format to its file task and an SRT track to its video task. */
    public function testASyncRoutesTextFilesAndSrtTracksAndRefusesOtherTracks(): void
    {
        $routing = $this->apply(SubtitleApplyAction::Sync, [
            ['key' => $this->key($this->pilot, '.en.srt')],
            ['key' => $this->key($this->tideTable, '.en.ass')],
            ['key' => 'embedded:' . $this->tideTable . ':uid:333'],
            ['key' => 'embedded:' . $this->tideTable . ':uid:444'],
            ['key' => 'embedded:' . $this->tideTable . ':uid:555'],
        ], ['offset_ms' => 1500]);

        self::assertSame([TaskKeys::of(SyncSubtitleFiles::class), TaskKeys::of(SyncEmbeddedSubtitles::class)], array_column($this->launches, 'task_key'));
        self::assertSame([$this->key($this->pilot, '.en.srt'), $this->key($this->tideTable, '.en.ass')], $routing->routes[0]->sourceKeys);
        self::assertSame(['embedded:' . $this->tideTable . ':uid:333'], $routing->routes[1]->sourceKeys);
        self::assertSame(1500, $this->launched(0, 'options')['offset_ms']);
        self::assertSame([
            ['key' => 'embedded:' . $this->tideTable . ':uid:444', 'reason' => 'Retime Embedded Subtitles works on SRT tracks.'],
            ['key' => 'embedded:' . $this->tideTable . ':uid:555', 'reason' => SubtitleApplyGates::IMAGE_BASED],
        ], $routing->refused);
    }

    public function testRouteLeavesAnUnpreviewedFileUndated(): void
    {
        $routing = $this->route(SubtitleApplyAction::Fix, [['key' => $this->key($this->pilot, '.en.srt')]]);

        $entries = $routing->routes[0]->plan['entries'];
        self::assertIsArray($entries);
        $entry = $entries[0];
        self::assertIsArray($entry);
        self::assertNull($entry['fingerprint']);
    }

    public function testAConversionCollisionDoesNotDiscardALaterIndependentSource(): void
    {
        file_put_contents($this->season . '/Harbor Lights - S01E04 - The Tide Table.en.vtt', "WEBVTT\n");
        $routing = $this->route(SubtitleApplyAction::Convert, [
            ['key' => $this->key($this->tideTable, '.en.ass')],
            ['key' => $this->key($this->tideTable, '.en.vtt')],
            ['key' => $this->key($this->pilot, '.en.srt')],
        ], ['target_format' => 'SRT']);

        self::assertSame([$this->key($this->tideTable, '.en.ass')], $routing->routes[0]->sourceKeys);
        self::assertCount(2, $routing->refused);
        self::assertSame(SubtitleApplyRouter::REASON_SAME_TARGET, $routing->refused[0]['reason']);
        self::assertSame('The file is already SRT.', $routing->refused[1]['reason']);
    }

    public function testExternalAndEmbeddedConversionsOfOneVideoRemainIndependent(): void
    {
        $routing = $this->route(SubtitleApplyAction::Convert, [
            ['key' => $this->key($this->tideTable, '.en.ass')],
            ['key' => 'embedded:' . $this->tideTable . ':uid:444'],
        ]);

        self::assertSame([], $routing->refused);
        self::assertSame([TaskKeys::of(ConvertSubtitles::class), TaskKeys::of(ConvertAssToSrt::class)], array_map(static fn($route): string => $route->taskKey, $routing->routes));
    }

    public function testAScalarLaunchValueIsRetainedAndANoOpHasNoJob(): void
    {
        $this->launchResults = [Result::successWithInt(72), Result::noOp('No launch.')];
        $routing = $this->apply(SubtitleApplyAction::Clean, [
            ['key' => $this->key($this->pilot, '.en.srt')],
            ['key' => 'embedded:' . $this->tideTable . ':uid:333'],
        ]);

        self::assertSame(['value' => 72], $routing->routes[0]->job);
        self::assertNull($routing->routes[1]->job);
        self::assertSame('No launch.', $routing->routes[1]->error);
    }

    public function testNameAndRemovalRoutesRetainTheirAcceptedSourceKeys(): void
    {
        $key = 'embedded:' . $this->tideTable . ':uid:333';
        $name = $this->route(SubtitleApplyAction::Name, [['key' => $key, 'name' => ['language' => 'fr']]]);
        $trash = $this->route(SubtitleApplyAction::Trash, [['key' => $key]]);

        self::assertSame([$key], $name->routes[0]->sourceKeys);
        self::assertSame([$key], $trash->routes[0]->sourceKeys);
        self::assertSame('Move to Trash', $this->route(SubtitleApplyAction::Trash, [['key' => $this->key($this->pilot, '.en.srt')]])->routes[0]->taskLabel);
        self::assertSame('Embed Subtitles', $this->route(SubtitleApplyAction::Embed, [['key' => $this->key($this->pilot, '.en.srt')]])->routes[0]->taskLabel);
    }

    public function testVobSubTrashIncludesItsCompanionAndIgnoresOtherCompanions(): void
    {
        $stem = $this->season . '/Harbor Lights - S01E01 - Pilot Light.en';
        file_put_contents($stem . '.IDX', 'index');
        file_put_contents($stem . '.sub', 'images');
        $routing = $this->route(SubtitleApplyAction::Trash, [['key' => $this->key($this->pilot, '.IDX')]]);
        self::assertSame([$stem . '.IDX', $stem . '.sub'], $routing->routes[0]->targetPaths);

        $routing = $this->route(SubtitleApplyAction::Trash, [['key' => $this->key($this->pilot, '.en.srt')]]);
        self::assertSame([$stem . '.srt'], $routing->routes[0]->targetPaths);
    }

    public function testConvertRoutesOneEmbeddedFormatPerVideoAndListsTheOtherForAnotherApply(): void
    {
        $routing = $this->route(SubtitleApplyAction::Convert, [
            ['key' => 'embedded:' . $this->tideTable . ':uid:444'],
            ['key' => 'embedded:' . $this->tideTable . ':uid:666'],
            ['key' => $this->key($this->tideTable, '.en.ass')],
        ], ['target_format' => 'srt']);

        self::assertSame([TaskKeys::of(ConvertSubtitles::class), TaskKeys::of(ConvertAssToSrt::class)], array_map(static fn($route): string => $route->taskKey, $routing->routes), json_encode($routing->refused) ?: '');
        self::assertSame([['key' => 'embedded:' . $this->tideTable . ':uid:666', 'reason' => SubtitleApplyRouter::REASON_MIXED_VIDEO_FORMATS]], $routing->refused);
    }

    public function testConvertListsTheSecondOfTwoFilesThatConvertToOneName(): void
    {
        file_put_contents($this->season . '/Harbor Lights - S01E04 - The Tide Table.en.vtt', "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nHello.\n");
        $routing = $this->route(SubtitleApplyAction::Convert, [
            ['key' => $this->key($this->tideTable, '.en.ass')],
            ['key' => $this->key($this->tideTable, '.en.vtt')],
        ], ['target_format' => 'srt']);

        self::assertSame([$this->key($this->tideTable, '.en.ass')], $routing->routes[0]->sourceKeys);
        self::assertSame([['key' => $this->key($this->tideTable, '.en.vtt'), 'reason' => SubtitleApplyRouter::REASON_SAME_TARGET]], $routing->refused);
    }

    public function testAnEmbeddedTrackWhoseVideoChangedAfterThePreviewIsRefused(): void
    {
        $routing = $this->route(SubtitleApplyAction::Clean, [
            ['key' => 'embedded:' . $this->tideTable . ':uid:333', 'fingerprint' => ['size' => 9, 'mtime' => 1_790_000_004]],
        ]);

        self::assertSame([], $routing->routes);
        self::assertSame(SubtitleApplyRouter::REASON_VIDEO_CHANGED, $routing->refused[0]['reason']);
    }

    public function testAFailedLaunchIsReportedOnItsRouteAndTheOtherRouteStillLaunches(): void
    {
        $this->launchResults = [
            Result::invalidArgumentFailure('Clean Subtitle Files cannot run: the library is read only.'),
            Result::successWithArray(['job_id' => 72, 'status' => 'queued']),
        ];

        $routing = $this->apply(SubtitleApplyAction::Clean, [
            ['key' => $this->key($this->pilot, '.en.srt')],
            ['key' => 'embedded:' . $this->tideTable . ':uid:333'],
        ]);

        self::assertTrue($routing->launchedAny());
        self::assertSame('Clean Subtitle Files cannot run: the library is read only.', $routing->routes[0]->error);
        self::assertNull($routing->routes[0]->job);
        self::assertSame(['job_id' => 72, 'status' => 'queued'], $routing->routes[1]->job);
    }

    public function testNameRenamesAnExternalFileAndLeavesOutOneThatDoesNotChange(): void
    {
        $routing = $this->apply(SubtitleApplyAction::Name, [
            ['key' => $this->key($this->pilot, '.en.srt'), 'name' => ['sdh' => 'on']],
            ['key' => $this->key($this->pilot, '.fr.srt')],
        ]);

        self::assertSame([$this->key($this->pilot, '.fr.srt')], $routing->unchanged, 'A name that already follows its video and keeps every tag changes nothing.');
        self::assertSame([TaskKeys::of(RenameSubtitles::class)], array_column($this->launches, 'task_key'));
        self::assertSame(1, $routing->routes[0]->targetCount);
        $plan = SubtitleFilePlan::fromArray($this->launched(0, 'plan'));
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        self::assertSame('Harbor Lights - S01E01 - Pilot Light.en.sdh.srt', $plan->getValue()->entries()[0]->newName);
        self::assertSame(SubtitleNameConflict::Skip, $plan->getValue()->entries()[0]->onConflict);
    }

    public function testNamePlansARenameThatChangesOnlyTheCase(): void
    {
        file_put_contents($this->season . '/Harbor Lights - S01E04 - The Tide Table.EN.srt', "1
00:00:01,000 --> 00:00:02,000
Hello.

");

        $routing = $this->apply(SubtitleApplyAction::Name, [['key' => $this->key($this->tideTable, '.EN.srt')]]);

        self::assertSame([], $routing->unchanged, 'The rename task renames a case-only change.');
        self::assertSame([TaskKeys::of(RenameSubtitles::class)], array_column($this->launches, 'task_key'));
        $plan = SubtitleFilePlan::fromArray($this->launched(0, 'plan'));
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        self::assertSame('Harbor Lights - S01E04 - The Tide Table.en.srt', $plan->getValue()->entries()[0]->newName);
    }

    public function testATakenNameIsLeftOutWhenSkippedAndPlannedWithTheChoiceOtherwise(): void
    {
        $skipped = $this->route(SubtitleApplyAction::Name, [['key' => $this->key($this->pilot, '.fr.srt'), 'name' => ['language' => 'en']]]);
        $kept = $this->apply(SubtitleApplyAction::Name, [['key' => $this->key($this->pilot, '.fr.srt'), 'name' => ['language' => 'en', 'on_conflict' => 'keep_both']]]);

        $outcome = $skipped->outcomes[$this->key($this->pilot, '.fr.srt')];
        self::assertTrue($outcome->taken);
        self::assertSame('Harbor Lights - S01E01 - Pilot Light.1.en.srt', $outcome->keepBothName);
        self::assertSame([], $skipped->routes);
        self::assertSame([$this->key($this->pilot, '.fr.srt')], $skipped->unchanged);
        self::assertTrue($kept->launchedAny());
        $plan = SubtitleFilePlan::fromArray($this->launched(0, 'plan'));
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        self::assertSame('Harbor Lights - S01E01 - Pilot Light.en.srt', $plan->getValue()->entries()[0]->newName, 'The task picks the counter when it runs.');
        self::assertSame(SubtitleNameConflict::KeepBoth, $plan->getValue()->entries()[0]->onConflict);
    }

    public function testNameChangesTheTracksOfOneVideoThroughOneEditTracksEntry(): void
    {
        $routing = $this->apply(SubtitleApplyAction::Name, [
            ['key' => 'embedded:' . $this->tideTable . ':uid:333', 'name' => ['language' => 'fr', 'role' => 'default']],
            ['key' => 'embedded:' . $this->tideTable . ':uid:555', 'name' => ['sdh' => 'on']],
        ]);

        self::assertSame([], $routing->refused, 'An image-based track takes a language and flags.');
        self::assertSame([TaskKeys::of(EditTracks::class)], array_column($this->launches, 'task_key'));
        self::assertSame(1, $routing->routes[0]->targetCount);
        $plan = TrackEditPlan::fromArray($this->launched(0, 'plan'));
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $tracks = $plan->getValue()->entries()[0]->tracks;
        self::assertSame([0, 1, 2, 3, 4], array_map(static fn($track): int => $track->sourceStreamOrder, $tracks), 'Every stream stays, in its order.');
        self::assertSame('fra', $tracks[2]->languageEdit, 'A language travels as three letters, which an MP4 needs.');
        self::assertSame(TrackFlagEdit::On, $tracks[2]->flags['default']);
        self::assertSame(TrackFlagEdit::Leave, $tracks[2]->flags['hearing_impaired']);
        self::assertNull($tracks[3]->languageEdit);
        self::assertSame(TrackFlagEdit::Leave, $tracks[3]->flags['default']);
        self::assertSame(TrackFlagEdit::On, $tracks[4]->flags['hearing_impaired'], 'A title that says SDH does not set the flag, so the Apply sets it.');
        self::assertSame(TrackFlagEdit::Leave, $tracks[4]->flags['forced'], 'SDH alone leaves the role.');
    }

    public function testNameHandsEditTracksTheLaunchBoxes(): void
    {
        $this->apply(SubtitleApplyAction::Name, [
            ['key' => 'embedded:' . $this->tideTable . ':uid:333', 'name' => ['language' => 'fr']],
        ], [], ['ask_connections_to_rescan' => true, 'check_file_use' => false]);

        $options = $this->launched(0, 'options');
        self::assertTrue($options['ask_connections_to_rescan'] ?? null);
        self::assertFalse($options['check_file_use'] ?? null);
    }

    public function testNameRefusesALanguageTheAppDoesNotKnow(): void
    {
        $routing = $this->route(SubtitleApplyAction::Name, [['key' => $this->key($this->pilot, '.en.srt'), 'name' => ['language' => 'xq']]]);

        self::assertSame([['key' => $this->key($this->pilot, '.en.srt'), 'reason' => SubtitleApplyRouter::REASON_UNKNOWN_LANGUAGE]], $routing->refused);
    }

    public function testMoveToTrashSendsFilesToMoveToTrashAndTracksToEditTracks(): void
    {
        $routing = $this->apply(SubtitleApplyAction::Trash, [
            ['key' => $this->key($this->pilot, '.en.srt')],
            ['key' => 'embedded:' . $this->tideTable . ':uid:333'],
            ['key' => 'embedded:' . $this->tideTable . ':uid:555'],
        ]);

        self::assertSame([], $routing->refused);
        self::assertSame([TaskKeys::of(MoveToTrash::class), TaskKeys::of(EditTracks::class)], array_column($this->launches, 'task_key'));
        self::assertArrayNotHasKey('plan', $this->launches[0], 'Move to Trash takes the files as its targets.');
        self::assertSame([$this->season . '/Harbor Lights - S01E01 - Pilot Light.en.srt'], $this->launched(0, 'target_paths'));
        self::assertSame(1, $routing->routes[0]->targetCount);
        self::assertFalse($routing->routes[0]->targetsVideos());

        $plan = TrackEditPlan::fromArray($this->launched(1, 'plan'));
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        self::assertSame(
            [0, 1, 3],
            array_map(static fn($track): int => $track->sourceStreamOrder, $plan->getValue()->entries()[0]->tracks),
            'The removed tracks are left out of the entry, and every other stream stays in its order.',
        );
        self::assertSame(1, $routing->routes[1]->targetCount);
        self::assertTrue($routing->routes[1]->targetsVideos());
    }

    public function testExtractRoutesTheTracksOfAnMkvAndRefusesAnExternalFile(): void
    {
        $routing = $this->route(SubtitleApplyAction::Extract, [
            ['key' => $this->key($this->pilot, '.en.srt')],
            ['key' => 'embedded:' . $this->tideTable . ':uid:333'],
            ['key' => 'embedded:' . $this->tideTable . ':uid:555'],
        ]);

        self::assertSame([['key' => $this->key($this->pilot, '.en.srt'), 'reason' => SubtitleApplyGates::EXTRACT_EXTERNAL]], $routing->refused);
        self::assertCount(1, $routing->routes);
        self::assertSame(TaskKeys::of(ExtractSubtitles::class), $routing->routes[0]->taskKey);
        $plan = VideoSubtitlePlan::fromArray($routing->routes[0]->plan);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        self::assertSame([2, 4], array_map(static fn($track): int => $track->streamOrder, $plan->getValue()->entries()[0]->tracks));
    }

    public function testEmbedPlansTheFilesOfAVideoWithTheLanguageTheirNamesGive(): void
    {
        $routing = $this->apply(SubtitleApplyAction::Embed, [
            ['key' => $this->key($this->pilot, '.en.srt')],
            ['key' => $this->key($this->pilot, '.fr.srt')],
            ['key' => 'embedded:' . $this->tideTable . ':uid:333'],
        ], ['keep_subtitle_files' => true, 'languages' => ['en']]);

        self::assertSame([['key' => 'embedded:' . $this->tideTable . ':uid:333', 'reason' => SubtitleApplyGates::EMBED_EMBEDDED]], $routing->refused);
        self::assertSame([TaskKeys::of(EmbedSubtitles::class)], array_column($this->launches, 'task_key'));
        self::assertSame(1, $routing->routes[0]->targetCount);
        self::assertTrue($routing->routes[0]->targetsVideos(), 'Embed counts the videos it changes.');
        self::assertTrue($this->launched(0, 'options')['keep_subtitle_files'] ?? null);

        $plan = SubtitleEmbedPlan::fromArray($this->launched(0, 'plan'));
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $entry = $plan->getValue()->entries()[0];
        self::assertSame($this->season . '/Harbor Lights - S01E01 - Pilot Light.mkv', $entry->path);
        self::assertSame(5001, $entry->fingerprintSize, 'The video is dated by its stored size.');
        self::assertSame(['en', 'fr'], array_map(static fn($file): string => $file->language, $entry->files), 'A plan names its files, so the languages option does not narrow them.');
    }

    /**
     * The yes to Edit Subtitles' question converts the videos that need it. An MP4 that takes its
     * text file as it is stays an MP4, and one that gets an image file becomes an MKV.
     */
    public function testAnAgreedConversionConvertsOnlyTheVideosThatNeedIt(): void
    {
        $avi = ($this->addVideo)('avi', 6);
        $mp4 = ($this->addVideo)('mp4', 7);
        $image = ($this->addVideo)('mp4', 8);
        foreach (['06 - Ebb.en.srt', '07 - Ebb.en.srt', '08 - Ebb.en.sup'] as $name) {
            file_put_contents($this->season . '/Harbor Lights - S01E' . $name, "1\n00:00:01,000 --> 00:00:02,000\nHello.\n\n");
        }
        $sources = [
            ['key' => $this->key($avi, '.en.srt')],
            ['key' => $this->key($mp4, '.en.srt')],
            ['key' => $this->key($image, '.en.sup')],
        ];

        $routing = $this->apply(SubtitleApplyAction::Embed, $sources, ['convert_to_mkv' => true, SubtitleApplyRouter::CONVERT_ONLY_NEEDED => true]);

        self::assertSame([], $routing->refused);
        $options = $this->launched(0, 'options');
        self::assertTrue($options['convert_to_mkv'] ?? null);
        self::assertArrayNotHasKey(SubtitleApplyRouter::CONVERT_ONLY_NEEDED, $options, 'The task declares no such option.');
        self::assertSame(['mkv', 'mp4', 'm4v', 'avi'], $options['include_extensions'] ?? null, 'The run takes the AVI its plan names.');
        self::assertSame([$avi => false, $mp4 => true, $image => false], $this->keptContainers(0));

        $this->apply(SubtitleApplyAction::Embed, $sources, ['convert_to_mkv' => true]);
        self::assertSame([$avi => false, $mp4 => false, $image => false], $this->keptContainers(1), 'The option set by hand converts every video.');
    }

    /** @return array<int, bool> whether the launched plan keeps each video's container, by video ID */
    private function keptContainers(int $launch): array
    {
        $plan = SubtitleEmbedPlan::fromArray($this->launched($launch, 'plan'));
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $kept = [];
        foreach ($plan->getValue()->entries() as $entry) {
            $kept[$entry->videoId] = $entry->keepsContainer;
        }

        return $kept;
    }

    /** @return iterable<string, array{string, string}> */
    public static function externalFormats(): iterable
    {
        foreach (SubtitleFormat::EXTENSIONS as $extension) {
            $reason = in_array($extension, ['sup', 'idx'], true) ? SubtitleApplyGates::IMAGE_BASED
                : ($extension === 'srt' ? 'The file is already SRT.'
                    : (in_array($extension, ['ass', 'ssa', 'vtt'], true) ? '' : 'Only ASS, SSA, and WebVTT files convert to SRT.'));
            yield $extension => [$extension, $reason];
        }
    }

    #[DataProvider('externalFormats')]
    public function testConversionRoutesEveryExternalFormat(string $extension, string $reason): void
    {
        $stem = $this->season . '/Harbor Lights - S01E01 - Pilot Light.de';
        file_put_contents($stem . '.' . $extension, 'subtitle');
        $key = $this->key($this->pilot, '.de.' . $extension);
        $routing = $this->route(SubtitleApplyAction::Convert, [['key' => $key]], ['target_format' => 'srt']);
        self::assertSame(
            $reason === '' ? [[TaskKeys::of(ConvertSubtitles::class)], []] : [[], [['key' => $key, 'reason' => $reason]]],
            [array_map(static fn($route): string => $route->taskKey, $routing->routes), $routing->refused],
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function embeddedFormats(): iterable
    {
        foreach (SubtitleFormat::cases() as $format) {
            $reason = in_array($format, [SubtitleFormat::Srt, SubtitleFormat::Ass, SubtitleFormat::Ssa,
                SubtitleFormat::WebVtt, SubtitleFormat::Pgs, SubtitleFormat::VobSub], true)
                ? '' : SubtitleApplyGates::EXTRACT_FORMAT;
            yield $format->value => [$format->value, $reason];
        }
    }

    #[DataProvider('embeddedFormats')]
    public function testExtractionRoutesEveryEmbeddedFormat(string $format, string $reason): void
    {
        $fingerprint = new \App\MediaProcessing\Subtitles\Inventory\SourceFingerprint(5001, 1_790_000_001);
        $source = new \App\MediaProcessing\Subtitles\Inventory\SubtitleSource(
            \App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin::Embedded,
            $this->pilot,
            $this->season . '/Harbor Lights - S01E01 - Pilot Light.mkv',
            '',
            '',
            '123',
            2,
            '',
            'English',
            'en',
            false,
            false,
            false,
            false,
            SubtitleFormat::from($format),
            $format,
            10,
            $fingerprint,
            null,
            null,
        );
        $inventory = new \App\MediaProcessing\Subtitles\Inventory\SubtitleInventory([
            new \App\MediaProcessing\Subtitles\Inventory\VideoSubtitles(
                $this->pilot,
                $source->path,
                'Harbor Lights',
                [[1, 1]],
                'Pilot Light',
                60.0,
                $fingerprint,
                [$source],
            ),
        ], [], [], false);
        $result = $this->router()->route(SubtitleApplyAction::Extract, $this->request([['key' => $source->key()]], []), $inventory);
        $routing = self::assertSucceeded($result);
        self::assertSame(
            $reason === '' ? [[TaskKeys::of(ExtractSubtitles::class)], []]
            : [[], [['key' => $source->key(), 'reason' => $reason]]],
            [array_map(static fn($route): string => $route->taskKey, $routing->routes), $routing->refused],
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function embedLanguages(): iterable
    {
        yield 'region' => ['pt-BR', 'pt-BR'];
        yield 'plain' => ['de', 'de'];
        yield 'unknown' => ['zz', ''];
    }

    #[DataProvider('embedLanguages')]
    public function testEmbedPreservesTheLanguageAndSubtitleFlags(string $tag, string $expected): void
    {
        $path = $this->season . '/Harbor Lights - S01E01 - Pilot Light.' . $tag . '.forced.sdh.srt';
        file_put_contents($path, 'subtitle');
        $routing = $this->apply(SubtitleApplyAction::Embed, [['key' => $this->key($this->pilot, '.' . $tag . '.forced.sdh.srt')]]);
        $plan = self::assertSucceeded(SubtitleEmbedPlan::fromArray($routing->routes[0]->plan));
        $file = $plan->entries()[0]->files[0];
        self::assertSame([$path, $expected, true, true], [$file->path, $file->language, $file->forced, $file->hearingImpaired]);
    }

    public function testAReplaceCollisionKeepsTheReviewedRenameChoice(): void
    {
        $key = $this->key($this->pilot, '.fr.srt');
        $routing = $this->apply(SubtitleApplyAction::Name, [['key' => $key, 'name' => ['language' => 'en', 'on_conflict' => 'replace']]]);
        $plan = self::assertSucceeded(SubtitleFilePlan::fromArray($routing->routes[0]->plan));
        $entry = $plan->entries()[0];
        self::assertSame(
            [[$key], 'Harbor Lights - S01E01 - Pilot Light.en.srt', 'replace'],
            [$routing->routes[0]->sourceKeys, $entry->newName, $entry->onConflict->value],
        );
    }

    public function testConversionRefusesAnExistingDestination(): void
    {
        file_put_contents($this->season . '/Harbor Lights - S01E04 - The Tide Table.en.srt', 'existing subtitle');
        $key = $this->key($this->tideTable, '.en.ass');
        $routing = $this->route(SubtitleApplyAction::Convert, [['key' => $key]], ['target_format' => 'srt']);
        self::assertSame([[], [['key' => $key, 'reason' => 'The target subtitle already exists.']]], [$routing->routes, $routing->refused]);
    }

    /** An Edit of a file and of two tracks inside one video runs one task for each, and each video is written once. */
    public function testAnEditOfAFileAndOfTwoTracksOfAVideoRunsTheTaskOfEach(): void
    {
        $file = $this->key($this->pilot, '.en.srt');
        $tracks = ['embedded:' . $this->tideTable . ':uid:333', 'embedded:' . $this->tideTable . ':uid:444'];
        $cues = [['start' => 1000, 'end' => 2500, 'text' => 'The lamp is lit, friend.', 'from' => 'c1']];

        $routing = $this->apply(SubtitleApplyAction::Edit, array_map(static fn(string $key): array => ['key' => $key, 'cues' => $cues], [$file, ...$tracks]));

        self::assertSame([], $routing->refused);
        self::assertSame([TaskKeys::of(\App\Tasks\User\Subtitles\EditSubtitleFiles::class), TaskKeys::of(\App\Tasks\User\Subtitles\EditEmbeddedSubtitles::class)], array_column($this->launches, 'task_key'));
        $plan = \App\Tasks\Plans\VideoSubtitlePlan::fromArray($this->launched(1, 'plan'));
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        self::assertCount(1, $plan->getValue()->entries());
        self::assertSame([1, 1], array_map(static fn($track): int => count($track->editedCues), $plan->getValue()->entries()[0]->tracks));
    }

    /** A person who deletes every cue, or takes the text out of each, is told why that subtitle is not saved, and the others are. */
    public function testAnEditThatLeavesNoCueWithTextIsRefusedWithItsReasonAndTheOthersAreSaved(): void
    {
        $file = $this->key($this->pilot, '.en.srt');
        $tracks = ['embedded:' . $this->tideTable . ':uid:333', 'embedded:' . $this->tideTable . ':uid:444'];

        $routing = $this->apply(SubtitleApplyAction::Edit, [
            ['key' => $file, 'cues' => []],
            ['key' => $tracks[0], 'cues' => [['start' => 0, 'end' => 900, 'text' => " \u{a0}\n", 'from' => 'c1']]],
            ['key' => $tracks[1], 'cues' => [['start' => 1000, 'end' => 2500, 'text' => 'The lamp is lit, friend.', 'from' => 'c1']]],
        ]);

        self::assertSame([
            ['key' => $file, 'reason' => SubtitleApplyRouter::REASON_NO_CUE_LEFT],
            ['key' => $tracks[0], 'reason' => SubtitleApplyRouter::REASON_NO_CUE_LEFT],
        ], $routing->refused);
        self::assertSame([[$tracks[1]]], array_column($routing->routes, 'sourceKeys'));
        self::assertSame([], $routing->unchanged);
    }

    /**
     * An Edit of a track a run wrote into a copy that waits in Staged Files goes to Edit Subtitle
     * Tracks in Staged Files, with the copy dated as the Edit step read it and the track named by its
     * place in the copy, and every other step leaves the track with the reason it gives.
     */
    public function testAnEditOfATrackInAWaitingCopyWritesIntoTheCopyAndNoOtherStepTakesIt(): void
    {
        $copy = $this->season . '/.tmp/Harbor Lights - S01E04 - The Tide Table.mkv';
        $this->waitingTracks = [new WaitingVideoTrack(41, $this->tideTable, $this->season . '/Harbor Lights - S01E04 - The Tide Table.mkv', $copy, 1, 'Signs', 'eng', 'en', 'ass', false, false, new SourceFingerprint(2048, 1_790_000_100))];
        $key = 'staged:' . $this->tideTable . ':41:track:1';
        $cues = [['start' => 1000, 'end' => 2500, 'text' => 'The lamp is lit, friend.', 'from' => 'c1']];

        $routing = $this->apply(SubtitleApplyAction::Edit, [['key' => $key, 'fingerprint' => ['size' => 2048, 'mtime' => 1_790_000_100], 'cues' => $cues]]);

        self::assertSame([], $routing->refused);
        self::assertSame(TaskKeys::of(EditSubtitleTracksInStagedFiles::class), $routing->routes[0]->taskKey);
        self::assertSame(['version' => 1, 'entries' => [[
            'staged_id' => 41,
            'video_id' => $this->tideTable,
            'path' => $copy,
            'fingerprint' => ['size' => 2048, 'mtime' => 1_790_000_100],
            'tracks' => [['track' => 1, 'format' => 'ass', 'cues' => $cues]],
        ]]], $this->launched(0, 'plan'));

        foreach ([SubtitleApplyAction::Clean, SubtitleApplyAction::Fix, SubtitleApplyAction::Sync] as $action) {
            self::assertSame([['key' => $key, 'reason' => NameMark::fromStars(WaitingVideoTrack::ONLY_EDIT)]], $this->route($action, [['key' => $key]])->refused, $action->value);
        }
    }

    // helpers

    /**
     * One array field of a recorded launch.
     *
     * @return array<string, mixed>
     */
    private function launched(int $index, string $field): array
    {
        $value = $this->launches[$index][$field] ?? null;
        self::assertIsArray($value);

        return self::stringKeyed($value);
    }

    /**
     * @param array<array-key, mixed> $values
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $values): array
    {
        $out = [];
        foreach ($values as $key => $value) {
            $out[(string) $key] = $value;
        }

        return $out;
    }

    private function key(int $videoId, string $suffix): string
    {
        $inventory = $this->inventory()->forVideos([$videoId]);
        self::assertTrue($inventory->isSuccess(), $inventory->getMessage());
        foreach ($inventory->getValue()->videos[0]->sources as $source) {
            if ($source->isExternal() && str_ends_with($source->fileName, $suffix)) {
                return $source->key();
            }
        }
        self::fail('No ' . $suffix . ' beside video ' . $videoId);
    }

    /**
     * @param list<array<string, mixed>> $sources
     * @param array<string, mixed> $options
     */
    private function route(SubtitleApplyAction $action, array $sources, array $options = []): SubtitleApplyRouting
    {
        $result = $this->router()->route($action, $this->request($sources, $options));
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /**
     * @param list<array<string, mixed>> $sources
     * @param array<string, mixed> $options
     * @param array<string, mixed> $launchBoxes
     */
    private function apply(SubtitleApplyAction $action, array $sources, array $options = [], array $launchBoxes = []): SubtitleApplyRouting
    {
        $result = $this->router()->apply($action, $this->request($sources, $options, $launchBoxes));
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /**
     * @param list<array<string, mixed>> $sources
     * @param array<string, mixed> $options
     * @param array<string, mixed> $launchBoxes
     */
    private function request(array $sources, array $options, array $launchBoxes = []): SubtitleApplyRequest
    {
        $request = SubtitleApplyRequest::fromArray(['sources' => $sources, 'options' => $options, ...$launchBoxes]);
        self::assertTrue($request->isSuccess(), $request->getMessage());

        return $request->getValue();
    }

    private function router(): SubtitleApplyRouter
    {
        return $this->subtitleApplyRouter($this->inventory(), function (array $input): Result {
            $this->launches[] = self::stringKeyed($input);

            return array_shift($this->launchResults) ?? Result::successWithArray(['job_id' => 71, 'status' => 'starting']);
        }, [$this->tideTable => self::mkvRecord($this->tideTable, [
            ['stream_order' => 2, 'unique_id' => '333', 'format' => 'UTF-8', 'language' => 'en', 'default' => 1],
            ['stream_order' => 3, 'unique_id' => '444', 'format' => 'ASS', 'language' => 'en'],
            ['stream_order' => 4, 'unique_id' => '555', 'format' => 'PGS', 'language' => 'en', 'title' => 'English SDH'],
        ])]);
    }

    private function inventory(): SubtitleInventoryService
    {
        $logger = new SpyLogger();
        $parser = new EpisodeEvidenceParser();

        return new SubtitleInventoryService(
            new SubtitleInventoryRepository($this->openLibraryDatabase(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), resultHandler: new \App\Core\Utils\ResultHandler(self::createStub(LoggerInterface::class)), ),
            new SubtitleFolderLister(ProbeGuardFactory::probesEverything(), $logger),
            new VideoMatcher($parser),
            $parser,
            new SubtitleNameParser(new LanguageUtils()),
            new SubtitleInventoryFactory(),
            $this->extensionGroups(),
            new ResultHandler($logger),
            $logger,
            new VobSubLanguages(new LanguageUtils()),
            new \Tests\Support\Subtitles\WaitingFiles(),
            new \Tests\Support\Subtitles\WaitingTracks($this->waitingTracks),
            \Tests\Support\Subtitles\ReplacedVideosFactory::over($this->openLibraryDatabase(), self::createStub(\App\Config\Config::class)),
        );
    }
}

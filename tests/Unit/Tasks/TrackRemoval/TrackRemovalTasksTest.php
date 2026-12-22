<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackRemoval;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\LongNameFailure;
use App\Core\Models\Result;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\ValueCatalog;
use App\Library\Files\MediaFileRepository;
use App\Library\Models\MediaFile;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\TrackRemovalWriter;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshotService;
use App\Tasks\TrackRemoval\AudioTrackRemovalSelector;
use App\Tasks\TrackRemoval\SubtitleTrackRemovalSelector;
use App\Tasks\TrackRemoval\TrackRemovalLanguages;
use App\Tasks\User\Audio\RemoveAudioTracks;
use App\Tasks\User\Subtitles\RemoveSubtitleTracks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\UnreadableMediaFiles;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Each exposed option changes its task's selection and produces an explanatory report. */
final class TrackRemovalTasksTest extends TestCase
{
    use UnreadableMediaFiles;
    use CreatesTemporaryDirectories;
    private int $writes = 0;

    /**
     * What the writer answers when a dry run asks whether the copy would lose a language, or null for nothing lost.
     *
     * @var Result<mixed>|null
     */
    private ?Result $dryRunAnswer = null;
    /** @var list<?int> */
    private array $writtenOrders = [];

    /** The plan of the run, which Keep Tracks sets for a run again, or none. */
    private ?\App\Tasks\Plans\TaskPlanRegistry $plans = null;

    /**
     * @param array<string, mixed> $options
     * @param Result<mixed>|null $planned what the installer answers for the new version's name
     * @return Result<ProcessOutcome>
     */
    private function decide(bool $audio, array $options, MediaInfoAudio|MediaInfoText $candidate, ?string $original = null, bool $dry = true, string $container = 'mkv', ?Result $planned = null, ?MediaFileRepository $unreadable = null): Result
    {
        $utils = new LanguageUtils();
        $normalizer = new TrackLanguageNormalizer($utils);
        $languages = new TrackRemovalLanguages(new LanguageMatcher($utils), $normalizer);
        $roles = new TrackRoleDetector();
        $logger = new SpyLogger();
        $results = new ResultHandler($logger);
        $run = self::createStub(RunOptions::class);
        $run->method('isDryRun')->willReturn($dry);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($run);
        $audioTracks = [new MediaInfoAudio(streamOrder: 1, language: 'en', format: 'AAC', channels: 6)];
        $textTracks = [new MediaInfoText(streamOrder: 2, language: 'en', format: 'UTF-8')];
        if ($audio) {
            self::assertInstanceOf(MediaInfoAudio::class, $candidate);
            $audioTracks[] = $candidate;
        } else {
            self::assertInstanceOf(MediaInfoText::class, $candidate);
            $textTracks[] = $candidate;
        }
        $record = new MediaInfoRecord(audioTracks: $audioTracks, textTracks: $textTracks);
        $media = self::createStub(MediaInfoService::class);
        $media->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject($record));
        $files = $unreadable;
        if ($files === null) {
            $files = $this->createMock(MediaFileRepository::class);
            $files->expects(self::once())->method('findFileById')->with(42)->willReturn(
                FileLookup::found(new MediaFile(42, 1, 1, '/library/Movie.mkv', 'Movie.mkv', 'mkv', 100, null, 0, null, null, '', originalLanguage: $original)),
            );
        }
        $writer = self::createStub(TrackRemovalWriter::class);
        $writer->method('checkInADryRun')->willReturnCallback(fn(): Result => $this->dryRunAnswer ?? Result::success());
        $writer->method('remove')->willReturnCallback($this->recordWrite(...));
        $installer = self::createStub(FileInstaller::class);
        $installer->method('planNewVersionPath')->willReturn($planned ?? Result::success());
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);
        $class = $audio ? RemoveAudioTracks::class : RemoveSubtitleTracks::class;
        $task = new $class(
            $config,
            $logger,
            $results,
            $media,
            new TrackSnapshotService($normalizer),
            $files,
            $writer,
            $installer,
            $utils,
            $taskOptions,
            new AudioTrackRemovalSelector($languages, $roles, new \App\Tasks\TrackSelection\TrackSelector(new \App\Tasks\TrackEdit\TrackRoleDetector(), new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils()), new \App\Core\Utils\LanguageUtils())),
            new SubtitleTrackRemovalSelector($languages, $roles, new \App\Tasks\TrackSelection\TrackSelector(new \App\Tasks\TrackEdit\TrackRoleDetector(), new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils()), new \App\Core\Utils\LanguageUtils())),
            $this->plans ?? new \App\Tasks\Plans\TaskPlanRegistry(),
        );
        $file = new TaskRunFile('/library/Movie.' . $container);
        $file->setDbIdentityResolver(static fn(): array => ['media_file_id' => 42]);
        return $task->processItem($file);
    }

    /** @param list<?int> $orders
     * @return Result<null>
     */
    private function recordWrite(TaskRunFile $file, string $kind, array $orders): Result
    {
        $this->writes++;
        $this->writtenOrders = $orders;
        return Result::success();
    }

    /**
     * A track a person kept in Keep Tracks on the staged output of an earlier run stays, whatever
     * the options say, the report names it as kept as the person chose, and the next Keep Tracks
     * lists it, kept, beside the tracks the run removed.
     */
    #[DataProvider('bothKinds')]
    public function testATrackThePersonKeptStaysAndTheReportSaysSo(bool $audio): void
    {
        $this->plans = new \App\Tasks\Plans\TaskPlanRegistry();
        $plan = \App\Tasks\Plans\ChosenItemsPlan::fromArray(['version' => 1, 'entries' => [
            ['media_file_id' => 42, 'path' => '/library/Movie.mkv', 'items' => [['id' => 'stream:3', 'kept' => true]]],
        ]])->getValue();
        $this->plans->initialize($plan, ['/library/Movie.mkv' => $plan->entries()[0]]);

        $kept = $this->decide($audio, ['languages_to_keep' => ['ja']], self::track($audio, 'fr', 3), dry: false);
        self::assertTrue($kept->isSuccess(), $kept->getMessage());
        $outcome = $kept->getValue();

        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame([$audio ? 1 : 2], $this->writtenOrders, 'the English track goes and the French track the person kept stays');
        self::assertNotNull($outcome->report);
        $items = $outcome->report->adjustment['items'] ?? [];
        self::assertIsArray($items);
        self::assertSame(['stream:' . ($audio ? 1 : 2), 'stream:3'], array_column($items, 'id'));
        self::assertSame([false, true], array_column($items, 'kept'));
        // Every track kept is the original, which the dialog and Apply refuse for a removal.
        self::assertTrue($outcome->report->adjustment[\App\Tasks\Execution\ItemsAdjustment::KEEPING_ALL_IS_ORIGINAL] ?? null);
        self::assertContains('Kept as you chose', array_map(static fn($detail): string => $detail->label, $outcome->report->details));
        // Keep Tracks names each track by MediaInfo's format, and lists the formats so a page names them as the media table does.
        self::assertNotSame([], $outcome->report->adjustment[\App\Tasks\Execution\ItemsAdjustment::FORMATS] ?? []);
    }

    /**
     * A file the database did not answer about fails rather than reading as one whose title
     * has no original language, and nothing is written.
     */
    public function testAFileReadThatFailsFailsTheFileAndWritesNothing(): void
    {
        $result = $this->decide(true, ['audio_languages_to_keep' => ['original']], new MediaInfoAudio(streamOrder: 1, language: 'fr'), unreadable: $this->unreadableMediaFiles($this->createTemporaryDirectory('unreadable')));

        self::assertSame([true, 0], [$result->isDatabaseFailure(), $this->writes]);
    }

    public function testAudioSchemaAndUnsetDefaults(): void
    {
        $def = (new TaskRegistry())->get(TaskKeys::of(RemoveAudioTracks::class));
        self::assertNotNull($def);
        self::assertSame(['include_extensions' => ['@video'], 'languages_to_keep' => [], 'languages_to_remove' => [], 'codecs_to_keep' => [], 'codecs_to_remove' => [], 'min_channels' => 0, 'max_channels' => 0, 'remove_commentary' => false, 'remove_audio_description' => false, 'remove_untagged' => false, 'track_positions' => []], $def->getDefaultOptions());
        $own = array_values(array_diff(array_keys($def->getDefaultOptions()), ['include_extensions']));
        self::assertSame($own, array_column($def->getOptionsSchema(), 'key'));
        self::assertSame($own, $def->getRequiresOneOf());
        self::assertSame([ValueCatalog::AudioLanguage, ValueCatalog::AudioLanguage, ValueCatalog::AudioCodec, ValueCatalog::AudioCodec], array_column(array_slice($def->getOptionsSchema(), 0, 4), 'suggest'));
        self::assertSame('fa-volume-xmark', $def->getIcon());
        self::assertTrue($def->writesFiles());
        self::assertTrue($def->stagesOutput());
        self::assertTrue($def->mutatesFiles());
    }

    public function testSubtitleSchemaAndUnsetDefaults(): void
    {
        $def = (new TaskRegistry())->get(TaskKeys::of(RemoveSubtitleTracks::class));
        self::assertNotNull($def);
        self::assertSame(['include_extensions' => ['@video'], 'languages_to_keep' => [], 'languages_to_remove' => [], 'formats_to_keep' => [], 'formats_to_remove' => [], 'keep_forced' => false, 'remove_sdh' => false, 'remove_commentary' => false, 'remove_untagged' => false, 'track_positions' => []], $def->getDefaultOptions());
        self::assertSame(array_values(array_diff(array_keys($def->getDefaultOptions()), ['include_extensions'])), array_column($def->getOptionsSchema(), 'key'));
        self::assertSame(['languages_to_keep', 'languages_to_remove', 'formats_to_keep', 'formats_to_remove', 'remove_sdh', 'remove_commentary', 'remove_untagged', 'track_positions'], $def->getRequiresOneOf());
        self::assertSame([ValueCatalog::SubtitleLanguage, ValueCatalog::SubtitleLanguage, ValueCatalog::SubtitleFormat, ValueCatalog::SubtitleFormat], array_column(array_slice($def->getOptionsSchema(), 0, 4), 'suggest'));
        self::assertTrue($def->writesFiles());
        self::assertTrue($def->stagesOutput());
        self::assertTrue($def->mutatesFiles());
    }

    /**
     * A shortened name another file holds fails the file, as in the other tasks that write a
     * new version. The batch processor skips only a refusal Long Name Handling marks.
     */
    #[DataProvider('bothKinds')]
    public function testAShortenedNameAnotherFileHoldsFailsTheFile(bool $audio): void
    {
        $conflict = Result::fileSystemFailure('Another file already has the shortened name Movie~1.mkv');
        $result = $this->decide($audio, ['track_positions' => ['2']], $audio ? new MediaInfoAudio(streamOrder: 3, language: 'fr', format: 'AAC') : new MediaInfoText(streamOrder: 3, language: 'fr', format: 'UTF-8'), dry: false, planned: $conflict);

        self::assertTrue($result->isFileSystemFailure());
        self::assertSame('Could not name the edited file', $result->getMessage());
        self::assertSame($conflict, $result->getCause());
        self::assertSame(0, $this->writes);
    }

    #[DataProvider('bothKinds')]
    public function testANameLongNamesRefusesCarriesTheRefusalForTheSkip(bool $audio): void
    {
        $refusal = Result::fileSystemFailure('The new name is too long')->withFailureReason(LongNameFailure::Refused);
        $result = $this->decide($audio, ['track_positions' => ['2']], $audio ? new MediaInfoAudio(streamOrder: 3, language: 'fr', format: 'AAC') : new MediaInfoText(streamOrder: 3, language: 'fr', format: 'UTF-8'), planned: $refusal);

        self::assertTrue($result->isFailure());
        self::assertSame(LongNameFailure::Refused, $result->getCause()?->getFailureReason());
    }

    /** @return iterable<string, array{bool}> */
    public static function bothKinds(): iterable
    {
        yield 'Remove Audio Tracks' => [true];
        yield 'Remove Subtitle Tracks' => [false];
    }

    public function testPositionAloneRemovesTheNamedTrackAndNarrowsExistingRules(): void
    {
        $subtitle = new MediaInfoText(streamOrder: 3, language: 'fr', format: 'UTF-8');
        foreach (['2', 'last'] as $position) {
            $result = $this->decide(false, ['track_positions' => [$position]], $subtitle);
            self::assertTrue($result->isSuccess());
            self::assertTrue($result->getValue()->wouldChange);
            self::assertNotNull($result->getValue()->report);
            self::assertStringContainsString('Tabularr picked subtitle 2 (French, SRT) to remove, because it is at ' . ($position === 'last' ? 'the last position' : 'position 2') . ', which Subtitle Positions to Remove names.', $result->getValue()->report->toLogLine());
        }
        foreach ([['track_positions' => ['3']], ['track_positions' => ['1'], 'languages_to_remove' => ['fr']]] as $options) {
            $result = $this->decide(false, $options, $subtitle);
            self::assertTrue($result->isSuccess());
            self::assertFalse($result->getValue()->hasEffect());
        }
        $audio = $this->decide(true, ['track_positions' => ['2']], new MediaInfoAudio(streamOrder: 3, language: 'en', format: 'AAC'));
        self::assertTrue($audio->isSuccess());
        self::assertTrue($audio->getValue()->wouldChange);
    }

    public function testSavedMasterPresetKeepsItsForcedLanguageExceptionAndAdditiveSdhRule(): void
    {
        $preset = json_decode('{"languages_to_keep":["en"],"keep_forced":true,"remove_sdh":true}', true, flags: JSON_THROW_ON_ERROR);
        $forced = new MediaInfoText(streamOrder: 3, language: 'fr', format: 'UTF-8', forced: true);
        $kept = $this->decide(false, $preset, $forced);
        self::assertTrue($kept->isSuccess());
        self::assertFalse($kept->getValue()->hasEffect());
        $sdh = new MediaInfoText(streamOrder: 3, language: 'fr', format: 'UTF-8', title: 'SDH', forced: true);
        $removed = $this->decide(false, $preset, $sdh);
        self::assertTrue($removed->isSuccess());
        self::assertTrue($removed->getValue()->wouldChange);
        self::assertNotNull($removed->getValue()->report);
        self::assertStringContainsString('SDH', $removed->getValue()->report->toLogLine());
    }

    /** @return iterable<string, array{bool, array<string, mixed>, MediaInfoAudio|MediaInfoText, string}> */
    public static function options(): iterable
    {
        $audio = new MediaInfoAudio(streamOrder: 3, trackId: 4, language: 'fr', format: 'AC-3', channels: 8);
        yield 'audio keep languages' => [true, ['languages_to_keep' => ['en']], $audio, 'Not in Audio Languages to Keep'];
        yield 'audio remove languages' => [true, ['languages_to_remove' => ['fra']], $audio, 'In Audio Languages to Remove'];
        yield 'audio keep codecs' => [true, ['codecs_to_keep' => ['aac']], $audio, 'Not in Audio Codecs to Keep'];
        yield 'audio remove codecs' => [true, ['codecs_to_remove' => ['ac3']], $audio, 'In Audio Codecs to Remove'];
        yield 'audio min channels' => [true, ['min_channels' => 6], new MediaInfoAudio(streamOrder: 3, language: 'fr', channels: 2), 'Fewer than 6 channels'];
        yield 'audio max channels' => [true, ['max_channels' => 6], $audio, 'More than 6 channels'];
        yield 'audio commentary title' => [true, ['remove_commentary' => true], new MediaInfoAudio(streamOrder: 3, language: 'fr', title: 'Director commentary'), 'Commentary'];
        yield 'audio commentary flag' => [true, ['remove_commentary' => true], new MediaInfoAudio(streamOrder: 3, language: 'fr', serviceKind: 'C'), 'Commentary'];
        yield 'audio description' => [true, ['remove_audio_description' => true], new MediaInfoAudio(streamOrder: 3, language: 'fr', serviceKind: 'VI'), 'Audio description'];
        yield 'audio undetermined' => [true, ['remove_untagged' => true], new MediaInfoAudio(streamOrder: 3), 'Undetermined'];
        $subtitle = new MediaInfoText(streamOrder: 3, language: 'fr', format: 'PGS');
        yield 'subtitle keep languages' => [false, ['languages_to_keep' => ['en']], $subtitle, 'Not in Subtitle Languages to Keep'];
        yield 'subtitle remove languages' => [false, ['languages_to_remove' => ['fre']], $subtitle, 'In Subtitle Languages to Remove'];
        yield 'subtitle keep formats' => [false, ['formats_to_keep' => ['SRT']], $subtitle, 'Not in Subtitle Formats to Keep'];
        yield 'subtitle remove formats' => [false, ['formats_to_remove' => ['PGS']], $subtitle, 'In Subtitle Formats to Remove'];
        yield 'subtitle codec fallback' => [false, ['formats_to_remove' => ['pgs']], new MediaInfoText(streamOrder: 3, language: 'fr', codecId: 'PGS'), 'In Subtitle Formats to Remove'];
        yield 'subtitle SDH title' => [false, ['remove_sdh' => true], new MediaInfoText(streamOrder: 3, language: 'fr', title: '[CC]'), 'SDH'];
        yield 'subtitle SDH Flag' => [false, ['remove_sdh' => true], new MediaInfoText(streamOrder: 3, language: 'fr', serviceKind: 'HI'), 'SDH'];
        yield 'subtitle commentary' => [false, ['remove_commentary' => true], new MediaInfoText(streamOrder: 3, language: 'fr', title: 'Commentary'), 'Commentary'];
        yield 'subtitle undetermined' => [false, ['remove_untagged' => true], new MediaInfoText(streamOrder: 3, language: 'und'), 'Undetermined'];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('options')]
    public function testEachOptionChangesTheTaskSelection(bool $audio, array $options, MediaInfoAudio|MediaInfoText $track, string $reason): void
    {
        $unchanged = $this->decide($audio, [], $track);
        self::assertTrue($unchanged->isSuccess());
        self::assertFalse($unchanged->getValue()->wouldChange);
        $changed = $this->decide($audio, $options, $track);
        self::assertTrue($changed->isSuccess(), $changed->getMessage());
        $outcome = $changed->getValue();
        self::assertNotNull($outcome->report);
        self::assertTrue($outcome->wouldChange);
        self::assertFalse($outcome->changed);
        self::assertSame('Would remove 1 ' . ($audio ? 'audio' : 'subtitle') . ' track', $outcome->report->summary);
        self::assertSame(FileReportTagTone::Removed, $outcome->report->details[0]->tone);
        self::assertStringContainsString($reason, $outcome->report->details[0]->items[0]['title']);
        self::assertSame(0, $this->writes);
    }

    /** @return iterable<string, array{0: bool, 1: array<string, mixed>, 2: MediaInfoAudio|MediaInfoText, 3: list<string>, 4?: string}> */
    public static function plainNotes(): iterable
    {
        $french = new MediaInfoAudio(streamOrder: 3, language: 'fr', format: 'AC-3', channels: 2);
        $kept = 'Tabularr did not pick audio 1 (English, AAC), because no removal option names it.';
        $english = 'Tabularr did not pick audio 1 (English, AAC), because its language, English, is in Audio Languages to Keep.';
        yield 'audio keep languages' => [true, ['languages_to_keep' => ['en']], $french, [$english, 'Tabularr picked audio 2 (French, AC3) to remove, because its language, French, is not in Audio Languages to Keep.']];
        yield 'audio remove languages' => [true, ['languages_to_remove' => ['fr']], $french, [$kept, 'Tabularr picked audio 2 (French, AC3) to remove, because its language, French, is in Audio Languages to Remove.']];
        yield 'audio keep codecs' => [true, ['codecs_to_keep' => ['aac']], $french, [NameMark::fromStars('Tabularr did not pick audio 1 (English, AAC), because its codec, AAC, is in *Audio Codecs to Keep*.'), 'Tabularr picked audio 2 (French, AC3) to remove, because its codec, AC3, is not in Audio Codecs to Keep.']];
        yield 'audio remove codecs' => [true, ['codecs_to_remove' => ['ac3']], $french, [$kept, 'Tabularr picked audio 2 (French, AC3) to remove, because its codec, AC3, is in Audio Codecs to Remove.']];
        yield 'audio min channels' => [true, ['min_channels' => 6], $french, ['Tabularr did not pick audio 1 (English, AAC), because it has 6 channels, and Minimum Channels to Keep is 6.', NameMark::fromStars('Tabularr picked audio 2 (French, AC3) to remove, because it has 2 channels, fewer than *Minimum Channels to Keep*, which is 6.')]];
        yield 'audio max channels' => [true, ['max_channels' => 6], new MediaInfoAudio(streamOrder: 3, language: 'fr', format: 'AC-3', channels: 8), ['Tabularr did not pick audio 1 (English, AAC), because it has 6 channels, and Maximum Channels to Keep is 6.', NameMark::fromStars('Tabularr picked audio 2 (French, AC3) to remove, because it has 8 channels, more than *Maximum Channels to Keep*, which is 6.')]];
        yield 'audio commentary' => [true, ['remove_commentary' => true], new MediaInfoAudio(streamOrder: 3, language: 'fr', format: 'AC-3', title: 'Director commentary'), [$kept, NameMark::fromStars('Tabularr picked audio 2 (French, AC3) to remove, because it is a commentary track, which *Remove Commentary Tracks* removes.')]];
        yield 'audio description' => [true, ['remove_audio_description' => true], new MediaInfoAudio(streamOrder: 3, language: 'fr', format: 'AC-3', serviceKind: 'VI'), [$kept, NameMark::fromStars('Tabularr picked audio 2 (French, AC3) to remove, because it is an audio description track, which *Remove Audio Description Tracks* removes.')]];
        yield 'audio undetermined' => [true, ['remove_untagged' => true], new MediaInfoAudio(streamOrder: 3, format: 'AC-3'), [$kept, NameMark::fromStars('Tabularr picked audio 2 (no language, AC3) to remove, because it has no language, and *Remove Undetermined Audio* is on.')]];
        yield 'audio position' => [true, ['track_positions' => ['2']], $french, ['Tabularr did not pick audio 1 (English, AAC), because it is not at position 2, which Audio Positions to Remove names.', 'Tabularr picked audio 2 (French, AC3) to remove, because it is at position 2, which Audio Positions to Remove names.']];
        yield 'audio channel limits' => [true, ['min_channels' => 2, 'max_channels' => 8], new MediaInfoAudio(streamOrder: 3, language: 'fr', format: 'AC-3', channels: 1), ['Tabularr did not pick audio 1 (English, AAC), because it has 6 channels, Minimum Channels to Keep is 2, and Maximum Channels to Keep is 8.', NameMark::fromStars('Tabularr picked audio 2 (French, AC3) to remove, because it has 1 channel, fewer than *Minimum Channels to Keep*, which is 2.')]];
        yield 'audio keep language and codec' => [true, ['languages_to_keep' => ['en'], 'codecs_to_keep' => ['aac']], $french, [NameMark::fromStars('Tabularr did not pick audio 1 (English, AAC), because its language, English, is in Audio Languages to Keep and its codec, AAC, is in *Audio Codecs to Keep*.'), 'Tabularr picked audio 2 (French, AC3) to remove, because its language, French, is not in Audio Languages to Keep.']];
        yield 'audio keep original' => [true, ['languages_to_keep' => ['original']], $french, ['Tabularr did not pick audio 1 (English, AAC), because its language, English, is the title\'s original language, which Audio Languages to Keep names.', 'Tabularr picked audio 2 (French, AC3) to remove, because its language, French, is not in Audio Languages to Keep.'], 'English'];
        yield 'audio keep leaves no language' => [true, ['languages_to_keep' => ['en']], new MediaInfoAudio(streamOrder: 3, format: 'AC-3'), [$english, NameMark::fromStars('Tabularr did not pick audio 2 (no language, AC3), because it has no language, and *Remove Undetermined Audio* is off.')]];
        $pgs = new MediaInfoText(streamOrder: 3, language: 'fr', format: 'PGS');
        $srt = 'Tabularr did not pick subtitle 1 (English, SRT), because no removal option names it.';
        yield 'subtitle keep formats' => [false, ['formats_to_keep' => ['SRT']], $pgs, [NameMark::fromStars('Tabularr did not pick subtitle 1 (English, SRT), because its format, SRT, is in *Subtitle Formats to Keep*.'), 'Tabularr picked subtitle 2 (French, PGS) to remove, because its format, PGS, is not in Subtitle Formats to Keep.']];
        yield 'subtitle remove formats' => [false, ['formats_to_remove' => ['PGS']], $pgs, [$srt, 'Tabularr picked subtitle 2 (French, PGS) to remove, because its format, PGS, is in Subtitle Formats to Remove.']];
        yield 'subtitle SDH' => [false, ['remove_sdh' => true], new MediaInfoText(streamOrder: 3, language: 'fr', format: 'PGS', serviceKind: 'HI'), [$srt, NameMark::fromStars('Tabularr picked subtitle 2 (French, PGS) to remove, because it is an SDH track, which *Remove SDH Subtitles* removes.')]];
        yield 'subtitle keep forced' => [false, ['languages_to_keep' => ['en'], 'keep_forced' => true], new MediaInfoText(streamOrder: 3, language: 'fr', format: 'UTF-8', forced: true), ['Tabularr did not pick subtitle 1 (English, SRT), because its language, English, is in Subtitle Languages to Keep.', NameMark::fromStars('Tabularr did not pick subtitle 2 (French, SRT), because it is a forced track, and *Keep Forced Subtitles* is on.')]];
        yield 'subtitle position and language' => [false, ['languages_to_remove' => ['fr'], 'track_positions' => ['2']], $pgs, ['Tabularr did not pick subtitle 1 (English, SRT), because it is not at position 2, which Subtitle Positions to Remove names.', 'Tabularr picked subtitle 2 (French, PGS) to remove, because its language, French, is in Subtitle Languages to Remove and it is at position 2, which Subtitle Positions to Remove names.']];
    }

    /**
     * Every track of the file gets a note that says in plain words whether Tabularr picked it to
     * remove and why, as the subtitle tasks' notes do. A track it keeps names each setting that
     * keeps it, and only a track no setting names says no removal option names it.
     *
     * @param array<string, mixed> $options
     * @param list<string> $expected
     */
    #[DataProvider('plainNotes')]
    public function testEachTrackSaysInPlainWordsWhyTabularrPickedItToRemoveOrNot(bool $audio, array $options, MediaInfoAudio|MediaInfoText $track, array $expected, ?string $original = null): void
    {
        $result = $this->decide($audio, $options, $track, $original);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $report = $result->getValue()->report;
        self::assertNotNull($report);
        $notes = array_values(array_map(static fn($detail): string => $detail->text, array_filter($report->details, static fn($detail): bool => $detail->kind === \App\Tasks\Batch\Results\FileReportDetail::TEXT)));

        self::assertSame($expected, $notes);
    }

    /** @return iterable<string, array{bool}> */
    public static function kinds(): iterable
    {
        yield 'audio' => [true];
        yield 'subtitles' => [false];
    }

    private static function track(bool $audio, ?string $language = 'fr', ?int $order = 3): MediaInfoAudio|MediaInfoText
    {
        return $audio ? new MediaInfoAudio(streamOrder: $order, language: $language, format: 'AC-3', channels: 8)
            : new MediaInfoText(streamOrder: $order, language: $language, format: 'PGS');
    }

    #[DataProvider('kinds')]
    public function testRemoveListsBeatKeepListsAndOtherRules(bool $audio): void
    {
        $result = $this->decide($audio, ['languages_to_keep' => ['en', 'fr'], 'languages_to_remove' => ['fr'], 'max_channels' => 6], self::track($audio));
        self::assertTrue($result->isSuccess());
        self::assertStringContainsString('In ' . ($audio ? 'Audio' : 'Subtitle') . ' Languages to Remove', $result->getValue()->report?->details[0]->items[0]['title'] ?? '');
    }

    #[DataProvider('kinds')]
    public function testOriginalIsTheTitleLanguageAndMissingOriginalIsExplained(bool $audio): void
    {
        $track = self::track($audio, 'ja');
        $kept = $this->decide($audio, ['languages_to_keep' => ['en', 'original']], $track, 'Japanese');
        self::assertTrue($kept->isSuccess());
        self::assertFalse($kept->getValue()->wouldChange);
        $removed = $this->decide($audio, ['languages_to_remove' => ['original']], $track, 'Japanese');
        self::assertTrue($removed->isSuccess());
        self::assertTrue($removed->getValue()->wouldChange);
        $missingKeep = $this->decide($audio, ['languages_to_keep' => ['en', 'original']], $track);
        self::assertTrue($missingKeep->isSuccess());
        self::assertTrue($missingKeep->getValue()->isSkipped(), 'the Japanese track may be the original, so nothing goes on a guess');
        self::assertFalse($missingKeep->getValue()->wouldChange);
        $missingRemove = $this->decide($audio, ['languages_to_remove' => ['original']], $track);
        self::assertTrue($missingRemove->isSuccess());
        self::assertStringContainsString('The title has no original language', $missingRemove->getValue()->report?->toLogLine() ?? '');
        self::assertFalse($missingRemove->getValue()->wouldChange);
    }

    /**
     * `original` alone in the keep list, on a title with no original language, kept no track
     * and removed every tagged one. A real run now skips the file with its reason, writes
     * nothing, and keeps the untagged track's rule out of it.
     */
    #[DataProvider('kinds')]
    public function testOriginalAloneInTheKeepListWithNoOriginalLanguageRemovesNothing(bool $audio): void
    {
        $result = $this->decide($audio, ['languages_to_keep' => ['original']], self::track($audio, 'ja'), null, dry: false);

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertTrue($outcome->isSkipped());
        self::assertFalse($outcome->changed);
        self::assertSame(0, $this->writes, 'no track may be removed');
        self::assertSame(
            ($audio ? 'Audio' : 'Subtitle') . ' Languages to Keep names original, and the title has no original language',
            $outcome->report?->summary,
        );
        // Every track stays, so the result lists them as kept and never as selected for removal.
        $texts = array_map(static fn($detail): string => $detail->kind === \App\Tasks\Batch\Results\FileReportDetail::TAGS ? $detail->label : $detail->text, $outcome->report->details);
        self::assertSame(['Kept'], $texts);
        self::assertSame(FileReportTagTone::Kept, $outcome->report->details[0]->tone);
        self::assertSame(['English', 'Japanese'], array_column($outcome->report->details[0]->items, 'text'));
    }

    /** A title whose original language is known keeps the original track, and the rest go. */
    #[DataProvider('kinds')]
    public function testOriginalAloneInTheKeepListKeepsTheOriginalWhenTheTitleHasOne(bool $audio): void
    {
        $result = $this->decide($audio, ['languages_to_keep' => ['original']], self::track($audio, 'ja'), 'Japanese', dry: false);

        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue()->isSkipped());
        self::assertSame([$audio ? 1 : 2], $this->writtenOrders, 'the English track goes and the Japanese original stays');
    }

    /** @return iterable<string, array{bool, ?string}> */
    public static function missingLanguages(): iterable
    {
        foreach ([true, false] as $audio) {
            foreach ([null, '', 'und', 'null', '  UND  '] as $language) {
                yield ($audio ? 'audio ' : 'subtitle ') . var_export($language, true) => [$audio, $language];
            }
        }
    }

    #[DataProvider('missingLanguages')]
    public function testMissingTagsBypassLanguageListsAndFollowRemoveUndetermined(bool $audio, ?string $language): void
    {
        $track = self::track($audio, $language);
        foreach (['languages_to_keep', 'languages_to_remove'] as $key) {
            $result = $this->decide($audio, [$key => $key === 'languages_to_keep' ? ['en', 'und'] : ['fr', 'und']], $track);
            self::assertTrue($result->isSuccess());
            self::assertFalse($result->getValue()->wouldChange);
        }
        $result = $this->decide($audio, ['languages_to_remove' => ['und'], 'remove_untagged' => true], $track);
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->wouldChange);
        self::assertStringContainsString('Undetermined', $result->getValue()->report?->details[0]->items[0]['title'] ?? '');
    }

    #[DataProvider('kinds')]
    public function testNonLanguageTagsAreLanguagesForTheLists(bool $audio): void
    {
        foreach (['zxx', 'mul'] as $language) {
            foreach (['languages_to_keep' => ['en'], 'languages_to_remove' => [$language]] as $key => $list) {
                $result = $this->decide($audio, [$key => $list], self::track($audio, $language));
                self::assertTrue($result->isSuccess());
                self::assertTrue($result->getValue()->wouldChange);
            }
        }
    }

    public function testUnknownChannelCountIsKeptAndBoundaryCountsAreIncluded(): void
    {
        foreach ([null, 6] as $channels) {
            $result = $this->decide(true, ['min_channels' => 6, 'max_channels' => 6], new MediaInfoAudio(streamOrder: 3, language: 'fr', channels: $channels));
            self::assertTrue($result->isSuccess());
            self::assertFalse($result->getValue()->wouldChange);
        }
    }

    public function testEveryAudioTrackRemovedSkipsAndEverySubtitleRemovedChanges(): void
    {
        $audio = $this->decide(true, ['languages_to_keep' => ['ja']], self::track(true), dry: false);
        self::assertTrue($audio->isSuccess());
        self::assertTrue($audio->getValue()->isSkipped());
        self::assertSame(NameMark::fromStars('Every audio track is kept, because each one is outside *Audio Languages to Keep* and a file always keeps at least one audio track'), $audio->getValue()->report?->summary);
        self::assertSame(0, $this->writes);
        $subtitles = $this->decide(false, ['languages_to_remove' => ['en', 'fr']], self::track(false), dry: false);
        self::assertTrue($subtitles->isSuccess());
        self::assertFalse($subtitles->getValue()->isSkipped());
        self::assertTrue($subtitles->getValue()->changed);
        self::assertTrue($subtitles->getValue()->needsUpdate);
        self::assertSame('Removed 2 subtitle tracks', $subtitles->getValue()->report?->summary);
        self::assertSame([2, 3], $this->writtenOrders);
    }

    /**
     * A file whose every audio track the options would remove is skipped with every track kept,
     * so its result names the tracks as kept, in a dry run and in a real run, and says nowhere
     * that a track would be removed or was.
     */
    #[DataProvider('dryAndReal')]
    public function testAFileThatWouldLoseEveryAudioTrackSaysItKeepsThemAll(bool $dry): void
    {
        $result = $this->decide(true, ['languages_to_keep' => ['ja']], new MediaInfoAudio(streamOrder: 3, language: 'fr', format: 'AC-3', channels: 2), dry: $dry);

        self::assertTrue($result->isSuccess());
        $report = $result->getValue()->report;
        self::assertNotNull($report);
        self::assertTrue($result->getValue()->isSkipped());
        self::assertSame(NameMark::fromStars('Every audio track is kept, because each one is outside *Audio Languages to Keep* and a file always keeps at least one audio track'), $report->summary);
        $tags = array_values(array_filter($report->details, static fn($detail): bool => $detail->kind === \App\Tasks\Batch\Results\FileReportDetail::TAGS));
        self::assertCount(1, $tags);
        self::assertSame('Kept', $tags[0]->label);
        self::assertSame(FileReportTagTone::Kept, $tags[0]->tone);
        self::assertSame(['English', 'French'], array_column($tags[0]->items, 'text'));
        $lines = array_map(static fn($detail): string => $detail->text, array_filter($report->details, static fn($detail): bool => $detail->kind !== \App\Tasks\Batch\Results\FileReportDetail::TAGS));
        self::assertSame([
            'Tabularr would remove audio 1 (English, AAC), because its language, English, is not in Audio Languages to Keep.',
            'Tabularr would remove audio 2 (French, AC3), because its language, French, is not in Audio Languages to Keep.',
        ], array_values($lines));
        self::assertSame(0, $this->writes);
    }

    /** A file whose options name several rules says which rules would remove every track. */
    public function testAFileThatSeveralRulesWouldEmptyNamesTheRules(): void
    {
        $result = $this->decide(true, ['languages_to_remove' => ['en'], 'codecs_to_remove' => ['ac3']], new MediaInfoAudio(streamOrder: 3, language: 'fr', format: 'AC-3', channels: 2));

        self::assertTrue($result->isSuccess());
        $report = $result->getValue()->report;
        self::assertNotNull($report);
        self::assertSame('Every audio track is kept, because these rules would remove each one and a file always keeps at least one audio track: In Audio Languages to Remove; In Audio Codecs to Remove', $report->summary);
        self::assertNotContains(FileReportTagTone::Removed, array_map(static fn($detail) => $detail->tone, $report->details));
    }

    /** @return iterable<string, array{bool}> */
    public static function dryAndReal(): iterable
    {
        yield 'a dry run' => [true];
        yield 'a real run' => [false];
    }

    public function testForcedSubtitlesBypassLanguagesAndStillFollowFormatsAndRoles(): void
    {
        foreach ([new MediaInfoText(streamOrder: 3, language: 'fr', format: 'PGS', forced: true), new MediaInfoText(streamOrder: 3, language: 'fr', format: 'PGS', title: 'Signs')] as $track) {
            $removed = $this->decide(false, ['languages_to_keep' => ['en']], $track);
            self::assertTrue($removed->isSuccess());
            self::assertTrue($removed->getValue()->wouldChange);
            foreach (['languages_to_keep' => ['en'], 'languages_to_remove' => ['fr']] as $key => $list) {
                $kept = $this->decide(false, [$key => $list, 'keep_forced' => true], $track);
                self::assertTrue($kept->isSuccess());
                self::assertFalse($kept->getValue()->wouldChange);
            }
            $format = $this->decide(false, ['languages_to_keep' => ['en'], 'keep_forced' => true, 'formats_to_remove' => ['pgs']], $track);
            self::assertTrue($format->isSuccess());
            self::assertTrue($format->getValue()->wouldChange);
            self::assertStringContainsString('In Subtitle Formats to Remove', $format->getValue()->report?->details[0]->items[0]['title'] ?? '');
        }
        $role = $this->decide(false, ['keep_forced' => true, 'remove_sdh' => true], new MediaInfoText(streamOrder: 3, language: 'fr', forced: true, title: 'SDH'));
        self::assertTrue($role->isSuccess());
        self::assertTrue($role->getValue()->wouldChange);
    }

    #[DataProvider('kinds')]
    public function testUnsupportedContainerSkipsAndRawMissingOrdersRefuseBeforeWriting(bool $audio): void
    {
        $unsupported = $this->decide($audio, ['languages_to_remove' => ['fr']], self::track($audio), container: 'avi');
        self::assertTrue($unsupported->isSuccess());
        self::assertTrue($unsupported->getValue()->isSkipped());
        self::assertNotNull($unsupported->getValue()->report);
        self::assertStringContainsString('Convert this video to MKV first', $unsupported->getValue()->report->summary);
        foreach ([null, -1] as $order) {
            $missing = $this->decide($audio, ['languages_to_remove' => ['fr']], self::track($audio, order: $order), dry: false);
            self::assertTrue($missing->isInvalidMetadataFailure());
        }
        self::assertSame(0, $this->writes);
    }

    /**
     * A dry run over a MOV whose copy would lose a language says the file would be skipped with the
     * reason, as the real run skips it, and writes nothing.
     */
    public function testADryRunOverAMovWhoseCopyWouldLoseALanguageGivesTheReason(): void
    {
        // A subtitle track, because removing a video's only audio track is refused before the dry run.
        $audio = false;
        $this->dryRunAnswer = Result::commandFailure('Could not remove the tracks')->withCause(Result::invalidArgumentFailure(\App\MediaProcessing\Pipeline\Services\MovLanguageRefusal::sentence('the language code "fil"'), \App\Core\Models\LogLevel::Info, \App\MediaProcessing\Pipeline\Services\MovLanguageRefusal::NotHeld));

        $result = $this->decide($audio, ['languages_to_keep' => ['ja']], self::track($audio, 'fr', 3), container: 'mov');

        self::assertNotNull(\App\MediaProcessing\Pipeline\Services\MovLanguageRefusal::in($result));
        self::assertSame(0, $this->writes);
    }
}

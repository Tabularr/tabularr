<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaManager\RenamedFileQualities;
use App\MediaProcessing\Metadata\Analyzers\MediaInfoAnalyzer;
use App\MediaProcessing\Metadata\VersionTagEditor;
use App\MediaProcessing\Metadata\VersionTagPlacement;
use App\MediaProcessing\Metadata\VersionTagStyle;
use App\MediaProcessing\Metadata\VersionTagStyleFactory;
use App\MediaProcessing\Metadata\VersionTagWrap;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Rename\AudioLanguageTag;
use App\Tasks\User\Rename\RenameFromMediaInfo;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\MediaInfo\SizedMediaInfoRecords;
use Tests\Support\MediaManager\RecordingFileRecords;

/**
 * This task decided which files get an audio-language tag from three literals in its own
 * body: the folder names `ANIME` / `ANIME-DUB`, the exclusion `Specials`, and the rule
 * "never add [EN] if that's the only language". All three are facts about *this* library,
 * so anyone else's shows were unreachable without editing the source.
 *
 * Every case runs in dry-run and reads the intended name out of the log. The task's real
 * path calls rename(), and nothing here should touch a disk.
 */
final class RenameFromMediaInfoOptionsTest extends TestCase
{
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;

    /** @var list<string> */
    private array $echoed = [];

    /** @var list<string> */
    private array $errors = [];

    /**
 * @param list<string> $audioLanguages Uppercase ISO2, as MediaInfoAnalyzer returns them.
 * @param array<string, mixed> $options
 * @return Result<mixed>
 */
    private function rename(
        string $path,
        array $audioLanguages,
        array $options = [],
        string $videoFormat = 'hevc',
        string $resolution = '1080p',
        ?MediaInfoRecord $record = null,
    ): Result {
        $this->echoed = [];
        $this->errors = [];

        $logger = self::createStub(LoggerInterface::class);
        $logger->method('echo')->willReturnCallback(
            function (mixed $message): void {
                $this->echoed[] = Cast::toString($message);
            },
        );
        $logger->method('error')->willReturnCallback(
            function (mixed $message): void {
                $this->errors[] = is_array($message) ? implode(' ', array_map(Cast::toString(...), $message)) : Cast::toString($message);
            },
        );

        $analyzer = self::createStub(MediaInfoAnalyzer::class);
        // Both already present in the fixture filename, so the format and resolution
        // branches leave it alone and only the language tag can move.
        $analyzer->method('getVideoFormat')->willReturn($videoFormat);
        $analyzer->method('getAudioLanguages')->willReturn($audioLanguages);

        $mediainfoService = self::createStub(MediaInfoService::class);
        // No audio tracks: getAudioInfo() reads the record directly and returns '' for an
        // empty list, which keeps the audio-tag branch out of the way.
        $mediainfoService->method('getMediaInfoWithInMemoryFallback')
            ->willReturn(Result::successWithObject(SizedMediaInfoRecords::withResolution($resolution, $record), 'ok'));

        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('isDryRun')->willReturn(true);
        $masterOptions->method('isIgnoreErrors')->willReturn(false);
        $masterOptions->method('getDelaySeconds')->willReturn(0);

        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options + ['language_tag_folders' => ['ANIME', 'ANIME-DUB']]);

        $task = new RenameFromMediaInfo(
            $config,
            $logger,
            self::createStub(ResultHandler::class),
            $mediainfoService,
            $analyzer,
            FileTransferFactory::sidecarFiles(),
            // The real one: it is the app's single language authority. Normalizing
            // the option is so that it agrees with the tracks.
            new LanguageUtils(),
            $runOptions,
            new VersionTagEditor(),
            $this->styleFactory(),
            $this->temporaryTransfer(FileTransferFactory::sameDevice()),
            FileTransferFactory::renamedNameFitter(),
            new AudioLanguageTag(new LanguageUtils()),
            self::createStub(RenamedFileQualities::class),
            new RecordingFileRecords(),
        );

        return $task->processItem(new TaskRunFile($path));
    }

    /** The name the task would have renamed to, as it announced it in the dry run. */
    private function proposedName(): string
    {
        foreach ($this->echoed as $line) {
            if (str_starts_with($line, 'New Name: ')) {
                return substr($line, strlen('New Name: '));
            }
        }

        return '';
    }

    /**
 * Assert the task found nothing to do.
 *
 * A dry run that would rename returns a would-change outcome, so a no-op is the file left
 * alone. The proposed name is checked as well, because a no-op alone once let seven of the
 * tests below pass no matter what the task decided.
 *
 * @param Result<mixed> $result
 */
    private function assertLeftAlone(Result $result): void
    {
        self::assertTrue(
            $result->isSuccess() && $result->getValue() instanceof ProcessOutcome && $result->getValue()->isEvaluated() && !$result->getValue()->hasEffect(),
            'the task would have renamed this file to "' . $this->proposedName() . '", not left it alone',
        );
        self::assertSame('', $this->proposedName(), 'nothing should have been proposed');
    }

    /**
 * Assert the task would have renamed the file, and that the new name contains $tag.
 *
 * @param Result<mixed> $result
 */
    private function assertWouldTag(Result $result, string $tag): void
    {
        $outcome = $result->isSuccess() ? $result->getValue() : null;
        self::assertInstanceOf(ProcessOutcome::class, $outcome, 'the task did not propose a rename at all');
        self::assertTrue($outcome->wouldChange, 'the task did not propose a rename at all');
        self::assertStringContainsString($tag, $this->proposedName());
        self::assertInstanceOf(FileReport::class, $outcome->report);
        self::assertContains(
            'Audio languages ' . trim($tag, '[]'),
            array_column($outcome->report->details[0]->items, 'text'),
            'the report does not name the language tag',
        );
    }

    private const string ANIME_PATH    = '/library/ANIME/Show/Season 01/Show - S01E01 [x265][1080p] - Title.mkv';
    private const string SPECIALS_PATH = '/library/ANIME/Show/Specials/Show - S00E01 [x265][1080p] - Title.mkv';
    private const string MOVIES_PATH   = '/library/MOVIES/Show/Show - S01E01 [x265][1080p] - Title.mkv';
    private const string ANIME_FILM_PATH = '/library/Videos/Anime/Porco Rosso (1992)/Porco Rosso (1992) [Bluray-1080p][AAC 2.0][8bit][x265] -Prof.mkv';

    /** A 254-byte anime episode name, which a language tag takes past 255 bytes. */
    private const string LONG_ANIME_PATH = '/library/ANIME/Show/Season 01/Show - S01E01 [x265][1080p] - Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Titles.mkv';

    public function testATagThatTakesTheNamePastTheLimitIsFittedUnderTheAppSetting(): void
    {
        self::assertSame(254, strlen(basename(self::LONG_ANIME_PATH)));

        $result = $this->rename(self::LONG_ANIME_PATH, ['JA', 'EN']);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->wouldChange);
        self::assertStringContainsString('[JA+EN]', $this->proposedName());
        self::assertStringEndsWith('....mkv', $this->proposedName());
        self::assertLessThanOrEqual(255, strlen(basename($this->proposedName())));
        self::assertContains(
            'Name shortened to fit ' . NameMark::of(SettingsPath::FileNaming->then('Long Name Handling')) . ': ',
            array_map(static fn(string $text): string => substr($text, 0, strlen('Name shortened to fit ' . NameMark::of(SettingsPath::FileNaming->then('Long Name Handling')) . ': ')), array_column($outcome->report->details ?? [], 'text')),
        );
    }

    public function testTheLongNamesOptionRefusesATagThatTakesTheNamePastTheLimit(): void
    {
        $result = $this->rename(self::LONG_ANIME_PATH, ['JA', 'EN'], ['long_names' => 'refuse']);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertSame('The new name is too long', $outcome->report?->summary);
        self::assertSame('', $this->proposedName());
    }

    /** The task starts with no folder, because a folder's name is one library's own. */
    public function testByDefaultNoFileGetsALanguageTag(): void
    {
        $task = (new \ReflectionClass(RenameFromMediaInfo::class))->getAttributes(\App\Tasks\Contracts\Task::class)[0]->newInstance();

        self::assertSame([], $task->defaults['language_tag_folders']);
        $this->assertLeftAlone($this->rename(self::ANIME_PATH, ['JA', 'EN'], ['language_tag_folders' => RenameFromMediaInfo::DEFAULT_LANGUAGE_TAG_FOLDERS]));
    }

    // With Language-Tag Folders set to ANIME and ANIME-DUB, as every test here starts

    public function testAnAnimeFileGetsItsLanguageTag(): void
    {
        $result = $this->rename(self::ANIME_PATH, ['JA', 'EN']);

        $this->assertWouldTag($result, '[JA+EN]');
    }

    public function testAFileOutsideTheAnimeFoldersIsLeftAlone(): void
    {
        $this->assertLeftAlone($this->rename(self::MOVIES_PATH, ['JA', 'EN']));
    }

    public function testSpecialsAreExcludedByDefaultEvenUnderAnime(): void
    {
        $this->assertLeftAlone($this->rename(self::SPECIALS_PATH, ['JA', 'EN']));
    }

    public function testAnEnglishOnlyFileIsNotTaggedByDefault(): void
    {
        $this->assertLeftAlone($this->rename(self::ANIME_PATH, ['EN']));
    }

    // Tuned

    public function testTheFolderListReachesAnotherLibrarysFolders(): void
    {
        $result = $this->rename(self::MOVIES_PATH, ['JA', 'EN'], ['language_tag_folders' => ['MOVIES']]);

        $this->assertWouldTag($result, '[JA+EN]');
    }

    /** Clearing the list is a real answer. "never tag". Not an accident to correct. */
    public function testAnEmptyFolderListTagsNothing(): void
    {
        $this->assertLeftAlone($this->rename(self::ANIME_PATH, ['JA', 'EN'], ['language_tag_folders' => []]));
    }

    public function testClearingTheExclusionsLetsSpecialsBeTagged(): void
    {
        $result = $this->rename(self::SPECIALS_PATH, ['JA', 'EN'], ['language_tag_exclusions' => []]);

        $this->assertWouldTag($result, '[JA+EN]');
    }

    /** A CLI `--option language_tag_folders=A,B` arrives as one string, not a list. */
    public function testACommaSeparatedFolderListIsAccepted(): void
    {
        $result = $this->rename(self::MOVIES_PATH, ['JA', 'EN'], ['language_tag_folders' => 'ANIME,MOVIES']);

        $this->assertWouldTag($result, '[JA+EN]');
    }

    /** Folder names match in any letter case, so a typed `anime` reaches an `ANIME` folder. */
    public function testFolderNamesMatchInAnyLetterCase(): void
    {
        $this->assertWouldTag($this->rename(self::ANIME_PATH, ['JA', 'EN'], ['language_tag_folders' => ['anime']]), '[JA+EN]');
    }

    /** The default `ANIME` reaches a film folder named `Anime`, as the live library keeps them. */
    public function testByDefaultAFilmUnderAnAnimeFolderGetsItsLanguageTag(): void
    {
        $this->assertWouldTag($this->rename(self::ANIME_FILM_PATH, ['JA', 'EN']), '[JA+EN]');
    }

    public function testAnExclusionMatchesInAnyLetterCase(): void
    {
        $this->assertLeftAlone($this->rename(self::SPECIALS_PATH, ['JA', 'EN'], ['language_tag_exclusions' => ['specials']]));
    }

    // untagged_language

    public function testTheUntaggedLanguageCanBeMovedOffEnglish(): void
    {
        // A Japanese-only file in a Japanese-first library says nothing by being tagged…
        $this->assertLeftAlone($this->rename(self::ANIME_PATH, ['JA'], ['untagged_language' => 'ja']));

        // …while English becomes worth naming.
        $result = $this->rename(self::ANIME_PATH, ['EN'], ['untagged_language' => 'ja']);
        $this->assertWouldTag($result, '[EN]');
    }

    /**
 * The option is typed by a human and the tracks report ISO2, so the comparison has to
 * go through LanguageUtils. `substr('jpn', 0, 2)` would answer JP, and the tracks say
 * JA. The two would never meet and the tag would never be suppressed.
 */
    public function testAThreeLetterCodeIsNormalizedRatherThanTruncated(): void
    {
        $this->assertLeftAlone($this->rename(self::ANIME_PATH, ['JA'], ['untagged_language' => 'jpn']));
    }

    public function testAnEmptyUntaggedLanguageTagsEvenASingleLanguageFile(): void
    {
        $result = $this->rename(self::ANIME_PATH, ['EN'], ['untagged_language' => '']);

        $this->assertWouldTag($result, '[EN]');
    }

    /** Only the sole-language case is suppressed; EN alongside another still gets named. */
    public function testTheUntaggedLanguageOnlySuppressesWhenItIsTheOnlyOne(): void
    {
        $result = $this->rename(self::ANIME_PATH, ['EN', 'JA']);

        $this->assertWouldTag($result, '[EN+JA]');
    }

    private function styleFactory(): VersionTagStyleFactory
    {
        $factory = self::createStub(VersionTagStyleFactory::class);
        $factory->method('fromConfig')->willReturn(new VersionTagStyle(
            false,
            'MB',
            VersionTagWrap::Brackets,
            VersionTagPlacement::CustomFormats,
            '',
            '',
        ));

        return $factory;
    }

    // tag switches, the HEVC label and the audio tag track

    private const string SHOW = '/library/TV/Show/Season 01/';

    /**
     * HEVC Filename Label is empty unless a person sets it, because x265 is one person's habit
     * and not what most libraries use, so no label is added to a name that has no codec tag,
     * and a file that is not HEVC is never reported as carrying the empty label.
     */
    public function testByDefaultNoHevcLabelIsAdded(): void
    {
        self::assertSame('', RenameFromMediaInfo::DEFAULT_HEVC_LABEL);
        $this->assertLeftAlone($this->rename(self::SHOW . 'Show - S01E01 [1080p][10bit] - GRP.mkv', []));
        $this->assertLeftAlone($this->rename(self::SHOW . 'Show - S01E01 [1080p][x264] - GRP.mkv', [], videoFormat: 'avc'));
        self::assertSame([], $this->errors);
    }

    /**
     * With the label empty, a bracketed codec tag that names another codec is wrong for an HEVC
     * file, so it becomes [HEVC], and a tag that already names HEVC in any of its spellings stays.
     */
    public function testWithTheLabelEmptyAWrongCodecTagOfAnHevcFileBecomesHevc(): void
    {
        foreach (['x264', 'H264', 'xvid', 'avc', 'AV1', 'vp9', 'mpeg2'] as $wrong) {
            self::assertTrue($this->rename(self::SHOW . 'Show - S01E01 [1080p][' . $wrong . '] - GRP.mkv', [])->isSuccess());
            self::assertSame(self::SHOW . 'Show - S01E01 [1080p][HEVC] - GRP.mkv', $this->proposedName(), $wrong);
        }
        foreach (['x265', 'h265', 'HEVC', 'hevc'] as $right) {
            $this->assertLeftAlone($this->rename(self::SHOW . 'Show - S01E01 [1080p][' . $right . '] - GRP.mkv', []));
        }
        $this->assertLeftAlone($this->rename(self::SHOW . 'Show - S01E01 [1080p][x264] - GRP.mkv', [], ['update_codec_tag' => false]));
        self::assertSame([], $this->errors);
    }

    public function testAnHevcFileGetsTheHevcLabelInPlaceOfItsCodec(): void
    {
        self::assertTrue($this->rename(self::SHOW . 'Show - S01E01 [1080p][x264] - GRP.mkv', [], ['hevc_label' => 'x265'], resolution: '1080p')->isSuccess());
        self::assertSame(self::SHOW . 'Show - S01E01 [1080p][x265] - GRP.mkv', $this->proposedName());

        self::assertTrue($this->rename(self::SHOW . 'Show - S01E01 [1080p][10bit] - GRP.mkv', [], ['hevc_label' => 'x265'])->isSuccess());
        self::assertSame(self::SHOW . 'Show - S01E01 [1080p][10bit][x265] - GRP.mkv', $this->proposedName());

        self::assertTrue($this->rename(self::SHOW . 'Show - S01E01 [1080p][x264] - GRP.mkv', [], ['hevc_label' => 'HEVC'])->isSuccess());
        self::assertSame(self::SHOW . 'Show - S01E01 [1080p][HEVC] - GRP.mkv', $this->proposedName());
    }

    public function testTheCodecTagCanBeLeftAlone(): void
    {
        $this->assertLeftAlone($this->rename(self::SHOW . 'Show - S01E01 [1080p][x264] - GRP.mkv', [], ['update_codec_tag' => false]));
    }

    public function testTheResolutionTagFollowsMediaInfoUnlessTurnedOff(): void
    {
        self::assertTrue($this->rename(self::SHOW . 'Show - S01E01 [720p][x265] - GRP.mkv', [])->isSuccess());
        self::assertSame(self::SHOW . 'Show - S01E01 [1080p][x265] - GRP.mkv', $this->proposedName());

        $this->assertLeftAlone($this->rename(self::SHOW . 'Show - S01E01 [720p][x265] - GRP.mkv', [], ['update_resolution_tag' => false]));
    }

    private function stereoThenDefaultSurround(): MediaInfoRecord
    {
        return new MediaInfoRecord(audioTracks: [
            new MediaInfoAudio(format: 'AAC', channels: 2, default: false),
            new MediaInfoAudio(format: 'E-AC-3', channels: 6, default: true),
        ]);
    }

    public function testTheAudioTagDescribesTheDefaultTrackUnlessAskedForTheFirst(): void
    {
        $path = self::SHOW . 'Show - S01E01 [1080p][x265][FLAC 2.0] - GRP.mkv';

        self::assertTrue($this->rename($path, [], record: $this->stereoThenDefaultSurround())->isSuccess());
        self::assertSame(self::SHOW . 'Show - S01E01 [1080p][x265][EAC3 5.1] - GRP.mkv', $this->proposedName());

        self::assertTrue($this->rename($path, [], ['audio_tag_track' => RenameFromMediaInfo::AUDIO_TRACK_FIRST], record: $this->stereoThenDefaultSurround())->isSuccess());
        self::assertSame(self::SHOW . 'Show - S01E01 [1080p][x265][AAC 2.0] - GRP.mkv', $this->proposedName());
    }

    public function testTheAudioTagCanBeLeftAlone(): void
    {
        $this->assertLeftAlone($this->rename(
            self::SHOW . 'Show - S01E01 [1080p][x265][FLAC 2.0] - GRP.mkv',
            [],
            ['update_audio_tag' => false],
            record: $this->stereoThenDefaultSurround(),
        ));
    }

    /** @param array{format: string, format_profile: ?string, codec_id: ?string, format_additional_features: ?string, format_commercial_if_any: ?string, rename: string} $row */
    #[\PHPUnit\Framework\Attributes\DataProviderExternal(\Tests\Support\MediaInfo\AudioCodecRows::class, 'cases')]
    public function testRecordedAudioCodecTokens(array $row): void
    {
        $record = new MediaInfoRecord(audioTracks: [new MediaInfoAudio(
            format: $row['format'],
            formatProfile: $row['format_profile'],
            codecId: $row['codec_id'],
            formatAdditionalFeatures: $row['format_additional_features'],
            formatCommercialIfAny: $row['format_commercial_if_any'],
            channels: 6,
        )]);
        $result = $this->rename('/library/MOVIES/Show/Show [x265][1080p][AAC 2.0].mkv', [], record: $record);
        self::assertTrue($result->isSuccess());
        self::assertStringContainsString($row['rename'], $this->proposedName());
    }

    public function testDolbyDigitalPlusAtmosFromAnAc3Core(): void
    {
        foreach (['AC-3', 'E-AC-3'] as $format) {
            $record = new MediaInfoRecord(audioTracks: [new MediaInfoAudio(
                format: $format,
                codecId: 'A_EAC3',
                formatCommercialIfAny: 'Dolby Digital Plus with Dolby Atmos',
                formatAdditionalFeatures: 'JOC',
                formatProfile: 'Blu-ray Disc',
                channels: 6,
            )]);
            self::assertTrue($this->rename('/library/MOVIES/Show/Show [x265][1080p][AC3 5.1].mkv', [], record: $record)->isSuccess());
            self::assertStringContainsString('[EAC3 Atmos 5.1]', $this->proposedName());
        }
    }
}

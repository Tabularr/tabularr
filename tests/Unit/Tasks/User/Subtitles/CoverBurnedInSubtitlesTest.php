<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\VersionTagEditor;
use App\MediaProcessing\Metadata\VersionTagStyleFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Subtitles\Cover\CoverAssWriter;
use App\MediaProcessing\Subtitles\Cover\CoverBoxStyle;
use App\MediaProcessing\Subtitles\Cover\CoverEvent;
use App\MediaProcessing\Subtitles\Cover\CoverOutputName;
use App\MediaProcessing\Subtitles\Cover\CoverTaskOptions;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Plans\SubtitleFilePlan;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\User\Subtitles\CoverBuiltInPresets;
use App\Tasks\User\Subtitles\CoverBurnedInSubtitles;
use App\Tasks\User\Subtitles\FixBuiltInPresets;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\FlatTrashPathProvider;
use Tests\Support\OutputTempPaths;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Subtitles\CoverPreviewFactory;
use Tests\Support\Subtitles\SubtitleFilePlanAdmissionFactory;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class CoverBurnedInSubtitlesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SOURCE = "1\n00:00:01,000 --> 00:00:02,000\nHello\nthere\n\n2\n00:00:02,500 --> 00:00:03,500\nGood\nmorning\n";

    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('cover-task');
        mkdir($this->dir . '/trash');
        mkdir($this->dir . '/tmp');
        file_put_contents($this->dir . '/Episode.en.srt', self::SOURCE);
    }

    public function testTheDefinitionRunsEverySidecarEachTimeWithItsNameKept(): void
    {
        $attribute = self::attribute();

        self::assertSame(TaskKeys::of(CoverBurnedInSubtitles::class), $attribute->key);
        self::assertSame('Cover Burned-in Subtitles', $attribute->label);
        self::assertSame(SubtitleFilePlan::class, $attribute->planClass);
        self::assertTrue($attribute->resolvesSidecars);
        self::assertTrue($attribute->stagesOutput);
        self::assertInstanceOf(\App\Tasks\Contracts\StagedAdjustment::class, $attribute->stagedAdjustment);
        self::assertSame(['kind' => 'open-editor', 'parameters' => ['label' => 'Open in Edit Subtitles', 'editor' => 'edit-subtitles', 'step' => 'cover']], $attribute->stagedAdjustment->toArray());
        self::assertSame(['update_version_tag'], $attribute->hiddenSharedOptions);
        self::assertSame(['srt'], $attribute->defaults['include_extensions']);
        self::assertFalse($attribute->defaults['skip_processed']);
        self::assertFalse($attribute->defaults['update_version_tag']);
    }

    /**
     * The folded Fix defaults are Advanced One-Line Reshape with dialogue joined, and the cover's are the
     * measured ones.
     */
    public function testTheDefaultsArePreferOneLineThenTheMeasuredCover(): void
    {
        $defaults = self::attribute()->defaults;

        foreach ([...FixBuiltInPresets::ONE_LINE_RESHAPE, 'join_dialogue' => true, ...CoverTaskOptions::DEFAULTS] as $key => $value) {
            self::assertSame($value, $defaults[$key], $key);
        }
        self::assertTrue($defaults['merge_repeating_lines']);
        self::assertFalse($defaults['keep_line_breaks']);
        self::assertTrue($defaults['join_short_lines'], 'Join Dialogue Rows needs Unwrap Short Lines.');
        self::assertSame(['standard', 'without-fix'], array_column(CoverBuiltInPresets::PRESETS, 'key'));
        $standard = CoverBuiltInPresets::STANDARD;
        $held = array_intersect_key($defaults, $standard);
        ksort($standard);
        ksort($held);
        self::assertSame($standard, $held);
    }

    /** A value the form accepts is one the style accepts, and every field has its default. */
    public function testTheSchemaRangesAreTheStyleBounds(): void
    {
        $fields = array_column(CoverBurnedInSubtitles::taskOptionsSchema(), null, 'key');

        self::assertSame(CoverBoxStyle::FONT_SIZE_MAX, $fields[CoverTaskOptions::FONT_SIZE]['max']);
        self::assertSame(CoverBoxStyle::BOX_PADDING_MAX, $fields[CoverTaskOptions::BOX_PADDING]['max']);
        self::assertSame(CoverBoxStyle::SCRIPT_HEIGHT, $fields[CoverTaskOptions::BOTTOM_MARGIN]['max']);
        self::assertSame(100, $fields[CoverTaskOptions::BOX_OPACITY]['max']);
        self::assertSame(0, $fields[CoverTaskOptions::BOX_OPACITY]['min']);
        foreach (array_keys($fields) as $key) {
            self::assertArrayHasKey($key, self::attribute()->defaults, $key);
        }
        self::assertEqualsCanonicalizing(array_keys(CoverTaskOptions::DEFAULTS), array_column(CoverBurnedInSubtitles::COVER_SCHEMA, 'key'));
    }

    /** Run Task opens on the options that size, time, and place the box, and Advanced holds the rest. */
    public function testTheOptionsThatPlaceTheBoxStayOpen(): void
    {
        $open = array_filter(CoverBurnedInSubtitles::taskOptionsSchema(), static fn(array $field): bool => ($field['folded'] ?? false) !== true);

        self::assertSame([
            CoverTaskOptions::START_EARLIER,
            CoverTaskOptions::END_LATER,
            CoverTaskOptions::CLOSE_GAPS,
            CoverTaskOptions::FONT_SIZE,
            CoverTaskOptions::BOX_OPACITY,
            CoverTaskOptions::BOTTOM_MARGIN,
            CoverTaskOptions::KEEP_ORIGINAL,
            CoverTaskOptions::FIX_FIRST,
        ], array_column($open, 'key'));
    }

    /** Every Fix option is offered folded, under a heading that names the fix. */
    public function testTheFixOptionsFoldUnderFixHeadings(): void
    {
        $fields = array_column(CoverBurnedInSubtitles::taskOptionsSchema(), null, 'key');

        foreach (FixSubtitleFiles::OPTIONS_SCHEMA as $fixField) {
            $field = $fields[$fixField['key']];
            self::assertTrue($field['folded'], $fixField['key']);
            self::assertSame('Fix ' . $fixField['heading'], $field['heading']);
        }
        self::assertArrayNotHasKey('folded', $fields[CoverTaskOptions::FIX_FIRST]);
    }

    public function testTheCoverIsWrittenBesideTheSubtitleWithThePreviewedBytes(): void
    {
        $expected = CoverPreviewFactory::create(self::config(), self::createStub(DisplayUtils::class))
            ->fromText(self::SOURCE, $this->dir . '/Episode.en.srt', CoverBurnedInSubtitles::DEFAULTS);
        self::assertTrue($expected->isSuccess(), $expected->getMessage());

        $outcome = $this->covered($this->task()->processItem(new TaskRunFile($this->dir . '/Episode.en.srt')));

        self::assertTrue($outcome->changed);
        self::assertTrue($outcome->needsUpdate);
        self::assertCount(1, $outcome->outputs);
        self::assertSame($this->dir . '/Episode.en.ass', $outcome->outputs[0]->path);
        self::assertSame(OutputKind::AddIndependent, $outcome->outputs[0]->kind);
        self::assertSame('Covered 2 cues', $outcome->report?->summary);
        self::assertSame($expected->getValue()['afterText'], file_get_contents($this->dir . '/Episode.en.ass'));
        self::assertSame(self::SOURCE, file_get_contents($this->dir . '/Episode.en.srt'));
        self::assertSame([], $this->tempFiles());
    }

    /**
     * The cover asks for room for the script it writes, a file of a few kilobytes, rather than for
     * the subtitle it reads, in both the installed and the staged run.
     */
    public function testTheCoverAsksForRoomForTheScriptItWrites(): void
    {
        $sizes = [];
        $tempPaths = new class ($this->dir . '/tmp', $sizes) extends OutputTempPathProvider {
            /**
             * @param list<?int> $sizes
             * @noinspection PhpMissingParentConstructorInspection
             */
            public function __construct(private readonly string $directory, private array &$sizes) {}

            #[\Override]
            public function forSource(string $sourcePath, ?string $extension = null, ?array $sizedBy = null, ?int $outputBytes = null, int $pieceBytes = 0): Result
            {
                $this->sizes[] = $outputBytes;

                return Result::successWithString($this->directory . '/' . count($this->sizes) . '.' . $extension);
            }

            #[\Override]
            public function recordWritten(string $path, string $sourcePath): void {}

            #[\Override]
            public function release(string $path): void {}
        };

        $first = $this->task(tempPaths: $tempPaths)->processItem(new TaskRunFile($this->dir . '/Episode.en.srt'));
        self::assertTrue($first->isSuccess(), $first->getMessage());
        $installed = (int) filesize($this->dir . '/Episode.en.ass');
        unlink($this->dir . '/Episode.en.ass');
        $staged = $this->task(master: ['finished_output' => 'always-wait'], tempPaths: $tempPaths)->processItem(new TaskRunFile($this->dir . '/Episode.en.srt'));
        self::assertTrue($staged->isSuccess(), $staged->getMessage());

        self::assertSame([$installed, $installed], $sizes);
        self::assertGreaterThan(0, $installed);
    }

    /** A row says how many cues the cover holds and, as news, that it replaced an earlier cover, and no plain count of the gaps it closed. */
    public function testTheRowSaysOnlyWhatIsNews(): void
    {
        $report = new \ReflectionMethod(CoverBurnedInSubtitles::class, 'report');
        $task = (new \ReflectionClass(CoverBurnedInSubtitles::class))->newInstanceWithoutConstructor();

        $closed = $report->invoke($task, 3, [1, 2], false, false);
        $replaced = $report->invoke($task, 3, [1], true, false);

        self::assertInstanceOf(\App\Tasks\Batch\Results\FileReport::class, $closed);
        self::assertInstanceOf(\App\Tasks\Batch\Results\FileReport::class, $replaced);
        self::assertSame([['Covered 3 cues', []], ['Covered 3 cues', ['Replaced the earlier cover']]], [
            [$closed->summary, array_column($closed->details, 'text')],
            [$replaced->summary, array_column($replaced->details, 'text')],
        ]);
    }

    public function testAnEarlierCoverGoesToTheTrashAndAnUnchangedOneStays(): void
    {
        $earlier = (new CoverAssWriter())->write([new CoverEvent(0, 1_000, 'earlier')], new CoverBoxStyle(bottomMargin: 40))->getValue();
        file_put_contents($this->dir . '/Episode.en.ass', $earlier);

        $first = $this->covered($this->task()->processItem(new TaskRunFile($this->dir . '/Episode.en.srt')));
        $written = file_get_contents($this->dir . '/Episode.en.ass');
        $second = $this->covered($this->task()->processItem(new TaskRunFile($this->dir . '/Episode.en.srt')));

        self::assertTrue($first->changed);
        self::assertSame('Replaced the earlier cover', $first->report?->details[0]->text ?? null);
        self::assertSame($earlier, file_get_contents($this->dir . '/trash/Episode.en.ass'));
        self::assertFalse($second->changed, 'An unchanged cover is not written again.');
        self::assertSame('The cover is up to date', $second->report?->summary);
        self::assertSame($written, file_get_contents($this->dir . '/Episode.en.ass'));
    }

    public function testAStyledSubtitleAtTheCoverNameStays(): void
    {
        $styled = "[V4+ Styles]\nFormat: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding\n"
            . "Style: Default,Arial,20,&H00FFFFFF,&H000000FF,&H00000000,&H00000000,0,0,0,0,100,100,0,0,1,2,2,2,10,10,10,1\n";
        file_put_contents($this->dir . '/Episode.en.ass', $styled);

        $outcome = $this->covered($this->task([CoverTaskOptions::KEEP_ORIGINAL => false])->processItem(new TaskRunFile($this->dir . '/Episode.en.srt')));

        self::assertFalse($outcome->changed);
        self::assertSame('Episode.en.ass is a styled subtitle, not a cover', $outcome->report?->summary);
        self::assertSame($styled, file_get_contents($this->dir . '/Episode.en.ass'));
        self::assertSame(self::SOURCE, file_get_contents($this->dir . '/Episode.en.srt'));
        self::assertFileDoesNotExist($this->dir . '/trash/Episode.en.srt');
    }

    public function testWithoutKeepOriginalTheSubtitleMovesToTheTrashAfterTheCover(): void
    {
        $item = new TaskRunFile($this->dir . '/Episode.en.srt');

        $outcome = $this->covered($this->task([CoverTaskOptions::KEEP_ORIGINAL => false])->processItem($item));

        self::assertSame([OutputKind::AddIndependent, OutputKind::Trash], array_map(static fn($output) => $output->kind, $outcome->outputs));
        self::assertSame($this->dir . '/trash/Episode.en.srt', $outcome->outputs[1]->path);
        self::assertSame(self::SOURCE, file_get_contents($this->dir . '/trash/Episode.en.srt'));
        self::assertFileDoesNotExist($this->dir . '/Episode.en.srt');
        self::assertFileExists($this->dir . '/Episode.en.ass');
        self::assertSame(
            [['role' => 'original_subtitle', 'filename' => 'Episode.en.srt', 'track' => null, 'original_path' => \App\Core\Utils\PathNormalizer::normalize($this->dir . '/Episode.en.srt'), 'track_info' => null]],
            $item->getItemDataValue('__trash_files'),
        );
    }

    /**
     * At Always Wait the cover waits in Staged Files beside the subtitle under its own name, and no
     * file changes: the row names the earlier cover the cover replaces as it is now, and the subtitle
     * that goes to the trash with Keep Original Subtitle off, which only Accept moves.
     */
    public function testAlwaysWaitStagesTheCoverAndChangesNoFile(): void
    {
        $earlier = (new CoverAssWriter())->write([new CoverEvent(0, 1_000, 'earlier')], new CoverBoxStyle(bottomMargin: 40))->getValue();
        file_put_contents($this->dir . '/Episode.en.ass', $earlier);
        $stamp = \App\Core\Files\FileStamp::of($this->dir . '/Episode.en.ass');
        $source = \App\Core\Files\FileStamp::of($this->dir . '/Episode.en.srt');

        $outcome = $this->covered($this->task([CoverTaskOptions::KEEP_ORIGINAL => false], ['finished_output' => 'always-wait'])->processItem(new TaskRunFile($this->dir . '/Episode.en.srt')));

        self::assertTrue($outcome->isStaged());
        [$cover, $subtitle] = $outcome->stagedFiles;
        self::assertSame([StagedFileRole::Beside, OutputKind::AddIndependent, $this->dir . '/Episode.en.ass', $stamp?->size, $stamp?->mtime], [$cover->role, $cover->kind, $cover->finalPath, $cover->sourceSize, $cover->sourceMtime]);
        self::assertStringContainsString('[Events]', (string) file_get_contents($cover->tempPath));
        self::assertSame([StagedFileRole::Archive, OutputKind::Trash, $this->dir . '/Episode.en.srt', $this->dir . '/trash/Episode.en.srt', $source?->size], [$subtitle->role, $subtitle->kind, $subtitle->tempPath, $subtitle->finalPath, $subtitle->sourceSize]);
        self::assertSame($earlier, file_get_contents($this->dir . '/Episode.en.ass'));
        self::assertSame(self::SOURCE, file_get_contents($this->dir . '/Episode.en.srt'));
        self::assertFileDoesNotExist($this->dir . '/trash/Episode.en.srt');
        self::assertSame('Covered 2 cues', $outcome->report?->summary);
    }

    /** A cover whose name is free waits with no file named, so Accept refuses a file that takes the name since. */
    public function testAStagedCoverOfAFreeNameNamesNoFileThere(): void
    {
        $outcome = $this->covered($this->task(master: ['finished_output' => 'always-wait'])->processItem(new TaskRunFile($this->dir . '/Episode.en.srt')));

        self::assertCount(1, $outcome->stagedFiles);
        self::assertNull($outcome->stagedFiles[0]->sourceStamp());
        self::assertFileDoesNotExist($this->dir . '/Episode.en.ass');
    }

    /** A subtitle the trash cannot take gets no cover, so a failed run leaves the folder as it was. */
    public function testWithoutKeepOriginalAnUnavailableTrashWritesNothing(): void
    {
        $result = $this->task([CoverTaskOptions::KEEP_ORIGINAL => false], trashDir: '')->processItem(new TaskRunFile($this->dir . '/Episode.en.srt'));

        self::assertTrue($result->isFailure());
        self::assertFileDoesNotExist($this->dir . '/Episode.en.ass');
        self::assertSame(self::SOURCE, file_get_contents($this->dir . '/Episode.en.srt'));
    }

    public function testADryRunWritesNothing(): void
    {
        $outcome = $this->covered($this->task(master: ['dry_run' => true])->processItem(new TaskRunFile($this->dir . '/Episode.en.srt')));

        self::assertTrue($outcome->wouldChange);
        self::assertFalse($outcome->changed);
        self::assertSame('Would cover 2 cues', $outcome->report?->summary);
        self::assertFileDoesNotExist($this->dir . '/Episode.en.ass');
        self::assertSame([], $this->tempFiles());
    }

    public function testASubtitleWithNoTextIsLeftAlone(): void
    {
        file_put_contents($this->dir . '/Empty.en.srt', "1\n00:00:01,000 --> 00:00:02,000\n<i> </i>\n\n2\n00:00:03,000 --> 00:00:04,000\n<b></b>\n");

        $outcome = $this->covered($this->task([CoverTaskOptions::FIX_FIRST => false])->processItem(new TaskRunFile($this->dir . '/Empty.en.srt')));

        self::assertFalse($outcome->changed);
        self::assertSame('The subtitle has no text to cover', $outcome->report?->summary);
        self::assertFileDoesNotExist($this->dir . '/Empty.en.ass');
    }

    public function testAnInvalidBoxOptionRefusesTheRun(): void
    {
        self::assertTrue($this->task()->prepareDiscovery()->isSuccess());
        self::assertTrue($this->task([CoverTaskOptions::TEXT_COLOR => 'white'])->prepareDiscovery()->isFailure());
        self::assertTrue($this->task([CoverTaskOptions::FONT => 'Arial,Bold'])->prepareDiscovery()->isFailure());
        self::assertSame(
            NameMark::fromStars('A box option has a value the cover cannot write. *Font Name* takes letters, digits, spaces, dots, dashes, and underscores, and *Box Color* and *Text Color* are each written as #RRGGBB.'),
            $this->task([CoverTaskOptions::FONT => 'Arial,Bold'])->prepareDiscovery()->getMessage(),
            'The refusal names each option as the options panel labels it.',
        );
    }

    /** @param Result<ProcessOutcome> $result */
    private function covered(Result $result): ProcessOutcome
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /** @return list<string> */
    private function tempFiles(): array
    {
        return array_values(array_diff(scandir($this->dir . '/tmp') ?: [], ['.', '..']));
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $master
     */
    private function task(array $options = [], array $master = [], ?string $trashDir = null, ?OutputTempPathProvider $tempPaths = null): CoverBurnedInSubtitles
    {
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);
        $runOptions = RunOptionsFactory::with(['finished_output' => 'install', ...$master]);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($runOptions);
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize([...CoverBurnedInSubtitles::DEFAULTS, 'clean_first' => false, ...$options]);
        $transfer = FileTransferFactory::sameDevice();
        $tempPaths ??= OutputTempPaths::under($this->dir . '/tmp');
        $trashPaths = new FlatTrashPathProvider(fn(): string => $trashDir ?? $this->dir . '/trash');

        return new CoverBurnedInSubtitles(
            $config,
            $logger,
            $handler,
            CoverPreviewFactory::create(self::config(), self::createStub(DisplayUtils::class)),
            new CoverOutputName(new SubtitleNameParser(new LanguageUtils())),
            SubtitleFilePlanAdmissionFactory::withoutPlan(),
            $taskOptions,
            $tempPaths,
            $transfer,
            new FileInstaller(
                FileTransferFactory::sidecarFiles(),
                $trashPaths,
                self::createStub(VersionTagEditor::class),
                self::createStub(VersionTagStyleFactory::class),
                $runOptions,
                $logger,
                $handler,
                $transfer,
                $tempPaths,
                FixedLongNameConfig::policy(),
            ),
            FixedLongNameConfig::policy(),
            $trashPaths,
        );
    }

    private static function config(): Config
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        $config->method('runOptions')->willReturn(new RunOptions([]));

        return $config;
    }

    private static function attribute(): Task
    {
        return (new \ReflectionClass(CoverBurnedInSubtitles::class))->getAttributes(Task::class)[0]->newInstance();
    }

    /** A cue is called a cue. A line is a line of text. */
    public function testTheTimingOptionsSpeakOfCues(): void
    {
        $timing = array_column(array_filter(CoverBurnedInSubtitles::COVER_SCHEMA, static fn(array $field): bool => $field['heading'] === 'Timing'), 'description', 'key');

        self::assertNotSame([], $timing);
        self::assertSame([], preg_grep('/\blines?\b|\bsubtitles?\b/i', $timing));
    }
}

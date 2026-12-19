<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Subtitles\Embedding\BlankForcedSubtitleInserter;
use App\MediaProcessing\Subtitles\Embedding\BlankSubtitleFormat;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerLayout;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerLayoutReader;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerTrack;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackKind;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackProperties;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Subtitles\AddBlankForcedSubtitleTracks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Covers language admission, option forwarding and mutation outcomes for the task. */
final class AddBlankForcedSubtitleTracksTest extends TestCase
{
    use \Tests\Support\Tasks\ProvidesDeniedMutationClaim;
    use \Tests\Support\Tasks\RunsTaskSearchQuery;

    private const string QUERY_FIXTURE = <<<SQL
        CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT, deleted_at TEXT);
        CREATE INDEX idx_media_files_path_range ON media_files(file_path) WHERE deleted_at IS NULL;
        CREATE TABLE mediainfo_text_tracks (media_file_id INTEGER, codec_id TEXT, format TEXT, language TEXT, language_normalized TEXT, "default" INTEGER, forced INTEGER);
        INSERT INTO media_files VALUES
        (1, '/library/Show/A.mkv', NULL), (2, '/library/Show/B.mkv', NULL), (3, '/library/Show/C.mkv', NULL),
        (4, '/library/Show/D.mkv', NULL), (5, '/library/Show/E.mp4', NULL), (6, '/library/Show/F.mkv', NULL),
        (7, '/library/Show/G.mkv', NULL), (8, '/library/Show/H.mkv', 'deleted'), (9, '/library/Other/I.mkv', NULL);
        INSERT INTO mediainfo_text_tracks VALUES
        (1, 'S_TEXT/UTF8', 'UTF-8', 'en', 'EN', 1, 0),
        (2, 'S_TEXT/UTF8', 'UTF-8', 'en', 'EN', 0, 0),
        (3, 'S_TEXT/UTF8', 'UTF-8', 'en', 'EN', 1, 1),
        (4, 'S_TEXT/UTF8', 'UTF-8', 'en', 'EN', 1, 0), (4, 'S_TEXT/UTF8', 'UTF-8', 'fr', 'FR', 0, 1),
        (5, NULL, 'SubRip', 'en', 'EN', NULL, NULL),
        (6, 'S_TEXT/UTF8', 'UTF-8', 'fr', 'FR', 1, 0),
        (7, 'S_TEXT/ASS', 'ASS', 'en-US', 'EN', 1, 0),
        (8, 'S_TEXT/UTF8', 'UTF-8', 'en', 'EN', 1, 0),
        (9, 'S_TEXT/UTF8', 'UTF-8', 'en', 'EN', 1, 0);
        SQL;

    /**
     * @param array{language?: string, subtitle_format?: string, track_title?: string, skip_existing_forced?: bool} $options
     * @param list<string> $subtitleCodecs
     * @return Result<ProcessOutcome>
     */
    private function runTask(array $options = [], string $language = 'eng', bool $forced = false, bool $default = true, bool $dryRun = true, string $extension = 'mkv', array $subtitleCodecs = ['S_TEXT/UTF8', 'S_TEXT/UTF8'], BlankSubtitleFormat $expectedFormat = BlankSubtitleFormat::Srt): Result
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isDryRun')->willReturn($dryRun);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($runOptions);
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);
        $layout = new ContainerLayout(ContainerFormat::fromExtension($extension) ?? ContainerFormat::Matroska, [
            new ContainerTrack(0, TrackKind::Video, 'video', '1', 'und', new TrackProperties()),
            new ContainerTrack(1, TrackKind::Subtitles, $subtitleCodecs[0], '2', $language, new TrackProperties(language: $language, default: $default, forced: false)),
            new ContainerTrack(2, TrackKind::Subtitles, $subtitleCodecs[1], '3', 'fra', new TrackProperties(language: 'fra', forced: $forced)),
        ]);
        $reader = self::createStub(ContainerLayoutReader::class);
        $reader->method('read')->willReturn(Result::successWithObject($layout));
        $inserter = self::createMock(BlankForcedSubtitleInserter::class);
        $installer = self::createMock(FileInstaller::class);
        $installer->method('planNewVersionPath')->willReturn(Result::success());
        if ($dryRun) {
            $inserter->expects(self::never())->method('insert');
            $installer->expects(self::never())->method('installNewVersion');
        } else {
            $expectedLanguage = (new LanguageUtils())->iso639Code((new LanguageUtils())->normalizeToIso2($options['language'] ?? 'en'));
            $inserter->expects(self::once())->method('insert')->with(
                self::isInstanceOf(TaskRunFile::class),
                $layout,
                $expectedFormat,
                $options['track_title'] ?? 'Forced',
                $expectedLanguage,
            )->willReturn(Result::successWithString('/temp/output.' . $extension));
            $installer->expects(self::once())->method('installNewVersion')
                ->with(self::isInstanceOf(TaskRunFile::class), '/temp/output.' . $extension)->willReturn(Result::success());
        }
        $task = new AddBlankForcedSubtitleTracks(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $taskOptions,
            $reader,
            $inserter,
            $installer,
            new LanguageUtils(),
            new \App\Core\Utils\LanguageMatcher(new LanguageUtils()),
            \Tests\Support\Tasks\LiveFileQueryFactory::create(),
        );

        return $task->processItem(new TaskRunFile('/media/episode.' . $extension));
    }

    public function testNameRefusalStopsBeforeInsertingTheTrack(): void
    {
        $result = $this->refusedRun(forced: false);

        // The batch processor skips a file whose failure holds a refused name in its cause.
        self::assertTrue($result->isFailure());
        self::assertSame('The new version cannot be installed', $result->getCause()?->getMessage());
        self::assertSame('Could not name the edited file', $result->getMessage());
    }

    public function testAVideoThatNeedsNoTrackReportsItsOwnReasonRatherThanTheRefusal(): void
    {
        $result = $this->refusedRun(forced: true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNotNull($result->getValue()->report);
        self::assertStringContainsString('already has a forced subtitle', $result->getValue()->report->summary);
    }

    /** @return Result<ProcessOutcome> */
    private function refusedRun(bool $forced): Result
    {
        $layout = new ContainerLayout(ContainerFormat::Matroska, [
            new ContainerTrack(0, TrackKind::Video, 'video', '1', 'und', new TrackProperties()),
            new ContainerTrack(1, TrackKind::Subtitles, 'S_TEXT/UTF8', '2', 'eng', new TrackProperties(language: 'eng', default: true)),
            new ContainerTrack(2, TrackKind::Subtitles, 'S_TEXT/UTF8', '3', 'fra', new TrackProperties(language: 'fra', forced: $forced)),
        ]);
        $reader = self::createStub(ContainerLayoutReader::class);
        $reader->method('read')->willReturn(Result::successWithObject($layout));
        $inserter = self::createMock(BlankForcedSubtitleInserter::class);
        $inserter->expects(self::never())->method('insert');
        $installer = self::createMock(FileInstaller::class);
        $installer->expects($forced ? self::never() : self::once())->method('planNewVersionPath')
            ->willReturn(Result::fileSystemFailure('The new version cannot be installed'));
        $task = new AddBlankForcedSubtitleTracks(
            self::createStub(Config::class),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new TaskRunOptions(),
            $reader,
            $inserter,
            $installer,
            new LanguageUtils(),
            new \App\Core\Utils\LanguageMatcher(new LanguageUtils()),
            \Tests\Support\Tasks\LiveFileQueryFactory::create(),
        );

        return $task->processItem(new TaskRunFile('/media/episode.mkv'));
    }

    public function testDefaultOptionsAreDeclaredForThePicker(): void
    {
        $attribute = (new \ReflectionClass(AddBlankForcedSubtitleTracks::class))->getAttributes(Task::class)[0]->newInstance();
        self::assertSame('en', $attribute->defaults['language']);
        self::assertSame('auto', $attribute->defaults['subtitle_format']);
        self::assertSame('Forced', $attribute->defaults['track_title']);
        self::assertTrue($attribute->defaults['skip_existing_forced']);
        self::assertSame(['mkv', 'mp4', 'm4v'], $attribute->defaults['include_extensions']);
        $fields = array_column($attribute->optionsSchema, null, 'key');
        self::assertIsArray($fields['skip_existing_forced']);
        self::assertTrue($fields['skip_existing_forced']['folded']);
        self::assertSame('Other', $fields['skip_existing_forced']['heading']);
        self::assertIsArray($fields['subtitle_format']);
        self::assertSame([
            ['value' => 'auto', 'label' => 'Automatic'], ['value' => 'srt', 'label' => 'SRT'], ['value' => 'ass', 'label' => 'ASS'],
            ['value' => 'ssa', 'label' => 'SSA'], ['value' => 'vtt', 'label' => 'VTT'],
        ], $fields['subtitle_format']['options']);
    }

    public function testDryRunDescribesDefaultsWithoutWriting(): void
    {
        $result = $this->runTask();
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->wouldChange);
        self::assertFalse($result->getValue()->changed);
        self::assertNotNull($result->getValue()->report);
        self::assertStringContainsString('SRT subtitle track in English', $result->getValue()->report->summary);
    }

    public function testAnyExistingForcedSubtitleSkipsByDefault(): void
    {
        $result = $this->runTask(forced: true);
        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue()->wouldChange);
        self::assertStringContainsString('already has a forced subtitle', $result->getMessage());
        self::assertTrue($result->getValue()->isSkipped());
    }

    public function testExistingForcedSubtitleCanBeAllowed(): void
    {
        self::assertTrue($this->runTask(['skip_existing_forced' => false], forced: true)->getValue()->wouldChange);
    }

    public function testTheDefaultSubtitleMustMatchTheSelectedLanguage(): void
    {
        $result = $this->runTask(['language' => 'fr']);
        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue()->wouldChange);
        self::assertStringContainsString('no default subtitle in French', $result->getMessage());
        self::assertTrue($this->runTask(['language' => 'fr'], language: 'fra')->getValue()->wouldChange);
    }

    public function testAnOrdinarySubtitleWithoutTheDefaultFlagSkips(): void
    {
        $result = $this->runTask(default: false);
        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue()->wouldChange);
        self::assertStringContainsString('no default subtitle', $result->getMessage());
    }

    public function testLanguageAliasesAndRegionalMetadataMatch(): void
    {
        self::assertTrue($this->runTask(['language' => 'English'], language: 'en-US')->getValue()->wouldChange);
    }

    public function testInvalidLanguageAndFormatFail(): void
    {
        self::assertTrue($this->runTask(['language' => ''])->isFailure());
        self::assertTrue($this->runTask(['language' => 'invalid'])->isFailure());
        self::assertTrue($this->runTask(['subtitle_format' => 'pgs'])->isFailure());
    }

    public function testAnUnsupportedContainerSkips(): void
    {
        $result = $this->runTask(extension: 'avi');
        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue()->wouldChange);
        self::assertStringContainsString('Supported video containers', $result->getMessage());
    }

    /** @return iterable<string, array{string, string}> */
    public static function formatsAndContainers(): iterable
    {
        foreach (['srt', 'ass', 'ssa', 'vtt'] as $format) {
            foreach (['mkv', 'mp4', 'm4v'] as $container) {
                yield $format . '-' . $container => [$format, $container];
            }
        }
    }

    #[DataProvider('formatsAndContainers')]
    public function testOptionsReachTheMuxAndInstall(string $format, string $container): void
    {
        $result = $this->runTask(
            ['subtitle_format' => $format, 'track_title' => 'Placeholder', 'language' => 'fr'],
            language: 'fra',
            dryRun: false,
            extension: $container,
            expectedFormat: BlankSubtitleFormat::from($format),
        );
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertInstanceOf(ProcessOutcome::class, $result->getValue());
        self::assertTrue($result->getValue()->changed);
    }

    public function testBlankTitleIsForwardedWithoutInventingADefault(): void
    {
        self::assertTrue($this->runTask(['track_title' => ''], dryRun: false)->isSuccess());
    }

    /** @return iterable<string, array{string, string}> */
    public static function automaticOptions(): iterable
    {
        yield 'default' => ['auto', 'ass'];
        yield 'blank' => ['', 'ass'];
        yield 'whitespace' => ['  ', 'ass'];
        yield 'explicit override' => ['srt', 'srt'];
        yield 'normalized override' => [' VTT ', 'vtt'];
    }

    #[DataProvider('automaticOptions')]
    public function testFormatChoiceReachesTheMux(string $option, string $expected): void
    {
        $result = $this->runTask(
            ['subtitle_format' => $option],
            dryRun: false,
            subtitleCodecs: ['S_TEXT/ASS', 'S_TEXT/ASS'],
            expectedFormat: BlankSubtitleFormat::from($expected),
        );
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue()->changed);
    }

    public function testDefaultAutomaticReportsTheDetectedFormatInDryRun(): void
    {
        $result = $this->runTask(subtitleCodecs: ['S_TEXT/ASS', 'S_TEXT/ASS']);
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->wouldChange);
        self::assertFalse($result->getValue()->changed);
        self::assertNotNull($result->getValue()->report);
        self::assertStringContainsString('ASS subtitle track', $result->getValue()->report->summary);
    }

    public function testAmbiguousFormatsReachTheMuxAsSrt(): void
    {
        $result = $this->runTask(dryRun: false, subtitleCodecs: ['S_TEXT/ASS', 'S_TEXT/UTF8']);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue()->changed);
    }
    /** Whitespace around a requested track title does not enter the installed metadata. */
    public function testTrackTitleWhitespaceIsTrimmedBeforeInsertion(): void
    {
        $options = new TaskRunOptions();
        $options->initialize(['track_title' => '  Placeholder  ']);
        $layout = new ContainerLayout(ContainerFormat::Matroska, [
            new ContainerTrack(1, TrackKind::Subtitles, 'S_TEXT/UTF8', '2', 'eng', new TrackProperties(language: 'eng', default: true)),
        ]);
        $reader = self::createStub(ContainerLayoutReader::class);
        $reader->method('read')->willReturn(Result::successWithObject($layout));
        $inserter = $this->createMock(BlankForcedSubtitleInserter::class);
        $inserter->expects(self::once())->method('insert')->with(self::anything(), $layout, BlankSubtitleFormat::Srt, 'Placeholder', 'eng')->willReturn(Result::successWithString('/temp/held.mkv'));
        $installer = self::createStub(FileInstaller::class);
        $installer->method('planNewVersionPath')->willReturn(Result::success());
        $installer->method('installNewVersion')->willReturn(Result::success());
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(new RunOptions([]));
        $task = new AddBlankForcedSubtitleTracks($config, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class), $options, $reader, $inserter, $installer, new LanguageUtils(), new \App\Core\Utils\LanguageMatcher(new LanguageUtils()), \Tests\Support\Tasks\LiveFileQueryFactory::create());
        $result = $task->processItem(new TaskRunFile('/media/Episode.mkv'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue()->changed);
        self::assertTrue($result->getValue()->needsUpdate);
        self::assertSame([], $result->getValue()->outputs);
    }

    /** @return iterable<string, array{ContainerFormat, bool}> */
    public static function containersWithData(): iterable
    {
        yield 'mp4 data cannot be preserved' => [ContainerFormat::Mp4, true];
        yield 'matroska data stays supported' => [ContainerFormat::Matroska, false];
    }

    /** A data stream blocks an MP4 remux and does not block Matroska. */
    #[DataProvider('containersWithData')]
    public function testDataStreamAdmissionDependsOnTheContainer(ContainerFormat $container, bool $skipped): void
    {
        $layout = new ContainerLayout($container, [
            new ContainerTrack(1, TrackKind::Data, 'data', '1', 'und', new TrackProperties()),
            new ContainerTrack(2, TrackKind::Subtitles, 'S_TEXT/UTF8', '2', 'eng', new TrackProperties(language: 'eng', default: true)),
        ]);
        $reader = self::createStub(ContainerLayoutReader::class);
        $reader->method('read')->willReturn(Result::successWithObject($layout));
        $inserter = $this->createMock(BlankForcedSubtitleInserter::class);
        $inserter->expects(self::never())->method('insert');
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(\Tests\Support\RunOptionsFactory::with(['dry_run' => true]));
        $installer = self::createStub(FileInstaller::class);
        $installer->method('planNewVersionPath')->willReturn(Result::success());
        $task = new AddBlankForcedSubtitleTracks($config, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class), new TaskRunOptions(), $reader, $inserter, $installer, new LanguageUtils(), new \App\Core\Utils\LanguageMatcher(new LanguageUtils()), \Tests\Support\Tasks\LiveFileQueryFactory::create(['dry_run' => true]));
        $result = $task->processItem(new TaskRunFile('/media/Episode.' . ($container === ContainerFormat::Mp4 ? 'mp4' : 'mkv')));

        self::assertFalse($result->isFailure(), $result->getMessage());
        self::assertSame(!$skipped, $result->getValue()->wouldChange);
        if ($skipped) {
            self::assertTrue($result->getValue()->isSkipped());
        }
    }

    /** The run finds its files with the task's own query rather than opening every video. */
    public function testTheTaskFindsItsFilesWithItsOwnQuery(): void
    {
        self::assertSame(\App\Tasks\Batch\Models\SearchMode::QUERY, $this->queryTask([])->getDefaultSearchMode());
    }

    /**
     * Discovery keeps a live file under the folders with a default, unforced subtitle in the
     * Language, reads a blank flag as either value, and leaves out a file with a forced track.
     *
     * @param array<string, mixed> $options
     * @param list<string> $expected
     */
    #[DataProvider('queryCases')]
    public function testTheQueryKeepsTheFilesTheCheckCanChange(array $options, array $expected): void
    {
        self::assertSame($expected, self::searchQueryPaths($this->queryTask($options)->getSearchQuery(), self::QUERY_FIXTURE));
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> */
    public static function queryCases(): iterable
    {
        yield 'defaults' => [[], ['/library/Show/A.mkv', '/library/Show/E.mp4', '/library/Show/G.mkv']];
        yield 'a regional tag reads as its language' => [['language' => 'en-US'], ['/library/Show/A.mkv', '/library/Show/E.mp4', '/library/Show/G.mkv']];
        yield 'a three letter code' => [['language' => 'eng'], ['/library/Show/A.mkv', '/library/Show/E.mp4', '/library/Show/G.mkv']];
        yield 'forced tracks kept when not skipped' => [['skip_existing_forced' => false], ['/library/Show/A.mkv', '/library/Show/D.mkv', '/library/Show/E.mp4', '/library/Show/G.mkv']];
        yield 'another language' => [['language' => 'fr', 'skip_existing_forced' => false], ['/library/Show/F.mkv']];
    }

    /**
     * An option the task cannot use stops the run before any file is searched.
     *
     * @param array<string, string> $options
     */
    #[DataProvider('refusedOptions')]
    public function testAnUnusableOptionIsRefusedBeforeDiscovery(array $options, string $message): void
    {
        $result = $this->queryTask($options)->prepareDiscovery();

        self::assertSame([true, $message], [$result->isFailure(), $result->getMessage()]);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function refusedOptions(): iterable
    {
        yield 'format' => [['subtitle_format' => 'pgs'], NameMark::fromStars('*New Track Format* must be *Automatic*, SRT, ASS, SSA, or VTT.')];
        yield 'language' => [['language' => 'invalid'], NameMark::fromStars('*New Track Language* must be a recognized language code or name, such as en for English.')];
    }

    public function testUsableOptionsPassDiscovery(): void
    {
        self::assertTrue($this->queryTask(['subtitle_format' => 'auto', 'language' => 'eng'])->prepareDiscovery()->isSuccess());
    }

    /** @param array<string, mixed> $options */
    private function queryTask(array $options): AddBlankForcedSubtitleTracks
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(\Tests\Support\RunOptionsFactory::with(['directories' => ['/library/Show']]));
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);

        return new AddBlankForcedSubtitleTracks(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $taskOptions,
            self::createStub(ContainerLayoutReader::class),
            self::createStub(BlankForcedSubtitleInserter::class),
            self::createStub(FileInstaller::class),
            new LanguageUtils(),
            new \App\Core\Utils\LanguageMatcher(new LanguageUtils()),
            \Tests\Support\Tasks\LiveFileQueryFactory::create(['directories' => ['/library/Show']]),
        );
    }

    /** A file another run holds is read, and then neither muxed nor installed. */
    public function testAClaimedFileIsReadButLeftUnchanged(): void
    {
        $reader = $this->createMock(ContainerLayoutReader::class);
        $reader->expects(self::once())->method('read')->willReturn(Result::successWithObject(self::layoutWithSubtitle(default: true)));
        $inserter = $this->createMock(BlankForcedSubtitleInserter::class);
        $inserter->expects(self::never())->method('insert');
        $installer = $this->createMock(FileInstaller::class);
        $installer->method('planNewVersionPath')->willReturn(Result::success());
        $installer->expects(self::never())->method('installNewVersion');
        $task = $this->claimTask($reader, $inserter, $installer);
        $file = new TaskRunFile('/media/Episode.mkv');
        $this->denyMutation($task, $file);

        self::assertTrue($task->processItem($file)->isRuntimeFailure());
    }

    /** A file the task leaves as it is never asks for the claim, so another run's hold does not stop its skip. */
    public function testASkippedFileIsNeverClaimed(): void
    {
        $reader = self::createStub(ContainerLayoutReader::class);
        $reader->method('read')->willReturn(Result::successWithObject(self::layoutWithSubtitle(default: false)));
        $inserter = $this->createMock(BlankForcedSubtitleInserter::class);
        $inserter->expects(self::never())->method('insert');
        $installer = $this->createMock(FileInstaller::class);
        $installer->expects(self::never())->method('installNewVersion');
        $task = $this->claimTask($reader, $inserter, $installer);
        $file = new TaskRunFile('/media/Episode.mkv');
        $this->denyMutation($task, $file);
        $result = $task->processItem($file);

        self::assertFalse($result->isFailure(), $result->getMessage());
        self::assertTrue($result->getValue()->isSkipped());
    }

    private function claimTask(ContainerLayoutReader $reader, BlankForcedSubtitleInserter $inserter, FileInstaller $installer): AddBlankForcedSubtitleTracks
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(\Tests\Support\RunOptionsFactory::with([]));

        return new AddBlankForcedSubtitleTracks($config, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class), new TaskRunOptions(), $reader, $inserter, $installer, new LanguageUtils(), new \App\Core\Utils\LanguageMatcher(new LanguageUtils()), \Tests\Support\Tasks\LiveFileQueryFactory::create([]));
    }

    private static function layoutWithSubtitle(bool $default): ContainerLayout
    {
        return new ContainerLayout(ContainerFormat::Matroska, [
            new ContainerTrack(0, TrackKind::Video, 'video', '1', 'und', new TrackProperties()),
            new ContainerTrack(1, TrackKind::Subtitles, 'S_TEXT/UTF8', '2', 'eng', new TrackProperties(language: 'eng', default: $default, forced: false)),
        ]);
    }


    /** @return iterable<string, array{string, string, bool, bool, bool, bool}> */
    public static function reportPaths(): iterable
    {
        yield 'changed' => ['changed', 'Added a blank forced SRT subtitle track in English', true, false, false, false];
        yield 'dry' => ['dry', 'Would add a blank forced SRT subtitle track in English', false, true, false, false];
        yield 'forced' => ['forced', 'The video already has a forced subtitle track', false, false, false, true];
        yield 'no default' => ['no-default', 'The video has no default subtitle in English', false, false, false, true];
        yield 'data' => ['data', 'The video has a data stream that cannot be preserved by this remux', false, false, false, true];
        yield 'unsupported' => ['unsupported', 'Supported video containers are MKV, MP4, and M4V. MOV remuxing cannot preserve the forced flag', false, false, false, true];
        yield 'format' => ['format', NameMark::fromStars('*New Track Format* must be *Automatic*, SRT, ASS, SSA, or VTT.'), false, false, true, false];
        yield 'language' => ['language', NameMark::fromStars('*New Track Language* must be a recognized language code or name, such as en for English.'), false, false, true, false];
        yield 'read' => ['read', 'Could not read the tracks', false, false, true, false];
        yield 'mux' => ['mux', 'Could not add the track', false, false, true, false];
        yield 'install' => ['install', 'Could not install the edited file', false, false, true, false];
    }

    #[DataProvider('reportPaths')]
    public function testEachResultCarriesItsReport(string $path, string $summary, bool $changed, bool $dry, bool $failure, bool $skipped): void
    {
        $extension = $path === 'data' ? 'mp4' : ($path === 'unsupported' ? 'mov' : 'mkv');
        $options = new TaskRunOptions();
        $options->initialize(['subtitle_format' => $path === 'format' ? 'pgs' : 'srt', 'language' => $path === 'language' ? 'invalid' : 'en']);
        $tracks = [new ContainerTrack(1, TrackKind::Subtitles, 'S_TEXT/UTF8', '2', 'eng', new TrackProperties(language: 'eng', default: $path !== 'no-default', forced: $path === 'forced'))];
        if ($path === 'data') {
            array_unshift($tracks, new ContainerTrack(0, TrackKind::Data, 'data', '1', 'und', new TrackProperties()));
        }
        $layout = new ContainerLayout(ContainerFormat::fromExtension($extension) ?? ContainerFormat::Matroska, $tracks);
        $reader = self::createStub(ContainerLayoutReader::class);
        $reader->method('read')->willReturn($path === 'read' ? Result::commandFailure('/private/input tool detail') : Result::successWithObject($layout));
        $inserter = self::createStub(BlankForcedSubtitleInserter::class);
        $inserter->method('insert')->willReturn($path === 'mux' ? Result::commandFailure('/private/input tool detail') : Result::successWithString('/private/output.mkv'));
        $installer = self::createStub(FileInstaller::class);
        $installer->method('planNewVersionPath')->willReturn(Result::success());
        $installer->method('installNewVersion')->willReturn($path === 'install' ? Result::fileSystemFailure('/private/input tool detail') : Result::success());
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(\Tests\Support\RunOptionsFactory::with(['dry_run' => $dry]));
        $task = new AddBlankForcedSubtitleTracks($config, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class), $options, $reader, $inserter, $installer, new LanguageUtils(), new \App\Core\Utils\LanguageMatcher(new LanguageUtils()), \Tests\Support\Tasks\LiveFileQueryFactory::create(['dry_run' => $dry]));
        $result = $task->processItem(new TaskRunFile('/private/input.' . $extension));
        $detailsExpected = in_array($path, ['read', 'mux', 'install'], true);
        $tags = [];

        if ($failure) {
            self::assertTrue($result->isFailure());
            $report = FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertStringNotContainsString('/private/', $report->summary);
            self::assertStringNotContainsString('tool detail', $report->summary);
            if ($detailsExpected) {
                self::assertStringContainsString('tool detail', $report->details[0]->text);
            }
            return;
        }
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame($skipped ? ItemResolution::Skipped : ItemResolution::Evaluated, $outcome->resolution);
        self::assertSame($changed, $outcome->changed);
        self::assertSame($dry, $outcome->wouldChange);
        self::assertFalse($outcome->matched);
        self::assertNotNull($outcome->report);
        self::assertSame($summary, $outcome->report->summary);
        $actual = [];
        foreach ($outcome->report->details as $detail) {
            if ($detail->kind === 'tags') {
                $actual[] = [$detail->label, $detail->tone];
                self::assertNotEmpty($detail->items);
            }
        }
        self::assertSame($tags, $actual);
    }

}

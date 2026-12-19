<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagChecker;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageVocabulary;
use App\MediaProcessing\Subtitles\Analysis\Language\SubtitleTextStripper;
use App\MediaProcessing\Subtitles\Analysis\Language\TextLanguageDetector;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\MediaProcessing\Subtitles\Naming\SubtitleFileNamer;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Subtitles\SetLanguagesOfUndeterminedSubtitleFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Subtitles\CueListLoaderFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Set Languages of Undetermined Subtitle Files renames a subtitle file whose name carries no
 * language with the language its text reads as, and leaves every file it is not sure of as it is,
 * listed with the reason. The detector, the parser, and the namer are the real ones, and the files
 * are real files in a temporary folder.
 */
final class SetLanguagesOfUndeterminedSubtitleFilesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string ENGLISH_FIXTURE = __DIR__ . '/../../../../Fixtures/LanguageDetection/The Harbor House (2020).en.srt';
    private const string SPANISH_FIXTURE = __DIR__ . '/../../../../Fixtures/LanguageDetection/La Casa del Puerto (2020).fr.srt';
    private const string SHORT_TEXT = "1\n00:00:01,000 --> 00:00:02,000\nHello there.\n";

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('undetermined-subtitle-files');
    }

    public function testAFileWhoseNameNamesNoLanguageTakesTheLanguageItsTextReadsAs(): void
    {
        $source = $this->subtitle('Show - S01E04.srt', self::english());

        $outcome = self::outcome($this->task()->processItem(new TaskRunFile($source)));

        self::assertTrue($outcome->changed);
        self::assertFileDoesNotExist($source);
        self::assertFileExists($this->dir . '/Show - S01E04.en.srt');
        self::assertSame('Renamed to Show - S01E04.en.srt', $outcome->report?->summary);
        self::assertSame(['The text reads as English.'], self::lines($outcome));
    }

    /** The language goes after the name and before the tags, as Edit Subtitles names a file. */
    public function testTheLanguageGoesBeforeTheTagsTheNameCarries(): void
    {
        $source = $this->subtitle('Show - S01E04.forced.srt', self::spanish());

        self::outcome($this->task()->processItem(new TaskRunFile($source)));

        self::assertFileExists($this->dir . '/Show - S01E04.es.forced.srt');
    }

    public function testAFileWhoseNameNamesALanguageKeepsIt(): void
    {
        $source = $this->subtitle('Show - S01E04.fr.srt', self::english());

        $outcome = self::outcome($this->task()->processItem(new TaskRunFile($source)));

        self::assertTrue($outcome->isSkipped());
        self::assertSame('The file name already names a language', $outcome->report?->summary);
        self::assertFileExists($source);
    }

    /** A language Tabularr is not sure of is never written: the file keeps its name and its row says why. */
    public function testATextTooShortToTellIsListedForAPersonAndKeepsItsName(): void
    {
        $source = $this->subtitle('Show - S01E05.srt', self::SHORT_TEXT);

        $outcome = self::outcome($this->task()->processItem(new TaskRunFile($source)));

        self::assertTrue($outcome->isSkipped());
        self::assertSame('Tabularr is not sure which language the text is in, because there is too little text to tell', $outcome->report?->summary);
        self::assertContains('To choose its language, select the file and open ' . NameMark::of('Edit Subtitles') . '.', self::lines($outcome));
        self::assertFileExists($source);
        self::assertSame(['Show - S01E05.srt'], self::names($this->dir));
    }

    public function testALanguageOutsideLanguagesToSetKeepsTheName(): void
    {
        $source = $this->subtitle('Show - S01E04.srt', self::spanish());

        $outcome = self::outcome($this->task(['languages' => ['en']])->processItem(new TaskRunFile($source)));

        self::assertTrue($outcome->isSkipped());
        self::assertSame(NameMark::fromStars('The text reads as Spanish, which is not in *Languages to Set*'), $outcome->report?->summary);
        self::assertFileExists($source);
    }

    public function testANameAnotherFileHoldsLeavesBothFilesAsTheyAre(): void
    {
        $source = $this->subtitle('Show - S01E04.srt', self::english());
        $other = $this->subtitle('Show - S01E04.en.srt', 'the other file');

        $outcome = self::outcome($this->task()->processItem(new TaskRunFile($source)));

        self::assertTrue($outcome->isSkipped());
        self::assertSame('A file named Show - S01E04.en.srt exists', $outcome->report?->summary);
        self::assertFileExists($source);
        self::assertSame('the other file', file_get_contents($other));
    }

    public function testADryRunSaysWhatItWouldRenameAndRenamesNothing(): void
    {
        $source = $this->subtitle('Show - S01E04.srt', self::english());

        $outcome = self::outcome($this->task(dryRun: true)->processItem(new TaskRunFile($source)));

        self::assertTrue($outcome->wouldChange);
        self::assertSame('Would rename to Show - S01E04.en.srt', $outcome->report?->summary);
        self::assertSame(['Show - S01E04.srt'], self::names($this->dir));
    }

    /** The media servers hear of the run's renames once, after the run, and a later run starts with none. */
    public function testTheRunTellsTheConnectionsOfItsRenamesOnce(): void
    {
        $source = $this->subtitle('Show - S01E04.srt', self::english());
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('afterMoveOrRename')->with(
            [['kind' => 'file', 'oldPath' => $source, 'newPath' => $this->dir . '/Show - S01E04.en.srt']],
            true,
        );
        $task = $this->task(runOptions: ['ask_connections_to_rescan' => true], broadcaster: $broadcaster);

        $task->beforeRun([$source]);
        self::outcome($task->processItem(new TaskRunFile($source)));
        $task->afterRun();
        $task->beforeRun([]);
        $task->afterRun();
    }

    /**
     * @param array<string, mixed> $options the task's own options
     * @param array<string, mixed> $runOptions the run options every task has
     */
    private function task(array $options = [], bool $dryRun = false, ?LibraryChangeBroadcaster $broadcaster = null, array $runOptions = []): SetLanguagesOfUndeterminedSubtitleFiles
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with($runOptions + ['dry_run' => $dryRun]));
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);
        $languageUtils = new LanguageUtils();
        $parser = new SubtitleNameParser($languageUtils);
        $logger = self::createStub(LoggerInterface::class);

        return new SetLanguagesOfUndeterminedSubtitleFiles(
            $config,
            $logger,
            new ResultHandler(FileTransferFactory::silentLogger()),
            CueListLoaderFactory::real(),
            new LanguageTagChecker(new TextLanguageDetector(new SubtitleTextStripper(), new LanguageVocabulary()), $languageUtils),
            $parser,
            new SubtitleFileNamer($parser),
            FileTransferFactory::sameDevice(),
            FixedLongNameConfig::policy(),
            $broadcaster ?? self::createStub(LibraryChangeBroadcaster::class),
            $languageUtils,
            new LanguageMatcher($languageUtils),
            $taskOptions,
        );
    }

    private function subtitle(string $name, string $text): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, $text);

        return $path;
    }

    private static function english(): string
    {
        return (string) file_get_contents(self::ENGLISH_FIXTURE);
    }

    private static function spanish(): string
    {
        return (string) file_get_contents(self::SPANISH_FIXTURE);
    }

    /** @param Result<mixed> $result */
    private static function outcome(Result $result): ProcessOutcome
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        return $outcome;
    }

    /** @return list<string> The text lines below the result's summary. */
    private static function lines(ProcessOutcome $outcome): array
    {
        return array_values(array_map(
            static fn(FileReportDetail $detail): string => $detail->text,
            array_filter($outcome->report->details ?? [], static fn(FileReportDetail $detail): bool => $detail->kind === FileReportDetail::TEXT),
        ));
    }

    /** @return list<string> */
    private static function names(string $dir): array
    {
        $names = array_values(array_diff((array) scandir($dir), ['.', '..']));
        sort($names);

        return array_map('strval', $names);
    }
}

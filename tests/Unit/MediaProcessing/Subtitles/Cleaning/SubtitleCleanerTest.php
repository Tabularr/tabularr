<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cleaning;

use App\Config\Config;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LogRecord;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SubtitleLanguageFromName;
use App\MediaProcessing\Subtitles\Cleaning\CleanFailure;
use App\MediaProcessing\Subtitles\Cleaning\CueTextCorrector;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleAdDetector;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaner;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleRegexCleaner;
use App\MediaProcessing\Subtitles\Formatting\SubtitleFormatter;
use App\MediaProcessing\Subtitles\Parsing\SubtitleFileReader;
use App\MediaProcessing\Subtitles\Parsing\SubtitleParser;
use App\MediaProcessing\Subtitles\SubtitleChangeReason;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleCleanerLineData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Logging\CollectingLogSink;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Subtitles\SubtitleCleanerFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * What the cleaner decides, and what it tells the user about the decision.
 *
 * A reported run failed both halves: the dry run said "Dry-run! Subtitle will be cleaned."
 * for every track without naming the track or the reason, and it said it for tracks whose
 * only difference was CRLF line endings. A real run would have extracted, rewritten and
 * re-muxed nearly every file in the library for that.
 */
final class SubtitleCleanerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private CollectingLogSink $sink;

    public function testNormalizationAloneIsNotCleaning(): void
    {
        $file = $this->subtitleFile('.Show S01E01_track4_[eng].srt');
        $file->markModified(SubtitleChangeReason::LineEndingsNormalized);
        $file->markModified(SubtitleChangeReason::ByteOrderMarkRemoved);

        $result = $this->cleaner(dryRun: true)->cleanSubtitle($file);

        self::assertTrue($result->isNoOp());
        self::assertFalse($result->isDryRunNoOp(), 'nothing would change, so nothing is booked as would-change');
        self::assertStringContainsString('already clean', $result->getMessage());
        self::assertSame([], $this->infoLines(), 'a subtitle that needs nothing stays silent at info');
    }

    /** A backup callback runs only when a real write is needed. */
    public function testBackupRunsBeforeARealWriteAndNotForANoOp(): void
    {
        $clean = $this->subtitleFile('Clean.en.srt');
        $callbackCount = 0;
        $backup = static function () use (&$callbackCount): Result {
            $callbackCount++;

            return Result::success();
        };

        self::assertTrue($this->cleaner(dryRun: false)->cleanSubtitle($clean, null, $backup)->isNoOp());
        self::assertSame(0, $callbackCount);

        $changed = $this->subtitleFile('Changed.en.srt');
        $changed->markModified(SubtitleChangeReason::CueTextCorrected);
        $original = file_get_contents($changed->getRealPath());
        $backup = static function () use (&$callbackCount, $changed, $original): Result {
            $callbackCount++;
            self::assertSame($original, file_get_contents($changed->getRealPath()));

            return Result::success();
        };

        self::assertTrue($this->cleaner(dryRun: false)->cleanSubtitle($changed, null, $backup)->isSuccess());
        self::assertSame(1, $callbackCount);
        self::assertSame('cleaned contents', file_get_contents($changed->getRealPath()));
    }

    /** A failed backup stops the write and leaves the original bytes in place. */
    public function testFailedBackupPreventsTheRewrite(): void
    {
        $file = $this->subtitleFile('Changed.en.srt');
        $file->markModified(SubtitleChangeReason::CueTextCorrected);
        $original = file_get_contents($file->getRealPath());

        $result = $this->cleaner(dryRun: false)->cleanSubtitle(
            $file,
            null,
            static fn(): Result => Result::fileSystemFailure('Backup failed.'),
        );

        self::assertTrue($result->isFailure());
        self::assertSame($original, file_get_contents($file->getRealPath()));
    }

    /**
     * An encoding conversion is cleaning, and the file is written. It fires only on a
     * sidecar, because a Matroska text track is UTF-8 by specification, and leaving one
     * in Windows-1252 leaves its accented characters as mojibake in a player.
     */
    public function testAnEncodingConversionAloneIsCleanedAndWritten(): void
    {
        $file = $this->subtitleFile('Show S01E01.en.srt');
        $file->markModified(SubtitleChangeReason::EncodingConverted);

        $result = $this->cleaner(dryRun: false)->cleanSubtitle($file);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertContains(
            $file->getBaseName() . ': changed: encoding converted to UTF-8',
            $this->infoLines(),
        );
        self::assertSame('cleaned contents', file_get_contents($file->getRealPath()));
    }

    public function testADryRunNamesTheTrackAndTheReason(): void
    {
        $file = $this->subtitleFile('.Show S01E01_track4_[eng].srt');
        $file->markModified(SubtitleChangeReason::LineEndingsNormalized);
        $file->markModified(SubtitleChangeReason::CueTextCorrected);

        $result = $this->cleaner(dryRun: true)->cleanSubtitle($file);

        self::assertTrue($result->isNoOp());
        self::assertTrue($result->isDryRunNoOp());
        self::assertSame(
            'Dry run: would clean (line endings normalized, cue text corrected).',
            $result->getMessage(),
        );
        self::assertContains(
            'Track 4 [eng] srt: would change: line endings normalized, cue text corrected',
            $this->infoLines(),
        );
    }

    /** Removed ad blocks are the other half of the summary, and they are counted. */
    public function testARealRunSaysWhatItChanged(): void
    {
        $file = $this->subtitleFile('.Show S01E01_track4_[eng].srt');
        $file->getCleanerData()->addPurgeBlock(new SubtitleLine(new SubtitleCleanerLineData()));

        $result = $this->cleaner(dryRun: false)->cleanSubtitle($file);

        self::assertTrue($result->isSuccess());
        self::assertContains('Track 4 [eng] srt: changed: 1 block removed', $this->infoLines());
        self::assertSame('cleaned contents', file_get_contents($file->getRealPath()));
    }

    /** A standalone subtitle carries no track number, so the label is its own name. */
    public function testAStandaloneSubtitleIsNamedByItsFile(): void
    {
        $file = $this->subtitleFile('Show S01E01.en.srt');
        $file->markModified(SubtitleChangeReason::CuesReordered);

        self::assertTrue($this->cleaner(dryRun: true)->cleanSubtitle($file)->isDryRunNoOp());
        self::assertContains(
            $file->getBaseName() . ': would change: cues re-ordered by start time',
            $this->infoLines(),
        );
    }

    /** An empty file is refused before anything else, as it always was. */
    public function testAnEmptyFileIsRefused(): void
    {
        $path = $this->makeTempFile('x', 'tiny.srt');

        $result = $this->cleaner(dryRun: true)->cleanSubtitle(new SubtitleFile($path, new SubtitleCleanerFileData()));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Empty subtitle file', $result->getMessage());
    }

    /** A subtitle tagged with another language is skipped by default. */
    public function testAForeignSubtitleIsSkipped(): void
    {
        $file = $this->subtitleFile('Show S01E01.hr.srt');
        $file->markModified(SubtitleChangeReason::EncodingConverted);

        $result = $this->cleaner(dryRun: false)->cleanSubtitle($file);

        self::assertTrue($result->isNoOp());
        self::assertSame(
            NameMark::fromStars('Show S01E01.hr.srt: skipped, this subtitle is Croatian and its language is outside *Subtitle Languages to Clean*.'),
            $result->getMessage(),
        );
        self::assertSame(
            "1\n00:00:01,000 --> 00:00:02,000\nhello\n",
            file_get_contents($file->getRealPath()),
            'a skipped subtitle is not rewritten',
        );
    }

    /** A subtitle whose name claims Middle English is named so when a list without enm skips it. */
    public function testAMiddleEnglishSubtitleOutsideTheListIsNamedMiddleEnglish(): void
    {
        $file = $this->subtitleFile('Show S01E01.enm.srt');

        $result = $this->cleaner(dryRun: false)->cleanSubtitle($file, new SubtitleCleaningOptions(languages: ['en', 'und']));

        self::assertTrue($result->isNoOp());
        self::assertSame(
            NameMark::fromStars('Show S01E01.enm.srt: skipped, this subtitle is Middle English and its language is outside *Subtitle Languages to Clean*.'),
            $result->getMessage(),
        );
    }

    /** An extracted track carries its language in the temp name, and is judged by it. */
    public function testAForeignExtractedTrackIsSkipped(): void
    {
        $file = $this->subtitleFile('.Show S01E01_track5_[spa].srt');
        $file->markModified(SubtitleChangeReason::EncodingConverted);

        $result = $this->cleaner(dryRun: false)->cleanSubtitle($file);

        self::assertTrue($result->isNoOp());
        self::assertStringContainsString('this subtitle is Spanish', $result->getMessage());
    }

    /**
     * A name that claims no language is cleaned. Most sidecars in a library carry no
     * language tag, and skipping them would turn the task off for most libraries.
     */
    public function testASubtitleWithNoLanguageInItsNameIsCleaned(): void
    {
        $file = $this->subtitleFile('Show S01E01.srt');
        $file->markModified(SubtitleChangeReason::EncodingConverted);

        $result = $this->cleaner(dryRun: false)->cleanSubtitle($file);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('cleaned contents', file_get_contents($file->getRealPath()));
    }

    /** The gate is an option, for a user who curates the profile for their own library. */
    public function testTurningTheGateOffCleansAForeignSubtitle(): void
    {
        $file = $this->subtitleFile('Show S01E01.hr.srt');
        $file->markModified(SubtitleChangeReason::EncodingConverted);

        $result = $this->cleaner(dryRun: false)
            ->cleanSubtitle($file, new SubtitleCleaningOptions(languages: []));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('cleaned contents', file_get_contents($file->getRealPath()));
    }

    /** @param list<string>|string $languages */
    #[DataProvider('cleaningLanguages')]
    public function testLanguageSelectionControlsARealClean(string $name, array|string $languages, bool $cleaned): void
    {
        $file = $this->subtitleFile($name);
        $original = file_get_contents($file->getRealPath());
        $file->markModified(SubtitleChangeReason::EncodingConverted);

        $result = $this->cleaner(dryRun: false)->cleanSubtitle(
            $file,
            SubtitleCleaningOptions::fromValues(['cleaning_languages' => $languages]),
        );

        self::assertSame($cleaned, $result->isSuccess(), $result->getMessage());
        self::assertSame($cleaned ? 'cleaned contents' : $original, file_get_contents($file->getRealPath()));
    }

    /** @return iterable<string, array{string, list<string>|string, bool}> */
    public static function cleaningLanguages(): iterable
    {
        yield 'selected French alias' => ['Show.fr.srt', 'fra', true];
        yield 'excluded French' => ['Show.fr.srt', ['en', 'und'], false];
        yield 'blank allows French' => ['Show.fr.srt', '', true];
        yield 'untagged selected' => ['Show.srt', ['und'], true];
        yield 'untagged excluded' => ['Show.srt', ['en'], false];
        yield 'embedded Spanish alias' => ['Show_track4_[spa].srt', ['es'], true];
        yield 'embedded und excluded' => ['Show_track4_[und].srt', ['es'], false];
    }

    #[DataProvider('emptyFileBytes')]
    public function testEmptyAndBomOnlyFilesFailWithoutWriting(string $bytes): void
    {
        $path = $this->makeTempFile($bytes, 'Empty.en.srt');
        $file = new SubtitleFile($path, new SubtitleCleanerFileData());

        $result = $this->realCleaner()->cleanSubtitle($file);

        self::assertSame([true, $bytes], [$result->isSubtype(ResultSubtype::InvalidArgumentFailure), file_get_contents($path)]);
    }

    /** @return iterable<string, array{string}> */
    public static function emptyFileBytes(): iterable
    {
        yield 'empty' => [''];
        yield 'BOM only' => ["\xEF\xBB\xBF"];
        yield 'CRLF only' => ["\r\n"];
    }

    public function testBomAndCrlfNormalizationLeavesTheSourceBytesAlone(): void
    {
        $bytes = "\xEF\xBB\xBF1\r\n00:00:01,000 --> 00:00:03,000\r\n<i>Cafe\u{0301} noir.</i>\r\n\r\n";
        $path = $this->makeTempFile($bytes, 'Episode.en.srt');

        $result = $this->realCleaner()->cleanSubtitle(new SubtitleFile($path, new SubtitleCleanerFileData()));

        self::assertSame([true, $bytes], [$result->isNoOp(), file_get_contents($path)]);
    }

    public function testAutomaticAdRemovalCannotDeleteEveryCueOrStartABackup(): void
    {
        $bytes = "1\n00:00:01,000 --> 00:00:03,000\nwww.opensubtitles.org\n\n"
            . "2\n00:00:05,000 --> 00:00:07,000\nwww.opensubtitles.org\n\n";
        $path = $this->makeTempFile($bytes, 'Ads.en.srt');
        $backups = 0;

        $result = $this->realCleaner()->cleanSubtitle(
            new SubtitleFile($path, new SubtitleCleanerFileData()),
            beforeWrite: static function () use (&$backups): Result {
                $backups++;
                return Result::success();
            },
        );

        self::assertSame([true, $bytes, 0], [$result->isSubtype(ResultSubtype::CommandFailure), file_get_contents($path), $backups]);
        self::assertSame(CleanFailure::EveryCueIsAnAd, $result->getFailureReason(), 'A caller keeps such a track by this reason.');
        self::assertSame(LogLevel::Warning, $result->getLogLevel());
    }

    /**
     * Two closing credits from a real subtitle name captioning companies that put formal credits in
     * real subtitles, so Keep Company Credits keeps them at the options Clean Subtitle Files runs
     * with by default, while the ad beside them goes.
     */
    public function testTheCaptioningCompaniesTheKeepListNamesStayWithTheDefaultOptions(): void
    {
        $bytes = "1\n00:00:55,000 --> 00:00:58,000\nWe should go before the rain starts.\n\n"
            . "2\n00:01:00,017 --> 00:01:03,000\nClosed Captions provided by\nScripps Networks, LLC.\n\n"
            . "3\n00:01:03,087 --> 00:01:06,000\nCaptioned by\nClosed Captioning Services, Inc.\n\n"
            . "4\n00:01:08,000 --> 00:01:10,000\nDownload more subtitles at www.example-subs.com\n\n";
        $path = $this->makeTempFile($bytes, 'Episode.en.srt');

        $result = $this->realCleaner()->cleanSubtitle(new SubtitleFile($path, new SubtitleCleanerFileData()), new SubtitleCleaningOptions());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $cleaned = (string) file_get_contents($path);
        self::assertStringContainsString("00:01:00,017 --> 00:01:03,000\nClosed Captions provided by\nScripps Networks, LLC.", str_replace("\r\n", "\n", $cleaned));
        self::assertStringContainsString("00:01:03,087 --> 00:01:06,000\nCaptioned by\nClosed Captioning Services, Inc.", str_replace("\r\n", "\n", $cleaned));
        self::assertStringNotContainsString('example-subs', $cleaned, 'the ad beside the credits still goes, so the file was cleaned');
    }

    /** Builds the cleaner with the real parser, detector and formatter. */
    private function realCleaner(): SubtitleCleaner
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        [, $cleaner] = SubtitleCleanerFactory::pipeline($config, self::createStub(DisplayUtils::class));

        return $cleaner;
    }

    /**
     * A cleaner wired with doubles for everything it delegates to: the decision and the
     * reporting under test are its own.
     */
    private function cleaner(bool $dryRun, ?SubtitleParser $parser = null): SubtitleCleaner
    {
        $this->sink = new CollectingLogSink();

        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        $config->method('getStringSetting')->willReturnArgument(1);

        $formatter = self::createStub(SubtitleFormatter::class);
        $formatter->method('formatToTarget')->willReturnCallback(
            static function (SubtitleFile $file): Result {
                $file->setContents('cleaned contents');

                return Result::success();
            },
        );

        $regexCleaner = self::createStub(SubtitleRegexCleaner::class);
        $regexCleaner->method('runRegexCleaner')->willReturn(Result::success());

        return new SubtitleCleaner(
            $config,
            RunOptionsFactory::with(['dry_run' => $dryRun, 'formatting' => false]),
            $this->logger($config),
            self::createStub(ResultHandler::class),
            $parser ?? self::createStub(SubtitleParser::class),
            $formatter,
            $regexCleaner,
            self::createStub(SubtitleAdDetector::class),
            self::createStub(DisplayUtils::class),
            self::createStub(SubtitleFileReader::class),
            new SubtitleLanguageFromName(new LanguageUtils(), new LanguageMatcher(new LanguageUtils())),
            new CueTextCorrector($this->logger($config)),
            FileTransferFactory::sameDevice(),
        );
    }

    private function logger(Config $config): Logger
    {
        return new Logger(
            LogThreshold::Silent,
            LogThreshold::Debug,
            new LogClock($config),
            'test',
            0,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [$this->sink],
            new TaskLogCapture(),
        );
    }

    /**
     * A subtitle with one cue already parsed, so the cleaner skips the reader and the
     * parser and reaches its decision.
     */
    private function subtitleFile(string $name): SubtitleFile
    {
        $path = $this->makeTempFile("1\n00:00:01,000 --> 00:00:02,000\nhello\n", $name);

        $file = new SubtitleFile($path, new SubtitleCleanerFileData());
        $file->setLines([new SubtitleLine(new SubtitleCleanerLineData())]);

        return $file;
    }

    /**
     * The info lines the run emitted, which is what the user reads.
     *
     * @return list<string>
     */
    private function infoLines(): array
    {
        $info = array_filter(
            $this->sink->records,
            static fn(LogRecord $record): bool => $record->level === LogLevel::Info,
        );

        return array_values(array_map(static fn(LogRecord $record): string => $record->message, $info));
    }

    private function makeTempFile(string $contents, string $name): string
    {
        $path = $this->createTemporaryDirectory('subclean') . '/' . $name;
        file_put_contents($path, $contents);
        return $path;
    }
}

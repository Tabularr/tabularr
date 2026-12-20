<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\TaskLogCapture;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Core\Utils\StringUtils;
use App\Library\Rename\SidecarFiles;
use App\MediaManager\FileRecords\RenamedFilePlace;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\Models\LongNamesTaskOption;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Logging\BatchLogPresenter;
use App\Tasks\User\Rename\SpecialCharacterOptions;
use App\Tasks\User\Rename\StripSpecialCharacters;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\MediaManager\ChecksKeptFileRecords;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * StripSpecialCharacters renames a file to the version StringUtils::stripSpecialCharacters()
 * produces. The transform under test is that one call and the branches around it: a name that
 * is already clean (or strips to nothing) is a real no-op, a dirty name in a dry run only
 * reports the rename, and a dirty name in a live run actually moves the file.
 *
 * The report tests run the real StringUtils, because the characters it replaced come back
 * through a by-reference argument that a mock cannot fill.
 */
final class StripSpecialCharactersTest extends TestCase
{
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;
    use ChecksKeptFileRecords;

    use CreatesTemporaryDirectories;

    private string $tmp = '';

    /** A name with no special characters comes back unchanged: a genuine no-op, not a dry-run one. */
    public function testAlreadyCleanNameIsRealNoOp(): void
    {
        $path = '/library/Movies/Clean Title (2020).mkv';
        $result = $this->task($this->stringUtils($path, $path), false)
            ->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess() && $result->getValue() instanceof ProcessOutcome && $result->getValue()->isEvaluated() && !$result->getValue()->hasEffect());
        self::assertFalse($result->isDryRunNoOp(), 'a clean file must be an actual no-op, never a dry-run no-op');
    }

    /** Stripping down to only whitespace is treated as nothing to do. Also a real no-op. */
    public function testStrippingToBlankIsRealNoOp(): void
    {
        $path = '/library/Movies/★★★.mkv';
        $result = $this->task($this->stringUtils($path, '   '), false)
            ->processItem(new TaskRunFile($path));

        self::assertTrue($result->isSuccess() && $result->getValue() instanceof ProcessOutcome && $result->getValue()->isEvaluated() && !$result->getValue()->hasEffect());
        self::assertFalse($result->isDryRunNoOp());
    }

    /**
     * A dry run over a dirty name reports each replaced character once, with its code point
     * on hover, and the name a real run would give the file.
     */
    public function testDirtyNameInDryRunReportsTheReplacedCharacters(): void
    {
        $dirty = '/library/Movies/Título ★★ Special.mkv';
        $result = $this->task(new StringUtils(self::createStub(LoggerInterface::class)), true)
            ->processItem(new TaskRunFile($dirty));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->wouldChange);
        self::assertFalse($outcome->changed);
        $report = $outcome->report;
        self::assertInstanceOf(FileReport::class, $report);
        self::assertSame('Would replace 3 special characters', $report->summary);
        self::assertCount(2, $report->details);
        self::assertSame(FileReportDetail::TAGS, $report->details[0]->kind);
        self::assertSame('Would replace', $report->details[0]->label);
        self::assertSame(
            [['text' => 'í', 'title' => 'U+00ED'], ['text' => '★', 'title' => 'U+2605']],
            $report->details[0]->items,
        );
        self::assertSame('New name', $report->details[1]->label);
        self::assertSame('Titulo __ Special.mkv', $report->details[1]->items[0]['text']);
    }

    /**
     * A dry run names each sidecar a real run renames with the video, under Sidecars with its
     * new name and its old name on hover, and moves nothing. The real run's report names the
     * same files, which its File History records as moved with the video.
     */
    public function testADryRunNamesTheSidecarsTheRealRunRenames(): void
    {
        $this->tmp = $this->createTemporaryDirectory('strip-sidecars');
        $dirty = $this->tmp . DIRECTORY_SEPARATOR . 'Café♥.mkv';
        foreach (['Café♥.mkv', 'Café♥.en.srt', 'Café♥.nfo', 'Café♥-poster.jpg'] as $name) {
            file_put_contents($this->tmp . DIRECTORY_SEPARATOR . $name, $name);
        }

        $dry = $this->task(new StringUtils(self::createStub(LoggerInterface::class)), true)->processItem(new TaskRunFile($dirty));

        self::assertTrue($dry->isSuccess(), $dry->getMessage());
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'Café♥.en.srt');
        $dryTags = $this->sidecarTags($dry->getValue());
        self::assertCount(3, $dryTags);
        foreach ($dryTags as $tag) {
            self::assertIsString($tag['title']);
            self::assertIsString($tag['text']);
            self::assertStringStartsWith('From Café♥', $tag['title']);
            self::assertStringNotContainsString('♥', $tag['text']);
        }

        $real = $this->task(new StringUtils(self::createStub(LoggerInterface::class)), false)->processItem(new TaskRunFile($dirty));

        self::assertTrue($real->isSuccess(), $real->getMessage());
        $moved = array_values(array_filter($real->getValue()->outputs, static fn($output): bool => $output->kind === OutputKind::MoveAuxiliary));
        self::assertEqualsCanonicalizing(array_column($dryTags, 'text'), array_map(static fn($output): string => basename($output->path), $moved));
        self::assertEqualsCanonicalizing($dryTags, $this->sidecarTags($real->getValue()));
    }

    /**
     * A video whose name needs no change still cleans the own ending of each of its sidecars,
     * which follows the video's name, because the run lists no sidecar as a file of its own.
     * A dry run names the sidecar it would rename and renames nothing, and a sidecar whose
     * ending is clean keeps its name.
     */
    public function testAVideoWithACleanNameCleansItsSidecarsOwnEndings(): void
    {
        $this->tmp = $this->createTemporaryDirectory('strip-sidecar-endings');
        $video = $this->tmp . DIRECTORY_SEPARATOR . 'Movie (2020).mkv';
        foreach (['Movie (2020).mkv', 'Movie (2020).en♥.srt', 'Movie (2020).nfo'] as $name) {
            file_put_contents($this->tmp . DIRECTORY_SEPARATOR . $name, $name);
        }

        $dry = $this->task(new StringUtils(self::createStub(LoggerInterface::class)), true)->processItem(new TaskRunFile($video));

        self::assertTrue($dry->isSuccess(), $dry->getMessage());
        self::assertInstanceOf(ProcessOutcome::class, $dry->getValue());
        self::assertTrue($dry->getValue()->wouldChange);
        self::assertSame('Would replace special characters in the name of 1 sidecar', $dry->getValue()->report?->summary);
        self::assertSame([['text' => 'Movie (2020).en_.srt', 'title' => 'From Movie (2020).en♥.srt']], $this->sidecarTags($dry->getValue()));
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'Movie (2020).en♥.srt');

        $real = $this->task(new StringUtils(self::createStub(LoggerInterface::class)), false)->processItem(new TaskRunFile($video));

        self::assertTrue($real->isSuccess(), $real->getMessage());
        $outcome = $real->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertSame('Replaced special characters in the name of 1 sidecar', $outcome->report?->summary);
        self::assertSame([OutputKind::MoveAuxiliary], array_map(static fn($output) => $output->kind, $outcome->outputs));
        self::assertFileExists($video);
        self::assertSame('Movie (2020).en♥.srt', file_get_contents($this->tmp . DIRECTORY_SEPARATOR . 'Movie (2020).en_.srt'));
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'Movie (2020).nfo');
    }

    /** A video that is renamed gives each sidecar its new name with the sidecar's own ending cleaned too. */
    public function testARenamedVideoCleansItsSidecarsOwnEndings(): void
    {
        $this->tmp = $this->createTemporaryDirectory('strip-renamed-endings');
        foreach (['Café♥.mkv', 'Café♥.en★.srt', 'Café♥-thumb.jpg'] as $name) {
            file_put_contents($this->tmp . DIRECTORY_SEPARATOR . $name, $name);
        }

        $real = $this->task(new StringUtils(self::createStub(LoggerInterface::class)), false)->processItem(new TaskRunFile($this->tmp . DIRECTORY_SEPARATOR . 'Café♥.mkv'));

        self::assertTrue($real->isSuccess(), $real->getMessage());
        $names = array_values(array_diff(scandir($this->tmp) ?: [], ['.', '..']));
        sort($names);
        self::assertSame(['Cafe_-thumb.jpg', 'Cafe_.en_.srt', 'Cafe_.mkv'], $names);
    }

    /** A sidecar whose cleaned ending would no longer pair it with its video keeps its name. */
    public function testAnEndingThatWouldLoseItsSeparatorIsLeftAlone(): void
    {
        $this->tmp = $this->createTemporaryDirectory('strip-ending-separator');
        foreach (['Movie.mkv', 'Movie.★'] as $name) {
            file_put_contents($this->tmp . DIRECTORY_SEPARATOR . $name, $name);
        }

        $options = new TaskRunOptions();
        $options->initialize(['replacement_character' => '']);
        $result = $this->task(new StringUtils(self::createStub(LoggerInterface::class)), false, taskOptions: $options)->processItem(new TaskRunFile($this->tmp . DIRECTORY_SEPARATOR . 'Movie.mkv'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFalse($result->getValue()->hasEffect());
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'Movie.★');
    }

    /** @return list<array<string, mixed>> The tags of the report's one Sidecars row. */
    private function sidecarTags(ProcessOutcome $outcome): array
    {
        $rows = array_values(array_filter($outcome->report->details ?? [], static fn(FileReportDetail $detail): bool => $detail->label === 'Sidecars'));
        self::assertCount(1, $rows);

        return $rows[0]->items;
    }

    /** A name changed by the steps that list no characters says so rather than tagging nothing. */
    public function testANameChangedOnlyBySpacingListsNoCharacters(): void
    {
        $dirty = '/library/Movies/Two  Spaces.mkv';
        $result = $this->task(new StringUtils(self::createStub(LoggerInterface::class)), true)
            ->processItem(new TaskRunFile($dirty));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame('Would normalize the characters and spacing', $outcome->report?->summary);
        self::assertSame(['New name'], array_map(static fn(FileReportDetail $d): string => $d->label, $outcome->report->details));
    }

    /** A live run over a dirty name whose source is gone attempts the rename and reports the failure. */
    public function testLiveRunReportsFileSystemFailureWhenSourceMissing(): void
    {
        $dirty = '/nonexistent/Movies/Título#1.mkv';
        $clean = '/nonexistent/Movies/Titulo1.mkv';
        $result = $this->task($this->stringUtils($dirty, $clean), false)
            ->processItem(new TaskRunFile($dirty));

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isFileSystemFailure());
    }

    /** A live rename tags the replaced characters and leaves the new name to the monitor's diff. */
    public function testLiveRunReportsTheReplacedCharacters(): void
    {
        $this->tmp = $this->createTemporaryDirectory('strip');
        $dirty = $this->tmp . DIRECTORY_SEPARATOR . 'Café♥.mkv';
        file_put_contents($dirty, 'x');

        $result = $this->task(new StringUtils(self::createStub(LoggerInterface::class)), false)
            ->processItem(new TaskRunFile($dirty));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertSame('Replaced 2 special characters', $outcome->report?->summary);
        self::assertCount(1, $outcome->report->details);
        self::assertSame('Replaced', $outcome->report->details[0]->label);
        self::assertSame(['é', '♥'], array_column($outcome->report->details[0]->items, 'text'));
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'Cafe_.mkv');
    }

    /** A folder the options would change keeps its name, so the file stays in the folder it is in. */
    public function testOnlyTheFileNameIsCleaned(): void
    {
        $this->tmp = $this->createTemporaryDirectory('strip');
        $folder = $this->tmp . DIRECTORY_SEPARATOR . 'Pokémon ★ (1997)';
        mkdir($folder);
        $dirty = $folder . DIRECTORY_SEPARATOR . 'Pokémon ★ Movie.mkv';
        file_put_contents($dirty, 'x');

        $result = $this->task(new StringUtils(self::createStub(LoggerInterface::class)), false)
            ->processItem(new TaskRunFile($dirty));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileExists($folder . DIRECTORY_SEPARATOR . 'Pokemon _ Movie.mkv');
        self::assertFileDoesNotExist($dirty);
    }

    /** The full live transform: the file is moved and a Move OutputFile pointing at the clean name is produced. */
    public function testLiveRunRenamesFileAndDeclaresMoveOutput(): void
    {
        $this->tmp = $this->createTemporaryDirectory('strip');
        $dirty = $this->tmp . DIRECTORY_SEPARATOR . 'Dirty#Name.mkv';
        $clean = $this->tmp . DIRECTORY_SEPARATOR . 'DirtyName.mkv';
        file_put_contents($dirty, 'x');
        $sidecar = substr($dirty, 0, -4) . '.en.srt';
        file_put_contents($sidecar, 'subtitle');
        $sidecarFiles = new SidecarFiles($this->temporaryTransfer(FileTransferFactory::sameDevice()), self::createStub(ResultHandler::class), FixedLongNameConfig::policy(), \Tests\Support\Library\OwedSidecarMovesFactory::repository());

        $result = $this->task($this->stringUtils($dirty, $clean), false, $sidecarFiles)
            ->processItem(new TaskRunFile($dirty));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertTrue($outcome->needsUpdate);
        self::assertSame($clean, $outcome->outputs[0]->path);
        self::assertSame(OutputKind::Move, $outcome->outputs[0]->kind);
        self::assertSame('subtitle', file_get_contents(substr($clean, 0, -4) . '.en.srt'));
        self::assertFileDoesNotExist($sidecar);
        self::assertFileExists($clean);
        self::assertFileDoesNotExist($dirty);
    }


    /** @return iterable<string, array{string, string}> */
    public static function reportPaths(): iterable
    {
        yield 'clean' => ['clean', 'The name has no character to replace'];
        yield 'blank' => ['blank', 'The name has no character to replace'];
        yield 'dry' => ['dry', 'Would replace 2 special characters'];
        yield 'changed' => ['changed', 'Replaced 2 special characters'];
        yield 'spacing' => ['spacing', 'Would normalize the characters and spacing'];
        yield 'failed' => ['failed', 'Could not rename the file'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reportPaths')]
    public function testEachResultCarriesItsReport(string $path, string $summary): void
    {
        $dir = $this->createTemporaryDirectory('strip-report');
        $source = $dir . '/' . match ($path) {
            'clean' => 'Clean.mkv', 'spacing' => 'Two  Spaces.mkv', default => 'Café♥.mkv',
        };
        if ($path !== 'failed') {
            file_put_contents($source, 'video');
        }
        $stripper = $path === 'blank' ? $this->stringUtils($source, '   ') : new StringUtils(self::createStub(LoggerInterface::class));
        $result = $this->task($stripper, in_array($path, ['dry', 'spacing'], true))->processItem(new TaskRunFile($source));
        if ($path === 'failed') {
            self::assertTrue($result->isFailure());
            $report = FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertStringContainsString(PathNormalizer::forDisplay($dir), $report->details[0]->text);
            return;
        }
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame([true, $path === 'changed', in_array($path, ['dry', 'spacing'], true), false], [$outcome->isEvaluated(), $outcome->changed, $outcome->wouldChange, $outcome->matched]);
        self::assertSame($summary, $outcome->report?->summary);
        $tags = array_values(array_filter($outcome->report->details, static fn($detail): bool => $detail->kind === 'tags'));
        self::assertSame(match ($path) {
            'dry' => ['Would replace', 'New name'], 'changed' => ['Replaced'], 'spacing' => ['New name'], default => [],
        }, array_column($tags, 'label'));
        foreach ($tags as $tag) {
            self::assertSame(\App\Tasks\Batch\Results\FileReportTagTone::Changed, $tag->tone);
        }
        if (in_array($path, ['dry', 'changed'], true)) {
            self::assertSame(['é', '♥'], array_column($tags[0]->items, 'text'));
        }
    }

    /** A dirty name of 304 bytes, whose title carries the excess. */
    private const string LONG_DIRTY_PATH = '/library/Show/Show (2020) - S01E01 - Long Title ★ Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title Long Title [WEBDL-1080p]-GRP.mkv';

    /** Under the default, File Naming Setting, the stripped name past 255 bytes is shortened as the setting says. */
    public function testALongStrippedNameIsShortenedUnderTheAppSetting(): void
    {
        $result = $this->task(new StringUtils(self::createStub(LoggerInterface::class)), true)
            ->processItem(new TaskRunFile(self::LONG_DIRTY_PATH));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->wouldChange);
        self::assertInstanceOf(FileReport::class, $outcome->report);
        $details = array_column($outcome->report->details, 'text');
        self::assertCount(1, array_filter($details, static fn(string $text): bool => str_starts_with($text, 'Name shortened to fit ' . NameMark::of(SettingsPath::FileNaming->then('Long Name Handling')) . ': ')));
        $tags = array_values(array_filter($outcome->report->details, static fn(FileReportDetail $detail): bool => $detail->label === 'New name'));
        $newName = $tags[0]->items[0]['text'] ?? '';
        self::assertStringEndsWith('... [WEBDL-1080p]-GRP.mkv', (string) $newName);
        self::assertLessThanOrEqual(255, strlen((string) $newName));
    }

    /** The task's Long Name Handling option overrides the setting for its run. */
    public function testTheLongNamesOptionRefusesALongStrippedName(): void
    {
        $options = new TaskRunOptions();
        $options->initialize([LongNamesTaskOption::KEY => 'refuse']);

        $result = $this->task(new StringUtils(self::createStub(LoggerInterface::class)), true, taskOptions: $options)
            ->processItem(new TaskRunFile(self::LONG_DIRTY_PATH));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertSame('The new name is too long', $outcome->report?->summary);
        self::assertStringEndsWith('the ' . NameMark::of('Long Name Handling') . ' option of this task.', (string) $outcome->report->details[0]->text);
    }

    // helpers

    /**
     * The task, with Replace Accented Letters on unless the test gives its own options, because
     * the names these tests read hold accents as well as symbols.
     */
    private function task(StringUtils $stringUtils, bool $dryRun, ?SidecarFiles $sidecarFiles = null, ?TaskRunOptions $taskOptions = null): StripSpecialCharacters
    {
        if ($taskOptions === null) {
            $taskOptions = new TaskRunOptions();
            $taskOptions->initialize(['transliterate_accents' => true]);
        }
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('isDryRun')->willReturn($dryRun);

        return new StripSpecialCharacters(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $sidecarFiles ?? FileTransferFactory::sidecarFiles(),
            new SpecialCharacterOptions($taskOptions, $stringUtils, self::createStub(LoggerInterface::class)),
            $this->presenter(),
            $this->temporaryTransfer(FileTransferFactory::sameDevice()),
            $taskOptions,
            FileTransferFactory::renamedNameFitter(),
            $this->fileRecords(),
        );
    }

    /** A real BatchLogPresenter (it is final): the task only calls setShowItemPath() on it. */
    private function presenter(): BatchLogPresenter
    {
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $config->method('getStringSetting')->willReturnArgument(1);

        $logger = new Logger(
            LogThreshold::Silent,
            LogThreshold::Silent,
            new LogClock($config),
            'test',
            0,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [],
            new TaskLogCapture(),
        );

        return new BatchLogPresenter($logger, self::createStub(ProcessState::class));
    }

    /** A StringUtils whose stripSpecialCharacters() maps the name of $input to the name of $output. */
    private function stringUtils(string $input, string $output): StringUtils
    {
        // The file's name gives `$output`, and a sidecar's own ending, which the video's item
        // cleans too, comes back as it was.
        $stringUtils = $this->createMock(StringUtils::class);
        $stringUtils->expects(self::atLeastOnce())->method('stripSpecialCharacters')
            ->willReturnCallback(static fn(string $text): string => $text === basename($input) ? basename($output) : $text);

        return $stringUtils;
    }

    // replacement_character, transliterate_accents and extra_characters

    /**
     * @param array<string, mixed> $options
     * @return array{replacement: string, transliterate: bool, extra: list<string>}
     */
    private function argumentsFor(array $options): array
    {
        $captured = null;
        $stringUtils = self::createStub(StringUtils::class);
        $stringUtils->method('stripSpecialCharacters')->willReturnCallback(
            function (string $str, ?string &$replaced = null, string $replacement = '_', bool $transliterate = true, array $extra = []) use (&$captured): string {
                $captured = ['replacement' => $replacement, 'transliterate' => $transliterate, 'extra' => array_values(array_map(static fn(mixed $c): string => is_string($c) ? $c : '', $extra))];
                return $str;
            },
        );

        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));
        $task = new StripSpecialCharacters(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            FileTransferFactory::sidecarFiles(),
            new SpecialCharacterOptions($runOptions, $stringUtils, self::createStub(LoggerInterface::class)),
            $this->presenter(),
            $this->temporaryTransfer(FileTransferFactory::sameDevice()),
            $runOptions,
            FileTransferFactory::renamedNameFitter(),
            $this->fileRecords(),
        );
        self::assertTrue(($result = $task->processItem(new TaskRunFile('/library/Show/Show.mkv')))->isSuccess() && $result->getValue() instanceof ProcessOutcome && !$result->getValue()->hasEffect(), 'the stub returns the name unchanged');
        self::assertIsArray($captured, 'the stripper was called');
        return $captured;
    }

    /** An accented letter is a letter, not a special character, so the defaults keep it. */
    public function testTheDefaultsReplaceWithAnUnderscoreAndKeepAccents(): void
    {
        self::assertSame(['replacement' => '_', 'transliterate' => false, 'extra' => []], $this->argumentsFor([]));
    }

    public function testTheOptionsReachTheStripper(): void
    {
        self::assertSame(
            ['replacement' => '-', 'transliterate' => false, 'extra' => ['&', '#', '@']],
            $this->argumentsFor(['replacement_character' => '-', 'transliterate_accents' => false, 'extra_characters' => ['&', '#@']]),
        );
    }

    public function testAReplacementNoNameCanHoldFallsBackToTheUnderscore(): void
    {
        self::assertSame('_', $this->argumentsFor(['replacement_character' => '/'])['replacement'], 'a slash would move the file');
        self::assertSame('_', $this->argumentsFor(['replacement_character' => ':'])['replacement']);
    }

    public function testAPathSeparatorIsDroppedFromTheExtraCharacters(): void
    {
        self::assertSame(['&'], $this->argumentsFor(['extra_characters' => ['/', '\\', '&']])['extra']);
    }

    public function testWhatTheMediaManagerRecordsForAFileIsKeptBeforeItsRename(): void
    {
        $this->tmp = $this->createTemporaryDirectory('strip-records');
        $dirty = $this->tmp . '/Café♥.mkv';
        $clean = $this->tmp . '/Cafe.mkv';
        file_put_contents($dirty, 'video');

        $this->assertRecordsAreKeptBeforeTheRename([$dirty => $clean], RenamedFilePlace::Named, fn() => $this->task($this->stringUtils($dirty, $clean), false)->processItem(new TaskRunFile($dirty)));
    }
}

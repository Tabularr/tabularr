<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\Model\MountMap;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\StringUtils;
use App\Library\Rename\FilenameTemplateEngine;
use App\Library\Rename\RenamedNameFitter;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\TemplateContext;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaManager\RenamedFileQualities;
use App\MediaProcessing\Metadata\Analyzers\MediaInfoAnalyzer;
use App\MediaProcessing\Metadata\VersionTagEditor;
use App\MediaProcessing\Metadata\VersionTagPlacement;
use App\MediaProcessing\Metadata\VersionTagStyle;
use App\MediaProcessing\Metadata\VersionTagStyleFactory;
use App\MediaProcessing\Metadata\VersionTagWrap;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Logging\BatchLogPresenter;
use App\Tasks\User\Rename\AudioLanguageTag;
use App\Tasks\User\Rename\RenameFromMediaInfo;
use App\Tasks\User\Rename\ShortenFilenames;
use App\Tasks\User\Rename\SpecialCharacterOptions;
use App\Tasks\User\Rename\StripSpecialCharacters;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\MediaManager\RecordingFileRecords;
use Tests\Support\RunOptionsFactory;

/**
 * Holds the Examples of the rename task pages to the tasks. Each example runs the real task
 * as a dry run, or the real template engine, and the name it gives must be the After the page
 * shows. An unchanged file must give the reason the page quotes.
 */
final class RenameTaskPageExamplesTest extends TestCase
{
    use \Tests\Support\Tasks\StubsTitleFolderShortening;

    use \Tests\Support\Tasks\GuardsTemporaryTransfers;

    private const string PAGES = __DIR__ . '/../../../../../site/content/manual/rename-tasks/';

    /** The folder the Shorten Long Paths for Windows examples name, and their Maximum Path Length. */
    private const string SHORTEN_FOLDER = '/tv/Shows/The Marvelous Mrs. Maisel (2017)/Season 02';
    private const int SHORTEN_TARGET = 185;

    /** The run options each value of the Options column of the Shorten Long Paths for Windows examples names. */
    private const array SHORTEN_OPTIONS = [
        'The defaults'                  => [],
        '*Shorten the Show\'s Title* on, *Fewest Characters Kept in the Show\'s Title* at 10' => ['shorten_show_title' => true, 'fewest_show_title_characters' => 10],
    ];

    /** @return iterable<string, array{string, string}> */
    public static function stripExamples(): iterable
    {
        yield from self::tableRows('replace-special-characters-in-filenames.md', 5);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function shortenExamples(): iterable
    {
        preg_match_all('/^\| `([^`]+)` \| ([^|]+?) \| (`[^`]+`|Unchanged: [^|]+?|Fails: [^|]+?) \|$/m', self::examples('shorten-long-paths-for-windows.md'), $rows, PREG_SET_ORDER);
        self::assertCount(7, $rows, 'shorten-long-paths-for-windows.md lost an example row.');
        foreach ($rows as $index => $row) {
            yield 'shorten-long-paths-for-windows.md row ' . ($index + 1) => [$row[1], $row[2], trim($row[3], '`')];
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function mediaInfoExamples(): iterable
    {
        yield from self::blockPairs('rename-from-mediainfo.md', 4);
    }

    /** @return iterable<string, array{string, string}> */
    public static function templateExamples(): iterable
    {
        yield from self::blockPairs('rename-from-template.md', 3);
    }

    #[DataProvider('stripExamples')]
    public function testStripSpecialCharactersGivesTheAfterName(string $before, string $after): void
    {
        $task = new StripSpecialCharacters(
            $this->config(),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            FileTransferFactory::sidecarFiles(),
            new SpecialCharacterOptions(self::options([]), new StringUtils(self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class)),
            $this->presenter(),
            $this->temporaryTransfer(FileTransferFactory::sameDevice()),
            self::options([]),
            FileTransferFactory::renamedNameFitter(),
            new RecordingFileRecords(),
        );

        self::assertSame($after, self::outcomeText($task->processItem(new TaskRunFile('/library/Films/' . $before))));
    }

    #[DataProvider('shortenExamples')]
    public function testShortenLongFilenamesGivesTheAfterName(string $before, string $options, string $after): void
    {
        self::assertArrayHasKey($options, self::SHORTEN_OPTIONS, 'the Options column names options the test knows');
        $logger = self::createStub(LoggerInterface::class);
        $longNames = new FixedLongNameConfig(['library.long_names' => 'fit_file_names'], mounts: new MountMap([]));
        $transfer = $this->temporaryTransfer(FileTransferFactory::sameDevice());
        $policy = FixedLongNameConfig::policyOver($longNames, HostPlatform::Linux);
        $sidecarFiles = new SidecarFiles($transfer, new ResultHandler($logger), $policy, \Tests\Support\Library\OwedSidecarMovesFactory::repository());
        $task = new ShortenFilenames(
            $this->config(),
            $logger,
            self::createStub(ResultHandler::class),
            new RenamedNameFitter($policy, $sidecarFiles),
            new MountMapResolver($longNames, $logger, HostPlatform::Linux),
            $sidecarFiles,
            self::options(['target_path_length' => self::SHORTEN_TARGET, ...self::SHORTEN_OPTIONS[$options]]),
            $transfer,
            LibraryPathGuardFactory::withRoots(['/tv/Shows']),
            self::inertTitleFolders(),
            new RecordingFileRecords(),
        );

        self::assertSame($after, self::outcomeText($task->processItem(new TaskRunFile(self::SHORTEN_FOLDER . '/' . $before))));
    }

    #[DataProvider('mediaInfoExamples')]
    public function testRenameFromMediaInfoGivesTheAfterName(string $before, string $after): void
    {
        $fields = self::fields($before);
        $mediaInfo = self::createStub(MediaInfoService::class);
        $mediaInfo->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject(self::record($fields)));
        $task = new RenameFromMediaInfo(
            $this->config(),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $mediaInfo,
            new MediaInfoAnalyzer(),
            FileTransferFactory::sidecarFiles(),
            new LanguageUtils(),
            self::options(['language_tag_folders' => ['ANIME'], 'hevc_label' => 'x265']),
            new VersionTagEditor(),
            self::versionTagStyle(),
            $this->temporaryTransfer(FileTransferFactory::sameDevice()),
            FileTransferFactory::renamedNameFitter(),
            new AudioLanguageTag(new LanguageUtils()),
            self::sonarrFileQualities(),
            new RecordingFileRecords(),
        );

        self::assertSame(trim($after), self::outcomeText($task->processItem(new TaskRunFile($fields['File']))));
    }

    /**
     * The page's examples are series in a Sonarr library, so a quality name in them takes Sonarr's
     * quality for its source, and no quality is set in Sonarr.
     */
    private static function sonarrFileQualities(): RenamedFileQualities
    {
        $qualities = self::createStub(RenamedFileQualities::class);
        $qualities->method('kindFor')->willReturn(\App\Config\Model\MediaKind::Series);

        return $qualities;
    }

    #[DataProvider('templateExamples')]
    public function testRenameFromTemplateGivesTheAfterName(string $before, string $after): void
    {
        $fields = self::fields($before);
        $values = [];
        foreach ($fields as $label => $value) {
            if (in_array($label, ['Template', 'File'], true)) {
                continue;
            }
            $key = $label === 'Episodes' ? 'entry.count' : strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $label));
            $values[$key] = ctype_digit($value) ? (int) $value : $value;
        }
        $render = FilenameTemplateEngine::render($fields['Template'], new TemplateContext($values, MediaKind::Series));

        $actual = $render->isSkip()
            ? 'Skipped: ' . rtrim((string) $render->skipReason, '.')
            : $render->stem . '.' . pathinfo($fields['File'], PATHINFO_EXTENSION);
        self::assertSame(trim($after), $actual);
    }

    /**
     * The rows of the table under Examples, each a Before name in backticks and an After that
     * is a name in backticks or an "Unchanged:" reason.
     *
     * @return iterable<string, array{string, string}>
     */
    private static function tableRows(string $page, int $expected): iterable
    {
        preg_match_all('/^\| `([^`]+)` \| (`[^`]+`|Unchanged: [^|]+?) \|$/m', self::examples($page), $rows, PREG_SET_ORDER);
        self::assertCount($expected, $rows, $page . ' lost an example row.');
        foreach ($rows as $index => $row) {
            yield $page . ' row ' . ($index + 1) => [$row[1], trim($row[2], '`')];
        }
    }

    /**
     * The Before and After blocks under Examples.
     *
     * @return iterable<string, array{string, string}>
     */
    private static function blockPairs(string $page, int $expected): iterable
    {
        preg_match_all('/```text title="Before"\n(.*?)```\s*```text title="After"\n(.*?)```/s', self::examples($page), $pairs, PREG_SET_ORDER);
        self::assertCount($expected, $pairs, $page . ' lost an example.');
        foreach ($pairs as $index => $pair) {
            yield $page . ' example ' . ($index + 1) => [$pair[1], $pair[2]];
        }
    }

    private static function examples(string $page): string
    {
        $text = (string) file_get_contents(self::PAGES . $page);

        return substr($text, (int) strpos($text, "\n## Examples\n"));
    }

    /** @return array<string, string> */
    private static function fields(string $block): array
    {
        $fields = [];
        foreach (explode("\n", trim($block)) as $line) {
            [$label, $value] = explode(':', $line, 2);
            $fields[trim($label)] = trim($value);
        }

        return $fields;
    }

    /**
     * A record from "Video: HEVC 1920x1080" and "Audio: E-AC-3 5.1 English (default)" lines.
     *
     * @param array<string, string> $fields
     */
    private static function record(array $fields): MediaInfoRecord
    {
        if (preg_match('/^(\S+) (\d+)x(\d+)$/', $fields['Video'], $video) !== 1) {
            self::fail('The Video line reads "FORMAT WIDTHxHEIGHT".');
        }
        $audio = [];
        foreach (explode(', ', $fields['Audio']) as $track) {
            if (preg_match('/^(\S+) (\d\.\d) (\w+)( \(default\))?$/', $track, $parts) !== 1) {
                self::fail('An Audio track reads "FORMAT CHANNELS Language", with " (default)" after the default one.');
            }
            $audio[] = new MediaInfoAudio(
                format: $parts[1],
                channels: ['1.0' => 1, '2.0' => 2, '5.1' => 6, '7.1' => 8][$parts[2]],
                languageNormalized: ['English' => 'EN', 'Japanese' => 'JA'][$parts[3]],
                default: ($parts[4] ?? '') !== '',
            );
        }

        return new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(format: $video[1], width: (int) $video[2], height: (int) $video[3])],
            audioTracks: $audio,
        );
    }

    /**
     * The new name a dry run reports, or "Unchanged: " and the reason for a file it left alone.
     *
     * @param Result<mixed> $result
     */
    private static function outcomeText(Result $result): string
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertNotNull($outcome->report);
        if ($outcome->isFailed()) {
            // A failure is quoted by the folder it names and what that folder would have to lose.
            return 'Fails: ' . ($outcome->report->details[1]->text ?? '') . ' ' . ($outcome->report->details[2]->text ?? '');
        }
        if (!$outcome->wouldChange) {
            return 'Unchanged: ' . $outcome->report->summary;
        }
        foreach ($outcome->report->details as $detail) {
            if ($detail->label === 'New name') {
                return $detail->items[0]['text'];
            }
        }
        self::fail('The report names no new name.');
    }

    /** @param array<string, mixed> $values */
    private static function options(array $values): TaskRunOptions
    {
        $options = new TaskRunOptions();
        $options->initialize($values);

        return $options;
    }

    private function config(): Config
    {
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('isDryRun')->willReturn(true);

        return $config;
    }

    private function presenter(): BatchLogPresenter
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));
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

    private static function versionTagStyle(): VersionTagStyleFactory
    {
        $factory = self::createStub(VersionTagStyleFactory::class);
        $factory->method('fromConfig')->willReturn(new VersionTagStyle(false, 'MB', VersionTagWrap::Brackets, VersionTagPlacement::CustomFormats, '', ''));

        return $factory;
    }
}

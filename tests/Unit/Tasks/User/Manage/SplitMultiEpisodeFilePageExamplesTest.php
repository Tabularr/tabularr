<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Config\Cli\FinishedOutput;
use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemIdentityResolver;
use App\Library\Paths\TitlePathResolver;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Splitting\BlackScreenDetector;
use App\MediaProcessing\Splitting\MediaSplitter;
use App\MediaProcessing\Splitting\SplitEpisodeResolver;
use App\MediaProcessing\Splitting\SplitSegmentNamer;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutputInstaller;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FfprobeChaptersFactory;
use Tests\Support\FileTransferFactory;
use Tests\Support\OutputTempPaths;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;
use Tests\Support\TrashPathProviderFactory;

/**
 * Holds the Examples of the task's manual page to the task: each Before block, split with
 * the task's defaults and the options its Options line turns on, gives the parts, the notes,
 * and the doubt its After block names.
 *
 * The task, the splitter and the namer are the real ones. FFmpeg is scripted: black detection
 * answers the Before block's black screens that fall inside the window it is asked about, in
 * times from the window's start as FFmpeg reports them. The segment muxer writes one file per
 * part and a segment list that starts each later part on the Before block's first keyframe at
 * or after the time it is sent. The Before block's stored titles reach the task through the
 * identity chain, and its chapters and keyframes through ffprobe.
 */
final class SplitMultiEpisodeFilePageExamplesTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;

    private const string PAGE = __DIR__ . '/../../../../../site/content/manual/manage-tasks/split-multi-episode-files.md';

    /** A doubt in an After block, which the Staged Files row shows. */
    private const string DOUBT = 'Needs a look: ';

    /** A note in an After block, which the task monitor shows below the parts. */
    private const string NOTE = 'Note: ';

    /** The options a Before block's Options line may turn on, by label, with their keys, and turn off, as the label followed by "off". */
    private const array OPTIONS = ['Split Evenly When No Break Is Found' => SplitMultiEpisodeFile::SPLIT_EVENLY, 'Exact Cuts' => \App\Tasks\Execution\ExactCutsOption::KEY];

    /** @return iterable<string, array{string, string}> */
    public static function examples(): iterable
    {
        $page = (string) file_get_contents(self::PAGE);
        $examples = substr($page, (int) strpos($page, "\n## Examples\n"));
        preg_match_all('/```text title="Before"\n(.*?)```\s*```text title="After"\n(.*?)```/s', $examples, $matches, PREG_SET_ORDER);
        self::assertGreaterThanOrEqual(2, count($matches), 'The page lost its Before and After examples.');

        foreach ($matches as $index => $match) {
            yield 'example ' . ($index + 1) => [$match[1], $match[2]];
        }
    }

    #[DataProvider('examples')]
    public function testTheExampleIsWhatTheTaskDoes(string $before, string $after): void
    {
        $source = self::field($before, 'File');
        $runtime = self::seconds(self::field($before, 'Runtime'));
        $blackScreens = [];
        $listed = self::field($before, 'Black screens');
        foreach (array_filter(array_map('trim', explode(',', $listed === 'none' ? '' : $listed))) as $range) {
            [$start, $end] = array_map('trim', explode(' to ', $range));
            $blackScreens[] = [self::seconds($start), self::seconds($end)];
        }

        $expectedParts = [];
        $expectedDoubt = null;
        $expectedNotes = [];
        foreach (array_filter(explode("\n", trim($after))) as $line) {
            if (str_starts_with($line, self::DOUBT)) {
                $expectedDoubt = substr($line, strlen(self::DOUBT));
                continue;
            }
            if (str_starts_with($line, self::NOTE)) {
                $expectedNotes[] = substr($line, strlen(self::NOTE));
                continue;
            }
            if (preg_match('/^(.+?\.\w+)\s{2,}(Starts at .+)$/', $line, $part) !== 1) {
                self::fail('An After line names a part, then where it starts: ' . $line);
            }
            $expectedParts[] = [$part[1], $part[2]];
        }

        $keyframes = array_map(self::seconds(...), array_map('trim', explode(',', self::field($before, 'Keyframes'))));
        $titles = array_map('trim', explode(';', self::field($before, 'Stored titles')));
        $chapterList = self::field($before, 'Chapters');
        $chapters = $chapterList === 'none' ? [] : array_map(self::seconds(...), array_map('trim', explode(',', $chapterList)));

        $options = [];
        if (preg_match('/^Options:\s*(.*)$/m', $before, $listedOptions) === 1) {
            foreach (array_map('trim', explode(',', $listedOptions[1])) as $label) {
                $off = str_ends_with($label, ' off');
                $label = $off ? substr($label, 0, -4) : $label;
                self::assertArrayHasKey($label, self::OPTIONS, 'The Options line names an option the test knows.');
                $options[self::OPTIONS[$label]] = !$off;
            }
        }

        $outcome = $this->split($source, $runtime, $blackScreens, $keyframes, $titles, $chapters, $options);

        self::assertTrue($outcome->isStaged(), 'With Finished Output set to Always Wait by default, the parts wait in Staged Files.');
        $parts = array_values(array_filter($outcome->stagedFiles, static fn(StagedFile $file): bool => $file->role === StagedFileRole::Part));
        self::assertSame(array_column($expectedParts, 0), array_map(static fn(StagedFile $file): string => basename($file->finalPath), $parts));
        self::assertNotNull($outcome->report);
        self::assertSame(
            array_column($expectedParts, 1),
            array_column($outcome->report->details[0]->items, 'title'),
            'Each part starts where the Parts row of the task monitor says.',
        );
        self::assertSame($expectedDoubt, $outcome->reviewReason);
        $notes = [];
        foreach ($outcome->report->details as $detail) {
            if ($detail->kind === FileReportDetail::TEXT && $detail->text !== $outcome->reviewReason) {
                $notes[] = NameMark::plain($detail->text);
            }
        }
        self::assertSame($expectedNotes, $notes, 'The task monitor shows each note below the parts.');
    }

    /**
     * @param list<array{float, float}> $blackScreens
     * @param list<float> $keyframes
     * @param list<string> $titles The stored title of each episode, in order.
     * @param list<float> $chapters The chapter starts ffprobe reports.
     * @param array<string, bool> $options The task options the example turns on.
     */
    private function split(string $name, float $runtime, array $blackScreens, array $keyframes, array $titles, array $chapters, array $options): ProcessOutcome
    {
        $season = $this->createTemporaryDirectory('split-page-examples') . '/Show (2020)/Season 01';
        mkdir($season . '/.tmp', 0777, true);
        $source = $season . '/' . $name;
        file_put_contents($source, 'original');

        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $config->method('getTrashDir')->willReturn('');
        $masterOptions->method('isDryRun')->willReturn(false);
        $masterOptions->method('getFinishedOutputValue')->willReturn(FinishedOutput::AlwaysWait->value);

        $mediainfo = self::createStub(MediaInfoService::class);
        $mediainfo->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject(
            new MediaInfoRecord(general: new MediaInfoGeneral(duration: $runtime)),
        ));

        $ffmpeg = self::scriptedFfmpeg($blackScreens, $keyframes, $runtime, count($titles));
        $logger = FileTransferFactory::silentLogger();
        $resultHandler = new ResultHandler($logger);
        $transfer = $this->guardedTransfer(dirname($season, 2), FileTransferFactory::sameDevice());
        $splitter = new MediaSplitter(
            new SplitSegmentNamer(),
            $ffmpeg,
            $resultHandler,
            $logger,
            ToolPaths::offPath(),
            $transfer,
            OutputTempPaths::under($season . '/.tmp'),
            namePolicy: FixedLongNameConfig::policy(),
            partWriter: \Tests\Support\SplitPartWriterFactory::plain(),
            exactCutter: \Tests\Support\ExactCutterFactory::unread(),
            trackProperties: \Tests\Support\TrackPropertiesFactory::none(),
            partLines: \Tests\Support\KeyframePartLinesFactory::none(),
            leadingPictures: \Tests\Support\LeadingPicturesFactory::none(),
        );

        // The task's own defaults, as a run with no options of its own takes them, and the
        // options the example turns on.
        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);

        $task = new SplitMultiEpisodeFile(
            $config,
            $logger,
            $resultHandler,
            $mediainfo,
            $splitter,
            \Tests\Support\SplitCutFinderFactory::with(new BlackScreenDetector($ffmpeg, $resultHandler, $logger, ToolPaths::offPath()), FfprobeChaptersFactory::withKeyframes($chapters, $keyframes)),
            $this->resolverStoring($name, $titles),
            new SplitSegmentNamer(),
            TrashPathProviderFactory::create($config, new \App\Core\Process\RuntimeProcessContext(), self::createStub(TitlePathResolver::class), new \App\Core\Utils\UniquePathBuilder(), new \App\Core\Utils\DirectoryMaker(), \Tests\Support\Files\FixedDirectoryWriteAccess::allWritable()),
            $runOptions,
            self::createStub(StagedOutputInstaller::class),
            \Tests\Support\Tasks\LiveFileQueryFactory::create(),
            \Tests\Support\SplitSubtitleCutters::under(sys_get_temp_dir()),
            self::createStub(\App\MediaProcessing\Splitting\SplitSidecarRows::class),
            self::createStub(\App\Tasks\Staging\StagedOutputHolder::class),
            \Tests\Support\SidecarFilesFactory::findingNothing(),
            new \App\Tasks\Plans\TaskPlanRegistry(),
            \Tests\Support\SeriesEpisodeLengths::unknown(),
            \Tests\Support\ExactCutterFactory::unread(),
        );

        $item = new TaskRunFile($source);
        $item->setDbIdentityResolver(static fn(): array => ['media_entry_ids' => range(1, count($titles))]);
        $item->setHoldsOutput(true);
        $result = $task->processItem($item);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        return $outcome;
    }

    /**
     * A resolver whose identity chain holds the episodes the name's `SxxEyy-Ezz` block names,
     * each with its stored title.
     *
     * @param list<string> $titles
     */
    private function resolverStoring(string $name, array $titles): SplitEpisodeResolver
    {
        if (preg_match('/S(\d+)E(\d+)-/', $name, $block) !== 1) {
            self::fail('The example names an episode range: ' . $name);
        }
        $season = (int) $block[1];
        $first = (int) $block[2];

        $identity = self::createStub(MediaIdentityRepository::class);
        $identity->method('findEntryById')->willReturnCallback(static fn(int $id): Result => Result::successWithArray([
            'number'          => $first + $id - 1,
            'name'            => $titles[$id - 1],
            'media_volume_id' => 10,
        ]));
        $identity->method('findVolumeById')->willReturn(Result::successWithArray(['number' => $season]));

        return new SplitEpisodeResolver($identity, self::createStub(MediaItemIdentityResolver::class), FileTransferFactory::silentLogger());
    }

    /**
     * Black detection reports each black screen inside the window `-ss` and `-t` name, in
     * times from the window's start. The segment muxer writes one file per part, and a segment
     * list that starts each later part on the first keyframe at or after the time it is sent.
     *
     * @param list<array{float, float}> $blackScreens
     * @param list<float> $keyframes
     */
    private static function scriptedFfmpeg(array $blackScreens, array $keyframes, float $runtime, int $parts): CommandRunner
    {
        $output = '';
        $runner = self::createStub(CommandRunner::class);
        $runner->method('output')->willReturnCallback(static function () use (&$output): string {
            return $output;
        });
        $runner->method('run')->willReturnCallback(static function (CommandLine $command) use (&$output, $blackScreens, $keyframes, $runtime, $parts): Result {
            $argv = $command->argv();
            if (in_array('segment', $argv, true)) {
                $template = (string) end($argv);
                for ($i = 0; $i < $parts; $i++) {
                    file_put_contents(str_replace(['%03d', '%%'], [str_pad((string) $i, 3, '0', STR_PAD_LEFT), '%'], $template), 'part ' . $i);
                }
                $starts = [0.0];
                foreach (explode(',', (string) $argv[(int) array_search('-segment_times', $argv, true) + 1]) as $cut) {
                    $after = array_filter($keyframes, static fn(float $keyframe): bool => $keyframe >= (float) $cut);
                    $starts[] = $after === [] ? (float) $cut : min($after);
                }
                $lines = [];
                foreach ($starts as $i => $start) {
                    $lines[] = sprintf('part_%03d.mkv,%.6f,%.6f', $i, $start, $starts[$i + 1] ?? $runtime);
                }
                file_put_contents((string) $argv[(int) array_search('-segment_list', $argv, true) + 1], implode("\n", $lines) . "\n");

                return Result::success();
            }

            $from = (float) ($argv[(int) array_search('-ss', $argv, true) + 1] ?? 0);
            $to = $from + (float) ($argv[(int) array_search('-t', $argv, true) + 1] ?? 0);
            $lines = [];
            foreach ($blackScreens as [$start, $end]) {
                if ($start >= $from && $end <= $to) {
                    $lines[] = sprintf('black_start:%s black_end:%s black_duration:%s', $start - $from, $end - $from, $end - $start);
                }
            }
            $output = implode("\n", $lines);

            return Result::success();
        });

        return $runner;
    }

    private static function field(string $block, string $label): string
    {
        if (preg_match('/^' . preg_quote($label, '/') . ':\s*(.*)$/m', $block, $match) !== 1) {
            self::fail('The Before block names its ' . $label . '.');
        }

        return trim($match[1]);
    }

    /** Seconds from `mm:ss` or `h:mm:ss`, where the seconds may carry a fraction. */
    private static function seconds(string $clock): float
    {
        $seconds = 0.0;
        foreach (explode(':', $clock) as $part) {
            $seconds = $seconds * 60 + (float) $part;
        }

        return $seconds;
    }
}

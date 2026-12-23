<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Identity\JoinableStack;
use App\Library\Identity\JoinableStackProblem;
use App\Library\Identity\JoinableStackReader;
use App\Library\Rename\SidecarFiles;
use App\MediaProcessing\Joining\JoinedParts;
use App\MediaProcessing\Joining\PartJoiner;
use App\MediaProcessing\Joining\SubtitlePartJoiner;
use App\MediaProcessing\Pipeline\Models\PlannedName;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;
use App\MediaProcessing\Subtitles\Timing\SubtitleRetimer;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Contracts\Task;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedInstallPreparer;
use App\Tasks\Staging\StagedOutputHolder;
use App\Tasks\Staging\StagedOutputInstaller;
use App\Tasks\User\Manage\JoinVideoParts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\OutputTempPaths;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** What the task decides for each set of parts, and the files it hands to the installer. */
final class JoinVideoPartsTest extends TestCase
{
    use CreatesTemporaryDirectories;
    /** The step of a join that fails, "join" or "trim", or ''. */
    private string $failing = '';

    /** @var list<bool> Whether each trim was asked to cut at its marks. */
    private array $trimsExact = [];

    /** @var array<string, mixed> The task options of the run. */
    private array $taskOptions = [];

    private string $folder;
    private JoinableStack $stack;

    /** @var array<string, mixed> Overrides of part 2's audio track. */
    private array $secondAudio = [];

    /** mkvmerge's name for the audio of the parts. */
    private string $audioCodec = 'AAC';

    /** @var list<string> */
    private array $warnings = [];

    private string $leftOut = '';

    private string $trashRefusal = '';

    /** @var list<float> The latest each part can start, in seconds. */
    private array $latestStarts = [0.0, 14.026];
    private int $joins = 0;

    /** @var list<float> Where each part starts in the joined file, in seconds. */
    private array $joinedStarts = [0.0, 10.026];

    private string $finishedOutput = '';

    /** @var \Closure(): void|null Runs while mkvmerge would. */
    private ?\Closure $duringJoin = null;

    /** @var list<list<StagedFile>> */
    private array $installs = [];

    /** @var list<float>|null Where each part's own file starts in the joined file, in seconds, or null where that is its first picture. */
    private ?array $ownStarts = null;

    /** @var list<float> Where the trim found each stretch in the file it wrote, in seconds. */
    private array $placed = [];

    /** Where the video of the joined file starts, in seconds. */
    private float $videoStart = 0.0;

    /** The plan the run reads, as Choose Parts or Trim at the Joins sends it, or null for none. */
    private ?\App\Tasks\Plans\ChosenItemsEntry $planned = null;

    /** @var list<list<array{int, int}>> The stretches each trim was asked to cut out. */
    private array $trims = [];

    /** @var list<array<mixed>> The paths each identify was asked to read. */
    private array $identified = [];

    protected function setUp(): void
    {
        $this->folder = $this->createTemporaryDirectory('join-parts') . '/Movie (1999)';
        mkdir($this->folder . '/.tmp', 0777, true);
        foreach (['Movie (1999) - cd1.avi', 'Movie (1999) - cd2.avi'] as $name) {
            file_put_contents($this->folder . '/' . $name, $name);
        }
        $this->stack = JoinableStack::of(1, [1 => $this->path('Movie (1999) - cd1.avi'), 2 => $this->path('Movie (1999) - cd2.avi')], 'Movie (1999)');
    }

    /** The joined file waits by default, with part 2 archived and nothing installed. */
    public function testWithAutoAcceptOffTheJoinWaits(): void
    {
        $outcome = $this->outcome(autoAccept: false);

        self::assertTrue($outcome->isStaged());
        self::assertSame([], $this->installs);
        [$joined, $archive] = $outcome->stagedFiles;
        self::assertSame([StagedFileRole::Joined, $this->path('Movie (1999).mkv'), 18.05], [$joined->role, $joined->finalPath, $joined->lengthSeconds]);
        self::assertSame([StagedFileRole::Archive, OutputKind::TrashJoined, $this->path('Movie (1999) - cd2.avi')], [$archive->role, $archive->kind, $archive->tempPath]);
        self::assertSame(filesize($this->path('Movie (1999) - cd2.avi')), $archive->sourceSize);
        self::assertSame(filemtime($this->path('Movie (1999) - cd2.avi')), $archive->sourceMtime);
        // Part 1 goes to the trash last, so the row names its trash path and the part as it was.
        $partOne = $outcome->stagedFiles[2] ?? null;
        self::assertSame([StagedFileRole::ReplacedPart, $this->path('Movie (1999) - cd1.avi'), '/trash/Movie (1999) - cd1.avi'], [$partOne?->role, $partOne?->tempPath, $partOne?->finalPath]);
        self::assertSame([filesize($this->path('Movie (1999) - cd1.avi')), filemtime($this->path('Movie (1999) - cd1.avi'))], [$partOne?->sourceSize, $partOne?->sourceMtime]);
        self::assertSame(NameMark::fromStars('Joined 2 parts into Movie (1999).mkv, waiting in *Staged Files*'), $outcome->report?->summary);
        self::assertSame(
            [['text' => 'Movie (1999) - cd1.avi', 'title' => 'Starts at 0:00, 0:10 long'], ['text' => 'Movie (1999) - cd2.avi', 'title' => 'Starts at 0:10, 0:08 long']],
            $outcome->report->details[0]->items,
        );
        self::assertNull($outcome->reviewReason);
    }

    public function testWithAutoAcceptOnTheJoinIsInstalled(): void
    {
        $outcome = $this->outcome(autoAccept: true);

        self::assertTrue($outcome->changed);
        self::assertCount(1, $this->installs);
        self::assertSame('Joined 2 parts into Movie (1999).mkv', $outcome->report?->summary);
    }

    /**
     * Wait When Unsure holds a join with a part a fifth of the longest part or shorter, which may
     * be a sample or an extra, and installs a join whose parts are alike in length.
     */
    public function testWaitWhenUnsureHoldsAJoinWithAVeryShortPart(): void
    {
        $this->finishedOutput = 'wait-when-unsure';
        $this->joinedStarts = [0.0, 16.0];

        $outcome = $this->outcome(autoAccept: true);

        self::assertTrue($outcome->isStaged());
        self::assertSame([], $this->installs);
        self::assertSame(
            NameMark::fromStars('*Finished Output* is *Wait When Unsure*, and the part Movie (1999) - cd2.avi may be a sample or an extra, because it is 0:02 long, a fifth of the longest part or less, so the joined file waits in *Staged Files*.'),
            $outcome->reviewReason,
        );
    }

    public function testWaitWhenUnsureInstallsAJoinOfPartsAlikeInLength(): void
    {
        $this->finishedOutput = 'wait-when-unsure';

        $outcome = $this->outcome(autoAccept: true);

        self::assertTrue($outcome->changed);
        self::assertCount(1, $this->installs);
    }

    /** A mkvmerge warning stages the join whatever Finished Output says. */
    public function testAWarningWaitsForALookEvenWithAutoAcceptOn(): void
    {
        $this->warnings = ["The codec's private data does not match."];

        $outcome = $this->outcome(autoAccept: true);

        self::assertTrue($outcome->isStaged());
        self::assertSame([], $this->installs);
        self::assertSame("mkvmerge warned: The codec's private data does not match.", $outcome->reviewReason);
    }

    /** A track mkvmerge cannot read is in the parts alone, which go to the trash. */
    public function testATrackLeftOutWaitsForALookEvenWithAutoAcceptOn(): void
    {
        $this->leftOut = 'mkvmerge left out 1 subtitle track.';

        $outcome = $this->outcome(autoAccept: true);

        self::assertTrue($outcome->isStaged());
        self::assertSame([], $this->installs);
        self::assertSame('mkvmerge left out 1 subtitle track.', $outcome->reviewReason);
    }

    /** Text subtitles every part has become one, with the second part's times moved. */
    /** The parts are read with mkvmerge, never their subtitle files, whose loop once took the parts' variable. */
    public function testThePartsAndNotTheirSubtitlesAreRead(): void
    {
        $cue = "1\n00:00:01,000 --> 00:00:02,000\n";
        file_put_contents($this->path('Movie (1999) - cd1.en.srt'), $cue . "One\n");
        file_put_contents($this->path('Movie (1999) - cd2.en.srt'), $cue . "Two\n");

        $this->outcome(autoAccept: false);

        self::assertSame([[1 => $this->path('Movie (1999) - cd1.avi'), 2 => $this->path('Movie (1999) - cd2.avi')]], $this->identified);
    }

    public function testTheSubtitlesAreJoinedWithTheSecondPartMoved(): void
    {
        $cue = "1\n00:00:01,000 --> 00:00:02,000\n";
        file_put_contents($this->path('Movie (1999) - cd1.en.srt'), $cue . "One\n");
        file_put_contents($this->path('Movie (1999) - cd2.en.srt'), $cue . "Two\n");

        $outcome = $this->outcome(autoAccept: false);

        [$subtitle, $joined] = $outcome->stagedFiles;
        self::assertSame([StagedFileRole::JoinedSidecar, OutputKind::Add, $this->path('Movie (1999).en.srt')], [$subtitle->role, $subtitle->kind, $subtitle->finalPath]);
        self::assertSame(StagedFileRole::Joined, $joined->role);
        self::assertSame(
            "1\n00:00:01,000 --> 00:00:02,000\nOne\n\n2\n00:00:11,026 --> 00:00:12,026\nTwo\n",
            file_get_contents($subtitle->tempPath),
        );
        self::assertSame(
            ['Movie (1999) - cd2.avi', 'Movie (1999) - cd1.en.srt', 'Movie (1999) - cd2.en.srt', 'Movie (1999) - cd1.avi'],
            array_map(static fn(StagedFile $file): string => basename($file->tempPath), array_slice($outcome->stagedFiles, 2)),
        );
    }

    /**
     * Trim at the Joins cuts the marked stretch out of the joined file and out of its subtitles at
     * the times the trim kept, and the report says what it cut out and carries the trimmed file's
     * timeline with the join where part 2 now starts, so a second trim opens on the output.
     */
    public function testTrimAtTheJoinsCutsTheMarkedStretchOutOfTheFileAndItsSubtitles(): void
    {
        file_put_contents($this->path('Movie (1999) - cd1.en.srt'), "1\n00:00:01,000 --> 00:00:02,000\nOne\n\n2\n00:00:05,500 --> 00:00:06,500\nRecap\n");
        file_put_contents($this->path('Movie (1999) - cd2.en.srt'), "1\n00:00:01,000 --> 00:00:02,000\nTwo\n");
        $this->planned = new \App\Tasks\Plans\ChosenItemsEntry(40, $this->path('Movie (1999) - cd1.avi'), [['id' => 'part:1', 'kept' => true], ['id' => 'part:2', 'kept' => true]], [[5000, 7000]]);

        $outcome = $this->outcome(autoAccept: false);

        self::assertSame([[[5000, 7000]]], $this->trims);
        [$subtitle, $joined] = $outcome->stagedFiles;
        self::assertSame([$this->folder . '/.tmp/trimmed.mkv', 16.05], [$joined->tempPath, $joined->lengthSeconds]);
        self::assertSame("1\n00:00:01,000 --> 00:00:02,000\nOne\n\n2\n00:00:09,026 --> 00:00:10,026\nTwo\n", file_get_contents($subtitle->tempPath));
        self::assertContains(NameMark::of('Trim at the Joins') . ' cut out 0:05 to 0:07 of the parts joined whole.', array_column($outcome->report->details ?? [], 'text'));
        $timeline = $outcome->report?->adjustmentOf('timeline') ?? [];
        self::assertSame([16.05, [8.026], [[0.0, 5.0], [7.0, 18.05]], [[5000, 7000]]], [$timeline['duration'] ?? null, $timeline['joins'] ?? null, $timeline['kept'] ?? null, $timeline['trims'] ?? null]);
    }

    /**
     * The marks of a trim count from the start of the video and the times of a subtitle from the start of
     * the file, so in a join whose video starts half a second after its sound the subtitle is cut half a
     * second later than the marks, and the timeline keeps the stretches in the video's times.
     */
    public function testASubtitleOfAJoinWhoseVideoStartsAfterItsSoundIsCutInTheFilesTimes(): void
    {
        $this->videoStart = 0.5;
        file_put_contents($this->path('Movie (1999) - cd1.en.srt'), "1\n00:00:05,100 --> 00:00:05,400\nLast\n\n2\n00:00:07,100 --> 00:00:07,400\nRecap\n\n3\n00:00:07,500 --> 00:00:08,000\nFirst\n");
        file_put_contents($this->path('Movie (1999) - cd2.en.srt'), "1\n00:00:01,000 --> 00:00:02,000\nTwo\n");
        $this->planned = new \App\Tasks\Plans\ChosenItemsEntry(40, $this->path('Movie (1999) - cd1.avi'), [['id' => 'part:1', 'kept' => true], ['id' => 'part:2', 'kept' => true]], [[5000, 7000]]);

        $outcome = $this->outcome(autoAccept: false);

        self::assertSame("1\n00:00:05,100 --> 00:00:05,400\nLast\n\n2\n00:00:05,500 --> 00:00:06,000\nFirst\n\n3\n00:00:09,026 --> 00:00:10,026\nTwo\n", file_get_contents($outcome->stagedFiles[0]->tempPath));
        self::assertSame([[0.0, 5.0], [7.0, 18.05]], ($outcome->report?->adjustmentOf('timeline') ?? [])['kept'] ?? null);
    }

    /**
     * The subtitle of part 2 counts from the start of its file, half a second before its first picture here,
     * where mkvmerge marks the part and the dialog draws the join. Joined at the mark, it stood 13 frames
     * late on a lab guest.
     */
    public function testTheSubtitleOfALaterPartCountsFromTheStartOfItsFile(): void
    {
        file_put_contents($this->path('Movie (1999) - cd1.en.srt'), "1\n00:00:01,000 --> 00:00:02,000\nOne\n");
        file_put_contents($this->path('Movie (1999) - cd2.en.srt'), "1\n00:00:01,000 --> 00:00:02,000\nTwo\n");
        $this->ownStarts = [0.0, 9.526];

        self::assertSame("1\n00:00:01,000 --> 00:00:02,000\nOne\n\n2\n00:00:10,526 --> 00:00:11,526\nTwo\n", file_get_contents($this->outcome(autoAccept: false)->stagedFiles[0]->tempPath));
    }

    /** In a trimmed join it counts from there too, and stands where the trim found its stretch in the file. */
    public function testTheSubtitleOfATrimmedJoinIsPlacedWhereItsStretchWasFound(): void
    {
        file_put_contents($this->path('Movie (1999) - cd1.en.srt'), "1\n00:00:01,000 --> 00:00:02,000\nOne\n");
        file_put_contents($this->path('Movie (1999) - cd2.en.srt'), "1\n00:00:01,000 --> 00:00:02,000\nTwo\n");
        $this->ownStarts = [0.0, 9.526];
        $this->planned = new \App\Tasks\Plans\ChosenItemsEntry(40, $this->path('Movie (1999) - cd1.avi'), [['id' => 'part:1', 'kept' => true], ['id' => 'part:2', 'kept' => true]], [[5000, 7000]]);
        $this->placed = [0.0, 5.03];
        $outcome = $this->outcome(autoAccept: false);

        self::assertSame("1\n00:00:01,000 --> 00:00:02,000\nOne\n\n2\n00:00:08,556 --> 00:00:09,556\nTwo\n", file_get_contents($outcome->stagedFiles[0]->tempPath));
        self::assertSame([8.056], ($outcome->report?->adjustmentOf('timeline') ?? [])['joins'] ?? null, 'the join line stays on the first picture of part 2');
    }

    /** Trim at the Joins cuts at its marks with Exact Cuts, which is on unless the run turns it off, and the row says what it re-encoded. */
    public function testTrimAtTheJoinsCutsAtItsMarksUnlessExactCutsIsOff(): void
    {
        $this->planned = new \App\Tasks\Plans\ChosenItemsEntry(40, $this->path('Movie (1999) - cd1.avi'), [['id' => 'part:1', 'kept' => true], ['id' => 'part:2', 'kept' => true]], [[5000, 7000]]);

        $outcome = $this->outcome(autoAccept: false);
        self::assertSame([true], $this->trimsExact);
        self::assertContains(NameMark::of('Exact Cuts') . ' re-encoded 1.2 seconds at 0:05.0 and 0.8 seconds at 0:07.0.', array_column($outcome->report->details ?? [], 'text'));

        $this->taskOptions = ['exact_cuts' => false];
        $this->outcome(autoAccept: false);
        self::assertSame([true, false], $this->trimsExact);
    }

    /** The claim on part 1 holds the later part and every part's subtitles, which the join sends to the trash. */
    public function testTheClaimHoldsEveryFileTheJoinTakes(): void
    {
        $cue = "1\n00:00:01,000 --> 00:00:02,000\n";
        file_put_contents($this->path('Movie (1999) - cd1.en.srt'), $cue . "One\n");
        file_put_contents($this->path('Movie (1999) - cd2.en.srt'), $cue . "Two\n");
        $claimed = [];
        $queue = self::createStub(\App\Tasks\Jobs\TaskQueueRepository::class);
        $queue->method('tryClaimFileForProcessing')->willReturnCallback(static function (int $jobId, int $mediaFileId, ?string $path, array $along = []) use (&$claimed): Result {
            $claimed = $along;

            return Result::successWithBool(true);
        });
        $task = $this->task(dryRun: false);
        $item = $this->item('Movie (1999) - cd1.avi', false);
        $batch = new \App\Tasks\Batch\Models\BatchContext([$item]);
        $batch->setFileMutationClaim(new \App\Tasks\Batch\Locking\FileMutationClaim(
            $queue,
            FileTransferFactory::silentLogger(),
            85,
            new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()),
        ));
        (new \ReflectionProperty(\App\Tasks\Batch\Processors\AbstractBatchProcessor::class, 'currentBatch'))->setValue($task, $batch);

        self::outcomeOf($task->processItem($item));

        $names = array_map(static fn(mixed $path): string => basename(is_string($path) ? $path : ''), $claimed);
        sort($names);
        self::assertSame(['Movie (1999) - cd1.en.srt', 'Movie (1999) - cd2.avi', 'Movie (1999) - cd2.en.srt'], $names);
    }

    /** A part past ten hours cannot have its subtitle moved there, so nothing is joined. */
    #[TestWith([36_000.0, 0])]
    #[TestWith([36_000.5, 1])]
    public function testASubtitlePastTenHoursIsRefusedBeforeTheJoin(float $start, int $refused): void
    {
        $cue = "1\n00:00:01,000 --> 00:00:02,000\n";
        file_put_contents($this->path('Movie (1999) - cd1.en.srt'), $cue . "One\n");
        file_put_contents($this->path('Movie (1999) - cd2.en.srt'), $cue . "Two\n");
        $this->latestStarts = [0.0, $start];

        $outcome = $this->outcome(autoAccept: false);

        self::assertSame(1 - $refused, $this->joins);
        self::assertSame(
            $refused === 1 ? 'Movie (1999) - cd2.en.srt would start more than ten hours in, so the parts are not joined' : NameMark::fromStars('Joined 2 parts into Movie (1999).mkv, waiting in *Staged Files*'),
            $outcome->report?->summary,
        );
    }

    /** A part past ten hours with no subtitle text has nothing to move. */
    public function testAnEmptySubtitlePastTenHoursDoesNotRefuse(): void
    {
        file_put_contents($this->path('Movie (1999) - cd1.en.srt'), "1\n00:00:01,000 --> 00:00:02,000\nOne\n");
        file_put_contents($this->path('Movie (1999) - cd2.en.srt'), '');
        $this->latestStarts = [0.0, 40_000.0];

        self::assertTrue($this->outcome(autoAccept: false)->isStaged());
    }

    /** @param array<string, string> $files */
    #[DataProvider('subtitleRefusals')]
    public function testASubtitleSetThatCannotBeJoinedLeavesThePartsWhole(array $files, string $summary): void
    {
        foreach ($files as $name => $text) {
            file_put_contents($this->path($name), $text);
        }

        $outcome = $this->outcome(autoAccept: false);

        self::assertTrue($outcome->isSkipped());
        self::assertSame($summary, $outcome->report?->summary);
        self::assertSame(0, $this->joins);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function subtitleRefusals(): iterable
    {
        $cue = "1\n00:00:01,000 --> 00:00:02,000\nOne\n";
        yield 'images' => [
            ['Movie (1999) - cd1.idx' => '', 'Movie (1999) - cd1.sub' => '', 'Movie (1999) - cd2.idx' => '', 'Movie (1999) - cd2.sub' => ''],
            'Movie (1999) - cd1.idx holds images and cannot be joined, so the parts are not joined',
        ];
        yield 'one part alone' => [
            ['Movie (1999) - cd1.en.srt' => $cue],
            'Part 2 has no subtitle to match Movie (1999) - cd1.en.srt, so the parts are not joined',
        ];
        yield 'another format' => [
            ['Movie (1999) - cd1.smi' => 'x', 'Movie (1999) - cd2.smi' => 'x'],
            'Movie (1999) - cd1.smi is in a subtitle format that cannot be joined, so the parts are not joined',
        ];
        yield 'no times' => [
            ['Movie (1999) - cd1.en.srt' => $cue, 'Movie (1999) - cd2.en.srt' => 'x'],
            'Movie (1999) - cd1.en.srt holds no times that can be read, so the parts are not joined',
        ];
        yield 'styles' => [
            ['Movie (1999) - cd1.vtt' => "WEBVTT\n\n00:01.000 --> 00:02.000\nOne\n", 'Movie (1999) - cd2.vtt' => "WEBVTT\n\nSTYLE\n::cue {}\n\n00:01.000 --> 00:02.000\nOne\n"],
            'The parts\' Movie (1999) - cd1.vtt subtitles have different styles, so the parts are not joined',
        ];
    }

    /** @param array<string, mixed> $audio */
    #[DataProvider('trackDifferences')]
    public function testTheTrackThatDiffersIsNamed(array $audio, string $summary): void
    {
        $this->secondAudio = $audio;

        $outcome = $this->outcome(autoAccept: true);

        self::assertTrue($outcome->isSkipped());
        self::assertSame($summary, $outcome->report?->summary);
        self::assertSame(0, $this->joins);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function trackDifferences(): iterable
    {
        yield 'codec' => [['codec' => 'AC-3'], 'Audio track 1 is AAC in part 1 and AC-3 in part 2, so the parts are not joined'];
        yield 'type' => [['type' => 'subtitles'], 'Track 2 is audio in part 1 and subtitle in part 2, so the parts are not joined'];
        yield 'channels' => [['properties' => ['audio_channels' => 6, 'audio_sampling_frequency' => 48000]], 'Audio track 1 has 2 channels in part 1 and 6 in part 2, so the parts are not joined'];
        yield 'sample rate' => [['properties' => ['audio_channels' => 2, 'audio_sampling_frequency' => 44100]], 'Audio track 1 is sampled at 48000 Hz in part 1 and 44100 Hz in part 2, so the parts are not joined'];
        yield 'count' => [['drop' => true], 'Part 2 has 1 track and part 1 has 2, so the parts are not joined'];
    }

    /** mkvmerge would fail such a join only once it runs, so the parts are asked about before it, in a dry run too. */
    #[DataProvider('audioThatIsNotJoined')]
    public function testAudioThatMkvmergeCannotAppendIsNamedBeforeTheJoin(string $codec, string $summary, string $step, string $extension = 'avi'): void
    {
        $this->audioCodec = $codec;
        $this->stack = JoinableStack::of(1, [1 => $this->path('Movie (1999) - cd1.' . $extension), 2 => $this->path('Movie (1999) - cd2.' . $extension)], 'Movie (1999)');
        foreach ([false, true] as $dryRun) {
            $outcome = $this->outcome(autoAccept: true, name: 'Movie (1999) - cd1.' . $extension, dryRun: $dryRun);

            self::assertTrue($outcome->isSkipped());
            self::assertSame($summary, $outcome->report?->summary);
            self::assertStringContainsString($step, $outcome->report->details[0]->text);
        }
        self::assertSame(0, $this->joins);
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string, 3?: string}> */
    public static function audioThatIsNotJoined(): iterable
    {
        yield 'FLAC in an MKV' => ['FLAC', 'These parts have FLAC audio, which cannot be joined', 'take out the FLAC track with ', 'mkv'];
        yield 'FLAC in an AVI' => ['unsupported (0xf1ac)', 'These parts have FLAC audio, which cannot be joined', 'with another program'];
        yield 'WMA in an AVI' => ['unsupported (0x0161)', 'These parts have WMA audio, which cannot be joined', 'with another program'];
        yield 'a format with no name' => ['unsupported (0x1234)', 'These parts have audio that mkvmerge cannot read, so they cannot be joined', 'with another program'];
    }

    #[DataProvider('stackProblems')]
    public function testAStackThatCannotBeJoinedSaysWhy(JoinableStackProblem $problem, string $detail, string $summary): void
    {
        $this->stack = JoinableStack::problem($problem, $detail);

        $outcome = $this->outcome(autoAccept: true);

        self::assertFalse($outcome->changed);
        self::assertSame($summary, $outcome->report?->summary);
    }

    /** @return iterable<string, array{JoinableStackProblem, string, string}> */
    public static function stackProblems(): iterable
    {
        yield 'not indexed' => [JoinableStackProblem::NotIndexed, '', 'The file is not in the library yet'];
        yield 'alone' => [JoinableStackProblem::NoStack, '', 'No other part is in the folder'];
        yield 'ambiguous' => [JoinableStackProblem::Ambiguous, '', 'More than one file could be the same part'];
        yield 'another title' => [JoinableStackProblem::LibraryDiffers, 'M - cd2.avi', 'M - cd2.avi is not a part of the same film or episode in the library, so the parts are not joined'];
        yield 'another spelling' => [JoinableStackProblem::LooseSibling, 'M - cd10.avi', 'M - cd10.avi could be another part, so the parts are not joined'];
        yield 'a gap' => [JoinableStackProblem::MissingPart, '2', 'Part 2 is missing, so the parts are not joined'];
        yield 'no name' => [JoinableStackProblem::NoName, '', 'The name holds only the part number'];
    }

    public function testALaterPartIsLeftForPartOne(): void
    {
        $this->stack = JoinableStack::of(2, [1 => $this->path('Movie (1999) - cd1.avi'), 2 => $this->path('Movie (1999) - cd2.avi')], 'Movie (1999)');

        self::assertSame('Joins with part 1, Movie (1999) - cd1.avi', $this->outcome(autoAccept: true, name: 'Movie (1999) - cd2.avi')->report?->summary);
        self::assertSame(0, $this->joins);
    }

    /** A run over the folder reaches part 2 after part 1 consumed it, until the next batch. */
    public function testAPartTheRunJoinedNamesTheJoinedFile(): void
    {
        $task = $this->task(dryRun: false);
        self::assertTrue(self::outcomeOf($task->processItem($this->item('Movie (1999) - cd1.avi', autoAccept: true)))->changed);

        $result = $task->processItem($this->item('Movie (1999) - cd2.avi', autoAccept: true));
        self::assertSame('Joined into Movie (1999).mkv', self::outcomeOf($result)->report?->summary);

        $task->processBatch(new BatchContext([]));
        self::assertNotSame('Joined into Movie (1999).mkv', self::outcomeOf($task->processItem($this->item('Movie (1999) - cd2.avi', autoAccept: true)))->report?->summary);
    }

    public function testATakenNameLeavesThePartsWhole(): void
    {
        file_put_contents($this->path('Movie (1999).mkv'), 'another version');

        $outcome = $this->outcome(autoAccept: true);

        self::assertSame('A file named Movie (1999).mkv is already in the folder, so the parts are not joined', $outcome->report?->summary);
        self::assertSame(0, $this->joins);
    }

    public function testATakenSubtitleNameLeavesThePartsWhole(): void
    {
        $cue = "1\n00:00:01,000 --> 00:00:02,000\nOne\n";
        foreach (['Movie (1999) - cd1.en.srt', 'Movie (1999) - cd2.en.srt', 'Movie (1999).en.srt'] as $name) {
            file_put_contents($this->path($name), $cue);
        }

        self::assertSame('A file named Movie (1999).en.srt is already in the folder, so the parts are not joined', $this->outcome(autoAccept: true)->report?->summary);
    }

    public function testAnUnavailableTrashRefusesBeforeAnythingIsJoined(): void
    {
        $this->trashRefusal = 'the share is away';

        $result = $this->task(dryRun: false)->processItem($this->item('Movie (1999) - cd1.avi', autoAccept: true));

        self::assertTrue($result->isFileSystemFailure());
        self::assertSame('The trash is unavailable for the parts', FileReport::failure($result)->summary);
        self::assertSame(0, $this->joins);
    }

    public function testADryRunReportsTheJoinAndWritesNothing(): void
    {
        $before = scandir($this->folder);

        $outcome = self::outcomeOf($this->task(dryRun: true)->processItem($this->item('Movie (1999) - cd1.avi', autoAccept: true)));

        self::assertTrue($outcome->wouldChange);
        self::assertSame('Would join 2 parts into Movie (1999).mkv', $outcome->report?->summary);
        self::assertSame(0, $this->joins);
        self::assertSame($before, scandir($this->folder));
    }

    /** The parts go to the trash, so a file that replaced one during the join must not. */
    public function testAPartThatChangedDuringTheJoinFailsAndLeavesNoOutput(): void
    {
        $this->duringJoin = function (): void {
            file_put_contents($this->path('Movie (1999) - cd2.avi'), 'a longer replacement of the second part');
        };

        $result = $this->task(dryRun: false)->processItem($this->item('Movie (1999) - cd1.avi', autoAccept: true));

        self::assertTrue($result->isFailure());
        self::assertSame('A part changed while the parts were joined', $result->getMessage());
        self::assertSame([], glob($this->folder . '/.tmp/*'));
        self::assertSame([], $this->installs);
    }

    /** A join or a trim that failed because a part was replaced meanwhile says so, and one whose parts are the same says what failed. */
    public function testAJoinAndATrimThatFailedSayThatAPartChanged(): void
    {
        foreach (['join' => 'Could not join the parts', 'trim' => 'Could not cut the marked stretches out of the joined file'] as $step => $own) {
            $this->failing = $step;
            $this->planned = $step === 'join' ? null : new \App\Tasks\Plans\ChosenItemsEntry(40, $this->path('Movie (1999) - cd1.avi'), [['id' => 'part:1', 'kept' => true], ['id' => 'part:2', 'kept' => true]], [[5000, 7000]]);
            foreach ([$own, 'A part changed while the parts were joined'] as $said) {
                $this->duringJoin = $said === $own ? null : function () use ($step, $own): void {
                    file_put_contents($this->path('Movie (1999) - cd2.avi'), str_repeat('another file, ', strlen($step . $own)));
                };

                self::assertSame($said, $this->task(dryRun: false)->processItem($this->item('Movie (1999) - cd1.avi', autoAccept: true))->getMessage());
                self::assertSame([], glob($this->folder . '/.tmp/*'));
            }
        }
    }

    public function testAFailedInstallLeavesNoOutput(): void
    {
        $installer = self::createStub(StagedOutputInstaller::class);
        $installer->method('install')->willReturn(Result::fileSystemFailure('refused'));

        $result = $this->task(dryRun: false, installer: $installer)->processItem($this->item('Movie (1999) - cd1.avi', autoAccept: true));

        self::assertSame('Could not install the joined file', FileReport::failure($result)->summary);
        self::assertSame([], glob($this->folder . '/.tmp/*'));
    }

    /** A label that differs is kept as part 1 has it, and named. */
    public function testADifferentLanguageIsNamedAndDoesNotRefuse(): void
    {
        $this->secondAudio = ['properties' => ['audio_channels' => 2, 'audio_sampling_frequency' => 48000, 'language' => 'fre']];

        $details = $this->outcome(autoAccept: true)->report->details ?? [];

        self::assertContains('Kept as in part 1: Audio track 1 language', array_map(static fn(FileReportDetail $detail): string => $detail->text, $details));
    }

    /** mkvmerge joins tracks by position, so the first audio would hold two languages. */
    public function testPartsWhoseLanguagesDifferWaitForALookEvenWithAutoAcceptOn(): void
    {
        $this->secondAudio = ['properties' => ['audio_channels' => 2, 'audio_sampling_frequency' => 48000, 'language' => 'jpn']];

        $outcome = $this->outcome(autoAccept: true);

        self::assertTrue($outcome->isStaged());
        self::assertSame([], $this->installs);
        self::assertSame('Audio track 1 is Undetermined in part 1 and Japanese in part 2.', $outcome->reviewReason);
    }

    public function testADryRunSaysThatTheJoinWouldWait(): void
    {
        $this->secondAudio = ['properties' => ['audio_channels' => 2, 'audio_sampling_frequency' => 48000, 'language' => 'jpn']];

        $details = self::outcomeOf($this->task(dryRun: true)->processItem($this->item('Movie (1999) - cd1.avi', autoAccept: true)))->report->details ?? [];

        self::assertContains(
            'Would wait in ' . NameMark::of('Staged Files') . '. Audio track 1 is Undetermined in part 1 and Japanese in part 2.',
            array_map(static fn(FileReportDetail $detail): string => $detail->text, $details),
        );
    }

    /** The rescan starts on, Trim at the Joins cuts at its marks, and the join waits for Accept. */
    public function testTheRunOptionsTheTaskStartsWith(): void
    {
        $attribute = (new \ReflectionClass(JoinVideoParts::class))->getAttributes(Task::class)[0]->newInstance();

        self::assertSame('always-wait', $attribute->defaults['finished_output'] ?? null);
        self::assertTrue($attribute->defaults['ask_connections_to_rescan'] ?? null);
        self::assertTrue($attribute->defaults['exact_cuts'] ?? null);
        self::assertSame(['skip_processed', 'include_extensions', 'finished_output', 'ask_connections_to_rescan', 'exact_cuts'], array_keys($attribute->defaults));
        self::assertSame(SearchMode::QUERY, $this->task(dryRun: false)->getDefaultSearchMode());
    }

    private function outcome(bool $autoAccept, string $name = 'Movie (1999) - cd1.avi', bool $dryRun = false): ProcessOutcome
    {
        return self::outcomeOf($this->task(dryRun: $dryRun)->processItem($this->item($name, $autoAccept)));
    }

    /** @param Result<mixed> $result */
    private static function outcomeOf(Result $result): ProcessOutcome
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        return $outcome;
    }

    private function item(string $name, bool $autoAccept): TaskRunFile
    {
        $item = new TaskRunFile($this->path($name));
        $item->setHoldsOutput(!$autoAccept);

        return $item;
    }

    private function path(string $name): string
    {
        return $this->folder . '/' . $name;
    }

    private function task(bool $dryRun, ?StagedOutputInstaller $installer = null): JoinVideoParts
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isDryRun')->willReturn($dryRun);
        $runOptions->method('getFinishedOutputValue')->willReturnCallback(fn(): string => $this->finishedOutput);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($runOptions);
        $logger = FileTransferFactory::silentLogger();
        $resultHandler = new ResultHandler($logger);
        $transfer = FileTransferFactory::sameDevice();

        $reader = self::createStub(JoinableStackReader::class);
        $reader->method('read')->willReturnCallback(fn(): Result => Result::successWithObject($this->stack));
        $fileInstaller = self::createStub(FileInstaller::class);
        $fileInstaller->method('planNewVersionPath')->willReturnCallback(
            static fn(TaskRunFile $file, ?string $extension, ?string $namedAfter): Result => Result::successWithObject(new PlannedName((string) $namedAfter, (string) $namedAfter)),
        );
        $trash = self::createStub(TrashPathProvider::class);
        $trash->method('unavailableReason')->willReturn($this->trashRefusal);
        $trash->method('getTrashFile')->willReturnCallback(static fn(string $path): Result => Result::successWithString('/trash/' . basename($path)));
        if ($installer === null) {
            $installer = self::createStub(StagedOutputInstaller::class);
            $installer->method('install')->willReturnCallback(function (array $files): Result {
                $this->installs[] = array_values(array_filter($files, static fn(mixed $file): bool => $file instanceof StagedFile));

                return Result::successWithObject(ProcessOutcome::changed());
            });
        }

        return new JoinVideoParts(
            $config,
            $logger,
            $resultHandler,
            $reader,
            $this->partJoiner(),
            new SubtitlePartJoiner(new SubtitleRetimer(), new SubtitleTextNormalizer(self::createStub(LoggerInterface::class))),
            new SidecarFiles($transfer, $resultHandler, FixedLongNameConfig::policy(), \Tests\Support\Library\OwedSidecarMovesFactory::repository()),
            $fileInstaller,
            $transfer,
            OutputTempPaths::under($this->folder . '/.tmp'),
            $trash,
            $installer,
            LiveFileQueryFactory::create(),
            new LanguageUtils(),
            self::createStub(StagedOutputHolder::class),
            $this->preparer(),
            $this->plans(),
            $this->runOptions(),
        );
    }

    private function runOptions(): \App\Tasks\Execution\TaskRunOptions
    {
        $options = new \App\Tasks\Execution\TaskRunOptions();
        $options->initialize($this->taskOptions);

        return $options;
    }

    private function plans(): \App\Tasks\Plans\TaskPlanRegistry
    {
        $plans = new \App\Tasks\Plans\TaskPlanRegistry();
        if ($this->planned !== null) {
            $plans->initialize(new \stdClass(), [$this->planned->path => $this->planned]);
        }

        return $plans;
    }

    /** A preparer that adds nothing, so the install gets the files the join staged. */
    private function preparer(): StagedInstallPreparer
    {
        $preparer = self::createStub(StagedInstallPreparer::class);
        $preparer->method('prepare')->willReturnCallback(static fn(array $files): Result => Result::successWithArray($files));

        return $preparer;
    }

    private function partJoiner(): PartJoiner
    {
        $video = ['type' => 'video', 'codec' => 'MPEG-4p2', 'properties' => ['pixel_dimensions' => '640x480']];
        $audio = ['type' => 'audio', 'codec' => $this->audioCodec, 'properties' => ['audio_channels' => 2, 'audio_sampling_frequency' => 48000]];
        $second = isset($this->secondAudio['drop']) ? [$video] : [$video, $this->secondAudio + $audio];

        $joiner = self::createStub(PartJoiner::class);
        $joiner->method('identify')->willReturnCallback(function (array $paths) use ($video, $audio, $second): Result {
            $this->identified[] = $paths;

            return Result::successWithArray([1 => ['tracks' => [$video, $audio]], 2 => ['tracks' => $second]]);
        });
        $joiner->method('latestStarts')->willReturnCallback(fn(): Result => Result::successWithArray($this->latestStarts));
        $joiner->method('join')->willReturnCallback(function (): Result {
            $this->joins++;
            $temp = $this->folder . '/.tmp/joined.mkv';
            file_put_contents($temp, 'joined');
            ($this->duringJoin ?? static function (): void {})();
            if ($this->failing === 'join') {
                @unlink($temp);

                return Result::commandFailure('mkvmerge could not join the parts');
            }

            return Result::successWithObject(new JoinedParts($temp, $this->joinedStarts, 18.05, $this->warnings, $this->leftOut, zeros: $this->ownStarts));
        });
        $joiner->method('discard')->willReturnCallback(static function (string $temp): void {
            @unlink($temp);
        });
        $joiner->method('trim')->willReturnCallback(function (JoinedParts $joined, array $parts, array $trims, bool $exactCuts = false): Result {
            /** @var list<array{int, int}> $trims */
            $this->trims[] = $trims;
            $this->trimsExact[] = $exactCuts;
            if ($this->failing === 'trim') {
                return Result::commandFailure('Could not read the keyframes of the joined file');
            }
            $temp = $this->folder . '/.tmp/trimmed.mkv';
            file_put_contents($temp, 'trimmed');

            return Result::successWithObject($joined->trimmedTo($temp, [[0.0, 5.0], [7.0, 18.05]], 16.05, $exactCuts ? NameMark::of('Exact Cuts') . ' re-encoded 1.2 seconds at 0:05.0 and 0.8 seconds at 0:07.0.' : '', $this->videoStart, $this->placed));
        });

        return $joiner;
    }
}

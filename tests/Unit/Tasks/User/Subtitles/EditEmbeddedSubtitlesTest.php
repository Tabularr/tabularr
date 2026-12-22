<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\MovLanguageRefusal;
use App\MediaProcessing\Subtitles\Editing\EditedTrackWriter;
use App\MediaProcessing\Subtitles\Embedding\EmbeddedTrackRewriter;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackRewrite;
use App\MediaProcessing\Subtitles\Extraction\SubtitleTrackText;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedTrackFacts;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Plans\VideoSubtitlePlan;
use App\Tasks\SubtitleApply\VideoSubtitlePlanAdmission;
use App\Tasks\User\Subtitles\EditEmbeddedSubtitles;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Subtitles\SubtitleCleanerFactory;
use Tests\Support\Subtitles\VideoSubtitlePlanAdmissionFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Edit Embedded Subtitles writes the cues a person left in the Edit step into each planned track of
 * a library video in one pass, and hands the new video to the install its sister tasks use.
 */
#[AllowMockObjectsWithoutExpectations]
#[CoversClass(EditEmbeddedSubtitles::class)]
final class EditEmbeddedSubtitlesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var Result<null>|null What the rewriter answers a dry run's question, success when null. */
    private ?Result $dryRunRefusal = null;

    private const string SRT = "1\n00:00:01,000 --> 00:00:02,000\nOne\n\n2\n00:00:03,000 --> 00:00:04,000\nTwo\n";

    private string $dir = '';
    /** @var list<list<TrackRewrite>> the rewrites of each mux */
    private array $muxes = [];
    /** @var list<string> the text of each track of the last mux */
    private array $muxed = [];
    /** @var list<string> each new video handed to the install */
    private array $installed = [];

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('edit-embedded');
    }

    public function testItRunsOnlyFromThePlanOfTheEditStep(): void
    {
        $task = (new TaskRegistry())->forClass(EditEmbeddedSubtitles::class);

        self::assertNotNull($task);
        self::assertSame('Edit Embedded Subtitles', $task->getLabel());
        self::assertSame(VideoSubtitlePlan::class, $task->getPlanClass());
        self::assertTrue($task->requiresPlan());
        self::assertSame(Schedulable::NeedsAPlan, $task->schedulable());
        self::assertSame(['mkv', 'mp4', 'm4v', 'mov'], $task->getDefaultOptions()['include_extensions']);
    }

    /** @return iterable<string, array{string}> */
    public static function videos(): iterable
    {
        foreach (['mkv', 'mp4', 'm4v', 'mov'] as $extension) {
            yield $extension => [$extension];
        }
    }

    /** Two edited tracks are written in one rewrite, and a track the plan does not name stays out of it. */
    #[DataProvider('videos')]
    public function testEveryEditedTrackOfAVideoIsWrittenInOnePass(string $extension): void
    {
        $file = $this->video($extension);
        $cues = $this->cues();

        $result = $this->task($file, [
            ['stream_order' => 2, 'unique_id' => '22', 'cues' => [[...$cues[0], 'text' => 'First'], $cues[1]]],
            ['stream_order' => 4, 'unique_id' => '44', 'cues' => [$cues[0], [...$cues[1], 'text' => 'Second']]],
        ])->processItem($file);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue()->changed);
        self::assertTrue($result->getValue()->needsUpdate);
        self::assertSame('Wrote 4 cues as they were edited into 2 subtitle tracks', $result->getValue()->report?->summary);
        self::assertCount(1, $this->muxes);
        self::assertSame([[2, '22'], [4, '44']], array_map(static fn(TrackRewrite $rewrite): array => [$rewrite->streamIndex, $rewrite->expectedUid], $this->muxes[0]));
        self::assertSame([str_replace('One', 'First', self::SRT), str_replace('Two', 'Second', self::SRT)], $this->muxed);
        self::assertSame([$this->dir . '/new.' . $extension], $this->installed);
        self::assertSame([], glob($this->dir . '/track-*'), 'The files written for the mux are removed.');
        self::assertSame(['uid:22', 'uid:44'], EmbeddedTrackFacts::of($file)->retimed, 'Each edited track waits for a person to check it again.');
    }

    public function testADryRunSaysWhatItWouldWriteAndChangesNothing(): void
    {
        $file = $this->video('mkv');
        $cues = $this->cues();

        $result = $this->task($file, [['stream_order' => 2, 'unique_id' => '22', 'cues' => [$cues[0]]]], dryRun: true)->processItem($file);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue()->wouldChange);
        self::assertSame('Would write 1 cue as it was edited into 1 subtitle track', $result->getValue()->report?->summary);
        self::assertSame([[], []], [$this->muxes, $this->installed]);
    }

    /** A dry run over a MOV the rewrite would skip for a language its table lacks says so, as the real run skips it. */
    public function testADryRunOverAMovTheRewriteWouldSkipIsTheRefusal(): void
    {
        $file = $this->video('mov');
        $this->dryRunRefusal = Result::invalidArgumentFailure('A MOV file cannot hold the language code "fil". Convert this video to MKV first', LogLevel::Info, MovLanguageRefusal::NotHeld);

        $result = $this->task($file, [['stream_order' => 2, 'unique_id' => '22', 'cues' => [$this->cues()[0]]]], dryRun: true)->processItem($file);

        self::assertNotNull(MovLanguageRefusal::in($result), $result->getMessage());
        self::assertSame([[], []], [$this->muxes, $this->installed]);
    }

    public function testCuesThatAreTheTracksOwnWriteNothing(): void
    {
        $file = $this->video('mkv');

        $result = $this->task($file, [['stream_order' => 2, 'unique_id' => '22', 'cues' => $this->cues()]])->processItem($file);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFalse($result->getValue()->hasEffect());
        self::assertSame('No cue of the subtitle tracks was edited', $result->getValue()->report?->summary);
        self::assertSame([], $this->muxes);
    }

    /** A track the person edited is written or named with the reason it was not, and a cue with no text is not counted as written. */
    public function testEachEditedTrackThatIsNotWrittenIsNamedWithItsReason(): void
    {
        $file = $this->video('mkv');
        $cues = $this->cues();

        $result = $this->task($file, [
            ['stream_order' => 2, 'unique_id' => '22', 'cues' => [[...$cues[0], 'text' => ''], [...$cues[1], 'text' => 'Second']]],
            ['stream_order' => 3, 'unique_id' => '33', 'cues' => $cues],
            ['stream_order' => 4, 'unique_id' => '44', 'cues' => [$cues[0]]],
        ], formats: ['srt', 'srt', 'sup'])->processItem($file);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('Wrote 1 cue as it was edited into 1 subtitle track', $result->getValue()->report?->summary);
        self::assertSame([
            'Subtitle 3 stays as it is, because Tabularr cannot write cues in its format, PGS.',
            'Subtitle 2 stays as it is, because it already holds the cues of the edit.',
        ], array_map(static fn(FileReportDetail $detail): string => $detail->text, $result->getValue()->report->details));

        $none = $this->task($file, [['stream_order' => 4, 'unique_id' => '44', 'cues' => [$cues[0]]]], formats: ['srt', 'srt', 'sup'])->processItem($file);
        self::assertTrue($none->isSuccess(), $none->getMessage());
        self::assertSame('Tabularr cannot write cues in the format of the subtitle tracks', $none->getValue()->report?->summary);
    }

    public function testAVideoThatChangedAfterTheStepReadItIsSkipped(): void
    {
        $file = $this->video('mkv');
        $task = $this->task($file, [['stream_order' => 2, 'unique_id' => '22', 'cues' => [$this->cues()[0]]]]);
        file_put_contents($file->getRealPath(), 'another video now');

        $result = $task->processItem($file);

        self::assertTrue($result->isSuccess() && $result->getValue()->isSkipped(), $result->getMessage());
        self::assertSame([], $this->muxes);
    }

    public function testATrackThatMovedInTheVideoIsNotWrittenInAnothersPlace(): void
    {
        $file = $this->video('mkv');

        $result = $this->task($file, [['stream_order' => 2, 'unique_id' => '99', 'cues' => [$this->cues()[0]]]])->processItem($file);

        self::assertTrue($result->isSuccess() && $result->getValue()->isSkipped(), $result->getMessage());
        self::assertSame([], $this->muxes);
    }

    private function video(string $extension): TaskRunFile
    {
        $path = $this->dir . '/Show - S01E01.' . $extension;
        file_put_contents($path, 'the video');

        return new TaskRunFile($path);
    }

    /** @return list<array{start: int, end: int, text: string, from: string}> */
    private function cues(): array
    {
        return array_map(
            static fn(array $cue): array => ['start' => $cue['start'], 'end' => $cue['end'], 'text' => $cue['text'], 'from' => $cue['key']],
            SubtitleCleanerFactory::cueEditor()->cues(self::SRT, 'track.srt')->getValue(),
        );
    }

    /**
     * @param list<array{stream_order: int, unique_id: string, cues: list<array{start: int, end: int, text: string, from: string}>}> $planned
     * @param array{string, string, string} $formats the file extension of each of the video's three subtitle tracks
     */
    private function task(TaskRunFile $file, array $planned, bool $dryRun = false, array $formats = ['srt', 'srt', 'srt']): EditEmbeddedSubtitles
    {
        $logger = FileTransferFactory::silentLogger();
        $handler = new ResultHandler($logger);
        $options = new RunOptions([]);
        $options->setScriptDefaults(['dry_run' => $dryRun]);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($options);
        $tracks = new SubtitleTrackCollection();
        foreach ([2, 3, 4] as $ordinal => $order) {
            $track = new SubtitleTrack();
            $track->setStreamOrder($order);
            $track->setSourcePosition($ordinal, 3);
            $track->setExtension($formats[$ordinal]);
            $track->setUid($order . $order);
            $tracks->add($track);
        }
        $provider = self::createStub(SubtitleTrackProvider::class);
        $provider->method('getTrackCollection')->willReturn(Result::successWithObject($tracks));
        $mkv = self::createStub(MkvMergeProvider::class);
        $mkv->method('getMetadataResult')->willReturn(Result::successWithArray(['tracks' => []]));
        $container = self::createStub(ContainerSubtitleTracks::class);
        $container->method('read')->willReturn(Result::successWithObject($tracks));
        $trackText = self::createStub(SubtitleTrackText::class);
        $trackText->method('read')->willReturn(Result::successWithString(self::SRT));
        $temps = self::createStub(OutputTempPathProvider::class);
        $count = 0;
        $temps->method('forSource')->willReturnCallback(function (string $source, ?string $extension = null) use (&$count): Result {
            return Result::successWithString($this->dir . '/track-' . ++$count . '.' . $extension);
        });
        $rewriter = self::createStub(EmbeddedTrackRewriter::class);
        $rewriter->method('checkInADryRun')->willReturnCallback(fn(): Result => $this->dryRunRefusal ?? Result::success());
        $rewriter->method('rewrite')->willReturnCallback(function (TaskRunFile $video, array $rewrites): Result {
            /** @var list<TrackRewrite> $rewrites */
            $this->muxes[] = $rewrites;
            $this->muxed = array_map(static fn(TrackRewrite $rewrite): string => (string) file_get_contents((string) $rewrite->contentPath), $rewrites);

            return Result::successWithString($this->dir . '/new.' . $video->getExtension());
        });
        $workflow = self::createStub(SubtitlesWorkflow::class);
        $workflow->method('finalize')->willReturnCallback(function (TaskRunFile $video, SubtitleTrackCollection $tracks, string $new): Result {
            $this->installed[] = $new;

            return Result::success();
        });

        return new EditEmbeddedSubtitles(
            $config,
            $logger,
            $handler,
            $this->admission($file, $planned),
            new EditedTrackWriter($trackText, SubtitleCleanerFactory::cueEditor(), $temps, FileTransferFactory::sameDevice(), $logger, $handler),
            $rewriter,
            $workflow,
            $provider,
            $mkv,
            $container,
            self::createStub(SubtitleHelper::class),
        );
    }

    /** @param list<array{stream_order: int, unique_id: string, cues: list<array{start: int, end: int, text: string, from: string}>}> $planned */
    private function admission(TaskRunFile $file, array $planned): VideoSubtitlePlanAdmission
    {
        return VideoSubtitlePlanAdmissionFactory::forPlan(VideoSubtitlePlanAdmissionFactory::planFor($file->getRealPath(), $planned));
    }
}

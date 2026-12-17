<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\TrackRemovalWriter;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Subtitles\RemoveNonEnglishSubtitles;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\ToolPaths;
use Tests\Support\UnreadSourceFactory;

/**
 * This task kept its languages in two places that disagreed.
 *
 * The detector counted any track that was not `en*` or `mul` as foreign. Including
 * `und`. And a foreign track triggered a remux. The remux it then ran was
 * `mkvmerge --subtitle-tracks eng,und,mul`, which *keeps* `und`. So a file whose only
 * "foreign" track was undetermined got remuxed, re-versioned and trashed to produce a
 * file with exactly the same tracks in it. Each half read correctly on its own; nothing
 * exercised the seam.
 *
 * Both now read one option, so they cannot disagree again. Every case here runs in dry
 * run: the point is which files this task *decides* to rewrite, and asserting that
 * without touching a real file is the whole idea.
 */
final class RemoveNonEnglishSubtitlesOptionsTest extends TestCase
{
    /** @var CommandRunner&Stub */
    private CommandRunner $execCommand;

    protected function setUp(): void
    {
        $this->execCommand = self::createStub(CommandRunner::class);
    }

    /**
 * @param list<string> $trackLanguages
 * @param array<string, mixed> $options
 * @return Result<mixed>
 */
    private function decide(array $trackLanguages, array $options = []): Result
    {
        $tracks = [];
        foreach ($trackLanguages as $language) {
            $tracks[] = new MediaInfoText(language: $language);
        }

        $mediainfo = self::createStub(MediaInfoService::class);
        $mediainfo->method('getMediaInfoWithInMemoryFallback')
            ->willReturn(Result::successWithObject(new MediaInfoRecord(textTracks: $tracks), 'ok'));

        // Dry run stops the task the moment it has decided to rewrite, so nothing here
        // ever runs mkvmerge or touches a file.
        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('isDryRun')->willReturn(true);

        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);

        $installer = self::createStub(FileInstaller::class);
        $installer->method('planNewVersionPath')->willReturn(Result::success());

        $task = new RemoveNonEnglishSubtitles(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $mediainfo,
            $installer,
            $runOptions,
            new LanguageUtils(),
            new TrackRemovalWriter(self::createStub(ResultHandler::class), $installer, self::createStub(OutputTempPathProvider::class), $this->execCommand, ToolPaths::offPath(), self::createStub(FfmpegProcessor::class), $masterOptions, UnreadSourceFactory::reading()),
            new LanguageMatcher(new LanguageUtils()),
            \Tests\Support\Tasks\LiveFileQueryFactory::create(),
            new \App\Tasks\Plans\TaskPlanRegistry(),
        );

        return $task->processItem(new TaskRunFile('/library/Movie.mkv'));
    }

    /**
 * @param list<string> $trackLanguages
 * @param array<string, mixed> $options
 */
    private function assertWouldRewrite(array $trackLanguages, string $message, array $options = []): void
    {
        // A dry-run decision to act is a would-change outcome, and finding nothing to do
        // is a no-op.
        $result = $this->decide($trackLanguages, $options);
        self::assertTrue($result->isSuccess(), $message);
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->wouldChange, $message);
    }

    /**
 * @param list<string> $trackLanguages
 * @param array<string, mixed> $options
 */
    private function assertWouldLeaveAlone(array $trackLanguages, string $message, array $options = []): void
    {
        $result = $this->decide($trackLanguages, $options);
        self::assertTrue($result->isSuccess(), $message);
        self::assertInstanceOf(ProcessOutcome::class, $result->getValue());
        self::assertFalse($result->getValue()->changed);
        self::assertFalse($result->getValue()->wouldChange);
        self::assertNotNull($result->getValue()->report);
    }

    /** The bug: `und` was removable to the detector and kept by the command. */
    public function testAnUndeterminedTrackNoLongerTriggersAPointlessRewrite(): void
    {
        $this->assertWouldLeaveAlone(
            ['eng', 'und'],
            'the remux kept `und` anyway, so deciding to remux only churned the file',
        );
    }

    /** A genuinely foreign track is still removed. The fix must not blunt the task. */
    public function testAForeignTrackStillTriggersARewrite(): void
    {
        $this->assertWouldRewrite(['eng', 'fre'], 'French is not in the keep list');
    }

    public function testTracksThatAreAllKeptAreLeftAlone(): void
    {
        $this->assertWouldLeaveAlone(['eng', 'en-US', 'mul'], 'every track is kept, so there is nothing to do');
    }

    /** `en` must match `eng` / `en-US`: prefix semantics, as the original had. */
    public function testKeepMatchingIsByPrefix(): void
    {
        $this->assertWouldLeaveAlone(['en-US'], 'en-US starts with en');
        $this->assertWouldRewrite(['enm'], 'enm (Middle English) also starts with en — prefix matching is deliberate', ['languages_to_keep' => ['eng']]);
    }

    public function testTheKeepListOptionChangesTheDecision(): void
    {
        $this->assertWouldLeaveAlone(
            ['eng', 'fre'],
            'French is kept once it is asked for',
            ['languages_to_keep' => ['en', 'fre']],
        );
        $this->assertWouldRewrite(
            ['eng', 'mul'],
            'mul is foreign once it is dropped from the keep list',
            ['languages_to_keep' => ['en']],
        );
    }

    /**
 * An empty tag-input must not read as "keep no subtitles at all". That would
 * strip every track from every file it touched.
 */
    public function testAnEmptyKeepListFallsBackToTheDefaultRatherThanStrippingEverything(): void
    {
        $this->assertWouldLeaveAlone(
            ['eng'],
            'an empty list is not an instruction to delete every subtitle track',
            ['languages_to_keep' => []],
        );
    }

    /** A track with no language at all is not evidence of anything. */
    public function testUntaggedTracksAreIgnored(): void
    {
        $this->assertWouldLeaveAlone([], 'no tracks, nothing to do');
    }

    /** A dry run names the tracks a real run would remove, in the words the monitor shows. */
    public function testADryRunReportsTheTracksItWouldRemove(): void
    {
        $outcome = $this->decide(['eng', 'fre', 'spa', ''], ['remove_untagged' => true])->getValue();

        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertNotNull($outcome->report);
        $report = $outcome->report->toJson();
        self::assertStringContainsString('Would remove 3 subtitle tracks', $report);
        self::assertStringContainsString('French', $report);
        self::assertStringContainsString('Spanish', $report);
        self::assertStringContainsString('Undetermined', $report);
    }
}

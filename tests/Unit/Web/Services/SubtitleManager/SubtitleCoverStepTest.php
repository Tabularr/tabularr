<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Cover\CoverBoxStyle;
use App\MediaProcessing\Subtitles\Cover\CoverTaskOptions;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\Tasks\SubtitleApply\SubtitleApplyRequest;
use App\Tasks\SubtitleApply\SubtitleApplyRoute;
use App\Tasks\SubtitleApply\SubtitleApplyRouting;
use App\Tasks\User\Subtitles\CoverBurnedInSubtitles;
use App\Web\Presenters\Diff\CueDiffNote;
use App\Web\Presenters\Diff\CueDiffRow;
use App\Web\Services\SubtitleManager\SubtitleCoverStep;
use App\Web\Services\SubtitleManager\SubtitleDiffKinds;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Subtitles\BuildsSubtitleCleanStep;
use Tests\Support\Subtitles\BuildsSubtitlePreview;
use Tests\Support\Subtitles\CoverPreviewFactory;
use Tests\Support\Tasks\TaskKeys;

/** The Cover panel previews the focused SRT with the run options and carries the script the Apply writes. */
final class SubtitleCoverStepTest extends TestCase
{
    use BuildsSubtitleCleanStep;
    use BuildsSubtitlePreview;

    private const string CUES = "1\n00:00:01,000 --> 00:00:02,000\nHello.\n\n2\n00:00:02,900 --> 00:00:04,000\nWorld.\n\n3\n00:00:09,000 --> 00:00:10,000\n{\\an8}A sign.\n";

    protected function setUp(): void
    {
        $this->buildLibrary();
    }

    protected function tearDown(): void
    {
        $this->closeLibraryDatabases();
    }

    public function testTheFocusedSidecarCarriesTheScriptTheDiffAndItsFingerprint(): void
    {
        [$key, $request, $routing, $inventory, $path] = $this->routed(self::CUES, [CoverTaskOptions::BOTTOM_MARGIN => 15, CoverTaskOptions::FIX_FIRST => false]);

        $step = $this->step()->panel($request, $routing, $inventory, [], '', '');

        self::assertSame($key, $step['focus']);
        self::assertSame('ready', $step['panel']['state']);
        self::assertSame('', $step['panel']['reason']);
        self::assertStringContainsString(',2,10,10,15,1', $step['panel']['script']);
        self::assertSame(15, $step['panel']['cover']['bottomMargin']);
        self::assertSame(CoverBoxStyle::SCRIPT_HEIGHT, $step['panel']['cover']['scriptHeight']);
        self::assertSame(15, $step['panel']['options']['values'][CoverTaskOptions::BOTTOM_MARGIN]);
        self::assertNotNull($step['panel']['diff']);
        self::assertCount(3, $step['panel']['diff']->rows);
        self::assertTrue($step['panel']['diff']->rows[2]->top);
        self::assertSame(9500, $step['panel']['diff']->rows[2]->jumpMs);
        self::assertSame((int) filesize($path), $step['results'][$key]['fingerprint']['size'] ?? null);
        self::assertTrue($step['results'][$key]['changed']);
        $boxes = substr_count($step['panel']['script'], "\nDialogue:");
        self::assertSame($boxes === 1 ? '1 box' : $boxes . ' boxes', $step['results'][$key]['chips'][0]['text']);
    }

    public function testAClosedGapMarksItsRowBridgedAndCountsOnTheChips(): void
    {
        [$key, $request, $routing, $inventory] = $this->routed(self::CUES, [CoverTaskOptions::FIX_FIRST => false, CoverTaskOptions::CLOSE_GAPS => true]);

        $step = $this->step()->panel($request, $routing, $inventory, [], $key, '');

        self::assertNotNull($step['panel']['diff']);
        $bridged = array_values(array_filter($step['panel']['diff']->rows, static fn(CueDiffRow $row): bool => in_array(SubtitleDiffKinds::BRIDGED, $row->kinds, true)));
        self::assertNotSame([], $bridged);
        self::assertEquals(new CueDiffNote('Close Box Gaps', CoverTaskOptions::CLOSE_GAPS), $bridged[0]->notes[0]);
        self::assertSame('Bridged', $bridged[0]->after[0]->mark);
        self::assertStringEndsWith('closed', $step['results'][$key]['chips'][1]['text']);
    }

    /** A double-click plays a row from where its box appears, which Box Lead Time puts before the line. */
    public function testARowStartsWhereItsBoxAppears(): void
    {
        [$key, $request, $routing, $inventory] = $this->routed(self::CUES, [CoverTaskOptions::FIX_FIRST => false, CoverTaskOptions::START_EARLIER => 300]);

        $step = $this->step()->panel($request, $routing, $inventory, [], $key, '');

        self::assertNotNull($step['panel']['diff']);
        $first = $step['panel']['diff']->rows[0];
        self::assertSame(1000, $first->before[0]->startMs);
        self::assertSame(700, $first->after[0]->startMs);
        self::assertSame(700, $first->startMs);
        self::assertSame(1500, $first->jumpMs, 'Jump to Cue still stops in the middle of the line the box covers.');
    }

    public function testASubtitleWithNoTextHasNothingToCover(): void
    {
        [$key, $request, $routing, $inventory] = $this->routed("1\n00:00:01,000 --> 00:00:02,000\n<i></i>\n", [CoverTaskOptions::FIX_FIRST => false]);

        $step = $this->step()->panel($request, $routing, $inventory, [], $key, '');

        self::assertNull($step['panel']['diff']);
        self::assertSame('Nothing to cover', $step['results'][$key]['chips'][0]['text']);
        self::assertFalse($step['results'][$key]['changed']);
    }

    /**
     * @param array<string, mixed> $options
     * @return array{string, SubtitleApplyRequest, SubtitleApplyRouting, SubtitleInventory, string}
     */
    private function routed(string $text, array $options): array
    {
        $key = $this->externalKey('.en.srt');
        $located = $this->locator()->locate($key);
        self::assertTrue($located->isSuccess(), $located->getMessage());
        $path = $located->getValue()->source->path;
        file_put_contents($path, $text);
        clearstatcache();
        $request = SubtitleApplyRequest::fromArray(['sources' => [['key' => $key]], 'options' => ['clean_first' => false, ...$options]]);
        self::assertTrue($request->isSuccess(), $request->getMessage());
        $inventory = new SubtitleInventory([$located->getValue()->video], [], [], false);
        $routing = new SubtitleApplyRouting([new SubtitleApplyRoute(SubtitleOrigin::External, TaskKeys::of(CoverBurnedInSubtitles::class), 'Cover Burned-In Subtitles', [$key], 1, [])], [], inventory: $inventory);

        return [$key, $request->getValue(), $routing, $inventory, $path];
    }

    private function step(): SubtitleCoverStep
    {
        $logger = FileTransferFactory::silentLogger();
        $handler = new ResultHandler($logger);
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        $config->method('runOptions')->willReturn(new RunOptions([]));

        return new SubtitleCoverStep(
            $this->subtitleStepOptions(),
            $this->stepTextReader($this->externalOnlyPreviewReader($this->library . '/embedded-text'), $this->library),
            CoverPreviewFactory::create($config, self::createStub(DisplayUtils::class)),
            $this->subtitleTaskRegistry(),
            $handler,
            $logger,
        );
    }
}

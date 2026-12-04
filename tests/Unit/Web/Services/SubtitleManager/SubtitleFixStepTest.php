<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Fixing\FixChangeKind;
use App\MediaProcessing\Subtitles\Fixing\FixPreviewGroup;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\Realtime\Mercure\MercureSettings;
use App\Tasks\Execution\Models\SubtitleCleaningTaskOption;
use App\Tasks\SubtitleApply\SubtitleApplyRequest;
use App\Tasks\SubtitleApply\SubtitleApplyRoute;
use App\Tasks\SubtitleApply\SubtitleApplyRouting;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use App\Web\Presenters\Diff\CueDiff;
use App\Web\Services\SubtitleManager\SubtitleFixStep;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Subtitles\BuildsSubtitleCleanStep;
use Tests\Support\Subtitles\BuildsSubtitlePreview;
use Tests\Support\Subtitles\FixPreviewFactory;
use Tests\Support\Tasks\TaskKeys;

/** The Fix panel previews one routed source with the task's options and its fingerprint. */
final class SubtitleFixStepTest extends TestCase
{
    use BuildsSubtitleCleanStep;
    use BuildsSubtitlePreview;

    private const string CUES = "1\n00:00:01,000 --> 00:00:02,000\nHello.\n\n2\n00:00:03,000 --> 00:00:04,000\nWorld.\n";

    protected function setUp(): void
    {
        $this->buildLibrary();
    }

    protected function tearDown(): void
    {
        $this->closeLibraryDatabases();
    }

    public function testTheFocusedSidecarUsesTheRunOptionsAndRecordsItsFingerprint(): void
    {
        $key = $this->externalKey('.en.srt');
        $located = $this->locator()->locate($key);
        self::assertTrue($located->isSuccess(), $located->getMessage());
        $path = $located->getValue()->source->path;
        file_put_contents($path, self::CUES);
        clearstatcache();
        $request = SubtitleApplyRequest::fromArray(['sources' => [['key' => $key]], 'options' => ['clean_first' => false]]);
        self::assertTrue($request->isSuccess(), $request->getMessage());
        $inventory = new SubtitleInventory([$located->getValue()->video], [], [], false);
        $routing = new SubtitleApplyRouting([new SubtitleApplyRoute(SubtitleOrigin::External, TaskKeys::of(FixSubtitleFiles::class), 'Fix Subtitle Files', [$key], 1, [])], [], inventory: $inventory);

        $step = $this->step()->panel($request->getValue(), $routing, $inventory, [], '', '');

        self::assertSame($key, $step['focus']);
        self::assertSame('ready', $step['panel']['state']);
        self::assertSame(self::CUES, $step['panel']['beforeText']);
        self::assertNotNull($step['panel']['diff']);
        self::assertCount(2, $step['panel']['diff']->rows);
        self::assertNotNull($step['results'][$key]['fingerprint']);
        self::assertSame((int) filesize($path), $step['results'][$key]['fingerprint']['size']);
        self::assertSame(false, $step['panel']['options']['values']['clean_first']);
    }

    public function testAFixThatLeavesNoCueShowsItsRefusalAndNoChanges(): void
    {
        $key = $this->externalKey('.en.srt');
        $located = $this->locator()->locate($key);
        self::assertTrue($located->isSuccess(), $located->getMessage());
        file_put_contents($located->getValue()->source->path, "1\n00:00:01,000 --> 00:00:02,000\n:)\n");
        clearstatcache();
        // Restyle Punctuation and Capitals removes a smiley alone, which leaves no cue.
        $request = SubtitleApplyRequest::fromArray(['sources' => [['key' => $key]], 'options' => ['clean_first' => false, 'restyle_text' => true]]);
        self::assertTrue($request->isSuccess(), $request->getMessage());
        $inventory = new SubtitleInventory([$located->getValue()->video], [], [], false);
        $routing = new SubtitleApplyRouting([new SubtitleApplyRoute(SubtitleOrigin::External, TaskKeys::of(FixSubtitleFiles::class), 'Fix Subtitle Files', [$key], 1, [])], [], inventory: $inventory);

        $step = $this->step()->panel($request->getValue(), $routing, $inventory, [], $key, '');

        self::assertNotSame('', $step['panel']['reason']);
        self::assertSame('Cannot fix', $step['results'][$key]['chips'][0]['text']);
        self::assertFalse($step['results'][$key]['changed']);
    }

    public function testASubtitleTheLanguageGateSkipsSaysSoInThePanelsOwnWords(): void
    {
        $key = $this->externalKey('.fr.srt');
        $located = $this->locator()->locate($key);
        self::assertTrue($located->isSuccess(), $located->getMessage());
        file_put_contents($located->getValue()->source->path, self::CUES);
        clearstatcache();
        $request = SubtitleApplyRequest::fromArray(['sources' => [['key' => $key]], 'options' => ['clean_first' => true]]);
        self::assertTrue($request->isSuccess(), $request->getMessage());
        $inventory = new SubtitleInventory([$located->getValue()->video], [], [], false);
        $routing = new SubtitleApplyRouting([new SubtitleApplyRoute(SubtitleOrigin::External, TaskKeys::of(FixSubtitleFiles::class), 'Fix Subtitle Files', [$key], 1, [])], [], inventory: $inventory);

        $step = $this->step()->panel($request->getValue(), $routing, $inventory, [], $key, '');

        self::assertSame('ready', $step['panel']['state']);
        self::assertSame(SubtitleCleaningTaskOption::skippedNote(), $step['panel']['warning']);
    }

    public function testTheFixDiffMarksTopPlacementAndTimingOnlyChanges(): void
    {
        $before = new Cue(1, 1000, 2000, 'Hello.', '{\an8}Hello.', false, false, false);
        $after = new Cue(1, 1250, 2250, 'Hello.', '{\an8}Hello.', false, false, false);
        $group = new FixPreviewGroup([0], [0], [], [FixChangeKind::Retimed], true);

        /** @var CueDiff $diff */
        $diff = (new \ReflectionMethod(SubtitleFixStep::class, 'diff'))->invoke(null, [
            'before' => new CueList([$before]),
            'after' => new CueList([$after]),
            'groups' => [$group],
            'kindCounts' => ['retimed' => 1],
        ]);

        self::assertTrue($diff->rows[0]->timingOnly);
        self::assertSame(250, $diff->rows[0]->after[0]->startDeltaMs);
        self::assertSame(250, $diff->rows[0]->after[0]->endDeltaMs);
        self::assertTrue($diff->rows[0]->before[0]->top);
        self::assertSame(['Hello.'], $diff->rows[0]->after[0]->lines);
        self::assertSame(['retimed' => 1], $diff->counts);
    }

    private function step(): SubtitleFixStep
    {
        $logger = FileTransferFactory::silentLogger();
        $handler = new ResultHandler($logger);
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        $preview = new FixPreviewFactory($config, self::createStub(DisplayUtils::class));

        return new SubtitleFixStep(
            $this->subtitleStepOptions(),
            $this->externalOnlyPreviewReader($this->library . '/embedded-text'),
            $this->stepTextReader($this->externalOnlyPreviewReader($this->library . '/embedded-text'), $this->library),
            $preview->preview,
            $this->subtitleTaskRegistry(),
            new LanguageUtils(),
            new MercureSettings('http://hub.test/.well-known/mercure', null, null, false, 'http://hub.test/.well-known/mercure'),
            $handler,
            $logger,
        );
    }
}

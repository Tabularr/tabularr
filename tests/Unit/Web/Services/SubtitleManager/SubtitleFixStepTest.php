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
use App\MediaProcessing\Subtitles\Fixing\FixReason;
use App\MediaProcessing\Subtitles\Fixing\FixRule;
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

    /** The step previews a WebVTT file as Fix Subtitle Files fixes it, and its After text is WebVTT. */
    public function testAWebVttFileIsPreviewedAndStaysWebVtt(): void
    {
        $source = "WEBVTT\n\nNOTE Kept.\n\n00:00:01.000 --> 00:00:01.300 align:start\nok\n\n00:00:03.000 --> 00:00:04.000\nWorld.\n";
        file_put_contents($this->season . '/Harbor Lights - S01E04 - The Tide Table.en.vtt', $source);
        clearstatcache();
        $key = $this->externalKey('.en.vtt');
        $located = $this->locator()->locate($key);
        self::assertTrue($located->isSuccess(), $located->getMessage());
        $request = SubtitleApplyRequest::fromArray(['sources' => [['key' => $key]], 'options' => ['clean_first' => false, 'extend_short_lines' => true]]);
        self::assertTrue($request->isSuccess(), $request->getMessage());
        $inventory = new SubtitleInventory([$located->getValue()->video], [], [], false);
        $routing = new SubtitleApplyRouting([new SubtitleApplyRoute(SubtitleOrigin::External, TaskKeys::of(FixSubtitleFiles::class), 'Fix Subtitle Files', [$key], 1, [])], [], inventory: $inventory);

        $step = $this->step()->panel($request->getValue(), $routing, $inventory, [], $key, '');

        self::assertSame('ready', $step['panel']['state'], $step['panel']['reason']);
        self::assertSame($source, $step['panel']['beforeText']);
        self::assertStringStartsWith("WEBVTT\n\nNOTE Kept.\n\n00:00:01.000 --> ", $step['panel']['afterText']);
        self::assertStringContainsString(' align:start', $step['panel']['afterText']);
        self::assertTrue($step['results'][$key]['changed']);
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

    /**
     * A Before cue a player shows nothing of, because it holds no text, only spaces, or only tags
     * a player hides, is Empty, so its row says why its Before is blank beside the After's
     * Removed. A cue that shows anything, a note or a dash included, is not.
     */
    public function testTheFixDiffMarksABeforeCueThatShowsNothingAsEmpty(): void
    {
        $cue = static fn(int $n, string $text, string $markup): Cue => new Cue($n, $n * 1000, $n * 1000 + 900, $text, $markup, false, false, false);
        $before = new CueList([$cue(1, '', ''), $cue(2, '', '   '), $cue(3, '', '{\an8}<i></i>'), $cue(4, '♪', '♪'), $cue(5, 'Hello.', 'Hello.')]);
        $after = new CueList([$cue(5, 'Hello.', 'Hello.')]);
        $removed = static fn(int $offset): FixPreviewGroup => new FixPreviewGroup([$offset], [], [], [FixChangeKind::Removed], true);

        /** @var CueDiff $diff */
        $diff = (new \ReflectionMethod(SubtitleFixStep::class, 'diff'))->invoke(null, [
            'before' => $before,
            'after' => $after,
            'groups' => [$removed(0), $removed(1), $removed(2), $removed(3), new FixPreviewGroup([4], [0], [], [], false)],
            'kindCounts' => ['removed' => 4],
        ]);

        self::assertSame([true, true, true, false, false], array_map(static fn($row): bool => $row->before[0]->empty, $diff->rows));
        self::assertFalse($diff->rows[4]->after[0]->empty);
    }

    /** The change labels of a Fix row carry one sentence for each rule that changed its cues. */
    public function testTheFixDiffSaysWhatEachRuleDidInTheLabelsTooltip(): void
    {
        $before = new Cue(176, 1000, 2000, 'Yes?', '<i>Yes?', true, false, false);
        $after = new Cue(176, 1000, 2000, 'Yes?', '<i>Yes?</i>', true, false, false);
        $group = new FixPreviewGroup([0], [0], [FixReason::TextNormalized], [FixChangeKind::Rewritten], true, [FixRule::UnclosedItalic]);

        /** @var CueDiff $diff */
        $diff = (new \ReflectionMethod(SubtitleFixStep::class, 'diff'))->invoke(null, [
            'before' => new CueList([$before]),
            'after' => new CueList([$after]),
            'groups' => [$group],
            'kindCounts' => ['rewritten' => 1],
        ]);

        self::assertSame('Repair Text Errors closed an italic tag the cue opened and never closed.', $diff->rows[0]->labelTooltip);
    }

    /**
     * A row whose two sides read the same but whose styling a player shows changed, as Restyle
     * Punctuation and Capitals removing a font color does, draws its cues with their tags set
     * apart, so the change shows. A row whose only change is a tag that styles nothing more, such
     * as an italic tag closed at the end, keeps the text a viewer sees.
     */
    public function testARowWhoseStylingChangedShowsItsTags(): void
    {
        $red = new Cue(51, 1000, 2000, 'Red means stop.', '<font color="#ff0000">Red</font> means stop.', false, false, false);
        $plain = new Cue(51, 1000, 2000, 'Red means stop.', 'Red means stop.', false, false, false);
        $open = new Cue(52, 3000, 4000, 'Yes?', '<i>Yes?', true, false, false);
        $closed = new Cue(52, 3000, 4000, 'Yes?', '<i>Yes?</i>', true, false, false);

        /** @var CueDiff $diff */
        $diff = (new \ReflectionMethod(SubtitleFixStep::class, 'diff'))->invoke(null, [
            'before' => new CueList([$red, $open]),
            'after' => new CueList([$plain, $closed]),
            'groups' => [
                new FixPreviewGroup([0], [0], [FixReason::TextRestyled], [FixChangeKind::Rewritten], true, [FixRule::FontTags]),
                new FixPreviewGroup([1], [1], [FixReason::TextNormalized], [FixChangeKind::Rewritten], true, [FixRule::UnclosedItalic]),
            ],
            'kindCounts' => ['rewritten' => 2],
        ]);

        self::assertTrue($diff->rows[0]->before[0]->markup);
        self::assertSame(['<font color="#ff0000">Red</font> means stop.'], $diff->rows[0]->before[0]->lines);
        self::assertSame(['Red means stop.'], $diff->rows[0]->after[0]->lines);
        self::assertFalse($diff->rows[1]->before[0]->markup, 'An italic tag closed at the end styles nothing more.');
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

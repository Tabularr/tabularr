<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\Web\Presenters\Diff\CueDiffBuilder;
use App\Web\Presenters\Diff\CueDiffGroup;
use App\Web\Presenters\Diff\CueDiffNote;
use App\Web\Services\SubtitleManager\SubtitleDiffKinds;
use PHPUnit\Framework\TestCase;

/** The Fix panel draws its diff through the shared partial, with option links on its notes. */
final class SubtitleFixStepViewTest extends TestCase
{
    public function testTimingChangeKeepsOffsetsAndUsesTheSharedOptionsPanel(): void
    {
        $cue = static fn(int $start, int $end): Cue => new Cue(1, $start, $end, 'The same words', 'The same words', false, false, false);
        $diff = CueDiffBuilder::build(
            new CueList([$cue(1000, 2000), $cue(3000, 4000)]),
            new CueList([$cue(1000, 2119), $cue(3000, 4000)]),
            [
                new CueDiffGroup([0], [0], ['retimed'], notes: [new CueDiffNote('Extend Short Cues', 'extend_short_lines')]),
                new CueDiffGroup([1], [1]),
            ],
            SubtitleDiffKinds::fix(),
            timing: true,
        );
        $panel = [
            'focus' => 'external:1:sample.srt',
            'external' => true,
            'videoName' => 'S01E01',
            'name' => 'sample.srt',
            'position' => 1,
            'total' => 1,
            'previous' => '',
            'next' => '',
            'state' => 'ready',
            'reason' => '',
            'mercureUrl' => '',
            'options' => ['fields' => [], 'values' => [], 'presets' => [], 'preset' => '', 'changed' => false],
            'videoId' => 1,
            'diff' => $diff,
            'beforeText' => '',
            'afterText' => '',
            'warning' => '',
            'result' => null,
        ];
        $cspNonce = null;

        ob_start();
        include dirname(__DIR__, 4) . '/src/Web/Views/partials/_subtitle-step-fix.php';
        $html = (string) ob_get_clean();

        self::assertMatchesRegularExpression('/aria-controls="sm-fix-options">.*? Fix Options</', $html, 'The footer has Run Options beside it.');
        self::assertStringContainsString('<h4>Fix Options</h4>', $html);
        self::assertStringContainsString('is-timing-only', $html);
        self::assertStringContainsString('End +119 ms', $html);
        self::assertStringNotContainsString('Timing only', $html);
        self::assertMatchesRegularExpression('/class="diff-view__note">.*Retimed.*data-action="subtitles\.fix-option" data-option="extend_short_lines">Extend Short Cues</s', $html);
        self::assertMatchesRegularExpression('~class="chip chip--sm chip--wash diff-kind--accent"[^>]*><span class="state-dot state-dot--data" aria-hidden="true"></span>~', $html);
        self::assertStringContainsString('data-diff-scope="subtitle-step" data-diff-key="external:1:sample.srt"', $html);
        self::assertStringContainsString('fa-chevron-up', $html);
        self::assertStringContainsString('fa-chevron-down', $html);
        self::assertStringContainsString('class="sm-options-panel sm-step-options"', $html);
    }
}

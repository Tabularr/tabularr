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

final class SubtitleCoverStepViewTest extends TestCase
{
    public function testTheCoverPanelShowsTheStripTheCoverTimingAndTheJumpInTheKindsRow(): void
    {
        $html = $this->render(retimed: true, saveTask: '47b73511');

        self::assertStringContainsString('data-cover-strip', $html);
        self::assertStringContainsString('data-cover-field="cover_bottom_margin"', $html);
        self::assertStringContainsString('data-cover-script>{"script":"[Script Info]', $html);
        self::assertStringContainsString('Start -200 ms', $html);
        self::assertStringContainsString('End +350 ms', $html);
        self::assertStringContainsString('<span class="cue-diff__mark">Bridged</span>', $html);
        self::assertStringContainsString('data-option="cover_close_gaps"', $html);
        self::assertStringContainsString('data-jump="1500" data-top="0" data-action="subtitles.cover-pick"', $html);
        self::assertStringContainsString('diff-view--pick', $html);
        self::assertStringContainsString('Timing only', $html);
        self::assertStringContainsString('data-fold-noun="cue with cover timing only|cues with cover timing only"', $html);
        self::assertMatchesRegularExpression('/data-kind="bridged".*data-action="subtitles\.cover-jump"[^>]*>.*Jump to Cue/s', $html);
        self::assertStringContainsString('class="sm-options-panel sm-step-options"', $html);
        self::assertMatchesRegularExpression('/data-save-task="47b73511".*Save As.*data-preset-name/s', $html);
    }

    public function testRowsWithNoCoverTimingFoldAsUnchanged(): void
    {
        $html = $this->render(retimed: false);

        self::assertStringContainsString('Unchanged', $html);
        self::assertStringContainsString('data-fold-noun="unchanged cue|unchanged cues"', $html);
        self::assertStringNotContainsString('data-cover-font-note', $html);
        self::assertStringNotContainsString('data-save-task', $html, 'With no one task to store under, Save As is not offered.');
    }

    public function testAFontThePreviewLacksSaysWhichFaceDrawsIt(): void
    {
        $html = $this->render(retimed: false, font: 'Comic Neue', previewFont: '');

        self::assertStringContainsString('data-cover-font-note>The preview draws Comic Neue with Liberation Sans', $html);
    }

    /** A bridged box over the first cue, and a second cue whose box is retimed or not. */
    private function render(bool $retimed, string $font = 'Arial', string $previewFont = 'Liberation Sans', string $saveTask = ''): string
    {
        $cue = static fn(int $start, int $end): Cue => new Cue(1, $start, $end, 'The same words', 'The same words', false, false, false);
        $fixed = new CueList([$cue(1000, 2000), $cue(3000, 4000)]);
        $diff = CueDiffBuilder::build(
            $fixed,
            new CueList([$cue(800, 2350), $retimed ? $cue(2800, 4200) : $cue(3000, 4000)]),
            [
                new CueDiffGroup([0], [0], [SubtitleDiffKinds::BRIDGED], notes: [new CueDiffNote('Close Box Gaps', 'cover_close_gaps')], afterMarks: [0 => 'Bridged']),
                new CueDiffGroup([1], [1]),
            ],
            SubtitleDiffKinds::cover(),
            timing: true,
            reference: $fixed,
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
            'options' => ['fields' => [], 'values' => [], 'presets' => [], 'preset' => '', 'changed' => false, 'saveTask' => $saveTask],
            'videoId' => 1,
            'diff' => $diff->timingOnly > 0 ? $diff->withSame('Timing only', 'cue with cover timing only|cues with cover timing only') : $diff,
            'script' => "[Script Info]\nScriptType: v4.00+\n",
            'cover' => ['bottomMargin' => 26, 'fontSize' => 20.0, 'boxPadding' => 3.0, 'scriptHeight' => 288, 'font' => $font, 'previewFont' => $previewFont],
            'warning' => '',
            'result' => null,
        ];
        $cspNonce = null;

        ob_start();
        include dirname(__DIR__, 4) . '/src/Web/Views/partials/_subtitle-step-cover.php';

        return (string) ob_get_clean();
    }
}

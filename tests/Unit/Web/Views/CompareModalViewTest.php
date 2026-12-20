<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\Web\Presenters\Diff\SubtitleCompareDiff;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** The compare dialog and the History buttons that open it. */
final class CompareModalViewTest extends TestCase
{
    public function testTheDialogNamesBothVersionsAndDrawsTheDiffReadOnlyAsACard(): void
    {
        $diff = SubtitleCompareDiff::build(
            new CueList([new Cue(1, 1000, 2000, "l don't think so.", "l don't think so.", false, false, false), new Cue(2, 5000, 6000, 'Ad', 'Ad', false, false, false)]),
            new CueList([new Cue(1, 1000, 2000, "I don't think so.", "I don't think so.", false, false, false)]),
        );

        $html = $this->render(['diff' => $diff, 'error' => '']);
        self::assertSame(1, preg_match('/<div class="hidden-line hidden-line--row" data-diff-hidden="([^"]+)" data-hidden-noun="cue\|cues" data-hidden-also="" hidden>/', $html, $line));
        self::assertStringContainsString('data-action="diff-view.kind" data-diff-scope="' . ($line[1] ?? '') . '"', $html);
        self::assertMatchesRegularExpression('/data-kind="[a-z_]+" data-label="[A-Z][^"]*"/', $html);
        self::assertStringContainsString('data-action="diff-view.show-all">Show All</button>', $html);

        self::assertStringContainsString('<h2 class="modal-title" id="compare-modal-title">Compare</h2>', $html);
        self::assertMatchesRegularExpression('~<span class="compare-files__side"><span class="parts parts--inline"><span>Before</span> <span><span class="badge[^"]*">v1</span></span></span></span>\s*<span class="compare-files__name" title="Episode.en.srt" data-title-value><bdi>Episode.en.srt</bdi></span>\s*<span class="compare-files__meta"><span>In trash</span><span>71 KB</span><span>2026-11-01</span></span>~', $html);
        self::assertStringContainsString('<span>Current file</span><span>70 KB</span><span>Clean Subtitle Files</span><span>2026-11-03</span>', $html, 'The After names the task that made it.');
        self::assertStringContainsString('data-on-mount="diff-view.mount" data-diff-mount="subtitle-compare"', $html);
        self::assertStringContainsString('<div class="compare-scroll" data-list-scroll>', $html);
        self::assertStringContainsString('data-diff-scope="subtitle-compare" data-diff-key="1-2"', $html);
        self::assertStringContainsString('<del>l</del>', $html);
        self::assertStringContainsString('<ins>I</ins>', $html);
        self::assertStringNotContainsString('data-action="subtitles.', $html, 'No Keep, Remove, Undo or option links.');
        self::assertStringContainsString('Read only. The Before file is the copy kept in the trash, which File History can restore.', strip_tags($html));
        self::assertStringContainsString('data-modal-dismiss="removeModal"', $html);
        self::assertStringContainsString('data-action="modal.remove"', $html);
    }

    public function testAVersionThatCannotBeReadSaysWhyInPlaceOfTheDiff(): void
    {
        $html = $this->render(['diff' => null, 'error' => 'The Before version is no longer in the trash, so it cannot be compared.']);

        self::assertStringContainsString('The Before version is no longer in the trash, so it cannot be compared.', $html);
        self::assertStringNotContainsString('compare-diff', $html);
        self::assertStringNotContainsString('compare-foot', $html);
    }

    public function testHistoryPutsCompareOnTheTaskAndOnAVersionReplacedOutsideTheApp(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/history-file-table.php', [
            'historyRows' => [
                ['id' => 3, 'is_live' => true, 'version_number' => 3, 'status_key' => 'live', 'filename' => 'Episode.en.srt', 'tasks' => [
                    ['task_label' => 'Clean Subtitle Files', 'result_label' => 'Changed', 'compare_before' => 2, 'compare_title' => 'Compare v2 with v3'],
                ]],
                ['id' => 2, 'version_number' => 2, 'status_key' => 'replaced', 'filename' => 'Episode.en.srt', 'compare_after' => 0],
                ['id' => 1, 'version_number' => 1, 'status_key' => 'replaced', 'filename' => 'Episode.en.srt', 'compare_after' => 2, 'compare_title' => 'Compare v1 with v2'],
            ],
            'scopePath' => '/library/Show/Episode.en.srt',
        ]);

        self::assertMatchesRegularExpression('~<span class="history-v-result">Changed</span>\s*<button type="button" class="btn btn--xs btn--quiet" data-tooltip="Compare v2 with v3" hx-get="/partials/files/2/compare/3" hx-target="#task-log-modal-anchor" hx-swap="innerHTML"><i class="fa-solid fa-code-compare" aria-hidden="true"></i><span>Compare</span></button>~', $html);
        self::assertMatchesRegularExpression('~<span class="history-v-actions">\s*<button type="button" class="btn btn--xs btn--quiet" data-tooltip="Compare v1 with v2" hx-get="/partials/files/1/compare/2"~', $html);
        self::assertSame(2, substr_count($html, '<span>Compare</span>'));
    }

    /** @param array{diff: \App\Web\Presenters\Diff\CueDiff|null, error: string} $state */
    private function render(array $state): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/compare-modal.php', ['compare' => [
            'before' => ['id' => 1, 'version_number' => 1, 'filename' => 'Episode.en.srt', 'is_live' => false, 'file_size_label' => '71 KB', 'file_mtime_label' => '2026-11-01'],
            'after' => ['id' => 2, 'version_number' => 2, 'filename' => 'Episode.en.srt', 'is_live' => true, 'file_size_label' => '70 KB', 'file_mtime_label' => '2026-11-03'],
            'task' => 'Clean Subtitle Files',
            'key' => '1-2',
            ...$state,
        ]]);
    }
}

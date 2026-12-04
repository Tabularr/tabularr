<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\HiddenLine;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** The line that says what a list's filters hide, and the views that carry it. */
final class HiddenLineTest extends TestCase
{
    public function testTheLineIsHiddenUntilItHasAText(): void
    {
        self::assertSame(
            '<div class="hidden-line" id="a&amp;b" data-hook hidden><span role="status" data-hidden-text></span></div>',
            HiddenLine::open(attributes: ['id' => 'a&b', 'data-hook' => true]) . HiddenLine::close(),
        );
        self::assertStringContainsString('class="hidden-line hidden-line--strip"', HiddenLine::open(strip: true));
        self::assertStringContainsString('class="hidden-line hidden-line--row"', HiddenLine::open(row: true));
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('viewsThatHideRows')]
    public function testAViewThatHidesRowsCarriesTheLineWithShowAll(string $view, array $data, string $hook, string $action): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render($view, $data);
        $document = new \DOMDocument();
        @$document->loadHTML($html);
        $line = '//div[contains(concat(" ", @class, " "), " hidden-line ")][@hidden][' . $hook . ']';
        $xpath = new \DOMXPath($document);

        self::assertSame(1.0, $xpath->evaluate('count(' . $line . ')'));
        self::assertSame('Show All', $xpath->evaluate('normalize-space(' . $line . '//button[@data-action="' . $action . '"])'));
    }

    /** @return iterable<string, array{string, array<string, mixed>, string, string}> */
    public static function viewsThatHideRows(): iterable
    {
        yield 'Edit Tracks' => ['partials/ctx-dialog-edit-tracks.php', ['files' => [], 'languageOptions' => [], 'presetOptions' => []], '@id="et-hidden-line"', 'track-editor.show-all'];
        yield 'File History with skipped tasks' => ['partials/history-file-table.php', ['history_rows' => [], 'has_no_impact_tasks' => true], '@data-history-hidden', 'history.show-all'];
    }

    public function testAHistoryWithNoSkippedTaskCarriesNoLine(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/history-file-table.php', ['history_rows' => []]);

        self::assertStringNotContainsString('hidden-line', $html);
    }
}

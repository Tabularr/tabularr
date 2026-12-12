<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Presenters\LibraryPathMetadataPanel;
use App\Web\Presenters\MetadataChoicesChanges;
use App\Web\Presenters\MetadataChoicesDialog;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** The Metadata Choices dialog's form, and an answer that draws What Changes with each field's line. */
final class MetadataChoicesDialogViewTest extends TestCase
{
    public function testTheDialogPostsItsTitlesAndHoldsSaveUntilAFieldIsTouched(): void
    {
        $html = $this->render('partials/ctx-dialog-metadata-choices.php', [
            'dialog' => new MetadataChoicesDialog([3, 4], '2 <titles>', [[
                'part' => 'first_source', 'label' => 'First Source', 'description' => '', 'options' => [['value' => 'keep', 'label' => 'No Change']],
                'value' => 'keep', 'searchable' => false, 'segmented' => false, 'line' => '2 titles use the default.',
            ], [
                'part' => 'original_title', 'label' => 'Use Original Title', 'description' => 'The <title>.',
                'options' => [['value' => '', 'label' => 'Use Default'], ['value' => 'yes', 'label' => 'Yes'], ['value' => 'no', 'label' => 'No']],
                'value' => 'yes', 'searchable' => false, 'segmented' => true, 'line' => 'The default is no.',
            ]], new MetadataChoicesChanges(['Nothing yet.'])),
            'csrfToken' => 'token',
        ]);

        self::assertStringContainsString('name="title_ids" value="3,4"', $html);
        self::assertStringContainsString('2 &lt;titles&gt;', $html);
        self::assertStringContainsString('data-commit-when-changed', $html);
        self::assertMatchesRegularExpression('/<button type="submit" class="btn btn--primary" disabled>/', $html);
        self::assertStringContainsString('id="metadata-choice-first_source-line">2 titles use the default.</p>', $html);
        self::assertStringContainsString('<li>Nothing yet.</li>', $html);
        self::assertSame(3, substr_count($html, 'type="radio" class="segmented-control__input"'));
        self::assertStringContainsString('name="original_title" value="yes" checked', $html);
        self::assertStringContainsString('The &lt;title&gt;.', $html);
        self::assertStringContainsString('hx-swap="innerHTML"', $html, 'The form swaps nothing, and What Changes must not inherit that.');
        self::assertStringNotContainsString('hx-swap-oob', $html);
    }

    /**
     * The Episode Order of one series is no field: the order Tabularr numbers the series by stands
     * as text beside Open in Episode Matching, which opens the series' card in the same tab, and
     * nothing posts an order. A series no view lists says why in the button's place.
     */
    public function testOneSeriesShowsItsOrderBesideOpenInEpisodeMatching(): void
    {
        $render = fn(string $url, string $why): string => $this->render('partials/ctx-dialog-metadata-choices.php', [
            'dialog' => new MetadataChoicesDialog([3], 'Show', [[
                'part' => 'episode_order', 'label' => 'Episode Order', 'description' => 'The order the files are numbered in.', 'options' => [],
                'value' => 'themoviedb|aired:', 'searchable' => false, 'segmented' => false, 'line' => '',
                'shown' => ['text' => '<span class="option-name">TMDB Aired</span> (matches Sonarr)', 'url' => $url, 'tooltip' => 'Opens <Episode: Matched>', 'why' => $why],
            ]], new MetadataChoicesChanges(['Nothing yet.'])),
            'csrfToken' => 'token',
        ]);

        $html = $render('/metadata-matches/episodes?view=orders&group=fits&q=tmdb-10', '');
        self::assertMatchesRegularExpression('~<div class="metadata-choices-order">\s*<span><span class="option-name">TMDB Aired</span> \(matches Sonarr\)</span>\s*<a class="btn btn--sm" href="/metadata-matches/episodes\?view=orders&amp;group=fits&amp;q=tmdb-10" data-tooltip="Opens &lt;Episode: Matched&gt;"><i [^>]*></i>Open in Episode Matching</a>~', $html);
        self::assertStringNotContainsString('name="episode_order"', $html, 'Nothing posts an order for one series.');
        self::assertStringNotContainsString('data-metadata-choice="episode_order"', $html, 'Use Default for All leaves it alone.');
        self::assertStringNotContainsString('metadata-choice-episode_order-line', $html, 'The shown order has no line to draw again.');

        $why = 'Episode Matching does not list this series yet.';
        $unlisted = $render('', $why);
        self::assertStringNotContainsString('Open in Episode Matching', $unlisted);
        self::assertStringContainsString('<p class="field-help">' . $why . '</p>', $unlisted);
    }

    /**
     * The lines under the fields name each default without saying where it comes from, so the
     * dialog says once, as the last line of its body, that a default comes from Settings → Metadata.
     */
    public function testTheDialogSaysOnceAtItsBottomWhereTheDefaultsComeFrom(): void
    {
        $html = $this->render('partials/ctx-dialog-metadata-choices.php', [
            'dialog' => new MetadataChoicesDialog([3], 'Show', [[
                'part' => 'first_source', 'label' => 'First Source', 'description' => '', 'options' => [['value' => '', 'label' => 'Use Default']],
                'value' => '', 'searchable' => false, 'segmented' => false, 'line' => 'The title uses the default, which is <span class="option-name">Sonarr</span>.',
            ]], new MetadataChoicesChanges(['Nothing yet.'])),
            'csrfToken' => 'token',
        ]);

        self::assertSame(1, substr_count($html, 'href="/settings/metadata"'), 'Settings → Metadata is named once.');
        self::assertMatchesRegularExpression('~<p class="field-help">Each default is set on <span class="text-emphasis">[^<]*<a [^>]*href="/settings/metadata"[^>]*>Metadata</a></span>, unless the line under its field says where else it comes from.</p>\s*</div>\s*<div class="modal-footer~s', $html);
    }

    /** A library path's Metadata tab says it once too, under its fields and What Changes. */
    public function testAPathsMetadataTabSaysOnceWhereTheDefaultsComeFrom(): void
    {
        $html = $this->render('partials/settings/libraries/path-metadata.php', [
            'panel' => new LibraryPathMetadataPanel([[
                'part' => 'first_source', 'label' => 'First Source', 'description' => '', 'options' => [['value' => '', 'label' => 'Use Default']],
                'value' => '', 'searchable' => false, 'segmented' => false, 'line' => 'This path uses the default, which is <span class="option-name">Sonarr</span>, from Metadata Priority.',
            ]], ['first_source' => 'metadata_source'], null, new MetadataChoicesChanges(['Nothing yet.'])),
        ]);

        self::assertSame(1, substr_count($html, 'href="/settings/metadata"'));
        self::assertMatchesRegularExpression('~</div>\s*<p class="field-help">Each default is set on .*?, unless the line under its field says where else it comes from.</p>\s*$~s', $html);
    }

    public function testAnAnswerDrawsTheLinesTheWarningsAndEachFieldsLine(): void
    {
        $html = $this->render('partials/metadata-choices-changes.php', [
            'changes'   => new MetadataChoicesChanges(['The title stays <b>A &amp; B</b>.'], ['<careful>'], ['language' => 'Changes 2 titles.']),
            'outOfBand' => true,
        ]);

        self::assertStringContainsString('<li>The title stays <b>A &amp; B</b>.</li>', $html);
        self::assertStringContainsString('&lt;careful&gt;', $html);
        self::assertStringContainsString('id="metadata-choice-language-line" hx-swap-oob="true">Changes 2 titles.</p>', $html);
    }

    /** @param array<string, mixed> $data */
    private function render(string $template, array $data): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render($template, $data);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Presenters\LibraryPathMetadataPanel;
use App\Web\Presenters\MetadataChoicesChanges;
use App\Web\Presenters\MetadataChoicesDialog;
use App\Web\Templating\ViewRenderer;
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

<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\Cli\FinishedOutput;
use App\Core\Logging\LoggerInterface;
use App\Core\Notices\NoticeKind;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Web\Help\HelpTip;
use App\Web\Help\HelpTopics;
use App\Web\Presenters\HelpTipCallout;
use App\Web\Presenters\OptionName;
use DOMDocument;
use DOMElement;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryNoticeRepository;
use Tests\Support\Web\CheckedViewRenderer;

final class TrackEditorDialogViewTest extends TestCase
{
    public function testHiddenSelectorIsHiddenBeforeJavaScriptRuns(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $html = $renderer->render('partials/ctx-dialog-edit-tracks.php', ['selectorShown' => false]);
        $document = new DOMDocument();
        @$document->loadHTML($html);

        $selector = $document->getElementById('et-selector');
        self::assertInstanceOf(DOMElement::class, $selector);
        self::assertTrue($selector->hasAttribute('hidden'));
        $toggle = $document->getElementById('et-selector-toggle');
        self::assertInstanceOf(DOMElement::class, $toggle);
        self::assertSame('false', $toggle->getAttribute('aria-expanded'));
        self::assertSame('false', $toggle->getAttribute('aria-pressed'));
        self::assertStringContainsString('fa-chevron-down et-selector-toggle-caret', $html);
    }

    public function testPresetPreviewIsAutomaticAndFooterUsesTrackCountChips(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        $html = $renderer->render('partials/ctx-dialog-edit-tracks.php', [
            'files' => [],
            'languageOptions' => [],
            'presetOptions' => [],
            'askConnectionsData' => ['enabled' => true, 'names' => ['Emby']],
            'askConnectionsDefaultChecked' => true,
        ]);

        self::assertStringContainsString('<div id="edit-tracks-preview" hidden></div>', $html);
        self::assertStringNotContainsString('id="et-preview-presets"', $html);
        self::assertStringNotContainsString('id="et-preview-state"', $html);
        self::assertStringContainsString('id="et-changed-files-count" aria-live="off">0 changed files', $html);
        self::assertStringContainsString('id="et-changed-tracks-count" aria-live="off">0 changed tracks', $html);
        self::assertStringContainsString('data-issue-region-announcement', $html);
        self::assertStringContainsString('id="et-warning-count"', $html);
        self::assertStringNotContainsString('id="et-bulk-tpl-reveal"', $html);
        self::assertStringContainsString('id="et-error-count"', $html);
        self::assertStringNotContainsString('id="et-safety-override"', $html);
        self::assertStringContainsString('data-et-status-icon', $html);
        self::assertStringNotContainsString('field-group et-preset-row', $html);
        self::assertStringContainsString('name="ask_connections_to_rescan"', $html);
        self::assertStringContainsString('Ask connections to rescan', $html);
    }

    public function testTheRenameSitsUnderItsRescanAndIsLiveOnlyWhileTheRescanIsChecked(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $render = static fn(bool $rescanChecked): string => $renderer->render('partials/ctx-dialog-edit-tracks.php', [
            'files' => [],
            'languageOptions' => [],
            'presetOptions' => [],
            'askConnectionsData' => ['enabled' => true, 'names' => ['Sonarr']],
            'askConnectionsDefaultChecked' => $rescanChecked,
            'mediaManagerRenameData' => ['enabled' => true, 'label' => 'Rename in Sonarr', 'reason' => ''],
            'mediaManagerRenameDefaultChecked' => true,
        ]);

        $on = $render(true);
        self::assertMatchesRegularExpression('~name="ask_connections_to_rescan".*name="rename_in_media_manager"~s', $on);
        self::assertMatchesRegularExpression('~<input type="checkbox"\s+name="rename_in_media_manager"[^>]*data-after-requires="ask_connections_to_rescan"[^>]*checked\s*>~', $on);
        self::assertStringContainsString('Ask connections to rescan, rename in Sonarr', $on);

        $off = $render(false);
        self::assertMatchesRegularExpression('~<input type="checkbox"\s+name="rename_in_media_manager"[^>]*disabled>~', $off);
        self::assertStringNotContainsString('Ask connections to rescan', $off);
    }

    public function testTheSelectorStripSitsBetweenThePresetRowAndTheList(): void
    {
        $html = $this->renderDialog([['id' => 0, 'uid' => 'a', 'type' => 'audio']]);

        $toggle = strpos($html, 'id="et-selector-toggle"');
        $strip = strpos($html, '<section class="et-selector" id="et-selector" aria-label="Select tracks">');
        $list = strpos($html, 'id="edit-tracks-root"');
        self::assertNotFalse($toggle);
        self::assertNotFalse($strip);
        self::assertNotFalse($list);
        self::assertLessThan($strip, $toggle);
        self::assertLessThan($list, $strip);
        self::assertStringContainsString('<span>Bulk Select</span>', $html);
        self::assertStringContainsString('id="et-selector-facets"', $html);
        self::assertStringContainsString('id="et-selector-tally" aria-live="polite">No tracks selected</span>', $html);
        self::assertMatchesRegularExpression(
            '/class="callout callout--guide callout--sm callout--tip et-selector-guide" id="et-selector-guide" hidden data-help-tip="edit-tracks.selector">\s*<i class="fa-solid fa-hand-pointer"/',
            $html,
        );
        self::assertStringContainsString('id="et-selector-menu" role="menu" hidden', $html);
        self::assertStringNotContainsString('id="et-bulk-toggle"', $html);
        self::assertStringNotContainsString('Bulk tools', $html);
        self::assertStringNotContainsString('data-selection-mode', $html);
        self::assertStringNotContainsString('data-negate', $html);
        self::assertStringNotContainsString('id="et-bulk-fcodec"', $html);
    }

    /**
     * The standing hint and the guide a tick by hand shows in its place are one tip, so hiding it
     * leaves out both, and a tick never adds a line to the strip and moves the list.
     */
    public function testTheSelectorsTwoGuidesAreOneTipThatHidesWhole(): void
    {
        $shown = $this->renderDialog([['id' => 0, 'uid' => 'a', 'type' => 'audio']]);
        self::assertSame(2, substr_count($shown, 'data-notice-key="help.edit-tracks.selector"'), 'Each half has the X.');

        $notices = new InMemoryNoticeRepository();
        $notices->seed(NoticeKind::Help, HelpTip::EditTracksSelector->value, HelpTip::EditTracksSelector->version());
        $hidden = $this->renderDialog([['id' => 0, 'uid' => 'a', 'type' => 'audio']], extra: [
            'helpTipCallout' => HelpTipCallout::fromNotices($notices, new ResultHandler(self::createStub(LoggerInterface::class)), HelpTopics::none()),
        ]);
        self::assertStringNotContainsString('id="et-selector-hint"', $hidden);
        self::assertStringNotContainsString('id="et-selector-guide"', $hidden);
        self::assertStringContainsString('id="et-selector-tally"', $hidden);
    }

    /** The builder opens there as a dialog of its own, and inside this one it would be a dialog in a dialog. */
    public function testThePresetBuilderHasItsPlaceBesideTheDialog(): void
    {
        $html = $this->renderDialog([['id' => 0, 'uid' => 'a', 'type' => 'audio']]);

        $before = strstr($html, '<div id="et-builder-view" hidden>', true) ?: '';
        self::assertStringContainsString('<div id="et-builder-view" hidden></div>', $html);
        self::assertSame(substr_count($before, '<div'), substr_count($before, '</div>'));
    }

    public function testTheActionBarSitsOutsideTheScrollHostAndTheMasterRowIsGone(): void
    {
        $html = $this->renderDialog([['id' => 0, 'uid' => 'a', 'type' => 'audio']]);

        $list = strpos($html, 'id="edit-tracks-root"');
        $bar = strpos($html, '<div class="bulk-bar bulk-bar--compact-narrow et-actions" id="et-actions" role="toolbar" aria-label="Selected tracks" hidden>');
        $languageTemplate = strpos($html, '<template id="et-lang-options" data-lang-options>');
        self::assertNotFalse($list);
        self::assertNotFalse($bar);
        self::assertNotFalse($languageTemplate);
        self::assertLessThan($bar, $list);
        self::assertLessThan($languageTemplate, $bar);
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML($html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $scrollHost = $document->getElementById('edit-tracks-root');
        $actionBar = $document->getElementById('et-actions');
        self::assertInstanceOf(DOMElement::class, $scrollHost);
        self::assertInstanceOf(DOMElement::class, $actionBar);
        self::assertSame($scrollHost->parentNode, $actionBar->parentNode);
        self::assertInstanceOf(DOMElement::class, $actionBar->parentNode);
        self::assertSame('et-body-region', $actionBar->parentNode->getAttribute('class'));
        self::assertSame(
            ['language', 'title', 'properties', 'move', 'remove', 'clear'],
            $this->actionsInOrder($html),
        );
        self::assertStringContainsString('<span data-et-action-count>0</span> selected', $html);
        self::assertStringContainsString('class="btn btn--sm bulk-bar-danger" data-et-action="remove"', $html);
        self::assertStringContainsString('aria-label="Clear the selection"', $html);
        self::assertStringNotContainsString('id="edit-tracks-bulk"', $html);
        self::assertStringNotContainsString('et-bulk', $html);
        self::assertStringNotContainsString('data-master=', $html);
        self::assertStringNotContainsString('Bulk edit', $html);
    }

    /** @return list<string> */
    private function actionsInOrder(string $html): array
    {
        preg_match_all('/data-et-action="([a-z]+)"/', $html, $matches);

        return $matches[1];
    }

    public function testPreviewPayloadKeepsWarningsGroupedByFile(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        $html = $renderer->render('partials/track-edit-preview.php', [
            'plan' => ['version' => 2, 'entries' => []],
            'issues' => [['code' => 'projection_unavailable', 'media_file_id' => 42, 'message' => 'Warning text.']],
            'matchCounts' => [],
            'skipped' => [],
        ]);

        self::assertStringContainsString('"issues":[{"code":"projection_unavailable","media_file_id":42,"message":"Warning text."}]', $html);
    }

    /** The row template folds the title format into one button beside the title, which every drawn row copies. */
    public function testEachRowFoldsItsTitleFormatIntoOneButtonBesideTheTitle(): void
    {
        $html = $this->renderDialog([
            ['id' => 0, 'uid' => 'a1', 'type' => 'audio', 'title' => 'English'],
            ['id' => 1, 'uid' => 's1', 'type' => 'text', 'title' => ''],
        ]);
        $row = $this->template($html, 'et-track-template');

        self::assertSame(1, substr_count($row, 'class="btn btn--icon btn--sm et-title-format"'));
        self::assertSame(1, preg_match_all(
            '~<span class="et-title-cell">\s*<span class="control-affix et-title-box">\s*<input[^>]*data-field="title"[^>]*>\s*'
            . '<button type="button" class="btn btn--icon btn--xs btn--ghost control-affix-action et-title-revert" hidden\s+aria-label="Revert the title"[^>]*>.*?</button>\s*</span>\s*'
            . '<button type="button" class="btn btn--icon btn--sm et-title-format"~s',
            $row,
        ));
        self::assertStringNotContainsString('data-field="title_policy"', $html);
        self::assertStringNotContainsString('data-field="title_format"', $html);
        self::assertStringNotContainsString('et-row-policy-combo-config', $html);
        self::assertStringNotContainsString('et-row-format-combo-config', $html);
        self::assertStringNotContainsString('<span>Policy</span>', $html);
        self::assertStringNotContainsString('<span>Format</span>', $html);
    }

    /**
     * A long series holds thousands of tracks, so the server renders none of them. It sends each
     * file's tracks as data, and the row template holds the label, the language name and the
     * status slots in their order, which app/track-editor-view fills from the data.
     */
    public function testTrackRowsComeAsDataAndTheRowTemplateHoldsTheirSlots(): void
    {
        $html = $this->renderDialog([
            ['id' => 0, 'uid' => 'v', 'type' => 'video', 'language' => '', 'flag_states' => ['default' => 'on'], 'title_tokens' => ['codec_display' => 'HEVC', 'hdr' => '']],
            ['id' => 1, 'uid' => 'a1', 'type' => 'audio', 'language' => 'en', 'title' => 'Main & audio'],
        ]);

        self::assertSame(0, substr_count($html, 'data-track-uid='));
        $files = $this->files($html);
        self::assertCount(1, $files);
        self::assertSame('7', $files[0]['mediaFileId']);
        $tracks = $this->tracks($files[0]);
        self::assertSame(['v', 'a1'], array_column($tracks, 'uid'));
        self::assertSame('Main & audio', $tracks[1]['title']);
        self::assertSame(['default' => 'on'], $tracks[0]['flag_states']);
        self::assertSame(['codec_display' => 'HEVC'], $tracks[0]['title_tokens']);

        $row = $this->template($html, 'et-track-template');
        self::assertStringContainsString('<span class="et-track-label"></span>', $row);
        self::assertStringContainsString('<span class="lang-field-name" aria-hidden="true"></span>', $row);
        self::assertStringContainsString('placeholder="None" size="4"', $row);
        $badge = strpos($row, 'et-modified-mark');
        $menu = strpos($row, 'class="btn btn--icon btn--ghost btn--sm et-like-this"');
        $trash = strpos($row, 'data-field="keep"');
        self::assertNotFalse($badge);
        self::assertNotFalse($menu);
        self::assertNotFalse($trash);
        self::assertLessThan($menu, $badge);
        self::assertLessThan($trash, $menu);
        self::assertSame(1, substr_count($row, 'aria-label="Select similar tracks"'));
        self::assertStringNotContainsString('et-like-this" disabled', $row);
        self::assertStringNotContainsString('shared-builder-row-num', $html);
    }

    /**
     * A row's facts travel with its track, each with MediaInfo's whole text where the pill shows
     * a short name, and app/track-editor-view draws them as pills that fit their room.
     */
    public function testEachTrackCarriesItsFactsAndTheirWholeText(): void
    {
        $html = $this->renderDialog([[
            'id' => 0,
            'uid' => 'v1',
            'type' => 'video',
            'spec' => ['4K', 'DV HDR10', 'TrueHD Atmos <x>'],
            'spec_titles' => ['DV HDR10' => 'Dolby Vision / SMPTE ST 2086, HDR10 / HDR10'],
        ]]);
        $track = $this->tracks($this->files($html)[0])[0];

        self::assertSame(['4K', 'DV HDR10', 'TrueHD Atmos <x>'], $track['spec']);
        self::assertSame(['DV HDR10' => 'Dolby Vision / SMPTE ST 2086, HDR10 / HDR10'], $track['spec_titles']);
        self::assertStringNotContainsString('TrueHD Atmos <x>', $html);
    }


    public function testOneHeaderServesTheListAndTheFileHeadingHoldsItsSelectBox(): void
    {
        $html = $this->renderDialog([['id' => 0, 'uid' => 'a', 'type' => 'audio']], files: 2);
        $file = $this->template($html, 'et-file-template');

        self::assertSame(1, substr_count($html, 'class="list-head et-colheader"'));
        self::assertLessThan(strpos($html, 'id="et-file-template"'), strpos($html, 'class="list-head et-colheader"'));
        self::assertCount(2, $this->files($html));
        self::assertSame(1, substr_count($file, 'data-select-file'));
        self::assertMatchesRegularExpression('/<span class="et-file-meta">\s*<label class="et-select et-select--file">/', $file);
        self::assertSame(1, substr_count($html, 'data-select-all'));
        self::assertSame(1, substr_count($file, '<span class="et-file-selected" hidden></span>'));
        self::assertSame(1, preg_match_all(
            '#<bdi class="et-file-name"></bdi>\s*<span class="state-dot state-dot--accent-highlight" role="img" data-tooltip="This file has unsaved changes" aria-label="This file has unsaved changes" hidden data-file-changed></span>\s*</span>#',
            $file,
        ));
        self::assertStringContainsString('<span class="list-head__name" aria-hidden="true">Track</span>', $html);
        self::assertStringNotContainsString('>Status</span>', $html);
    }

    /** Enabled leads the flags, as MKVToolNix lists them, under a Flags column. */
    public function testRowFlagsLeadWithEnabledUnderTheFlagsColumn(): void
    {
        $html = $this->renderDialog([['id' => 0, 'uid' => 'a', 'type' => 'audio']]);
        $row = $this->template($html, 'et-track-template');

        preg_match_all('/data-field="(forced|default|hearing_impaired|commentary|visual_impaired|original|enabled)"/', $row, $matches);

        self::assertSame(
            ['enabled', 'forced', 'default', 'hearing_impaired', 'commentary', 'visual_impaired', 'original'],
            $matches[1],
        );
        self::assertStringContainsString('<span class="list-head__name" aria-hidden="true">Flags</span>', $html);
        self::assertStringNotContainsString('Properties', $html);
        self::assertStringContainsString('data-tooltip="Forced"', $row);
    }

    public function testTheFooterContentCheckOpensShownOnlyWhenAFileCanStartOne(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $group = static function (string ...$states) use ($renderer): DOMElement {
            $analysis = array_map(static fn(string $state): array => ['track_key' => 's' . $state, 'state' => $state, 'cache_key' => '', 'mercure_url' => '', 'label' => 'S1'], $states);
            $file = ['mediaFileId' => 7, 'path' => 'a.mkv', 'filename' => 'a.mkv', 'container' => 'mkv', 'iconHtml' => '', 'supported' => true, 'reason' => '', 'tracks' => [], 'analysis' => $analysis];
            $document = new DOMDocument();
            @$document->loadHTML($renderer->render('partials/ctx-dialog-edit-tracks.php', ['files' => [$file], 'languageOptions' => [], 'presetOptions' => []]));
            foreach ($document->getElementsByTagName('div') as $div) {
                if ($div->hasAttribute('data-analyze-group')) {
                    return $div;
                }
            }
            self::fail('No footer content check group');
        };

        self::assertTrue($group('Unavailable', 'Ready', 'Pending')->hasAttribute('hidden'));
        self::assertFalse($group('Ready', 'Not analyzed')->hasAttribute('hidden'));
        self::assertFalse($group('Unavailable', 'Failed')->hasAttribute('hidden'));
    }

    public function testNoHeaderRendersWithoutFiles(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        $html = $renderer->render('partials/ctx-dialog-edit-tracks.php', [
            'files' => [],
            'languageOptions' => [],
            'presetOptions' => [],
        ]);

        self::assertStringNotContainsString('et-colheader', $html);
    }

    /**
     * Renders the dialog over `$files` copies of one file holding `$tracks`.
     *
     * @param list<array<string, mixed>> $tracks
     * @param array<string, mixed>       $extra  Further view data, such as the help tips.
     */
    private function renderDialog(array $tracks, int $files = 1, array $extra = []): string
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $entries = [];
        for ($index = 0; $index < $files; $index++) {
            $entries[] = [
                'mediaFileId' => 7 + $index,
                'path' => "test{$index}.mkv",
                'filename' => "test{$index}.mkv",
                'container' => 'mkv',
                'iconHtml' => '',
                'supported' => true,
                'reason' => '',
                'tracks' => $tracks,
            ];
        }

        return $renderer->render('partials/ctx-dialog-edit-tracks.php', [
            'files' => $entries,
            'cspNonce' => 'test-nonce',
            'languageOptions' => [],
            'presetOptions' => [],
            'titleFormatConfig' => ['languageNames' => ['en' => 'English', 'pt-BR' => 'Portuguese (Brazil)']],
        ] + $extra);
    }

    /** The markup of a `<template>` the dialog renders, by its id. */
    private function template(string $html, string $id): string
    {
        self::assertSame(1, preg_match('~<template id="' . preg_quote($id, '~') . '"[^>]*>(.*?)</template>~s', $html, $match));

        return $match[1] ?? '';
    }

    /**
     * The files the dialog sends as data for its list to draw.
     *
     * @return list<array<string, mixed>>
     */
    private function files(string $html): array
    {
        self::assertSame(1, preg_match('~<script[^>]*data-et-files>(.*?)</script>~s', $html, $match));
        $files = json_decode($match[1] ?? '', true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($files);

        return array_map(static fn(mixed $file): array => Cast::toStringKeyedArray($file), array_values($files));
    }

    /**
     * The tracks of one file the dialog sends as data.
     *
     * @param array<string, mixed> $file
     * @return list<array<string, mixed>>
     */
    private function tracks(array $file): array
    {
        self::assertIsArray($file['tracks'] ?? null);

        return array_map(static fn(mixed $track): array => Cast::toStringKeyedArray($track), array_values($file['tracks']));
    }

    /** The note about Staged Files starts hidden, because only an edit that writes a new video stages. */
    public function testTheStagedFilesNoteIsDrawnOnlyWithAutoAcceptOutputOff(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        $drawn = $renderer->render('partials/ctx-dialog-edit-tracks.php', ['stagesOutput' => true]);
        self::assertStringContainsString('<span class="et-footer-note" id="et-staged-note" hidden>', $drawn);
        self::assertStringContainsString('<span data-staged-form="waits" hidden>Each new video waits in', $drawn);
        self::assertStringContainsString('<span data-staged-form="at-once" hidden>' . OptionName::marked(FinishedOutput::WRITTEN_AT_ONCE . ' ' . FinishedOutput::UNDO_AT_ONCE) . '</span>', $drawn);
        self::assertStringContainsString('<span data-staged-count="waits"></span> new videos wait in', $drawn);
        self::assertSame(6, substr_count($drawn, 'data-staged-form='), 'Every form is drawn, and the script shows the one that fits the edits.');
        $replacing = $renderer->render('partials/ctx-dialog-edit-tracks.php', ['stagesOutput' => true, 'replacesStaged' => 4]);
        self::assertSame(1, substr_count($replacing, 'data-staged-form='), 'A dialog opened from Staged Files says no more than before.');
        self::assertStringNotContainsString('et-staged-note', $renderer->render('partials/ctx-dialog-edit-tracks.php', ['stagesOutput' => false]));
    }
}

<?php
declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Tasks\TrackEdit\TrackEditConversion;
use App\Web\Config\CommandKey;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Help\HelpTip;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\HelpTipCallout;
use App\Web\Presenters\HiddenLine;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\StateDot;
use App\Web\Presenters\StateDotTone;
use App\Web\Presenters\TrackFlag;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\StagedOutputNote;

/**
 * The Edit Tracks context dialog.
 *
 * Per-file track editor: each supported file lists its tracks (from the mediainfo_*
 * tables) as reorderable rows with keep, language, title, title format and flag
 * controls. The files travel as JSON in `script[data-et-files]`, and app/track-editor-view
 * draws only the files near the screen from the file and row templates, because a long
 * series holds thousands of tracks. `track-editor.js` builds the
 * {@see \App\Tasks\Plans\TrackEditPlan} JSON from that data and POSTs it to
 * `/partials/ctx-dialog/edit-tracks`, which launches the plan-driven Edit Tracks task.
 *
 * Layout: every track row and the one column header share one CSS grid template, --et-cols
 * on .et-modal, so each column lines up across both. A row's grid children are select,
 * track, codec, spec, language, title, flags and status.
 * The track cell holds the drag handle, the type icon and the track's label, such as A2.
 * The title cell holds the title and the title format button, which opens the one shared
 * popover track-editor-title-panel.js builds. The status cell keeps a fixed slot each for
 * the Modified or Removed badge, the row menu and the trash control. The row menu and a right-click on
 * the row open Select Similar Tracks from track-editor-row-menu.js. A list narrower than the grid
 * puts the codec and the spec on a line under the fields. The column header is pinned at
 * the top of the list, and each file's select box sits in its file heading. The selector
 * strip between the preset row and the list picks tracks, and Bulk Select in the preset row
 * shows or hides it. track-editor-selector.js renders its chips and track-editor-selected.js
 * holds the selection. The action bar under the list shows while any track is selected, and
 * track-editor-actions.js writes the selection's language, title, flags, order and removal
 * from it.
 *
 * Variables injected by the controller:
 * `iconHtml` is pre-built markup: the filename column's per-extension icon, rendered by
 * FileIconService from a fixed spec map, and echoed raw.
 *
 * @param list<array{mediaFileId:int,path:string,filename:string,container:string,iconHtml:string,supported:bool,reason:string,tracks:list<array<string,mixed>>}> $files
 * @param int|null $replacesStaged The staged row Open in Edit Tracks opened the dialog on, whose output Apply replaces, or 0.
 * @param array{preset_ids: list<string>, plan_entry: array<string, mixed>, notice: string}|null $opening The presets and the plan
 *     of the run that staged that row, which the dialog opens with, in `script[data-et-opening]`.
 */

/** @var list<array<string,mixed>> $files */
$files = array_values((array) ($files ?? []));
/** @var list<array{value:string,label:string}> $languageOptions */
$languageOptions = array_values((array) ($languageOptions ?? []));
/** @var list<array{id:int,label:string,menu:array<string, string>}> $presetOptions */
$presetOptions = array_values((array) ($presetOptions ?? []));
/** @var array<string,mixed> $titleFormatConfig */
$titleFormatConfig = (array) ($titleFormatConfig ?? []);

$fileCount = count($files);
// The column header hides while no file has tracks to edit, and
// app/track-editor-filter keeps `has-tracks` as the filters hide files.
$hasTracks = array_any($files, static fn(array $file): bool => (bool) ($file['supported'] ?? false));
$selectorShown = (bool) ($selectorShown ?? SettingsRegistry::defaultBool('ui.edit_tracks_selector_shown'));
// The footer's content check opens shown while a file has a subtitle track it can start.
$contentCheckStartable = array_any($files, static fn(array $file): bool => array_any(
    is_array($file['analysis'] ?? null) ? $file['analysis'] : [],
    static fn(mixed $track): bool => is_array($track) && in_array($track['state'] ?? null, ['Not analyzed', 'Failed'], true),
));

$presetCombo = [
        'value'       => [],
        'className'   => 'combobox--fit combobox--fit-value',
        'multiSelect' => true,
        'checkmark'   => true,
        'clearValue'  => '0',
        'options'     => array_merge(
                [['value' => '0', 'label' => 'No Presets']],
                array_map(static fn(array $p): array => $p['menu'], $presetOptions),
        ),
];
$presetLabels = [];
foreach ($presetOptions as $presetOption) {
    $presetLabels[(string) $presetOption['id']] = $presetOption['label'];
}

// The glyph and classes of each track type, and the two finding markers, which a drawn row
// takes from the row template.
$rowIcons = [
    'video'         => Icon::TrackVideo->glyph(),
    'audio'         => Icon::TrackAudio->glyph(),
    'text'          => Icon::TrackText->glyph(),
    'videoClasses'  => Icon::TrackVideo->classes(),
    'audioClasses'  => Icon::TrackAudio->classes(),
    'textClasses'   => Icon::TrackText->classes(),
    'statusError'   => Icon::StatusError->classes(),
    'statusWarning' => Icon::StatusWarning->classes(),
];

// Each file as the list draws it, with its subtitle content check line rendered once here,
// and each file's findings rendered once, which app/track-editor-issues copies as it draws.
$trackFields = ['id', 'uid', 'type', 'codec', 'codec_raw', 'language', 'title', 'flag_states', 'spec', 'spec_titles', 'title_tokens'];
$fileViews = [];
$issueRegions = [];
foreach ($files as $file) {
    $fileId = Cast::toString($file['mediaFileId'] ?? 0);
    $analysis = is_array($file['analysis'] ?? null) ? $file['analysis'] : [];
    $analysisHtml = '';
    if ($analysis !== []) {
        ob_start();
        require __DIR__ . '/track-analysis.php';
        $analysisHtml = trim((string) ob_get_clean());
    }
    $issues = is_array($file['issues'] ?? null) ? $file['issues'] : [];
    if ($issues !== []) {
        ob_start();
        require __DIR__ . '/track-issues.php';
        $issueRegions[$fileId] = trim((string) ob_get_clean());
    }
    $fileViews[] = [
        'mediaFileId'  => $fileId,
        'path'         => Cast::toString($file['path'] ?? ''),
        'filename'     => Cast::toString($file['filename'] ?? ''),
        'container'    => Cast::toString($file['container'] ?? ''),
        'iconHtml'     => Cast::toString($file['iconHtml'] ?? ''),
        'supported'    => (bool) ($file['supported'] ?? false),
        'converts'     => (bool) ($file['converts'] ?? false),
        'reason'       => Cast::toString($file['reason'] ?? ''),
        'fastRead'     => (bool) ($file['fastRead'] ?? false),
        'analysis'     => $analysis,
        'analysisHtml' => $analysisHtml,
        // A title token with no value is left out, because the browser reads a missing token
        // as empty and a long series repeats every name on every track.
        'tracks'       => array_map(
            static function (mixed $track) use ($trackFields): array {
                $view = array_intersect_key(is_array($track) ? $track : [], array_flip($trackFields));
                $view['title_tokens'] = array_filter(
                    is_array($view['title_tokens'] ?? null) ? $view['title_tokens'] : [],
                    static fn(mixed $value): bool => $value !== '' && $value !== null,
                );
                return $view;
            },
            array_values((array) ($file['tracks'] ?? [])),
        ),
    ];
}
?>
<div class="modal-backdrop"
     data-modal-dismiss="dismissCtxDialog">
    <div class="modal-content modal-size--wide et-modal" role="dialog" aria-modal="true" aria-label="Edit Tracks">
        <div class="modal-header modal-header--wrap">
            <div class="modal-header__main">
                <?= ModalChrome::title('Edit Tracks', Icon::EditTracks) ?>
                <?= Badge::html(CountFormatter::withNoun($fileCount, 'file', 'files'), BadgeTone::Accent) ?>
            </div>
            <div class="modal-header__actions">
                <?= ModalChrome::help(HelpDialog::EditTracks, $helpTopics ?? null) ?>
                <?= ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss']) ?>
            </div>
        </div>

        <div id="et-editor-view" class="et-editor-view<?= $hasTracks ? ' has-tracks' : '' ?>">
            <?php // Apply presets
            // Uses shared-builder spacing so the editor's top row and builder header
            // read as one family, without the field-group background around the combo.?>
            <div class="et-preset-row shared-builder-header-panel shared-builder-header-panel--compact-narrow" id="et-preset-row">
                <div class="shared-builder-header-row shared-builder-header-row--preset">
                    <label class="shared-builder-field-label" for="et-preset-combo-input">Apply Presets</label>
                    <div id="et-preset-combo" class="shared-builder-preset-select"
                         data-combo="<?= ViewEscape::jsonAttribute($presetCombo) ?>"></div>
                    <div class="shared-builder-hamburger-wrap et-preset-menu-wrap">
                        <button type="button" class="btn btn--sm shared-builder-hamburger-btn" id="et-preset-menu-toggle"
                                aria-expanded="false" aria-controls="et-preset-menu" aria-haspopup="menu"
                                aria-label="Preset actions" data-tooltip="Preset actions">
                            <i class="fa-solid fa-bars" aria-hidden="true"></i>
                        </button>
                        <div id="et-preset-menu" class="menu menu--end" role="menu"
                             aria-label="Preset actions" hidden>
                            <button type="button" class="menu-item" role="menuitem"
                                    data-preset-action="new">
                                <i class="<?= Icon::AddItem->classes() ?> menu-item-icon" aria-hidden="true"></i>New Preset
                            </button>
                            <button type="button" class="menu-item" role="menuitem"
                                    data-preset-action="edit" disabled>
                                <i class="<?= Icon::EditItem->classes() ?> menu-item-icon" aria-hidden="true"></i>Edit
                                Selected Preset
                            </button>
                            <button type="button" class="menu-item" role="menuitem"
                                    data-preset-action="duplicate" disabled>
                                <i class="<?= Icon::CopyAction->classes() ?> menu-item-icon" aria-hidden="true"></i>Duplicate
                                Selected Preset
                            </button>
                            <div class="menu-sep" role="presentation" aria-hidden="true"></div>
                            <button type="button" class="menu-item" role="menuitem"
                                    data-preset-action="manage">
                                <i class="fa-solid fa-list menu-item-icon" aria-hidden="true"></i>Manage
                                Presets
                            </button>
                        </div>
                    </div>
                    <div id="et-active-presets" class="shared-builder-actions-right shared-builder-actions-right--wrap et-active-presets" role="list"
                        aria-label="Active preset order"
                        data-preset-labels="<?= ViewEscape::jsonAttribute($presetLabels) ?>"></div>
                    <div class="et-file-filters">
                        <?= SearchField::open(small: true) ?>
                            <input type="search" class="search-field-input" id="et-file-search"
                                   aria-label="Search files" placeholder="Search files…" autocomplete="off" spellcheck="false">
                        <?= SearchField::close() ?>
                        <label class="et-supported-filter">
                            <input type="checkbox" id="et-supported-only">
                            <span>Supported Files Only</span>
                        </label>
                    </div>
                    <button type="button" class="btn btn--sm et-selector-toggle" id="et-selector-toggle"
                            aria-controls="et-selector" aria-expanded="<?= $selectorShown ? 'true' : 'false' ?>" aria-pressed="<?= $selectorShown ? 'true' : 'false' ?>"
                            data-tooltip="Show or hide the track selector">
                        <i class="<?= Icon::BulkSelect->classes() ?>" aria-hidden="true"></i>
                        <span>Bulk Select</span>
                        <i class="fa-solid <?= $selectorShown ? 'fa-chevron-up' : 'fa-chevron-down' ?> et-selector-toggle-caret" aria-hidden="true"></i>
                    </button>
                    <?= HiddenLine::open(row: true, attributes: ['id' => 'et-hidden-line']) ?>
                        <button type="button" class="btn btn--xs btn--ghost" data-tooltip="Empty the search and show every file" data-action="track-editor.show-all">Show All</button>
                    <?= HiddenLine::close() ?>
                </div>
            </div>

            <?php // Shown by app/track-editor while a shown file needs it, which says for how many
            // videos and of which formats. The label is the task option's own.?>
            <div class="et-convert" id="et-convert" hidden>
                <label class="et-convert-label">
                    <input type="checkbox" id="et-convert-check">
                    <span><?= ViewEscape::escape(TrackEditConversion::LABEL) ?></span>
                </label>
                <span class="et-convert-count" id="et-convert-count"></span>
                <span class="et-convert-note">Only a video you edit is converted.</span>
            </div>

            <?php // The selector strip picks the tracks a bulk change acts on. It sits outside the
            // scrolling list, so it never scrolls away. track-editor-selector.js renders the
            // facet chips from the tracks on screen and keeps them on two lines.?>
            <section class="et-selector" id="et-selector" aria-label="Select tracks"<?= $selectorShown ? '' : ' hidden' ?>>
                <span class="et-selector-lead">Select</span>
                <div class="et-selector-facets" id="et-selector-facets"></div>
                <div class="et-selector-side">
                    <span class="et-selector-tally" id="et-selector-tally" aria-live="polite">No tracks selected</span>
                    <button type="button" class="btn btn--sm btn--ghost" id="et-selector-clear" hidden>Clear</button>
                </div>
                <?php // The two guides are one tip that shows one half at a time, the by-hand guide in place
                // of the standing hint, so its X hides both and checking a box never adds a line to the strip.?>
                <?php if (HelpTipCallout::of($helpTipCallout ?? null)->shows(HelpTip::EditTracksSelector)): ?>
                    <?= Callout::open(CalloutTone::Guide, Icon::Guide, small: true, attributes: ['id' => 'et-selector-guide', 'hidden' => true], extra: 'et-selector-guide', tip: HelpTip::EditTracksSelector) ?>
                        <span>Your checked rows no longer match a chip. Click a chip to start over, or <?= ViewEscape::escape(CommandKey::current()->label()) ?>+click one to
                            add its tracks.</span>
                    <?= Callout::close() ?>
                    <?= Callout::open(CalloutTone::Guide, Icon::Guide, small: true, attributes: ['id' => 'et-selector-hint'], extra: 'et-selector-hint', tip: HelpTip::EditTracksSelector) ?>
                        <span>Chips in a group add up, and groups narrow each other, so <?= OptionName::html('Audio') ?> and Japanese picks
                            the Japanese audio. Check a row to add it, or Shift+click a range.</span>
                    <?= Callout::close() ?>
                <?php endif; ?>
                <div class="menu menu--sm menu--fixed et-selector-picks" id="et-selector-menu" role="menu" hidden></div>
            </section>

            <?php /*
                 HTMX transport only; the compiled plan is painted into the track rows and
                 warnings are shown with their matching file headings.
            */ ?>
            <div id="edit-tracks-preview" hidden></div>

            <?php // Modal-level title-format config: token picker catalog, premade
            // + saved formats, and the language display-name map so the client can
            // re-resolve {language_name} live. Parsed once by title-template wiring.?>
            <script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="application/json" id="et-title-format-config" data-lang-names><?= ViewEscape::jsonElement($titleFormatConfig) ?></script>

            <div class="et-body-region">
            <div class="et-body" id="edit-tracks-root" data-scroll-host<?= Cast::toInt($replacesStaged ?? 0) > 0 ? ' data-replaces-staged="' . Cast::toInt($replacesStaged ?? 0) . '"' : '' ?>>
                <?php if (($opening ?? null) !== null): ?>
                    <script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="application/json" data-et-opening><?= ViewEscape::jsonElement($opening) ?></script>
                <?php endif; ?>
                <?php // One column header for the whole list, pinned while it scrolls. It shares
                // the row grid, so each label sits over its column. The select column holds
                // the box that selects every shown track.?>
                <?php if ($files !== []): ?>
                    <div class="list-head et-colheader">
                        <label class="et-select et-select--all">
                            <input type="checkbox" class="et-select-check" data-select-all
                                   aria-label="Select every shown track">
                        </label>
                        <span class="list-head__name" aria-hidden="true">Track</span>
                        <span class="list-head__name" aria-hidden="true">Codec</span>
                        <span class="list-head__name" aria-hidden="true">Info</span>
                        <span class="list-head__name" aria-hidden="true">Language</span>
                        <span class="list-head__name" aria-hidden="true">Title</span>
                        <span class="list-head__name" aria-hidden="true">Flags</span>
                        <span class="list-head__name" aria-hidden="true"></span>
                    </div>
                <?php endif; ?>
                <?php // app/track-editor-view draws the files near the screen between two spacers
                // it adds here, from the files in script[data-et-files] and the two templates
                // below, so a long series opens without a row for each of its tracks.?>
                <?= EmptyState::open(small: true, attributes: ['id' => 'et-filter-empty', 'role' => 'status', 'hidden' => true], tag: 'p') ?>No files match the current filter.<?= EmptyState::close('p') ?>
            </div>
                <?php // The action bar sits outside the scrolling list so its shadow is not clipped.
                // Each button shows the selection's value and opens its popover.?>
                <div class="bulk-bar bulk-bar--compact-narrow et-actions" id="et-actions" role="toolbar" aria-label="Selected tracks" hidden>
                    <strong><span data-et-action-count>0</span> selected</strong>
                    <button type="button" class="btn btn--sm" data-et-action="language"
                            aria-haspopup="dialog" aria-expanded="false">
                        <?= Icon::TrackLanguage->html() ?>
                        <span>Language</span>
                        <span class="et-action-value" data-et-action-value></span>
                        <i class="fa-solid fa-caret-down" aria-hidden="true"></i>
                    </button>
                    <button type="button" class="btn btn--sm" data-et-action="title"
                            aria-haspopup="dialog" aria-expanded="false">
                        <?= Icon::TrackTitle->html() ?>
                        <span>Title</span>
                        <span class="et-action-value" data-et-action-value></span>
                        <i class="fa-solid fa-caret-down" aria-hidden="true"></i>
                    </button>
                    <button type="button" class="btn btn--sm" data-et-action="properties"
                            aria-haspopup="dialog" aria-expanded="false">
                        <?= Icon::TrackProperties->html() ?>
                        <span>Flags</span>
                        <i class="fa-solid fa-caret-down" aria-hidden="true"></i>
                    </button>
                    <button type="button" class="btn btn--sm" data-et-action="move"
                            aria-haspopup="menu" aria-expanded="false">
                        <?= Icon::TrackMove->html() ?>
                        <span>Move</span>
                        <i class="fa-solid fa-caret-down" aria-hidden="true"></i>
                    </button>
                    <button type="button" class="btn btn--sm bulk-bar-danger" data-et-action="remove">
                        <?= Icon::DeleteItem->html() ?>
                        <span data-et-action-label>Remove</span>
                    </button>
                    <button type="button" class="btn btn--sm btn--icon" data-et-action="clear"
                            aria-label="Clear the selection" data-tooltip="Clear the selection">
                        <?= Icon::ClearSelection->html() ?>
                    </button>
                </div>
            </div>

            <?php // Language-picker options, rendered once; track-editor.js clones these
            // into a single shared popover so a large folder modal stays light.?>
            <template id="et-lang-options" data-lang-options><?php
                $etRegionalStarted = false;
                foreach ($languageOptions as $etOpt):
                    $etVal = Cast::toString($etOpt['value'] ?? '');
                    $etLabel = Cast::toString($etOpt['label'] ?? '');
                    if ($etVal === '') {
                        continue;
                    }
                    if (!$etRegionalStarted && str_contains($etVal, '-')):
                        $etRegionalStarted = true; ?>
                        <div class="menu-heading lang-field-sep">Regional</div>
                    <?php endif; ?>
                    <button type="button" class="menu-item lang-field-opt"
                            data-value="<?= ViewEscape::escape($etVal) ?>"><?= ViewEscape::escape($etLabel) ?></button>
                <?php endforeach; ?></template>

            <div id="et-selection-issues" hidden></div>
            <details class="reference-disclosure" id="et-stale-issues" hidden><summary>Earlier Results</summary><ul class="issue-region-list" data-stale-list></ul></details>
            <div id="edit-tracks-issue-response" hidden></div>
            <script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="application/json" data-initial-issues><?= ViewEscape::jsonElement(['issues' => array_merge(...array_map(static fn(array $file): array => is_array($file['issues'] ?? null) ? $file['issues'] : [], $files)), 'regions' => $issueRegions]) ?></script>
            <script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="application/json" data-et-files><?= ViewEscape::jsonElement($fileViews) ?></script>
            <?php // The file a drawn file is built from. A file whose tracks cannot be edited
            // loses the parts that belong to tracks, and the others lose the note.?>
            <template id="et-file-template">
                <div class="et-file">
                    <div class="et-file-head">
                        <span class="et-file-meta">
                            <label class="et-select et-select--file">
                                <input type="checkbox" class="et-select-check" data-select-file
                                       aria-label="Select every track in this file">
                            </label>
                            <?php // The icon is the filename column's own per-extension icon, so an
                            // mkv heading here looks like the same mkv in the table.?>
                            <span class="et-file-identity">
                                <span class="et-file-icon"></span>
                                <?php // An isolating element, so a file name in a right-to-left script,
                                // such as "סרטים בעברית 4K (2024).mkv", reads whole.?>
                                <bdi class="et-file-name"></bdi>
                                <?php // Shown while a track of this file holds an unsaved edit. It
                                // follows the name, so appearing moves neither the name nor the meta.?>
                                <?= StateDot::html(StateDotTone::AccentHighlight, 'This file has unsaved changes', ['hidden' => true, 'data-file-changed' => true]) ?>
                            </span>
                            <span class="et-file-summary"></span>
                            <span class="et-file-selected" hidden></span>
                            <?= Badge::html('', small: true) ?>
                            <span class="et-file-note"></span>
                        </span>
                    </div>
                    <?php // Shown while the file's MediaInfo comes from a fast read that can hold a wrong value
                    // for one of its tracks. app/track-editor-fast-read reads it when the button is pressed.?>
                    <div data-fast-read hidden>
                        <?= Callout::html(
                            'The codec, channels, or HDR format shown here can be wrong until the ' . OptionName::html('Detailed MediaInfo') . ' of this file is read.',
                            CalloutTone::Info,
                            Icon::StatusInfo,
                            small: true,
                            trailing: '<button type="button" class="btn btn--sm" data-action="track-editor.read-detailed" data-tooltip="Reads it for every file listed here that waits for it, and keeps your edits.">Read Detailed MediaInfo</button>',
                        ) ?>
                    </div>
                    <div class="et-file-callouts" data-file-issues></div>
                    <div data-held-edits hidden></div>
                    <div data-analysis-region></div>
                    <div class="et-tracks"></div>
                </div>
            </template>
            <?php // The row a drawn track is built from, which app/track-editor-view fills from
            // the track's record. Its icon map names each track type's glyph and classes and
            // the two finding markers.?>
            <template id="et-track-template" data-icons="<?= ViewEscape::escape(Json::encodeValue($rowIcons) ?? '{}') ?>">
                <div class="et-track">
                    <span class="et-select-cell">
                        <label class="et-select" data-tooltip="Select for bulk edit">
                            <input type="checkbox" class="et-select-check"
                                   data-select aria-label="Select track for bulk edit">
                        </label>
                    </span>
                    <?php // The label names the track by its type and its place among that type's
                    // tracks, such as A2, and shows a move as A2 → A1.?>
                    <span class="et-track-name">
                        <button class="shared-builder-drag-handle" type="button" draggable="true"
                                data-tooltip="Drag to reorder" aria-label="Drag to reorder"
                                tabindex="-1">⣿
                        </button>
                        <i class="fa-solid et-type" aria-hidden="true"></i>
                        <span class="et-track-label"></span>
                        <span class="et-track-issue" role="img" hidden></span>
                    </span>
                    <span class="et-codec-wrap">
                        <span class="et-codec"></span>
                    </span>
                    <span class="et-spec"></span>
                    <span class="lang-field">
                        <input type="text" class="control control--sm control--bare control--fit et-input lang-field-input" data-field="language"
                               value="" placeholder="None" size="4"
                               aria-label="Language" spellcheck="false" autocomplete="off">
                        <span class="lang-field-name" aria-hidden="true"></span>
                        <button type="button" class="lang-field-pick" tabindex="-1"
                                aria-label="Pick language" data-tooltip="Pick language">
                            <i class="fa-solid fa-caret-down" aria-hidden="true"></i>
                        </button>
                    </span>
                    <?php // The title format button opens the popover that sets the track's format
                    // and how it combines with the current title.?>
                    <span class="et-title-cell">
                        <span class="control-affix et-title-box">
                            <input type="text" class="control control--sm et-input et-title et-input--flex"
                                   data-field="title" value=""
                                   placeholder="Title" spellcheck="false" autocomplete="off">
                            <button type="button" class="btn btn--icon btn--xs btn--ghost control-affix-action et-title-revert" hidden
                                    aria-label="Revert the title" data-tooltip="Revert the title">
                                <?= Icon::Undo->html() ?>
                            </button>
                        </span>
                        <button type="button" class="btn btn--icon btn--sm et-title-format"
                                aria-haspopup="dialog" aria-expanded="false"
                                aria-label="Title format" data-tooltip="Title format">
                            <?= Icon::TitleFormat->html() ?>
                        </button>
                    </span>
                    <span class="track-flag-group">
                    <?php foreach (TrackFlag::cases() as $flag): ?>
                        <?= TrackFlag::toggle($flag, false, ['data-field' => $flag->value, 'data-source-state' => 'unknown', 'data-edit-decision' => 'leave']) ?>
                    <?php endforeach; ?>
                    </span>
                    <?php // A fixed slot each for the Modified or Removed badge, the row menu and the
                    // trash, so the badge appearing moves neither control.?>
                    <span class="et-status">
                        <?= Badge::html('Modified', BadgeTone::AccentHighlight, attributes: ['aria-label' => 'Modified track'], extra: 'et-modified-mark') ?>
                        <?= Badge::html('Removed', BadgeTone::Danger, attributes: ['aria-label' => 'Removed track'], extra: 'et-removed-mark') ?>
                        <button type="button" class="btn btn--icon btn--ghost btn--sm et-like-this"
                                aria-haspopup="menu" aria-expanded="false"
                                aria-label="Select similar tracks"
                                data-tooltip="Select similar tracks">
                            <?= Icon::MoreActions->html() ?>
                        </button>
                        <input type="checkbox" class="et-keep-input" data-field="keep" checked
                               aria-label="Keep this track">
                        <label class="et-keep et-drop"
                               data-tooltip="Remove this track. This rewrites the whole file.">
                            <?= Icon::DeleteItem->html() ?>
                        </label>
                    </span>
                </div>
            </template>
            <div class="modal-statusbar modal-statusbar--strip" id="edit-tracks-status" aria-live="polite">
                <i class="<?= Icon::ErrorAlert->classes() ?>" data-et-status-icon aria-hidden="true" hidden></i>
                <span data-et-status-text></span>
                <?= Callout::open(CalloutTone::Danger, Icon::StatusError, small: true, attributes: ['id' => 'et-blocker', 'hidden' => true]) ?>
                    <div class="et-blocker-body">
                        <span data-et-blocker-text></span>
                    </div>
                <?= Callout::close() ?>
            </div>

            <div class="modal-footer modal-footer--split">
                <span class="et-footer-counts" id="et-footer-counts" aria-live="polite">
                    <?= Badge::html('0 changed files', attributes: ['id' => 'et-changed-files-count', 'aria-live' => 'off'], extra: 'et-count-detail') ?>
                    <?= Badge::html('0 changed tracks', attributes: ['id' => 'et-changed-tracks-count', 'aria-live' => 'off']) ?>
                    <?= Badge::html('0 removed tracks', attributes: ['id' => 'et-removed-tracks-count', 'aria-live' => 'off']) ?>
                    <?= Badge::open(attributes: ['id' => 'et-warning-count', 'role' => 'button', 'tabindex' => '0', 'aria-live' => 'off', 'aria-pressed' => 'false']) ?>
                        <i class="<?= Icon::StatusWarning->classes() ?>" aria-hidden="true"></i>
                        <span>0 warnings</span>
                    <?= Badge::close() ?>
                    <?= Badge::open(attributes: ['id' => 'et-error-count', 'role' => 'button', 'tabindex' => '0', 'aria-live' => 'off', 'aria-pressed' => 'false']) ?>
                        <i class="<?= Icon::ErrorAlert->classes() ?>" aria-hidden="true"></i>
                        <span>0 errors</span>
                    <?= Badge::close() ?>
                    <span class="et-footer-note et-count-detail" id="et-affected-files-count" aria-live="off" hidden>in 0 files</span>
                    <span class="et-footer-note" id="et-ignored-count" aria-live="off" hidden>0 ignored</span>
                    <span class="et-footer-note" id="et-left-out" aria-live="off" hidden></span>
                    <span class="issue-region-announcement" data-issue-region-announcement></span>
                </span>
                <?php // Undo and Reset act on every edit in the modal, not just the bulk
                // ones, so they lead the footer as its edit history rather than sit inside
                // the collapsible bulk toolbar, where they would be hidden and mislabeled.?>
                <div class="et-footer-group" role="group" aria-label="Edit history">
                    <button type="button" class="btn btn--xs btn--ghost" id="et-undo" disabled
                            data-tooltip="Undo the last change" aria-label="Undo the last change">
                        <?= Icon::Undo->html() ?>
                        <span>Undo</span>
                    </button>
                    <button type="button" class="btn btn--xs btn--ghost" id="et-reset"
                            data-tooltip="Reset every track in every file to how it opened" aria-label="Reset">
                        <?= Icon::ResetChanges->html() ?>
                        <span>Reset</span>
                    </button>
                </div>
                <div class="et-footer-group" role="group" aria-label="Subtitle content checks" data-analyze-group<?= $contentCheckStartable ? '' : ' hidden' ?>>
                    <button type="button" class="btn btn--xs btn--ghost" data-analyze-subtitles
                            data-tooltip="Read subtitle text in the background so cue count and language checks can run.">Check Subtitle Content</button>
                </div>
                <div class="modal-footer__actions">
                    <?php // app/track-editor-modified shows the form that fits the edits. A dialog
                    // opened from Staged Files only says that its new video replaces the waiting one.
                    if ($stagesOutput ?? false):
                        $stagedReplaces = Cast::toInt($replacesStaged ?? 0) > 0; ?>
                        <span class="et-footer-note" id="et-staged-note" hidden>
                            <?php foreach (StagedOutputNote::forms($stagedReplaces) as $stagedForm => $stagedParts): ?>
                                <span data-staged-form="<?= ViewEscape::escape($stagedForm) ?>" hidden><?php foreach ($stagedParts as $part): if ($part['count'] !== ''): ?><span data-staged-count="<?= ViewEscape::escape($part['count']) ?>"></span><?php endif; ?><?= OptionName::marked($part['text']) ?><?php endforeach; ?></span>
                            <?php endforeach; ?>
                        </span>
                    <?php endif; ?>
                    <?php // The same after options as move, copy and rename. Edit Tracks changes files
                    // in place, so a rescan is the matching follow-up, and the task gates the rescan
                    // on this option. app/track-editor.js reads the file use box by id.
                    $askConnectionsContext = 'edit-tracks';
                    $afterOptionsFileUse = true;
                    $fileUseInputId = 'edit-tracks-check-file-use';
                    require __DIR__ . '/ctx-dialog-after-options.php'; ?>
                    <button type="button" class="btn btn--ghost" data-action="ctx.dismiss">Cancel</button>
                    <button type="button" class="btn btn--primary" id="edit-tracks-save"
                            disabled
                            data-action="track-editor.submit">
                        Apply Edits
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>
<?php // The Tracks Preset Builder opens here as a dialog of its own. Edit Tracks stays in the page
// unseen meanwhile, so it keeps its edits, its selection and its scroll position.?>
<div id="et-builder-view" hidden></div>

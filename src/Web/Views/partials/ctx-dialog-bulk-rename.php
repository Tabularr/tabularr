<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\SettingsPath;
use App\Core\Utils\VisibleText;
use App\Library\Rename\BulkRenameMode;
use App\Library\Rename\RenameRules;
use App\MediaTable\Presets\PresetLimits;
use App\MediaTable\Presets\UiPreset;
use App\Tasks\Execution\Models\LongNamesTaskOption;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Help\HelpTip;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\ComboField;
use App\Web\Presenters\HelpTipCallout;
use App\Web\Presenters\HiddenLine;
use App\Web\Presenters\LibraryAccessLink;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\ViewEscape;

/** The bulk rename dialog previews Rules, List, Template and Edit modes. */

/** @var list<array{id: int, filename: string, dir: string, modified: int}> $files */
$files = array_values((array) ($files ?? []));
/** @var array<string, mixed> $rules */
$rules = (array) ($rules ?? []);
$errorMessage = Cast::toString($errorMessage ?? '');
$csrfToken = Cast::toString($csrfToken ?? '');
/** @var list<UiPreset> $renamePresets */
$renamePresets = array_values((array) ($renamePresets ?? []));
$lastMode = (BulkRenameMode::tryFrom(Cast::toString($lastMode ?? '')) ?? BulkRenameMode::Rules)->value;
$nameList = Cast::toString($nameList ?? '');
$edits = Cast::toString($edits ?? '');
$keepOriginalExtension = $keepOriginalExtension ?? true;
$numberConflicts = $numberConflicts ?? false;
$preserveSubtitleTags = Cast::toBool($rules['preserve_subtitle_tags'] ?? true);
$renameSidecars = Cast::toBool($rules['rename_sidecars'] ?? $renameSidecars ?? true);
$longNames = Cast::toString($rules[LongNamesTaskOption::KEY] ?? LongNamesTaskOption::APP_SETTING);
/** @var array<int, list<string>> $sidecars */
$sidecars = is_array($sidecars ?? null) ? $sidecars : [];
/** @var array<string, list<string>> $folderNames */
$folderNames = is_array($folderNames ?? null) ? $folderNames : [];
$matchMode = Cast::toString($rules['match_mode'] ?? 'literal');
if (!in_array($matchMode, RenameRules::MATCH_MODES, true)) {
    $matchMode = 'literal';
}
$subtitleNaming = $subtitleNaming ?? [];
$extensions = $extensions ?? [];
$caseVocabulary = $caseVocabulary ?? ['spellings' => [], 'audioCodecs' => [], 'smallWords' => []];
$selectedFileIds = is_array($selectedFileIds ?? null) ? $selectedFileIds : null;
/** @var array<int, array{season: int, episode: int}> $episodes */
$episodes = is_array($episodes ?? null) ? $episodes : [];
/** @var array<string, mixed> $templateContexts */
$templateContexts = is_array($templateContexts ?? null) ? $templateContexts : [];
/** @var list<string> $loadedFields the library fields every file's context holds */
$loadedFields = is_array($loadedFields ?? null) ? $loadedFields : [];
/** @var list<array<string, mixed>> $fieldGroups */
$fieldGroups = array_values((array) ($fieldGroups ?? []));
/** @var array<string, mixed> $tokenScopes */
$tokenScopes = is_array($tokenScopes ?? null) ? $tokenScopes : [];
$rv = static fn(string $key, string $default = ''): string => Cast::toString($rules[$key] ?? $default);
$checked = static fn(string $key): string => !empty($rules[$key]) ? ' checked' : '';
/** @param array<string, mixed> $config */
$comboAttr = static function (array $config): string {
    return ViewEscape::jsonAttribute($config);
};
/** The Count from segmented control beside a position field, with End checked when the rule counts from the end. */
$countFromTip = 'Positions count from the start or the end of the name. A negative one counts from the end.';
$countFromControl = static fn(string $name, string $id): string => '<span class="br-group-label" id="' . ViewEscape::escape($id) . '-label" data-tooltip="' . ViewEscape::escape($countFromTip) . '">Count from</span>'
    . '<div class="segmented-control segmented-control--sm" id="' . ViewEscape::escape($id) . '" role="radiogroup" aria-labelledby="' . ViewEscape::escape($id) . '-label"'
    . ' data-tooltip="' . ViewEscape::escape($countFromTip) . '">'
    . '<input type="radio" class="segmented-control__input" id="' . ViewEscape::escape($id) . '-start" name="' . ViewEscape::escape($name) . '" value="start"'
    . (Cast::toString($rules[$name] ?? '') === 'end' ? '' : ' checked') . '><label class="segmented-control__item" for="' . ViewEscape::escape($id) . '-start">Start</label>'
    . '<input type="radio" class="segmented-control__input" id="' . ViewEscape::escape($id) . '-end" name="' . ViewEscape::escape($name) . '" value="end"'
    . (Cast::toString($rules[$name] ?? '') === 'end' ? ' checked' : '') . '><label class="segmented-control__item" for="' . ViewEscape::escape($id) . '-end">End</label>'
    . '</div>';
$fileCount = count($files);

$presetData = ViewEscape::jsonElement([
        'presets' => $renamePresets,
        'lastMode' => $lastMode,
        'modes' => array_column(BulkRenameMode::cases(), 'value'),
        'contexts' => $templateContexts,
        'loadedFields' => $loadedFields,
        'fieldGroups' => $fieldGroups,
        'tokenScopes' => $tokenScopes,
        'subtitleNaming' => $subtitleNaming,
        'extensions' => $extensions,
        'caseVocabulary' => $caseVocabulary,
        'folderNames' => $folderNames,
    ]);
$presetOptions = [['value' => '', 'label' => 'No Preset']];
foreach ($renamePresets as $preset) {
    $presetMode = Cast::toString($preset->config['mode'] ?? '');
    if ($presetMode !== $lastMode) {
        continue;
    }
    $presetOptions[] = [
        'value' => (string) $preset->id,
        'label' => $preset->name,
        'optClass' => $preset->isSystem ? 'combobox-option--system' : '',
    ] + ($preset->description === '' ? [] : ['description' => $preset->description]);
}
?>
<div class="modal-backdrop"
     data-modal-dismiss="dismissCtxDialog">
    <div class="modal-content modal-size--elastic br-modal" role="dialog" aria-modal="true" aria-label="Bulk Rename">
        <div class="modal-header">
            <div class="modal-header__main">
                <?= ModalChrome::title('Bulk Rename', Icon::AutomaticRule) ?>
                <?= Badge::html(CountFormatter::withNoun($fileCount, 'file', 'files'), BadgeTone::Accent) ?>
            </div>
            <?= ModalChrome::help(HelpDialog::BulkRename, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss']) ?>
        </div>

        <form hx-post="/partials/ctx-dialog/bulk-rename"
              hx-ext="json-body"
              hx-target="#ctx-dialog-anchor"
              hx-swap="innerHTML"
              class="modal-form"
              id="bulk-rename-form" method="post">
            <input type="hidden" name="_csrf" value="<?= ViewEscape::escape($csrfToken) ?>">
            <input type="hidden" name="mode" id="br-mode" value="<?= ViewEscape::escape($lastMode) ?>">
            <input type="hidden" name="template" id="br-template" value="">
            <input type="hidden" name="edits" id="br-edits" value="<?= ViewEscape::escape($edits) ?>">

            <script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="application/json" id="br-preset-data"><?= $presetData ?></script>

            <div class="br-body">
                <div class="br-preview">
                    <div class="br-preview-head">
                        <label class="br-check br-select-all" data-tooltip="Include or exclude every file">
                            <input type="checkbox" id="br-select-all" checked>
                            <span>Select All</span>
                        </label>
                        <label class="br-check br-hide-unchanged" data-tooltip="Hides unchanged files, except in Edit mode before the first edit.">
                            <input type="checkbox" id="br-hide-unchanged">
                            <span>Hide Unchanged</span>
                        </label>
                        <div class="br-file-filter">
                            <label class="br-group-label" for="br-file-filter">Filter Files</label>
                            <?= SearchField::open(small: true) ?>
                                <input type="search" class="search-field-input" id="br-file-filter" autocomplete="off">
                            <?= SearchField::close() ?>
                        </div>
                        <span class="br-preview-meta" id="br-preview-meta"></span>
                        <?= HiddenLine::open(attributes: ['id' => 'br-hidden-line']) ?>
                            <button type="button" class="btn btn--xs btn--ghost" data-tooltip="Empty the filter and turn Hide Unchanged off" data-action="bulk-rename.show-all">Show All</button>
                        <?= HiddenLine::close() ?>
                    </div>
                    <div class="card card--flush br-list" id="bulk-rename-list">
                        <div class="br-rows">
                        <?php foreach ($files as $i => $f): ?>
                            <div class="br-row"
                                 data-file-id="<?= ViewEscape::escape((string) $f['id']) ?>"
                                 data-original="<?= ViewEscape::escape(VisibleText::validUtf8($f['filename'])) ?>"
                                 data-dir="<?= ViewEscape::path($f['dir']) ?>"
                                 data-modified="<?= ViewEscape::escape((string) $f['modified']) ?>"<?php if (isset($episodes[$f['id']])): ?>
                                 data-season="<?= ViewEscape::escape((string) $episodes[$f['id']]['season']) ?>"
                                 data-episode="<?= ViewEscape::escape((string) $episodes[$f['id']]['episode']) ?>"<?php endif; ?><?php if (isset($sidecars[$f['id']])): ?>
                                 data-sidecars="<?= ViewEscape::jsonAttribute($sidecars[$f['id']]) ?>"<?php endif; ?>>
                                <input type="hidden" name="ordered_file_ids[]" value="<?= ViewEscape::escape((string) $f['id']) ?>">
                                <label class="br-row-select" data-tooltip="Include this file in the rename">
                                    <input type="checkbox" class="br-row-check" name="file_ids[]"
                                           value="<?= ViewEscape::escape((string) $f['id']) ?>"<?= $selectedFileIds === null || in_array($f['id'], $selectedFileIds, true) ? ' checked' : '' ?>
                                           aria-label="Rename <?= ViewEscape::escape($f['filename']) ?>">
                                </label>
                                <div class="br-gutter">
                                    <span class="br-idx"><?= ViewEscape::escape((string) ($i + 1)) ?></span>
                                    <span class="br-mark" aria-hidden="true"></span>
                                </div>
                                <div class="br-names">
                                    <div class="name-change">
                                        <div class="br-old-name"><?= ViewEscape::name($f['filename']) ?></div>
                                        <div class="br-new-name"></div>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <div class="br-rules-top">
                    <div class="segmented-control br-mode" id="br-mode-switch" role="group"
                         aria-label="Rename mode"
                         data-tooltip="Choose how the new filenames are built.">
                        <?php foreach (BulkRenameMode::cases() as $mode): ?>
                        <button type="button" class="segmented-control__item<?= $lastMode === $mode->value ? ' is-active' : '' ?>"
                                data-mode="<?= ViewEscape::escape($mode->value) ?>" aria-pressed="<?= $lastMode === $mode->value ? 'true' : 'false' ?>"><?= ViewEscape::escape($mode->label()) ?></button>
                        <?php endforeach; ?>
                    </div>
                    <div class="br-preset-bar"<?= in_array($lastMode, [BulkRenameMode::List->value, BulkRenameMode::Edit->value], true) ? ' hidden' : '' ?>>
                        <div class="br-combo br-preset-select"
                             id="br-preset-select"
                             data-combo="<?= $comboAttr([
                                 'options' => $presetOptions,
                                 'value' => '',
                                 'className' => 'combobox--sm',
                                 'ariaLabel' => 'Rename Preset',
                             ]) ?>"></div>
                        <span class="br-preset-dirty" id="br-preset-dirty" role="img" aria-label="Rules differ from the loaded preset" data-tooltip="Rules differ from the loaded preset" hidden>&bull;</span>
                        <button type="button" class="btn btn--xs btn--ghost" id="br-preset-save" data-tooltip="Save the current rules over the loaded preset, with its name and description"
                                aria-expanded="false" aria-controls="br-preset-saveas-row" disabled>Save&hellip;</button>
                        <div class="br-preset-saveas-anchor">
                            <button type="button" class="btn btn--xs btn--ghost" id="br-preset-saveas" data-tooltip="Save the current rules as a new preset"
                                    aria-expanded="false" aria-controls="br-preset-saveas-row">Save As&hellip;</button>
                            <div class="popover popover--sm popover--above popover--end br-preset-saveas-panel" id="br-preset-saveas-row" role="group" aria-label="Save rename preset" hidden>
                                <label for="br-preset-name">Preset Name</label>
                                <input type="text" class="control control--sm br-input" id="br-preset-name"
                                       autocomplete="off" spellcheck="false" maxlength="120">
                                <label for="br-preset-description">Description</label>
                                <input type="text" class="control control--sm br-input" id="br-preset-description"
                                       autocomplete="off" maxlength="<?= PresetLimits::DESCRIPTION_LENGTH ?>" placeholder="<?= PresetLimits::DESCRIPTION_PLACEHOLDER ?>">
                                <div class="br-preset-saveas-actions">
                                    <button type="button" class="btn btn--xs btn--ghost" id="br-preset-saveas-confirm">Save Preset</button>
                                    <button type="button" class="btn btn--xs btn--ghost" id="br-preset-saveas-cancel">Cancel</button>
                                </div>
                            </div>
                        </div>
                        <button type="button" class="btn btn--xs btn--ghost btn--danger-quiet" id="br-preset-delete" data-tooltip="Delete the loaded preset" disabled>Delete</button>
                    </div>
                </div>

                <div class="br-mode-panels">
                    <div class="br-edit-strip" id="br-edit-strip"<?= $lastMode === BulkRenameMode::Edit->value ? '' : ' hidden' ?>>
                        <div class="list-toolbar">
                            <div class="br-edit-anchor" data-tooltip="New direct edits count their position from this end of the name.">
                                <span class="br-group-label" id="br-edit-anchor-label">Edit position</span>
                                <div class="segmented-control segmented-control--sm" id="br-edit-anchor" role="group" aria-labelledby="br-edit-anchor-label">
                                    <button type="button" class="segmented-control__item is-active" data-anchor="start" aria-pressed="true">Start</button>
                                    <button type="button" class="segmented-control__item" data-anchor="end" aria-pressed="false">End</button>
                                </div>
                            </div>
                            <label class="br-check" data-tooltip="Direct edits count positions in the whole name, extension and subtitle tags included">
                                <input type="checkbox" id="br-edit-ext">
                                <span>Edit the Whole Name</span>
                            </label>
                            <div class="br-edit-actions">
                                <div class="br-edit-case" id="br-edit-case" role="group" aria-label="Change case" hidden>
                                    <button type="button" class="btn btn--xs btn--ghost" data-case="upper" aria-keyshortcuts="Alt+U" data-tooltip="Makes the selection uppercase in every checked file. Alt+U does the same.">UPPERCASE</button>
                                    <button type="button" class="btn btn--xs btn--ghost" data-case="lower" aria-keyshortcuts="Alt+L" data-tooltip="Makes the selection lowercase in every checked file. Alt+L does the same.">lowercase</button>
                                    <button type="button" class="btn btn--xs btn--ghost" data-case="title" aria-keyshortcuts="Alt+C" data-tooltip="Makes the selection title case in every checked file. Alt+C does the same.">Title Case</button>
                                </div>
                                <button type="button" class="btn btn--xs btn--ghost" id="br-edit-undo" data-tooltip="Undo the last edit" disabled>Undo</button>
                                <button type="button" class="btn btn--xs btn--ghost" id="br-edit-redo" data-tooltip="Redo the last undone edit" disabled>Redo</button>
                                <button type="button" class="btn btn--xs btn--ghost" id="br-edit-clear" data-tooltip="Remove every direct edit" disabled>Clear</button>
                            </div>
                        </div>
                        <div class="br-edit-list" id="br-edit-list" role="list" aria-label="Direct edits"></div>
                        <div class="field-help" id="br-edit-guide">Drag across a new name and type to change every checked file.</div>
                    </div>

                    <div class="br-current-name" id="br-current-name"<?= $lastMode === 'current_name' ? '' : ' hidden' ?>>
                    <div class="tabs br-tabs-row">
                        <div class="br-families" role="tablist" aria-label="Rename rule families">
                            <button type="button" class="tabs__tab is-active" data-tab="replace" role="tab" aria-selected="true">Replace<span class="tabs__dot" hidden></span></button>
                            <button type="button" class="tabs__tab" data-tab="add" role="tab" aria-selected="false">Add<span class="tabs__dot" hidden></span></button>
                            <button type="button" class="tabs__tab" data-tab="remove" role="tab" aria-selected="false">Remove<span class="tabs__dot" hidden></span></button>
                            <button type="button" class="tabs__tab" data-tab="number" role="tab" aria-selected="false">Number<span class="tabs__dot" hidden></span></button>
                            <button type="button" class="tabs__tab" data-tab="case" role="tab" aria-selected="false">Case<span class="tabs__dot" hidden></span></button>
                            <button type="button" class="tabs__tab" data-tab="cleanup" role="tab" aria-selected="false">Cleanup<span class="tabs__dot" hidden></span></button>
                            <button type="button" class="tabs__tab" data-tab="characters" role="tab" aria-selected="false">Characters<span class="tabs__dot" hidden></span></button>
                            <button type="button" class="tabs__tab" data-tab="extension" role="tab" aria-selected="false">Extension<span class="tabs__dot" hidden></span></button>
                        </div>
                        <div class="br-tabs-global">
                            <label class="br-check" data-tooltip="Apply rules to the extension as well as the name stem">
                                <input type="checkbox" id="br-ext" name="include_extension" value="1"<?= $checked('include_extension') ?>>
                                <span>Include Extension</span>
                            </label>
                        </div>
                    </div>

                    <div class="br-tabpanel is-active" data-panel="replace" role="tabpanel">
                        <span class="br-field br-field--grow">
                            <label class="br-group-label" for="br-find">Find</label>
                            <input type="text" class="control control--sm br-input br-input--flex" id="br-find" name="find"
                                   value="<?= ViewEscape::escape($rv('find')) ?>" autocomplete="off" spellcheck="false">
                        </span>
                        <span class="br-field br-field--grow">
                            <span class="br-sep">&rarr;</span>
                            <label class="br-group-label" for="br-replace">With</label>
                            <input type="text" class="control control--sm br-input br-input--flex" id="br-replace" name="replace_with"
                                   value="<?= ViewEscape::escape($rv('replace_with')) ?>" autocomplete="off" spellcheck="false">
                            <label class="br-toggle" data-tooltip="Case sensitive">
                                <input type="checkbox" id="br-case" name="case_sensitive" value="1" aria-label="Case sensitive"<?= $checked('case_sensitive') ?>>
                                <span>Aa</span>
                            </label>
                        </span>
                        <span class="br-field">
                            <span class="br-group-label" id="br-match-mode-label">Match</span>
                            <div class="segmented-control segmented-control--sm" id="br-match-mode" role="radiogroup" aria-labelledby="br-match-mode-label">
                                <?php foreach (['literal' => 'Literal', 'wildcard' => 'Wildcard', 'regex' => 'Regex'] as $matchValue => $matchName): ?>
                                    <input type="radio" class="segmented-control__input" id="br-match-mode-<?= ViewEscape::escape($matchValue) ?>" name="match_mode" value="<?= ViewEscape::escape($matchValue) ?>"<?= $matchMode === $matchValue ? ' checked' : '' ?>><label class="segmented-control__item" for="br-match-mode-<?= ViewEscape::escape($matchValue) ?>"><?= ViewEscape::name($matchName) ?></label>
                                <?php endforeach; ?>
                            </div>
                        </span>
                        <span class="br-field">
                            <label class="br-group-label" for="br-occurrence-input" data-tooltip="Replace changes every match of Find, the first, or the last.">Occurrences</label>
                            <div class="br-combo" id="br-occurrence" data-combo="<?= $comboAttr([
                                'name' => 'occurrence',
                                'options' => [
                                    ['value' => 'all', 'label' => 'All'],
                                    ['value' => 'first', 'label' => 'First'],
                                    ['value' => 'last', 'label' => 'Last'],
                                ],
                                'value' => Cast::toString($rules['occurrence'] ?? 'all'),
                                'className' => 'combobox--sm',
                            ]) ?>"></div>
                        </span>
                        <div class="br-wildcard-hint" id="br-wildcard-hint"<?= $matchMode === 'wildcard' ? '' : ' hidden' ?>><p class="field-help">Matches any text with * and one character with ?, and each * in With puts back its match. Occurrences is off, because a wildcard matches the name once.</p></div>
                    </div>

                    <div class="br-tabpanel" data-panel="add" role="tabpanel" hidden>
                        <span class="br-field br-field--grow">
                            <label class="br-group-label" for="br-prefix">Prefix</label>
                            <input type="text" class="control control--sm br-input br-input--flex" id="br-prefix" name="prefix"
                                   value="<?= ViewEscape::escape($rv('prefix')) ?>" autocomplete="off" spellcheck="false">
                        </span>
                        <span class="br-field br-field--grow">
                            <label class="br-group-label" for="br-suffix">Suffix</label>
                            <input type="text" class="control control--sm br-input br-input--flex" id="br-suffix" name="suffix"
                                   value="<?= ViewEscape::escape($rv('suffix')) ?>" autocomplete="off" spellcheck="false">
                        </span>
                        <span class="br-field br-field--grow">
                            <label class="br-group-label" for="br-insert">Insert</label>
                            <input type="text" class="control control--sm br-input br-input--flex" id="br-insert" name="insert_text"
                                   value="<?= ViewEscape::escape($rv('insert_text')) ?>" autocomplete="off" spellcheck="false">
                            <span class="br-sep">@</span>
                            <input type="number" class="control control--sm br-input" id="br-insert-pos" name="insert_pos"
                                   value="<?= ViewEscape::escape($rv('insert_pos', '0')) ?>" min="0" data-tooltip="Position 0 is before the first character, or after the last when counting from the end">
                            <?= $countFromControl('insert_from', 'br-insert-from') ?>
                        </span>
                    </div>

                    <div class="br-tabpanel" data-panel="remove" role="tabpanel" hidden>
                        <span class="br-field">
                            <span class="br-field" data-tooltip="Position 1 is the first character, or the last when counting from the end">
                                <label class="br-group-label" for="br-remove-position">Position</label>
                                <input type="number" class="control control--sm br-input" id="br-remove-position" name="remove_position"
                                       value="<?= ViewEscape::escape($rv('remove_position', '0')) ?>" min="0">
                            </span>
                            <?= $countFromControl('remove_from', 'br-remove-from') ?>
                        </span>
                        <span class="br-field" data-tooltip="The number removed, left of the position when counting from the end. Position 0 removes none.">
                            <label class="br-group-label" for="br-remove-count">Characters</label>
                            <input type="number" class="control control--sm br-input" id="br-remove-count" name="remove_count"
                                   value="<?= ViewEscape::escape($rv('remove_count', '0')) ?>" min="0">
                        </span>
                    </div>

                    <div class="br-tabpanel" data-panel="number" role="tabpanel" hidden>
                        <label class="br-check">
                            <input type="checkbox" id="br-number" name="number_enabled" value="1"<?= $checked('number_enabled') ?>>
                            <span>Enable</span>
                        </label>
                        <span class="br-field" data-tooltip="The number the first file gets">
                            <label class="br-group-label" for="br-num-start">Start</label>
                            <input type="number" class="control control--sm br-input" id="br-num-start" name="number_start" value="<?= ViewEscape::escape($rv('number_start', '1')) ?>">
                        </span>
                        <span class="br-field" data-tooltip="How much each number grows over the one before">
                            <label class="br-group-label" for="br-num-incr">Step</label>
                            <input type="number" class="control control--sm br-input" id="br-num-incr" name="number_increment" value="<?= ViewEscape::escape($rv('number_increment', '1')) ?>">
                        </span>
                        <span class="br-field" data-tooltip="A shorter number gains leading zeros up to this width">
                            <label class="br-group-label" for="br-num-pad">Pad</label>
                            <input type="number" class="control control--sm br-input" id="br-num-pad" name="number_padding" value="<?= ViewEscape::escape($rv('number_padding', '2')) ?>" min="1">
                        </span>
                        <span class="br-field">
                            <label class="br-group-label" for="br-num-place-input">Place</label>
                            <div class="br-combo br-number-placement" id="br-num-place" data-combo="<?= $comboAttr([
                                'name' => 'number_placement',
                                'options' => [
                                    ['value' => 'suffix', 'label' => 'Suffix'],
                                    ['value' => 'prefix', 'label' => 'Prefix'],
                                    ['value' => 'pos', 'label' => 'At Pos'],
                                ],
                                'value' => Cast::toString($rules['number_placement'] ?? 'suffix'),
                                'className' => 'combobox--sm',
                            ]) ?>"></div>
                            <input type="number" class="control control--sm br-input" id="br-num-pos" name="number_pos"
                                   value="<?= ViewEscape::escape($rv('number_pos', '0')) ?>" min="0" data-tooltip="Position 0 is before the first character, or after the last when counting from the end">
                            <?= $countFromControl('number_pos_from', 'br-num-pos-from') ?>
                        </span>
                        <span class="br-field" data-tooltip="Text between the number and the name">
                            <label class="br-group-label" for="br-num-separator">Separator</label>
                            <input type="text" class="control control--sm br-input br-number-separator" id="br-num-separator"
                                   name="number_separator" value="<?= ViewEscape::escape($rv('number_separator')) ?>"
                                   autocomplete="off" spellcheck="false">
                        </span>
                        <span class="br-field">
                            <label class="br-group-label" for="br-num-order-input" data-tooltip="The numbers follow this order, and Episode puts the files without an episode last, by name.">Order</label>
                            <div class="br-combo br-number-order" id="br-num-order" data-combo="<?= $comboAttr([
                                'name' => 'number_order',
                                'options' => [
                                    ['value' => 'selection', 'label' => 'Selection'],
                                    ['value' => 'name', 'label' => 'Name'],
                                    ['value' => 'modified', 'label' => 'Modified Date'],
                                    ['value' => 'season_episode', 'label' => 'Episode'],
                                ],
                                'value' => Cast::toString($rules['number_order'] ?? 'selection'),
                                'className' => 'combobox--sm',
                            ]) ?>"></div>
                        </span>
                        <label class="br-check" data-tooltip="The first file of each folder takes the Start number.">
                            <input type="checkbox" id="br-num-restart" name="number_restart_per_folder" value="1"<?= $checked('number_restart_per_folder') ?>>
                            <span>Restart in Each Folder</span>
                        </label>
                        <span class="br-field">
                            <label class="br-check" data-tooltip="Each number shorter than the width gains leading zeros. A number beside a dot, as in 5.1, stays.">
                                <input type="checkbox" id="br-pad-numbers" name="pad_numbers" value="1"<?= $checked('pad_numbers') ?>>
                                <span>Pad Numbers</span>
                            </label>
                            <span class="br-field" data-tooltip="Digits each padded number has at least">
                                <label class="br-group-label" for="br-pad-numbers-width">Width</label>
                                <input type="number" class="control control--sm br-input" id="br-pad-numbers-width" name="pad_numbers_width"
                                       value="<?= ViewEscape::escape($rv('pad_numbers_width', '2')) ?>" min="1">
                            </span>
                        </span>
                    </div>

                    <div class="br-tabpanel" data-panel="case" role="tabpanel" hidden>
                        <span class="br-field">
                            <label class="br-group-label" for="br-case-transform-input" data-tooltip="Keeps media spellings such as BluRay, x265, and S02E05 in Title Case and Sentence case.">Transform</label>
                            <div class="br-combo" id="br-case-transform" data-combo="<?= $comboAttr([
                                'name' => 'case_transform',
                                'options' => [
                                    ['value' => 'keep', 'label' => 'Keep'],
                                    ['value' => 'title', 'label' => 'Title Case'],
                                    ['value' => 'lower', 'label' => 'lowercase'],
                                    ['value' => 'upper', 'label' => 'UPPERCASE'],
                                    ['value' => 'sentence', 'label' => 'Sentence case'],
                                ],
                                'value' => Cast::toString($rules['case_transform'] ?? 'keep'),
                                'className' => 'combobox--sm',
                            ]) ?>"></div>
                        </span>
                    </div>

                    <div class="br-tabpanel" data-panel="cleanup" role="tabpanel" hidden>
                        <span class="br-field">
                            <label class="br-check">
                                <input type="checkbox" id="br-cleanup-problematic" name="cleanup_problematic_chars" value="1"<?= $checked('cleanup_problematic_chars') ?>>
                                <span>Replace Problematic Path Characters</span>
                            </label>
                            <span class="br-field" data-tooltip="Text that replaces &lt; &gt; : &quot; / \ | ? * and control characters">
                                <label class="br-group-label" for="br-cleanup-replacement">With</label>
                                <input type="text" class="control control--sm br-input br-cleanup-replacement" id="br-cleanup-replacement"
                                       name="cleanup_problematic_replacement" value="<?= ViewEscape::escape($rv('cleanup_problematic_replacement', '-')) ?>"
                                       autocomplete="off" spellcheck="false">
                            </span>
                        </span>
                        <label class="br-check">
                            <input type="checkbox" id="br-cleanup-spaces" name="cleanup_collapse_spaces" value="1"<?= $checked('cleanup_collapse_spaces') ?>>
                            <span>Remove Extra Spaces</span>
                        </label>
                        <label class="br-check">
                            <input type="checkbox" id="br-cleanup-trim" name="cleanup_trim" value="1"<?= $checked('cleanup_trim') ?>>
                            <span>Trim Ends</span>
                        </label>
                        <label class="br-check">
                            <input type="checkbox" id="br-cleanup-brackets" name="cleanup_empty_brackets" value="1"<?= $checked('cleanup_empty_brackets') ?>>
                            <span>Remove Empty Brackets</span>
                        </label>
                    </div>

                    <div class="br-tabpanel" data-panel="characters" role="tabpanel" hidden>
                        <label class="br-check" data-tooltip="Convert accented letters such as naïve to naive without changing case">
                            <input type="checkbox" id="br-normalize-diacritics" name="normalize_diacritics" value="1"<?= $checked('normalize_diacritics') ?>>
                            <span>Remove Diacritics</span>
                        </label>
                        <span class="br-field">
                            <label class="br-check" data-tooltip="Replace Unicode math, currency, music, technical, and emoji symbols">
                                <input type="checkbox" id="br-replace-symbols" name="replace_symbols" value="1"<?= $checked('replace_symbols') ?>>
                                <span>Replace Symbols and Emoji</span>
                            </label>
                            <span class="br-field" data-tooltip="Text that replaces each run of symbols. Blank removes them.">
                                <label class="br-group-label" for="br-symbol-replacement">With</label>
                                <input type="text" class="control control--sm br-input br-character-replacement" id="br-symbol-replacement"
                                       name="symbol_replacement" value="<?= ViewEscape::escape($rv('symbol_replacement', '-')) ?>"
                                       placeholder="Blank removes symbols" autocomplete="off" spellcheck="false">
                            </span>
                        </span>
                    </div>

                    <div class="br-tabpanel" data-panel="extension" role="tabpanel" hidden>
                        <span class="br-field">
                            <label class="br-group-label" for="br-ext-transform-input">Extension</label>
                            <div class="br-combo" id="br-ext-transform" data-combo="<?= $comboAttr([
                                'name' => 'ext_transform',
                                'options' => [
                                    ['value' => 'keep', 'label' => 'Keep'],
                                    ['value' => 'lower', 'label' => 'lowercase'],
                                    ['value' => 'replace', 'label' => 'Replace With…'],
                                ],
                                'value' => Cast::toString($rules['ext_transform'] ?? 'keep'),
                                'className' => 'combobox--sm',
                            ]) ?>"></div>
                            <input type="text" class="control control--sm br-input br-ext-replace" id="br-ext-replace" name="ext_replace"
                                   value="<?= ViewEscape::escape($rv('ext_replace')) ?>" aria-label="New extension" autocomplete="off" spellcheck="false"
                                   data-tooltip="The new extension when Extension is Replace With…">
                        </span>
                    </div>
                    </div>

                    <div class="br-name-list" id="br-name-list-panel"<?= $lastMode === 'name_list' ? '' : ' hidden' ?>>
                        <label class="br-group-label" for="br-name-list">New Filenames</label>
                        <textarea class="control control--sm control--mono control--fill br-input br-name-list-input" id="br-name-list" name="name_list"
                                  rows="3" spellcheck="false" placeholder="One name per line, in the order above. A blank line keeps the name."><?= ViewEscape::escape($nameList) ?></textarea>
                        <div class="br-name-list-options">
                            <label class="br-check" data-tooltip="Gives each file the extension it has now and replaces a typed one. Other text after a dot stays.">
                                <input type="checkbox" id="br-keep-original-extension" name="keep_original_extension" value="1"<?= $keepOriginalExtension ? ' checked' : '' ?>>
                                <span>Keep Original Extensions</span>
                            </label>
                            <label class="br-check" data-tooltip="Adds .1, .2, and so on to names already in use when the task runs.">
                                <input type="checkbox" id="br-number-conflicts" name="number_conflicts" value="1"<?= $numberConflicts ? ' checked' : '' ?>>
                                <span>Auto Resolve Conflicting Names</span>
                            </label>
                        </div>
                        <?= Callout::open(CalloutTone::Warning, Icon::StatusWarning, small: true, attributes: ['id' => 'br-list-warning', 'role' => 'status', 'hidden' => true], extra: 'br-list-warning') ?>
                            <span id="br-list-warning-text"></span>
                        <?= Callout::close() ?>
                        <?= ($libraryReadOnly ?? false) ? LibraryAccessLink::callout('Rename is off') : '' ?>
                    </div>

                    <div class="br-template" id="br-template-panel"<?= $lastMode === 'template' ? '' : ' hidden' ?>>
                        <div class="br-tpl-editor" id="br-tpl-editor" aria-label="Filename template"></div>
                        <?php // The token builder draws its tip from these, and leaves it out once it was hidden.?>
                        <div class="br-builder" id="br-token-builder"<?php if (HelpTipCallout::of($helpTipCallout ?? null)->shows(HelpTip::BulkRenameTokens)): ?> data-tip-id="<?= ViewEscape::escape(HelpTip::BulkRenameTokens->value) ?>" data-tip-key="<?= ViewEscape::escape(HelpTip::BulkRenameTokens->noticeKey()) ?>"<?php endif; ?>></div>
                        <div class="br-template-then">
                            <span class="br-group-label">Then</span>
                            <label class="br-check">
                                <input type="checkbox" id="br-then-problematic" name="then_cleanup_problematic_chars" value="1"<?= $checked('then_cleanup_problematic_chars') ?: $checked('cleanup_problematic_chars') ?>>
                                <span>Replace Problematic Path Characters</span>
                            </label>
                            <label class="br-check">
                                <input type="checkbox" id="br-then-spaces" name="then_cleanup_collapse_spaces" value="1"<?= $checked('then_cleanup_collapse_spaces') ?: $checked('cleanup_collapse_spaces') ?>>
                                <span>Remove Extra Spaces</span>
                            </label>
                            <label class="br-check">
                                <input type="checkbox" id="br-then-diacritics" name="then_normalize_diacritics" value="1"<?= $checked('then_normalize_diacritics') ?: $checked('normalize_diacritics') ?>>
                                <span>Remove Diacritics</span>
                            </label>
                            <label class="br-check">
                                <input type="checkbox" id="br-then-ext" name="then_include_extension" value="1"<?= $checked('then_include_extension') ?: $checked('include_extension') ?>>
                                <span>Include Extension</span>
                            </label>
                        </div>
                    </div>
                </div>
                <div class="br-subtitle-options">
                    <label class="br-check" data-tooltip="Keeps language and flags such as .en.forced, with conflict numbers before them.">
                        <input type="checkbox" id="br-preserve-subtitle-tags" name="preserve_subtitle_tags" value="1"<?= $preserveSubtitleTags ? ' checked' : '' ?>>
                        <span>Preserve Subtitle Tags</span>
                    </label>
                    <label class="br-check" data-tooltip="Subtitles, artwork, and other files named after a checked video take its new name.">
                        <input type="checkbox" id="br-rename-sidecars" name="rename_sidecars" value="1"<?= $renameSidecars ? ' checked' : '' ?>>
                        <span>Rename Sidecars</span>
                    </label>
                    <span class="br-check" data-tooltip="Shortens or refuses long names. File Naming Setting follows <?= ViewEscape::escape(SettingsPath::FileNaming->value) ?>.">
                        <label class="br-group-label" for="br-long-names-input"><?= ViewEscape::escape(LongNamesTaskOption::FIELD['label']) ?></label>
                        <?= ComboField::html(LongNamesTaskOption::CHOICES, $longNames, ['name' => LongNamesTaskOption::KEY, 'className' => 'combobox--sm'], ['id' => 'br-long-names', 'class' => 'br-combo br-long-names']) ?>
                    </span>
                </div>
            </div>

            <div class="modal-footer">
                <div class="modal-statusbar<?= $errorMessage !== '' ? ' is-error' : '' ?>"
                     id="br-status"<?= $errorMessage !== '' ? ' data-br-refusal' : '' ?>><?= OptionName::marked($errorMessage) ?></div>
                <?php $afterOptionsFileUse = false;
                include __DIR__ . '/ctx-dialog-after-options.php'; ?>
                <button type="button" class="btn btn--ghost" data-action="ctx.dismiss">Cancel</button>
                <button type="submit" class="btn btn--primary" id="br-apply">Rename</button>
            </div>
        </form>
    </div>
</div>

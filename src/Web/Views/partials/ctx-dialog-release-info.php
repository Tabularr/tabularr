<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\MediaManager\Models\MediaManagerQualityChoice;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\ComboField;
use App\Web\Presenters\HelpIcon;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;

/** Edits release metadata and optional matched Sonarr or Radarr records. */
/** @var array<string, MediaManagerQualityChoice> $qualityChoices */
$qualityChoices = $qualityChoices ?? [];
/** @var array<string, array{mixed: bool, value: string|int|bool|null}> $remoteFields */
$remoteFields = $remoteFields ?? [];
/** @var array<string, int> $overrides */
$overrides = $overrides ?? [];
/** @var list<string> $dirtyFields */
$dirtyFields = $dirtyFields ?? [];
/** @var list<string> $resetFields */
$resetFields = $resetFields ?? [];
/** @var list<string> $resettable */
$resettable = $resettable ?? [];
/** @var list<string> $connectionNames */
$connectionNames = $connectionNames ?? [];
/** @var list<string> $unavailable */
$unavailable = $unavailable ?? [];
$remoteCount = Cast::toInt($remoteCount ?? 0);
$connectedCount = Cast::toInt($connectedCount ?? 0);
$updateRemote = Cast::toBool($updateRemote ?? true);
$retry = Cast::toBool($retry ?? false);

$fileIds = array_map(static fn(mixed $id): int => Cast::toInt($id), (array) ($fileIds ?? []));
$heading = Cast::toString($heading ?? '');
/** @var list<string> $filePaths */
$filePaths = $filePaths ?? [];
$editionIsLocal = Cast::toBool($editionIsLocal ?? true);
/** @var array<string, array{mixed?: bool, value?: string|int|bool|null}> $fields */
$fields = (array) ($fields ?? []);
$errorMessage = Cast::toString($errorMessage ?? '');
$csrfToken = Cast::toString($csrfToken ?? '');


/**
 * @param array<string, array{mixed?: bool, value?: string|int|bool|null}> $fields
 * @return array{mixed: bool, value: string|int|bool|null}
 */
$state = static function (array $fields, string $name): array {
    $row = $fields[$name] ?? null;
    if (!is_array($row)) {
        return ['mixed' => false, 'value' => null];
    }
    $value = $row['value'] ?? null;

    return [
        'mixed' => (bool) ($row['mixed'] ?? false),
        'value' => is_scalar($value) ? $value : null,
    ];
};

$releaseFields = [
    'quality_name' => 'Quality',
    ...($qualityChoices === [] ? ['source' => 'Source', 'resolution' => 'Resolution'] : []),
    'release_group' => 'Release Group',
    'streaming_service' => 'Streaming Service',
    'edition' => 'Edition',
    'version' => 'Revision Version',
    'revision_real' => 'Real Revision',
];
$localFields = [
    'notes' => 'Notes',
];
$sections = ['Release Metadata' => $releaseFields, 'Local Only' => $localFields];
$localOnlyFields = ['streaming_service', 'notes', ...($editionIsLocal ? ['edition'] : [])];
$fieldHelp = [
    'edition' => 'Edition updates Radarr only. Sonarr edits are saved only in Tabularr.',
    'streaming_service' => 'Sonarr records the streaming service through its custom formats, so edits here are saved only in Tabularr.',
];
$updateLabel = count($connectionNames) === 1 ? 'Update ' . $connectionNames[0] : 'Update Sonarr or Radarr';
$renameLabel = count($connectionNames) === 1 ? 'Rename in ' . $connectionNames[0] : 'Rename in Media Managers';
$renameInMediaManager = (bool) ($renameInMediaManager ?? false);
$updateHelp = 'When this is checked, the matched files are updated in Sonarr or Radarr too, not only in Tabularr.';
$noConnection = 'No usable Sonarr or Radarr connection matches these files.';
?>
<div class="modal-backdrop"
     data-modal-dismiss="dismissCtxDialog">
    <div class="modal-content modal-size--md" role="dialog" aria-modal="true" aria-label="Release Info">
        <div class="modal-header">
            <?= ModalChrome::title('Release Info', Icon::ReleaseInfo) ?>
            <?= ModalChrome::help(HelpDialog::ReleaseInfo, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss']) ?>
        </div>
        <form class="modal-form" id="release-info-form"<?= $retry ? ' data-release-retry="1"' : '' ?>
              hx-post="/partials/ctx-dialog/release-info"
              hx-ext="json-body"
              hx-target="#ctx-dialog-anchor"
              hx-swap="innerHTML" method="post">
            <div class="modal-body">
                <?php // First, because the dialog opens at its top and a long form hides its end.?>
                <?= InlineStatus::html($errorMessage, StatusTone::Error, attributes: ['role' => 'alert']) ?>
                <?php foreach ($fileIds as $fileId): ?>
                    <input type="hidden" name="file_ids[]" value="<?= ViewEscape::escape((string) $fileId) ?>">
                <?php endforeach; ?>
                <input type="hidden" name="_csrf" value="<?= ViewEscape::escape($csrfToken) ?>">
                <details class="ctx-dialog-affected">
                    <summary class="ctx-dialog-affected-summary"><?= ViewEscape::escape($heading) ?></summary>
                    <div class="ctx-dialog-affected-list">
                        <?php foreach ($filePaths as $filePath): ?>
                            <div class="er-selected-file"><?= ViewEscape::name(basename($filePath)) ?></div>
                        <?php endforeach; ?>
                    </div>
                </details>
                <?php foreach ($sections as $sectionLabel => $textFields): ?>
                <section class="er-section" aria-label="<?= ViewEscape::escape($sectionLabel) ?>">
                    <h3 class="modal-form-section">
                        <?= ViewEscape::escape($sectionLabel) ?>
                    </h3>
                    <p class="field-help er-section-note"><?= $sectionLabel === 'Release Metadata'
                        ? ($qualityChoices === [] ? 'Blank clears a value.' : 'Blank clears a value, except Quality when Sonarr or Radarr is updated.') . ' Mixed values stay unchanged until you edit them.'
                        : 'These fields are saved only in Tabularr.' ?></p>
                    <div class="modal-form-grid">
                        <?php foreach ($textFields as $name => $label):
                            $field = $state($fields, $name);
                            $mixed = $field['mixed'];
                            $value = $field['value'];
                            $display = $mixed || $value === null ? '' : (string) $value;
                            $original = $mixed ? '' : $display;
                            $inputId = 'er-field-' . $name;
                            ?>
                            <div class="field modal-form-row">
                                <label for="<?= ViewEscape::escape($inputId . ($name === 'quality_name' && $qualityChoices !== [] ? '-input' : '')) ?>" class="er-field-label"<?= $name === 'quality_name' && $qualityChoices !== [] ? ' data-tooltip="Source and resolution follow the selected quality."' : '' ?>><?= ViewEscape::escape($label) ?></label>
                                <div class="modal-form-control">
                                    <input type="hidden" name="changed[]" value="<?= ViewEscape::escape($name) ?>" <?= in_array($name, $dirtyFields, true) ? '' : 'disabled' ?>
                                           data-changed-for="<?= ViewEscape::escape($name) ?>">
                                    <?php if ($name === 'quality_name' && $qualityChoices !== []): ?>
                                        <?php
                                        $qualityOptions = [['value' => '', 'label' => $mixed ? 'Mixed' : 'Choose…']];
                                        if ($display !== '' && !isset($qualityChoices[$display])) {
                                            $qualityOptions[] = ['value' => $display, 'label' => $display];
                                        }
                                        foreach ($qualityChoices as $key => $choice) {
                                            $local = $choice->releasePatch();
                                            $qualityOptions[] = ['value' => (string) $key, 'label' => $choice->label, 'source' => (string) ($local['source'] ?? ''), 'resolution' => (string) ($local['resolution'] ?? '')];
                                        }
                                        ?>
                                        <?= ComboField::html($qualityOptions, $display, ['name' => 'quality_name', 'searchable' => true, 'searchAbove' => 10], [
                                            'id' => $inputId,
                                            'class' => 'ctx-dialog-input',
                                            'data-tooltip' => 'Source and resolution follow the selected quality.',
                                            'data-release-field' => 'quality_name',
                                            'data-mixed' => $mixed ? '1' : '0',
                                            'data-original' => $original,
                                        ]) ?>
                                        <div class="er-derived" aria-live="polite" aria-label="Values from quality">
                                            <span class="er-derived-cue">From quality</span>
                                            <?php foreach (['source' => 'Source', 'resolution' => 'Resolution'] as $derivedName => $derivedLabel):
                                                $derived = $state($fields, $derivedName); ?>
                                                <span class="er-derived-fact">
                                                    <span><?= ViewEscape::escape($derivedLabel) ?></span>
                                                    <output id="er-field-<?= ViewEscape::escape($derivedName) ?>" for="er-field-quality_name"
                                                            data-release-derived="<?= ViewEscape::escape($derivedName) ?>"><?= ViewEscape::escape($derived['mixed'] ? 'Mixed' : ($derived['value'] === null ? 'Unknown' : (string) $derived['value'])) ?></output>
                                                </span>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php elseif ($name === 'notes'): ?>
                                        <textarea id="<?= ViewEscape::escape($inputId) ?>" name="notes" rows="3" class="control ctx-dialog-input"
                                                  data-release-field="notes" data-mixed="<?= $mixed ? '1' : '0' ?>" data-original="<?= ViewEscape::escape($original) ?>" <?= $mixed ? 'placeholder="Mixed"' : '' ?>><?= ViewEscape::escape($display) ?></textarea>
                                    <?php else: ?>
                                        <input type="text" id="<?= ViewEscape::escape($inputId) ?>" name="<?= ViewEscape::escape($name) ?>" class="control ctx-dialog-input"
                                               value="<?= ViewEscape::escape($display) ?>" data-release-field="<?= ViewEscape::escape($name) ?>"
                                               data-mixed="<?= $mixed ? '1' : '0' ?>" data-original="<?= ViewEscape::escape($original) ?>"
                                               <?= in_array($name, ['resolution', 'revision_real', 'version'], true) ? 'inputmode="numeric"' : '' ?>
                                               <?= isset($fieldHelp[$name]) ? 'aria-describedby="' . ViewEscape::escape($inputId) . '-help"' : '' ?>
                                               <?= $mixed ? 'placeholder="Mixed" ' : '' ?>autocomplete="off" spellcheck="false">
                                    <?php endif; ?>
                                    <?php if (isset($fieldHelp[$name])): ?>
                                        <div class="field-help" id="<?= ViewEscape::escape($inputId) ?>-help"><?= ViewEscape::escape($fieldHelp[$name]) ?></div>
                                    <?php endif; ?>
                                    <?php if (isset($overrides[$name]) && !in_array($name, $localOnlyFields, true)): ?>
                                        <p class="ctx-dialog-note">Local override for <?= ViewEscape::escape(CountFormatter::withNoun($overrides[$name], 'file', 'files')) ?>.</p>
                                    <?php endif; ?>
                                    <?php if (isset($overrides[$name], $remoteFields[$name]) && !in_array($name, $localOnlyFields, true)):
                                        $remote = $remoteFields[$name]; ?>
                                        <p class="ctx-dialog-note">Remote value: <?= ViewEscape::escape($remote['mixed'] ? 'Mixed' : ($remote['value'] === null ? 'Empty' : (string) $remote['value'])) ?></p>
                                    <?php endif; ?>
                                    <?php if (isset($overrides[$name]) && in_array($name, $resettable, true)): ?>
                                        <label class="ctx-dialog-option-toggle">
                                            <input type="checkbox" name="reset[]" value="<?= ViewEscape::escape($name) ?>" data-release-reset="<?= ViewEscape::escape($name) ?>" <?= in_array($name, $resetFields, true) ? 'checked' : '' ?>>
                                            <span>Use Remote Value</span>
                                        </label>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                        <?php if ($sectionLabel === 'Release Metadata'): ?>
                        <div class="field modal-form-row modal-form-row--check">
                            <span class="modal-form-label">Release Flags</span>
                            <div class="modal-form-control er-checks field--inline-checks">
                            <?php foreach (['proper' => 'Proper', 'repack' => 'Repack'] as $name => $label):
                                $field = $state($fields, $name);
                                $mixed = $field['mixed'];
                                $checked = !$mixed && $field['value'] === true;
                                $original = $mixed ? '' : ($checked ? '1' : '0');
                                ?>
                                <input type="hidden" name="changed[]" value="<?= ViewEscape::escape($name) ?>" <?= in_array($name, $dirtyFields, true) ? '' : 'disabled' ?>
                                       data-changed-for="<?= ViewEscape::escape($name) ?>">
                                <label class="ctx-dialog-option-toggle">
                                    <input type="checkbox"
                                           name="<?= ViewEscape::escape($name) ?>"
                                           value="1"
                                           data-release-field="<?= ViewEscape::escape($name) ?>"
                                           data-mixed="<?= $mixed ? '1' : '0' ?>"
                                           data-original="<?= ViewEscape::escape($original) ?>"
                                        <?= $checked ? ' checked' : '' ?>
                                        <?= $mixed ? ' data-effective-state="mixed"' : '' ?>>
                                    <span><?= ViewEscape::escape($label) ?><?= isset($overrides[$name]) ? ' (local override)' : '' ?></span>
                                </label>
                            <?php endforeach; ?>
                            <?php if (isset($overrides['proper']) || isset($overrides['repack'])): ?>
                                <?php foreach (['proper', 'repack'] as $flag):
                                    if (!in_array($flag, $resettable, true)) { continue; } ?>
                                    <label class="ctx-dialog-option-toggle">
                                        <input type="checkbox" name="reset[]" value="<?= ViewEscape::escape($flag) ?>" data-release-reset="<?= ViewEscape::escape($flag) ?>" <?= in_array($flag, $resetFields, true) ? 'checked' : '' ?>>
                                        <span>Use Remote <?= ViewEscape::escape(ucfirst($flag)) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
                </section>
                <?php endforeach; ?>
                <?php if ($unavailable !== []): ?>
                    <div class="er-availability">
                        <span><?= ViewEscape::escape(CountFormatter::format($remoteCount)) ?> of <?= ViewEscape::escape(CountFormatter::format(count($fileIds))) ?> files can update Sonarr or Radarr</span>
                        <?= HelpIcon::popover('Connection availability', $unavailable) ?>
                    </div>
                <?php endif; ?>
            </div>
            <div class="modal-footer modal-footer--split">
                <?php // The edit goes to Sonarr or Radarr, and the rename that follows it reads the
                // names they suggest from the edited record. See
                // docs/MEDIA_MANAGERS.md "Rescan and rename".
                $afterOptionsLeadRow = [
                    'name' => 'update_remote',
                    'label' => $updateLabel,
                    'help' => $updateHelp,
                    'reason' => $noConnection,
                    'enabled' => $connectedCount > 0,
                    'checked' => $updateRemote,
                ];
                $mediaManagerRenameData = [
                    'enabled' => $connectedCount > 0,
                    'label' => $renameLabel,
                    'reason' => $noConnection,
                ];
                $mediaManagerRenameDefaultChecked = $renameInMediaManager;
                include __DIR__ . '/ctx-dialog-after-options.php'; ?>
                <div class="modal-footer__actions">
                    <button type="button" class="btn btn--ghost" data-action="ctx.dismiss">Cancel</button>
                    <button type="submit" class="btn btn--primary"<?= $retry || $dirtyFields !== [] || $resetFields !== [] ? '' : ' disabled' ?>><?= $retry ? 'Retry Update' : 'Save' ?></button>
                </div>
            </div>
        </form>
    </div>
</div>

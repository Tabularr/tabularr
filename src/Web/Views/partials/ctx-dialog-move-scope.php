<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * Compact Files / Folders / Titles switch shared by Move, Copy, and Delete.
 *
 * In Move and Copy an option carries the label and the tone of the button that runs it, such as
 * "Move 5 Folders (66 Files)" in red, which context-menus.js puts on the button as the mode changes.
 *
 * Every option is server-resolved. The browser posts only the mode name, so it
 * cannot promote an arbitrary path to a folder or title operation. A `locked` dialog is
 * hidden here and posts `title_locked`, so the server keeps it in Titles, and a `filesLocked`
 * dialog shows Files alone and posts `files_locked`, so the server keeps it in Files.
 *
 * @param array<string, mixed> $operationModeData
 */

/** @var array<string, mixed> $operationModeData */
$operationModeData = (array) ($operationModeData ?? []);
$operationMode = Cast::toString($operationModeData['mode'] ?? 'files');
$operationMode = in_array($operationMode, ['files', 'folders', 'titles'], true)
    ? $operationMode
    : 'files';
/** @var list<array<string, mixed>> $operationModeOptions */
$operationModeOptions = array_values((array) ($operationModeData['options'] ?? []));
// A locked dialog, opened by a menu item that says Title, keeps the switch for its script and
// shows none of it, so the mode stays Titles.
$locked = (bool) ($operationModeData['locked'] ?? false);
$currentOption = [];
foreach ($operationModeOptions as $option) {
    if (Cast::toString($option['value'] ?? '') === $operationMode) {
        $currentOption = $option;
        break;
    }
}

// No path display translation here, because `data-source-display` below is read by
// context-menus.js, which applies the user's path form itself when it writes the live
// preview. Translating it here as well would hand the JS an already-rewritten path.
?>
<section class="ctx-dialog-move-scope" data-path-operation-mode<?= $locked ? ' hidden' : '' ?>>
    <div class="ctx-dialog-move-mode">
        <span class="ctx-dialog-move-mode-label">Mode</span>
        <input type="hidden" name="operation_mode" value="<?= ViewEscape::escape($operationMode) ?>">
        <?php if ($locked): ?><input type="hidden" name="title_locked" value="1"><?php endif; ?>
        <?php if ((bool) ($operationModeData['filesLocked'] ?? false)): ?><input type="hidden" name="files_locked" value="1"><?php endif; ?>
        <div class="segmented-control ctx-dialog-operation-modes"
             role="group"
             aria-label="Operation mode">
            <?php foreach ($operationModeOptions as $option): ?>
                <?php
                $value = Cast::toString($option['value'] ?? '');
                $enabled = (bool) ($option['enabled'] ?? false);
                $reason = Cast::toString($option['reason'] ?? '');
                $help = Cast::toString($option['help'] ?? '');
                $reasonId = 'operation-mode-' . $value . '-reason';
                $selected = $value === $operationMode;
                ?>
                <button type="button"
                        class="segmented-control__item ctx-dialog-operation-mode<?= $selected ? ' is-active' : '' ?>"
                        data-operation-mode="<?= ViewEscape::escape($value) ?>"
                        data-source-label="<?= ViewEscape::escape(Cast::toString($option['sourceLabel'] ?? '')) ?>"
                        data-source-display="<?= ViewEscape::escape(Cast::toString($option['sourceDisplay'] ?? '')) ?>"
                        data-destination="<?= ViewEscape::escape(Cast::toString($option['destination'] ?? '')) ?>"
                        data-result-suffix="<?= ViewEscape::escape(Cast::toString($option['resultSuffix'] ?? '')) ?>"
                        data-result-count="<?= Cast::toInt($option['resultCount'] ?? 0) ?>"
                        <?php if (isset($option['submitLabel'])): ?>data-submit-label="<?= ViewEscape::escape(Cast::toString($option['submitLabel'])) ?>" data-submit-tone="<?= ViewEscape::escape(Cast::toString($option['submitTone'] ?? 'primary')) ?>"<?php endif; ?>
                        aria-pressed="<?= $selected ? 'true' : 'false' ?>"
                        <?= $enabled ? '' : 'disabled' ?>
                        <?= $reason !== '' ? 'aria-describedby="' . ViewEscape::escape($reasonId) . '"' : ($help !== '' ? 'data-tooltip="' . ViewEscape::escape($help) . '"' : '') ?>><?= ViewEscape::escape(Cast::toString($option['label'] ?? $value)) ?></button>
            <?php endforeach; ?>
        </div>
        <span class="ctx-dialog-move-source-name"
              data-path-operation-source-name><?= ViewEscape::escape(Cast::toString($currentOption['sourceLabel'] ?? '')) ?></span>
    </div>
    <?php foreach ($operationModeOptions as $option): ?>
        <?php if (Cast::toString($option['reason'] ?? '') !== ''): ?>
            <small class="field-help field-help--reason ctx-dialog-mode-reason" id="<?= ViewEscape::escape('operation-mode-' . Cast::toString($option['value'] ?? '') . '-reason') ?>"><?= OptionName::marked(Cast::toString($option['reason'] ?? '')) ?></small>
        <?php endif; ?>
    <?php endforeach; ?>
</section>

<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\MediaServer\Notify\AskConnectionsOptionsResolver;
use App\Web\Presenters\ControlHelp;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\OptionReason;
use App\Web\Presenters\StateDot;
use App\Web\Presenters\StateDotTone;
use App\Web\Presenters\ViewEscape;

/**
 * The after options of a dialog footer: one line saying what follows the action, and an
 * Options button whose popover holds the checkboxes. app/after-options.js opens the popover
 * and keeps the line and the changed mark current. See
 * docs/MEDIA_MANAGERS.md "Rescan and rename".
 *
 * Variables read from scope, beside the ones the toggle partials read:
 * @param bool $afterOptionsFileUse Whether the popover offers Skip Files in Use.
 * @param array{enabled?: bool, label?: string, reason?: string}|null $mediaManagerRenameData The rename answer, or null where the dialog offers no rename.
 * @param bool $mediaManagerRenameDefaultChecked Whether the rename opens checked, from `tasks.default_rename_in_media_manager`.
 * @param string $afterOptionsLabel The button's name, where a dialog has options of another kind beside it.
 * @param array{name: string, label: string, help: string, reason: string, enabled: bool, checked: bool}|null $afterOptionsLeadRow
 *     A dialog's own first box in place of Ask Connections to Rescan, such as
 *     Release Info's Update Sonarr. The rename then follows it.
 */

$afterOptionsFileUse = (bool) ($afterOptionsFileUse ?? false);
$afterOptionsLabel = Cast::toString($afterOptionsLabel ?? 'Options');
$afterRename = isset($mediaManagerRenameData) ? (array) $mediaManagerRenameData : null;
$afterLead = isset($afterOptionsLeadRow) ? (array) $afterOptionsLeadRow : null;

// The line names each push that opens checked, in the words of its box. The script rebuilds
// it from the same words on every change, and this copy is what the dialog opens with.
$afterPhrases = [];
$afterAsk = (array) ($askConnectionsData ?? []);
$afterLeadName = $afterLead === null ? 'ask_connections_to_rescan' : Cast::toString($afterLead['name'] ?? '');
$afterLeadEnabled = $afterLead !== null && (bool) ($afterLead['enabled'] ?? false);
$afterLeadChecked = $afterLeadEnabled && (bool) ($afterLead['checked'] ?? false);
$afterLeadLabel = $afterLead === null ? '' : Cast::toString($afterLead['label'] ?? '');
// The rename follows the box above it, so it is live only while that box is checked. The
// script keeps that rule as the boxes change.
$afterRescanOn = $afterLead === null
    ? (bool) ($afterAsk['enabled'] ?? false) && (bool) ($askConnectionsDefaultChecked ?? false)
    : $afterLeadChecked;
if ($afterRescanOn) {
    $afterPhrases[] = $afterLead === null ? AskConnectionsOptionsResolver::SUMMARY : lcfirst($afterLeadLabel);
}
$afterRenameEnabled = $afterRename !== null && (bool) ($afterRename['enabled'] ?? false);
$afterRenameChecked = $afterRenameEnabled && (bool) ($mediaManagerRenameDefaultChecked ?? false);
$afterRenameLabel = Cast::toString($afterRename['label'] ?? 'Rename in Media Managers');
if ($afterRescanOn && $afterRenameChecked) {
    $afterPhrases[] = lcfirst($afterRenameLabel);
}
$afterRenameReason = Cast::toString($afterRename['reason'] ?? '');
$afterRenameProduct = str_starts_with($afterRenameLabel, 'Rename in ') && $afterRenameLabel !== 'Rename in Media Managers'
    ? substr($afterRenameLabel, strlen('Rename in '))
    : 'Sonarr or Radarr';
$afterRenameHelp = match (true) {
    !$afterRenameEnabled => '',
    $afterLead === null => 'After the rescan, the changed files take the names ' . $afterRenameProduct . ' suggests, in a run of their own.',
    default => 'After the save, the edited files take the names ' . $afterRenameProduct . ' suggests, in a run of their own.',
};
$afterParentLabel = $afterLead === null ? AskConnectionsOptionsResolver::LABEL : $afterLeadLabel;
// The rename is off for good when no connection can do it, and otherwise while its parent is.
$afterRenameOff = match (true) {
    $afterRenameEnabled => 'Check "' . $afterParentLabel . '" first.',
    $afterRenameReason !== '' => $afterRenameReason,
    default => 'No Sonarr or Radarr connection covers this selection.',
};
$afterLeadOption = OptionReason::of($afterLeadEnabled ? '' : Cast::toString($afterLead['reason'] ?? ''), !$afterLeadEnabled);
$afterRenameOption = OptionReason::of($afterRenameOff, !$afterRenameEnabled || !$afterRescanOn);
$afterLeadTip = ControlHelp::of($afterLeadLabel, $afterLeadEnabled ? Cast::toString($afterLead['help'] ?? '') : '');
$afterRenameTip = ControlHelp::of($afterRenameLabel, $afterRenameHelp);
$afterSummary = ucfirst(implode(', ', $afterPhrases));
$afterPopoverId = 'after-options-' . bin2hex(random_bytes(4));
?>
<div class="ctx-dialog-after" data-after-options>
    <span class="ctx-dialog-after-summary" data-after-options-summary><?= OptionName::marked($afterSummary) ?></span>
    <button type="button" class="btn btn--ghost btn--sm"
            data-after-options-toggle
            aria-expanded="false"
            aria-controls="<?= ViewEscape::escape($afterPopoverId) ?>">
        <?= ViewEscape::escape($afterOptionsLabel) ?>
        <?= StateDot::html(StateDotTone::Accent, 'Changed from the defaults', ['hidden' => true, 'data-after-options-changed' => true]) ?>
    </button>
    <div class="popover popover--fixed popover--sm ctx-dialog-after-popover"
         id="<?= ViewEscape::escape($afterPopoverId) ?>"
         role="group"
         aria-label="<?= ViewEscape::escape($afterOptionsLabel) ?>"
         data-after-options-popover
         hidden>
        <?php if ($afterLead === null): ?>
            <?php require __DIR__ . '/ctx-dialog-ask-connections-toggle.php'; ?>
        <?php else: ?>
            <div class="ctx-dialog-option">
                <div class="ctx-dialog-option-line">
                    <label class="ctx-dialog-option-toggle<?= $afterLeadEnabled ? '' : ' is-disabled' ?>"<?= $afterLeadTip->hoverAttributeHtml() ?>>
                        <input type="checkbox"
                               name="<?= ViewEscape::escape($afterLeadName) ?>"
                               value="1"
                               data-after-summary="<?= ViewEscape::escape(lcfirst($afterLeadLabel)) ?>"
                               <?= $afterLeadOption->controlAttributesHtml() ?>
                               <?= $afterLeadChecked ? 'checked' : '' ?>
                               <?= $afterLeadEnabled ? '' : 'disabled' ?>>
                        <span><?= ViewEscape::escape($afterLeadLabel) ?></span>
                    </label>
                    <?= $afterLeadTip->helpIconHtml() ?>
                </div>
                <?= $afterLeadOption->reasonHtml() ?>
            </div>
        <?php endif; ?>
        <?php if ($afterRename !== null): ?>
            <div class="ctx-dialog-option ctx-dialog-option--nested">
                <div class="ctx-dialog-option-line">
                    <span class="ctx-dialog-option-branch" aria-hidden="true"></span>
                    <label class="ctx-dialog-option-toggle<?= $afterRenameEnabled && $afterRescanOn ? '' : ' is-disabled' ?>"<?= $afterRenameTip->hoverAttributeHtml() ?>>
                        <input type="checkbox"
                               name="rename_in_media_manager"
                               value="1"
                               data-after-summary="<?= ViewEscape::escape(lcfirst($afterRenameLabel)) ?>"
                               data-after-requires="<?= ViewEscape::escape($afterLeadName) ?>"
                               <?= $afterRenameEnabled ? '' : 'data-after-unavailable' ?>
                               <?= $afterRenameOption->controlAttributesHtml() ?>
                               <?= $afterRenameChecked ? 'checked' : '' ?>
                               <?= $afterRenameEnabled && $afterRescanOn ? '' : 'disabled' ?>>
                        <span><?= ViewEscape::escape($afterRenameLabel) ?></span>
                    </label>
                    <?= $afterRenameTip->helpIconHtml() ?>
                </div>
                <?= $afterRenameOption->reasonHtml() ?>
            </div>
        <?php endif; ?>
        <?php if ($afterOptionsFileUse) {
            require __DIR__ . '/ctx-dialog-file-use-toggle.php';
        } ?>
    </div>
</div>

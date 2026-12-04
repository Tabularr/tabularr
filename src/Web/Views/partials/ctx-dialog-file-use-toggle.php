<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\ViewEscape;

/**
 * The "Skip Files in Use" checkbox, shared by the universal move,
 * copy and rename dialogs and the Edit Tracks modal.
 *
 * These dialogs launch batch tasks, so the `check_file_use` option already applies
 * to them through the settings default. The checkbox exists for the one case the
 * default gets wrong: a file the user has just added and wants to act on reads as
 * recently-modified and would be skipped with no obvious cause. Unchecking says the
 * user knows what is writing the file and wants it processed anyway.
 *
 * Variables read from scope:
 * @param bool $fileUseDefaultChecked Default checked state (the `tasks.default_check_file_use` setting).
 * @param string $fileUseInputId The checkbox's id, for a dialog whose script reads it by id.
 */

$fileUseDefaultChecked = (bool) ($fileUseDefaultChecked ?? true);
$fileUseInputId = Cast::toString($fileUseInputId ?? '');
?>
<?php /* An unchecked checkbox posts NOTHING, which is indistinguishable from a
         request that never carried the field at all. This always-sent marker is
         what lets the controller tell "the user unchecked it" from "this caller
         does not know about the option", so only the former turns the check off. */ ?>
<input type="hidden" name="check_file_use_present" value="1">
<label class="ctx-dialog-option-toggle" data-tooltip="Skips files that another program uses or that changed a moment ago. Uncheck it for one you added.">
    <input type="checkbox" name="check_file_use" value="1"<?= $fileUseInputId !== '' ? ' id="' . ViewEscape::escape($fileUseInputId) . '"' : '' ?><?= $fileUseDefaultChecked ? ' checked' : '' ?>>
    <span>Skip Files in Use</span>
</label>

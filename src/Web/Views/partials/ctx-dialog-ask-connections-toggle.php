<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\MediaServer\Notify\AskConnectionsOptionsResolver;
use App\Web\Presenters\ControlHelp;
use App\Web\Presenters\OptionReason;
use App\Web\Presenters\ViewEscape;

/**
 * The Ask Connections to Rescan checkbox of a file dialog. A selection no connection covers
 * keeps the option visible but unchecked and disabled, and a line under it says why.
 *
 * Variables read from scope:
 * @param array{enabled?: bool, label?: string, reason?: string, names?: list<string>} $askConnectionsData The resolved answer, from {@see AskConnectionsOptionsResolver}.
 * @param bool $askConnectionsDefaultChecked Whether the available option starts checked for this action.
 * @param string $askConnectionsContext 'move', 'copy', 'upload', 'rename', 'rename-file', 'edit-tracks', 'trash' or 'title-removal', which selects the helper text.
 */

/** @var array{enabled?: bool, label?: string, reason?: string, names?: list<string>} $askConnectionsData */
$askConnectionsData = (array) ($askConnectionsData ?? []);
$askEnabled = (bool) ($askConnectionsData['enabled'] ?? false);
$askLabel = AskConnectionsOptionsResolver::LABEL;
// Falls back to false rather than true. Every dialog resolves the state and passes it,
// checked when a connection covering the paths accepts this app's changes, and unchecked when
// the person unchecked it before a validation error re-rendered the dialog. A push box never
// opens checked unless something the user set says so (docs/CONNECTIONS.md "Scan requests").
$askConnectionsDefaultChecked = (bool) ($askConnectionsDefaultChecked ?? false);
$askConnectionsContext = Cast::toString($askConnectionsContext ?? 'move');

$titleMoveHelper = 'Sonarr, Radarr, or Lidarr takes the title\'s new folder when the destination is under the same connection.';
$selectedFolderHelper = 'Sonarr, Radarr, or Lidarr takes a new folder only for a whole title or artist folder.';
$movingTitle = (bool) (((array) ($operationModeData ?? []))['movingTitle'] ?? false);
$askHelper = match ($askConnectionsContext) {
    'move' => $movingTitle ? $titleMoveHelper : $selectedFolderHelper,
    'rename' => 'For a whole title or artist folder, Sonarr, Radarr, or Lidarr takes the new name first.',
    default => '',
};

// Why the box is dead, in a sentence, from the resolver that decided it. A caller that passed
// no reason still gets a sentence rather than a bare grayed-out row.
$askReason = Cast::toString($askConnectionsData['reason'] ?? '');
if (!$askEnabled && $askReason === '') {
    $askReason = 'No connection covers this selection.';
}
// Only while the option is live and the dialog switches modes. context-menus.js swaps the two
// texts on every Files, Folders and Titles switch.
$askSwitches = $askConnectionsContext === 'move' && $askEnabled;
$askHelp = $askEnabled
    ? ControlHelp::of($askLabel, $askHelper, ...($askSwitches ? [$titleMoveHelper, $selectedFolderHelper] : []))
    : ControlHelp::of($askLabel, '');
$askOff = OptionReason::of($askEnabled ? '' : $askReason, !$askEnabled);
?>
<div class="ctx-dialog-option"<?= $askSwitches
    ? ' data-media-manager-move-helper data-title-helper="' . ViewEscape::escape($titleMoveHelper)
      . '" data-folder-helper="' . ViewEscape::escape($selectedFolderHelper) . '"'
    : '' ?>>
    <div class="ctx-dialog-option-line">
        <label class="ctx-dialog-option-toggle<?= $askEnabled ? '' : ' is-disabled' ?>"<?= $askHelp->hoverAttributeHtml() ?>>
            <input type="checkbox"
                   name="ask_connections_to_rescan"
                   value="1"
                   data-after-summary="<?= ViewEscape::escape(AskConnectionsOptionsResolver::SUMMARY) ?>"
                   <?= $askOff->controlAttributesHtml() ?>
                   <?= $askEnabled && $askConnectionsDefaultChecked ? 'checked' : '' ?>
                   <?= $askEnabled ? '' : 'disabled' ?>>
            <span><?= ViewEscape::escape($askLabel) ?></span>
        </label>
        <?= $askHelp->helpIconHtml() ?>
    </div>
    <?= $askOff->reasonHtml() ?>
</div>

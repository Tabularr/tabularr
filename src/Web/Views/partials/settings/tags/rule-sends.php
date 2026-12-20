<?php

declare(strict_types=1);

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Library\TitleTags\Models\RuleTagSend;
use App\Library\TitleTags\Sync\RuleTagSendService;
use App\MediaServer\MediaServerService;
use App\Web\Config\Icon;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ServiceMark;
use App\Web\Presenters\ViewEscape;

/**
 * The rule dialog's Send to Connections list: one box per output tag and enabled connection that
 * carries tags, Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby, the connections the tag editor's
 * Link a Connection Tag lists. A send a Sonarr, Radarr, or Lidarr app's own auto tagging rules
 * stop is shown off and locked, with the rule named. A media server makes a new label or tag when
 * the first title carries it, and its line says so. `sends_shown` tells the save that the list was there to read,
 * and `shown[]` names each box, so the save changes only the sends it listed. A tag the rule's
 * save makes is listed by its name, its boxes keyed by the tag id -1, and `new_tag` carries that
 * name to the save, which links the boxes checked for it once the tag is made.
 *
 * @param list<RuleTagSend> $sends
 * @param bool $hasTags
 * @param string $newTag the name of the tag the save makes, or "" when the rule holds none
 * @param list<string>|null $chosen the boxes the dialog had checked, or null for what the links do
 * @param list<string> $shown the boxes the dialog showed, which keep their check marks
 */

/** @var list<RuleTagSend> $sends */
/** @var bool $hasTags */
$chosen = isset($chosen) && is_array($chosen) ? $chosen : null;
$shown = isset($shown) && is_array($shown) ? $shown : [];
$newTag = isset($newTag) && is_string($newTag) ? $newTag : '';
?>
<?php if (!$hasTags): ?>
    <?= EmptyState::line('Choose output tags to send them to a connection.') ?>
<?php elseif ($sends === []): ?>
    <?= EmptyState::line('No Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby connection is on.') ?>
<?php else: ?>
    <input type="hidden" name="sends_shown" value="1">
    <?php if ($newTag !== ''): ?>
        <input type="hidden" name="new_tag" value="<?= ViewEscape::escape($newTag) ?>">
    <?php endif; ?>
    <ul class="ttag-rule-sends">
        <?php foreach ($sends as $send): ?>
            <?php
            // A stopped send is not made, so its box is clear whatever the link says. A box the
            // dialog had not shown yet, such as one of a tag just added, shows what its link does.
            $checked = !$send->blocked() && ($chosen !== null && in_array($send->key(), $shown, true)
                ? in_array($send->key(), $chosen, true)
                : $send->sends());
            $note = match (true) {
                $send->blocked() && $send->sends() => 'Stopped. ' . RuleTagSendService::refusal($send),
                $send->blocked() => RuleTagSendService::refusal($send),
                $send->sends() => 'Sent as ' . $send->remoteName . '.',
                $send->mappingId !== null => 'Linked to ' . $send->remoteName . ', which only pulls. Checking it sends the tag too.',
                $send->createsRemote && MediaServerService::tryFrom($send->connectionType) !== null => sprintf(
                    'Creates the %s %s in %s with the first title that has it.',
                    ConnectionTypeCatalog::tagNoun($send->connectionType),
                    $send->remoteName,
                    $send->connectionName,
                ),
                $send->createsRemote => 'Creates ' . $send->remoteName . ' in ' . $send->connectionName . '.',
                default => 'Links to ' . $send->remoteName . ' in ' . $send->connectionName . '.',
            };
            ?>
            <li class="ttag-rule-send<?= $send->blocked() ? ' is-blocked' : '' ?>">
                <input type="hidden" name="shown[]" value="<?= ViewEscape::escape($send->key()) ?>">
                <label class="ttag-rule-send-check">
                    <input type="checkbox" name="sends[]" value="<?= ViewEscape::escape($send->key()) ?>"<?= $checked ? ' checked' : '' ?><?= $send->blocked() ? ' disabled' : '' ?>>
                    <span class="ttag-rule-send-tag"><?= ViewEscape::name($send->tagLabel) ?></span>
                    <span class="ttag-rule-send-arrow" aria-hidden="true">→</span>
                    <?= ServiceMark::html($send->connectionType, 'sm') ?>
                    <span class="ttag-rule-send-app"><?= ViewEscape::name($send->connectionName) ?></span>
                </label>
                <span class="ttag-rule-send-note">
                    <?php if ($send->blocked()): ?><?= Icon::StatusWarning->html('ttag-rule-send-warn') ?><?php endif; ?>
                    <?= OptionName::marked($note) ?>
                </span>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>

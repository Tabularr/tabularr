<?php
declare(strict_types=1);

use App\Backup\SettingsBundle\ImportOutcome;
use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The post-import report on Settings → Backups (#import-report-modal).
 *
 * Returned inside the Import dialog's own response, so the presence of this markup means
 * there is a report and `settings-bundle.js` opens it on arrival. That is the same
 * contract the post-restore report uses, and it is why neither has a hidden-by-default
 * state to get wrong.
 *
 * An import writes settings, presets, schedules and, when the config group is checked,
 * libraries and connections belonging to another machine. Most of that lands verbatim.
 * The part that cannot is what the reader needs: a library path that does not exist here,
 * or a connection whose key the bundle did not carry.
 *
 * The page reload is the dialog's Done button, so closing this is not optional
 * housekeeping. See settings-bundle.js.
 *
 * Variables injected by SettingsBackupController::importPartial():
 * @param ImportOutcome $outcome What the import did.
 */

/** @var ImportOutcome|null $outcome */
$outcome = $outcome ?? null;
if (!$outcome instanceof ImportOutcome) {
    return;
}


$dateFormatter = $dateFormatter ?? null;
/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */
?>
<div id="import-report-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--md" role="dialog" aria-modal="true"
         aria-labelledby="import-report-title">
        <div class="modal-header">
            <div class="modal-header__main">
                <?= ModalChrome::title('Import Complete', $outcome->landedSomething() ? Icon::StatusSuccess : Icon::StatusWarning, 'import-report-title') ?>
            </div>
            <?= ModalChrome::help(HelpDialog::ImportReport, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-import-report-close' => true]) ?>
        </div>

        <div class="modal-body modal-body--scrollable">
            <p class="modal-description">
                <?= ViewEscape::escape($outcome->headline) ?>
                <?php if ($outcome->exportedAt !== ''): ?>
                    The file was exported
                    <?= $dateFormatter !== null
                            ? $dateFormatter->eventHtml($outcome->exportedAt)
                            : ViewEscape::escape($outcome->exportedAt) ?>.
                <?php endif; ?>
            </p>
            <?php // The numbers first: they are the answer to "did it work?", and everything
            // below is what the numbers cannot say.?>
            <div class="field">
                <label id="import-report-contents-label">This installation took</label>
                <table class="data-table data-table--sm data-table--flush"
                       aria-labelledby="import-report-contents-label">
                    <tbody>
                    <?php foreach ($outcome->counts as $row): ?>
                        <tr>
                            <th scope="row" class="data-table__fill"<?= ValueTitle::attribute($row['label']) ?>><?= ViewEscape::escape($row['label']) ?></th>
                            <td class="data-table__num"><?= ViewEscape::escape(CountFormatter::format($row['count'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <span class="field-help">
                    An import adds and updates. A schedule, preset, trigger, target, tag, connection,
                    or library the file does not carry stays as it was.
                </span>
            </div>

            <?php if ($outcome->tags !== ''): ?>
                <?php // A sentence rather than a row: the title-tag importer counts tags,
                // rules and mappings separately and says so itself.?>
                <div class="field">
                    <label>Title Tags</label>
                    <span class="field-help"><?= ViewEscape::escape($outcome->tags) ?></span>
                </div>
            <?php endif; ?>

            <?php if ($outcome->missingPaths !== []): ?>
                <?php // The reason this dialog exists. Listed in full, never truncated: each
                // one is a directory somebody has to create, mount or re-point, and a
                // list that stops at five hides the rest until a scan trips over them.?>
                <div class="field">
                    <label id="import-report-missing-label">
                        Missing Library Paths
                    </label>
                    <span class="field-help">
                        <?php
                        // The count and its agreement are built in one string, which reads
                        // better than fragments spliced through the markup.
                        $missingCount = count($outcome->missingPaths);
                        echo ViewEscape::escape(sprintf(
                                $missingCount === 1
                                        ? '%d imported path does not exist on this machine, so a scan finds nothing under it.'
                                        : '%d imported paths do not exist on this machine, so a scan finds nothing under them.',
                                $missingCount,
                        ));
                        ?>
                        Mount or create each folder, or change its path under
                        <?= AppLink::html(SettingsDestination::Libraries) ?> or <?= AppLink::html(SettingsDestination::Scanning) ?>.
                    </span>
                    <ul class="report-notes report-notes--scrollable"
                        aria-labelledby="import-report-missing-label">
                        <?php foreach ($outcome->missingPaths as $path): ?>
                            <li><code><?= ViewEscape::shownPath($path) ?></code></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if ($outcome->keysNeeded !== []): ?>
                <div class="field">
                    <label id="import-report-keys-label">Connections Needing a Key</label>
                    <span class="field-help">
                        <?php if (count($outcome->keysNeeded) === 1): ?>
                            This connection arrived turned off, because the file carries no API key
                            for it. Enter the key on the <?= AppLink::html(SettingsDestination::Connections) ?>
                            page, then turn on the connection's <?= OptionName::html('Enabled') ?> switch.
                        <?php else: ?>
                            These connections arrived turned off, because the file carries no API key
                            for them. Enter each key on the <?= AppLink::html(SettingsDestination::Connections) ?>
                            page, then turn on each connection's <?= OptionName::html('Enabled') ?> switch.
                        <?php endif; ?>
                    </span>
                    <ul class="report-notes" aria-labelledby="import-report-keys-label">
                        <?php foreach ($outcome->keysNeeded as $name): ?>
                            <li><?= ViewEscape::name($name) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if ($outcome->replacedPresets !== []): ?>
                <?php // A restore wants a preset of the same name replaced, and a person who imports
                // another person's file may not, so each preset written over is named.?>
                <div class="field">
                    <label id="import-report-replaced-label">Presets Replaced</label>
                    <span class="field-help">The file has a preset that matches each of these presets, because it has the same name or, for a task preset, because it was exported from that preset, so the import replaced the preset here with the one from the file. A preset the file holds an exact copy of is not named, because nothing about it changed.</span>
                    <ul class="report-notes report-notes--scrollable" aria-labelledby="import-report-replaced-label">
                        <?php foreach ($outcome->replacedPresets as $line): ?>
                            <li><?= ViewEscape::escape($line) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if ($outcome->switchedOff !== []): ?>
                <div class="field">
                    <label id="import-report-off-label">Schedules, Triggers, and Tag Rules Switched Off</label>
                    <span class="field-help">
                        These are off, because a file that is not encrypted starts no work by
                        itself. Check what each one does under
                        <?= AppLink::html(SettingsDestination::Schedules) ?>,
                        <?= AppLink::html(SettingsDestination::SystemSchedules) ?>,
                        <?= AppLink::html(SettingsDestination::Triggers) ?>, or
                        <?= AppLink::html(SettingsDestination::Tags) ?>, and switch it on there.
                    </span>
                    <ul class="report-notes report-notes--scrollable" aria-labelledby="import-report-off-label">
                        <?php foreach ($outcome->switchedOff as $line): ?>
                            <li><?= ViewEscape::escape($line) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if ($outcome->changedTriggerUrls !== []): ?>
                <?php // Listed in full: each row is a webhook in another app that fires the
                // wrong trigger, or none, until its URL is pasted again. settings-bundle.js
                // puts this page's address in front of each new path.?>
                <div class="field">
                    <label id="import-report-trigger-urls-label">Trigger URLs to Change</label>
                    <span class="field-help">
                        These triggers answer at another URL here than on the installation the
                        file came from. Paste each new URL into the webhook of the program that calls
                        the trigger, because its old URL fires nothing here. Find the triggers under
                        <?= AppLink::html(SettingsDestination::Triggers) ?>.
                    </span>
                    <?php // A list rather than a table, because a URL is too long for a column
                    // and the list wraps it.?>
                    <ul class="report-notes report-notes--scrollable" aria-labelledby="import-report-trigger-urls-label">
                        <?php foreach ($outcome->changedTriggerUrls as $changed): ?>
                            <li>
                                <?= ViewEscape::name($changed['name']) ?>:
                                <?php if ($changed['oldPath'] !== ''): ?>
                                    <code><?= ViewEscape::shownPath($changed['oldPath']) ?></code> is now
                                <?php else: ?>
                                    from a file older than trigger numbers, now at
                                <?php endif; ?>
                                <code data-hook-path="<?= ViewEscape::escape($changed['newPath']) ?>"><?= ViewEscape::shownPath($changed['newPath']) ?></code>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if ($outcome->notes !== []): ?>
                <div class="field">
                    <label id="import-report-notes-label">Import Notes</label>
                    <ul class="report-notes" aria-labelledby="import-report-notes-label">
                        <?php foreach ($outcome->notes as $note): ?>
                            <li><?= OptionName::marked($note) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
        </div>

        <?php // --split: the note belongs at the left edge, opposite the button it explains,
        // rather than crowding it under the shared footer's flex-end default.?>
        <div class="modal-footer modal-footer--split">
            <span class="field-help">Closing this reloads the page so the new settings take effect.</span>
            <div class="modal-footer__actions">
                <button class="btn btn--primary" type="button" data-import-report-close>Done</button>
            </div>
        </div>
    </div>
</div>

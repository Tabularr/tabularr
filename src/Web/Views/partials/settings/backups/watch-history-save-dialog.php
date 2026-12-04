<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The content of the Save Watch History dialog, GET /partials/settings/watch-history/save.
 *
 * The accounts of the chosen media server are read from it when the dialog opens and when another
 * one is chosen. The commit posts through `app/settings-watch-history`.
 *
 * @var array<int, string> $servers Connection names by row id.
 * @var int $keep The saves kept, as the task has it.
 * @var string $unavailable Why no watch history can be saved, which WatchHistoryServers gives the
 *                          button in the section header too, or '' when a server can be asked.
 * @var string $unreadable Why the connections of the media servers could not be read, or '' when
 *                         they were.
 */
/** @var array<int, string> $servers */
$servers = $servers ?? [];
$keep = Cast::toInt($keep ?? 0);
$unavailable = Cast::toString($unavailable ?? '');
$unreadable = Cast::toString($unreadable ?? '');
$choices = array_map(static fn(int $id, string $name): array => ['value' => (string) $id, 'label' => $name], array_keys($servers), $servers);
if (count($choices) > 1) {
    $choices[] = ['value' => '0', 'label' => 'All Media Servers'];
}
?>
<div class="modal-header">
    <div class="modal-header__main">
        <?= ModalChrome::title('Save Watch History', Icon::History, id: 'watch-history-save-title') ?>
    </div>
    <?= ModalChrome::help(HelpDialog::SaveWatchHistory, $helpTopics ?? null) ?>
    <?= ModalChrome::close(attributes: ['data-action' => 'watch-history.close']) ?>
</div>
<div class="modal-body">
    <p class="modal-description">Saves what each person has watched, how often, when last, where they stopped, and their star rating. Nothing changes on the server.</p>
    <?php if ($unreadable !== ''): ?>
        <p class="field-help"><?= ViewEscape::escape($unreadable) ?></p>
    <?php elseif ($servers === []): ?>
        <p class="field-help">No media server is connected and enabled. <?= ViewEscape::escape($unavailable) ?></p>
    <?php else: ?>
        <div class="field">
            <label for="watch-history-server-input">Media Server</label>
            <div id="watch-history-server" data-combo="<?= ViewEscape::jsonAttribute(['name' => 'connection', 'value' => $choices[0]['value'] ?? '', 'options' => $choices]) ?>"></div>
        </div>
        <div class="field">
            <label id="watch-history-accounts-label">Accounts</label>
            <span class="field-help"><?= OptionName::html('Every Account') ?> also takes in people who join later, when a schedule runs this task.</span>
            <div class="segmented-control" role="radiogroup" aria-labelledby="watch-history-accounts-label">
                <input type="radio" class="segmented-control__input" id="watch-history-every" name="accounts" value="every" data-action-change="watch-history.sync-accounts" checked>
                <label class="segmented-control__item" for="watch-history-every">Every Account</label>
                <input type="radio" class="segmented-control__input" id="watch-history-chosen" name="accounts" value="chosen" data-action-change="watch-history.sync-accounts">
                <label class="segmented-control__item" for="watch-history-chosen">Chosen Accounts</label>
            </div>
        </div>
        <div class="field" id="watch-history-accounts" hx-get="/partials/settings/watch-history/accounts" hx-include="#watch-history-server input"
             hx-trigger="load, change from:#watch-history-server" hx-target="this" hx-swap="innerHTML">
            <p class="data-table-caption">Reading the accounts…</p>
        </div>
        <div class="field">
            <label for="watch-history-keep">Saves to Keep</label>
            <span class="field-help">The newest saves of everything that stay for each media server. The save with the most marks of an account stays too while a newer save holds less than half of them, so a server that lost its watch history does not push out the last full save. A save of chosen titles is not counted and stays until you delete it. 0 keeps every save.</span>
            <input id="watch-history-keep" class="control" type="number" min="0" max="1000" value="<?= ViewEscape::escape($keep) ?>">
        </div>
    <?php endif; ?>
    <?= InlineStatus::html('', attributes: ['data-watch-status' => true, 'role' => 'status']) ?>
</div>
<div class="modal-footer">
    <button class="btn btn--ghost" type="button" data-action="watch-history.close">Cancel</button>
    <button class="btn btn--primary" type="button" data-action="watch-history.save"<?= $servers === [] ? ' disabled' : '' ?>>Save Watch History</button>
</div>

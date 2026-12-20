<?php
declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\MediaServer\WatchHistory\WatchHistorySave;
use App\MediaServer\WatchHistory\WatchRestorePreview;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\LineParts;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The accounts of a save and, once a dry run has ended, what it counted for each. GET
 * /partials/settings/watch-history/{name}/preview, with `watch-history-lines.php` out of band, and
 * the first content of the Restore dialog.
 *
 * @var WatchHistorySave $save
 * @var WatchRestorePreview|null $preview
 */
/** @var WatchRestorePreview|null $preview */
$preview = $preview ?? null;
$counts = $preview?->report()->counts() ?? [];
/** @var array<array-key, UnreadWatchAccount> $unread */
$unread = [];
foreach ($preview?->report()->unread() ?? [] as $account) {
    $unread[$account->id] = $account;
}
$chosen = $preview?->request->accountIds ?? [];
$number = static fn(?int $value): string => $value === null ? '' : CountFormatter::format($value);
$changes = $preview?->report()->total('changed') ?? 0;
?>
<div class="data-table-stack">
<table class="data-table data-table--stack data-table--stack-select"<?= $preview !== null ? ' data-watch-preview="' . ViewEscape::escape($preview->jobId) . '" data-watch-changes="' . ViewEscape::escape($changes) . '"' : '' ?>>
    <thead>
    <tr>
        <th class="data-table__fit data-table__select"><input type="checkbox" data-watch-all data-action-change="watch-history.all" data-on-mount="watch-history.sync-all" aria-label="Every account"<?= $chosen === [] ? ' checked' : '' ?>></th>
        <th>Account</th>
        <th class="data-table__num">In the Save</th>
        <th class="data-table__num">Already So</th>
        <th class="data-table__num">Would Change</th>
        <th class="data-table__num">Left Alone</th>
        <th></th>
    </tr>
    </thead>
    <tbody>
    <?php foreach ($save->accounts as $id => $held): ?>
        <?php
        $id = (string) $id;
        $of = $counts[$id] ?? null;
        $gone = $unread[$id] ?? null;
        ?>
        <tr<?= $gone !== null ? ' class="is-disabled"' : '' ?>>
            <td class="data-table__fit data-table__select"><input type="checkbox" data-watch-account="<?= ViewEscape::escape($id) ?>" aria-label="<?= ViewEscape::escape($held['name']) ?>"<?= $gone !== null ? ' disabled' : ($chosen === [] || in_array($id, $chosen, true) ? ' checked' : '') ?>></td>
            <td class="data-table__fill data-table__main"><?= ViewEscape::name($held['name']) ?></td>
            <td class="data-table__num" data-label="In the Save"><?= ViewEscape::escape($number($held['marks'])) ?></td>
            <td class="data-table__num<?= $of === null ? ' data-table__blank' : '' ?>" data-label="Already So"><?= ViewEscape::escape($number($of['same'] ?? null)) ?></td>
            <td class="data-table__num<?= $of === null ? ' data-table__blank' : '' ?>" data-label="Would Change"><?= ViewEscape::escape($number($of['changed'] ?? null)) ?></td>
            <td class="data-table__num<?= $of === null ? ' data-table__blank' : '' ?>" data-label="Left Alone"><?= ViewEscape::escape($number($of === null ? null : $of['played_since'] + $of['already_more'] + $of['outside'] + $of['failed'])) ?></td>
            <td class="data-table__whole<?= $gone === null ? ' data-table__blank' : '' ?>"><?= $gone !== null ? '<span class="parts">' . LineParts::htmlOf([Badge::html('Cannot be read', BadgeTone::Warning, small: true), OptionName::marked($gone->reason)]) . '</span>' : '' ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>

<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\MediaServer\WatchHistory\WatchAccountKind;
use App\MediaServer\WatchHistory\WatchAccounts;
use App\Web\Config\Icon;
use App\Web\Help\HelpTip;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\HelpTipCallout;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The accounts of one media server in the Save Watch History dialog, GET
 * /partials/settings/watch-history/accounts. Each row says whose access reads it, and the box in the
 * head checks or clears every account.
 *
 * @var bool $every Whether every media server is chosen, so there is no list.
 * @var WatchAccounts|null $accounts Null when they could not be read.
 * @var string $problem Why they could not be read.
 * @var string $service The service's name.
 */
/** @var WatchAccounts|null $accounts */
$accounts = $accounts ?? null;
$every = (bool) ($every ?? false);
$service = Cast::toString($service ?? '');
$readWith = static fn(WatchAccountKind $kind): string => match ($kind) {
    WatchAccountKind::HomeUser, WatchAccountKind::Friend => 'Access of the server owner',
    default                    => 'This connection',
};
?>
<?php if ($every): ?>
    <p class="data-table-caption" data-on-mount="watch-history.sync-accounts">Every account of each media server is saved.</p>
<?php elseif ($accounts === null): ?>
    <div data-on-mount="watch-history.sync-accounts">
        <?= Callout::html(ViewEscape::escape('The accounts could not be read. ' . Cast::toString($problem ?? '')), CalloutTone::Warning, Icon::StatusWarning, small: true) ?>
    </div>
<?php else: ?>
    <table class="data-table data-table--sm" data-on-mount="watch-history.sync-accounts" data-action-change="watch-history.account">
        <thead>
        <tr>
            <th class="data-table__fit"><input type="checkbox" data-watch-all data-action-change="watch-history.all" aria-label="Every account" checked></th>
            <th>Account</th>
            <th>Kind</th>
            <th>Read With</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($accounts->accounts as $account): ?>
            <tr>
                <td class="data-table__fit"><input type="checkbox" data-watch-account="<?= ViewEscape::escape($account->id) ?>" aria-label="<?= ViewEscape::escape($account->name) ?>" checked></td>
                <td class="data-table__fill"<?= ValueTitle::attribute($account->name) ?>><?= ViewEscape::name($account->name) ?></td>
                <td class="data-table__fit"><?= ViewEscape::escape($account->kind->label()) ?></td>
                <td class="data-table__fit data-table__muted"><?= ViewEscape::escape($readWith($account->kind)) ?></td>
            </tr>
        <?php endforeach; ?>
        <?php foreach ($accounts->unread as $account): ?>
            <tr class="is-disabled">
                <td class="data-table__fit"></td>
                <td class="data-table__fill"<?= ValueTitle::attribute($account->name) ?>><?= ViewEscape::name($account->name) ?></td>
                <td colspan="2" class="data-table__fill data-table__muted"<?= ValueTitle::attribute($account->reason) ?>><?= OptionName::marked($account->reason) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php if (array_any($accounts->accounts, static fn($account): bool => in_array($account->kind, [WatchAccountKind::HomeUser, WatchAccountKind::Friend], true)) && HelpTipCallout::of($helpTipCallout ?? null)->shows(HelpTip::BackupsWatchHistoryAccess)): ?>
        <?= Callout::html(ViewEscape::escape("Other people's access is asked of " . $service . ' for this run and forgotten when it ends.'), CalloutTone::Info, Icon::StatusInfo, small: true, tip: HelpTip::BackupsWatchHistoryAccess) ?>
    <?php endif; ?>
<?php endif; ?>

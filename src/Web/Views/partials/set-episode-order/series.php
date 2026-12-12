<?php

declare(strict_types=1);

use App\Connections\Registry\Connection;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\TitleYear;
use App\Web\Config\Icon;
use App\Web\Controllers\SetEpisodeOrderController;
use App\Web\Help\HelpSubject;
use App\Web\Presenters\Badge;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\ComboField;
use App\Web\Presenters\EpisodeOrderFix;
use App\Web\Presenters\EpisodeOrderWayAction;
use App\Web\Presenters\LearnMore;
use App\Web\Presenters\LineParts;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\OrderPreview;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * One series of the Set Episode Order in Media Servers dialog: its order, the orders Plex offers, and each episode
 * before and after. Choosing an order draws it again.
 *
 * The strip over the list is one panel that holds, in one row, the Media Server menu where two or
 * more media servers hold the series, the libraries that hold it, Order Now, an arrow, and New
 * Order, each value on one line with any qualifier on the line under it, and under them, in the
 * strip's row, why nothing can be set where the connection does not allow it. A callout shows only
 * while it applies to what a person can do now, one fact each. Where setting the order empties the
 * `.plexmatch` hints Tabularr wrote while another Plex server that reads the same folder still shows
 * the series in the hints' order, a warning names that server.
 *
 * On the order the server shows the series in now, which an Episode Matching card opens it on to
 * show the files the server shows as the wrong episode, the list shows every episode as the server
 * shows it now, with those files tinted in the warning tone, and the Shown as Wrong filter counts
 * them, so nothing stands over the list. What fixes them stands where it is used: an order that
 * fixes them carries a tag in the New Order menu, the menu ends with a warning note where no order
 * does, a Tabularr task that fixes them is a button beside Shown as Wrong, and a step in the server
 * is one sentence under the list in the Shown as Wrong view. `app/set-episode-order` scrolls the
 * first such file into view.
 *
 * @var OrderPreview $preview
 * @var EpisodeOrderFix|null $fix What fixes the files the server shows wrong, on the order it shows now.
 * @var string $serverName The name of the media server's connection.
 * @var string $mode One of the controller's dialogs.
 * @var string $connection
 * @var bool $allowed Whether the connection lets the app set orders.
 * @var bool|null $fetchOrders Whether the series' other orders were never fetched where the dialog cannot list the order, which offers their fetch.
 * @var list<Connection>|null $connections The media servers that hold the series, which the Media Server menu lists.
 * @var array{servers: list<string>, files: int}|null $hintsElsewhere The other Plex servers that read the series' folder and show it in the order of the hints Tabularr wrote, which setting this order empties, with how many files the hints number.
 * @var DateFormatter|null $dateFormatter
 * @var int $now
 */
$dateFormatter = $dateFormatter ?? null;
$now = $now ?? time();
$optionName = static fn(string $text): string => '<span class="option-name">' . ViewEscape::escape($text) . '</span>';
$show = $preview->shows[0] ?? null;
$plan = $preview->plan;
$fix = ($fix ?? null) instanceof EpisodeOrderFix ? $fix : null;
$serverChoices = is_array($connections ?? null) ? $connections : [];
$refused = $allowed ? null : array_find($serverChoices, static fn(Connection $one): bool => $one->id === $connection);
// The order the server shows the series in now, where the list says what the server shows of each file.
$orderNow = $mode === SetEpisodeOrderController::SET && $preview->showsOrderNow();
$shown = $plan !== null && $mode === SetEpisodeOrderController::SET && ($orderNow || !$plan->isSame());
$wrongNow = $orderNow ? $preview->shownWrongCount() : 0;
$fix = $wrongNow > 0 ? $fix : null;
$query = http_build_query(['connection' => $connection, 'wish' => $preview->wish()], '', '&', PHP_QUERY_RFC3986);
$fetchBusy = Icon::BusySpinner->html('fa-spin pm-busy');
?>
<div class="so-stack so-one" data-set-order-read data-set-order-order="<?= ViewEscape::escape($preview->wish()) ?>"<?= $preview->preservesWatchHistory() ? ' data-set-order-preserve' : '' ?><?= $preview->canBeSet() ? '' : ' data-set-order-blocked' ?><?= $preview->kept ? ' data-set-order-kept' : '' ?><?= $orderNow ? ' data-set-order-now' : '' ?>>
    <?php if ($show !== null || count($serverChoices) > 1 || $refused !== null): ?>
        <?php // The strip is one panel of the facts of the series in the server, its libraries, Order Now, and an arrow to New Order, each value on one line and any qualifier on the line under it.?>
        <div class="so-plan<?= count($serverChoices) > 1 ? ' so-plan--server' : '' ?>">
            <?php if (count($serverChoices) > 1): ?>
                <?php $serverChosen = $connection; $serverInStrip = true; require __DIR__ . '/server.php'; ?>
            <?php endif; ?>
            <?php if ($show !== null): ?>
                <div class="so-plan__cell so-plan__series">
                    <span class="so-plan__label"><?= ViewEscape::escape($preview->server . ' ' . CountFormatter::noun(count($preview->libraries()), 'Library', 'Libraries')) ?></span>
                    <span class="so-plan__value"<?= ValueTitle::attribute(implode(', ', $preview->libraries())) ?>><?= ViewEscape::escape(implode(', ', $preview->libraries())) ?></span>
                    <span class="so-plan__help"><?= ViewEscape::escape(CountFormatter::withNoun($preview->episodeCount($show), 'episode', 'episodes')) ?></span>
                </div>
                <div class="so-plan__cell so-plan__now">
                    <span class="so-plan__label">Order Now</span>
                    <span class="so-plan__value"<?= ValueTitle::attribute($show->orderName($show->orderId)) ?>><?= ViewEscape::escape($show->orderName($show->orderId)) ?></span>
                    <?php $nowHelp = array_values(array_filter([$show->namedByLibrary($show->orderId) ? 'The library\'s default' : '', $show->noLongerUpdated() ? OrderPreview::DEPRECATED_NOTE : ''])); ?>
                    <?php if ($nowHelp !== []): ?><span class="so-plan__help parts"><?= LineParts::html($nowHelp) ?></span><?php endif; ?>
                </div>
                <span class="so-plan__to" aria-hidden="true"><?= Icon::OrderChange->html() ?></span>
                <div class="so-plan__cell so-plan__new">
                    <?php if ($mode === SetEpisodeOrderController::SET): ?>
                        <label class="so-plan__label" for="set-episode-order-new-<?= (int) $preview->titleId ?>-input">New Order</label>
                        <?php
                        // The order that fixes the files the server shows wrong carries a tag, and where none does the menu ends with a note that says so.
                        $newConfig = ['className' => 'combobox--sm', 'changeEvent' => true];
                        if ($fix !== null && $fix->note !== '') {
                            $newConfig['note'] = ['text' => $fix->note, 'tone' => 'warning'];
                        }
                        ?>
                        <?= ComboField::html($preview->comboOptions($fix->wish ?? '', $fix->order ?? ''), $preview->comboValue(), $newConfig, ['class' => 'so-new', 'id' => 'set-episode-order-new-' . (int) $preview->titleId, 'data-action-change' => 'set-episode-order.series-wish']) ?>
                    <?php else: ?>
                        <span class="so-plan__label"><?= $mode === SetEpisodeOrderController::UNDO ? 'Order After' : 'New Order' ?></span>
                        <span class="so-plan__value"><?= ViewEscape::escape($preview->orderId === null ? '' : $show->orderNameFirst($preview->orderId)) ?></span>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
            <?php if ($refused !== null): ?>
                <div class="so-plan__row"><?php require __DIR__ . '/refusal.php'; ?></div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if (($fetchOrders ?? false) === true && $mode === SetEpisodeOrderController::SET): ?>
        <?php // It stands in place of the problem, which says the same, and the fetch runs only when a person presses the button, after which app/set-episode-order reads the series again.?>
        <?= Callout::html(
            ViewEscape::escape('Tabularr has not fetched the other episode orders of this series yet.'),
            CalloutTone::Info,
            Icon::StatusInfo,
            small: true,
            trailing: '<button type="button" class="btn btn--sm btn--holds-press" data-action="set-episode-order.fetch-orders" data-set-order-fetch="' . (int) $preview->titleId . '" data-tooltip="Fetches every other episode order of this series from TMDB and TVDB, and counts the files in each">' . $fetchBusy . ' Fetch Other Orders</button>',
            attributes: ['data-set-order-unfetched' => true],
        ) ?>
    <?php elseif ($preview->problem !== ''): ?>
        <?= Callout::html(ViewEscape::escape($preview->problem), CalloutTone::Warning, Icon::StatusWarning, small: true) ?>
    <?php elseif ($mode === SetEpisodeOrderController::SET && ($deprecatedCost = $preview->deprecatedCost($dateFormatter ?? new DateFormatter())) !== ''): ?>
        <?php // An order Plex marks Deprecated can be set, and for a series that goes on the dialog says what it costs before Set Order.?>
        <?= Callout::html(ViewEscape::escape($deprecatedCost), CalloutTone::Warning, Icon::StatusWarning, small: true) ?>
    <?php endif; ?>
    <?php if (is_array($hintsElsewhere ?? null) && $hintsElsewhere['servers'] !== []): ?>
        <?php // Setting the order empties the hints Tabularr wrote, which another Plex server that reads the same folder still uses.?>
        <?php $readers = $hintsElsewhere['servers']; ?>
        <?php // Each server is a connected app's name, so it is set as one.?>
        <?= Callout::html(
            ViewEscape::escape('Setting this order empties the .plexmatch file Tabularr wrote for this series. ')
            . ListWords::joined(array_map(static fn(string $reader): string => '<span class="option-name">' . ViewEscape::name($reader) . '</span>', $readers))
            . ViewEscape::escape(' ' . (count($readers) === 1 ? 'reads' : 'read') . ' the same folder, so ' . (count($readers) === 1 ? 'it then shows ' : 'they then show ')
            . CountFormatter::withNoun($hintsElsewhere['files'], 'file', 'files') . ' as the wrong episode.'),
            CalloutTone::Warning, Icon::StatusWarning, small: true, attributes: ['data-set-order-hints-elsewhere' => true]) ?>
    <?php endif; ?>
    <?php if ($show !== null && $preview->groupsMissing && $mode === SetEpisodeOrderController::SET): ?>
        <?php $refreshTip = $show->refreshedAt !== null && $dateFormatter !== null ? 'Plex last refreshed this series on ' . $dateFormatter->absolute($show->refreshedAt) . '.' : 'Asks Plex to refresh this series, which lists TMDB\'s other orders.'; ?>
        <div data-set-order-refresh>
            <?= Callout::open(CalloutTone::Info, Icon::StatusInfo, small: true) ?>
                <span>Plex lists only TMDB's aired order for this series.</span>
                <?php if ($allowed): ?>
                    <button type="button" class="btn btn--sm" data-recheck="set-order-refresh" hx-post="/ui/title/<?= (int) $preview->titleId ?>/set-episode-order/refresh" hx-vals="<?= ViewEscape::jsonAttribute(['connection' => $connection]) ?>" hx-target="closest [data-set-order-refresh]" hx-swap="innerHTML" data-tooltip="<?= ViewEscape::escape($refreshTip) ?>"><?= Icon::Rescan->html() ?> Refresh in Plex</button>
                <?php endif; ?>
            <?= Callout::close() ?>
        </div>
    <?php endif; ?>
    <?php if (($unlisted = $preview->unlistedText()) !== ''): ?>
        <?php // A Jellyfin or Emby file whose number the provider's order lists no episode at may still show right, so its place is not known.?>
        <?= Callout::html(ViewEscape::escape($unlisted), CalloutTone::Info, Icon::StatusInfo, small: true) ?>
    <?php endif; ?>
    <?php if ($preview->absoluteMovesMarks() && $mode === SetEpisodeOrderController::SET): ?>
        <?= Callout::html(ViewEscape::escape('In Absolute, Emby moves the watched marks of later seasons to other files and hides some files as duplicates.'), CalloutTone::Warning, Icon::StatusWarning, small: true, attributes: ['data-tooltip' => 'Emby keeps a watched mark on the episode number. Setting Aired again brings the marks back.']) ?>
    <?php endif; ?>
    <?php if ($preview->best !== '' && $mode === SetEpisodeOrderController::SET): ?>
        <?= Callout::html($optionName($preview->best) . ' has every file at its own episode number, but ' . ViewEscape::escape($preview->server) . ' does not offer it.' . ($preview->server === 'Plex' ? ' ' . LearnMore::html(HelpSubject::EpisodeOrderNotOffered->topic(), $helpTopics ?? null, 'Why does Plex not offer this order?') : ''), CalloutTone::Warning, Icon::StatusWarning, small: true) ?>
    <?php endif; ?>
    <?php if ($plan !== null && !$orderNow): ?>
        <div class="so-sum">
            <?= Badge::parts([...$preview->badges(), ...$preview->markBadges()], small: true) ?>
        </div>
    <?php endif; ?>
    <?php if ($shown && $plan !== null): ?>
        <?php
        // Each filter counts the library the list shows, the first at the start, and carries every
        // library's count, which app/set-episode-order shows when the toolbar switches libraries.
        $filterCounts = $preview->filterCounts();
        $firstLibrary = $plan->shows !== [] ? $plan->shows[0]->remoteId : '';
        $filters = $orderNow
            ? [['', 'All'], ['shown', 'Shown as Wrong']]
            : [['', 'All'], ['change', 'Changes'], ['wrong', 'Not Right'], ['mix', 'Watch History Mixes']];
        ?>
        <div class="list-toolbar so-toolbar">
            <?php if (count($plan->shows) > 1): ?>
                <div class="so-toolbar__group">
                    <span class="so-plan__label" id="set-episode-order-library-<?= (int) $preview->titleId ?>">Library</span>
                    <div class="segmented-control segmented-control--sm" role="group" aria-labelledby="set-episode-order-library-<?= (int) $preview->titleId ?>">
                        <?php foreach ($plan->shows as $index => $libraryShow): ?>
                            <button type="button" class="segmented-control__item" aria-pressed="<?= $index === 0 ? 'true' : 'false' ?>" data-action="set-episode-order.library" data-set-order-library="<?= ViewEscape::escape($libraryShow->remoteId) ?>"><?= ViewEscape::name($libraryShow->libraryName) ?></button>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>
            <div class="segmented-control segmented-control--sm so-filter" role="group" aria-label="Episodes">
                <?php foreach ($filters as [$value, $label]): ?>
                    <button type="button" class="segmented-control__item" aria-pressed="<?= $value === '' ? 'true' : 'false' ?>" data-action="set-episode-order.episodes" data-set-order-filter="<?= ViewEscape::escape($value) ?>"><?= ViewEscape::escape($label) ?> <span class="segmented-control__count" data-set-order-counts="<?= ViewEscape::jsonAttribute($filterCounts[$value]) ?>"><?= ViewEscape::escape(CountFormatter::format($filterCounts[$value][$firstLibrary] ?? 0)) ?></span></button>
                <?php endforeach; ?>
            </div>
            <?php if ($fix !== null && $fix->task !== null): ?>
                <?php // The Tabularr task that fixes the files the server shows wrong, whose run's line takes the button's place.?>
                <span class="so-task" data-set-order-task>
                    <?php if ($fix->task === EpisodeOrderWayAction::Rename): ?>
                        <button type="button" class="btn btn--sm btn--holds-press" hx-post="/ui/title/<?= (int) $preview->titleId ?>/episode-ways/<?= ViewEscape::escape($fix->task->value) ?>" hx-target="closest [data-set-order-task]" hx-swap="innerHTML" hx-disabled-elt="this" hx-indicator="closest [data-set-order-task]"
                                hx-confirm="<?= ViewEscape::escape('Rename Files to Episode Order renames the files of ' . TitleYear::name($preview->name, $show->year ?? null) . ' to the episode numbers of the order Tabularr uses, and saves their watch history first.') ?>"
                                data-confirm-title="Rename Files to Episode Order" data-confirm-ok="Rename" data-confirm-variant="warning" data-confirm-detail="Undo in the task's history gives the files their old file names back."
                                data-tooltip="<?= ViewEscape::escape($fix->taskTip) ?>"><?= $fetchBusy ?> Rename Files to Episode Order</button>
                    <?php else: ?>
                        <button type="button" class="btn btn--sm btn--holds-press" hx-post="/ui/title/<?= (int) $preview->titleId ?>/episode-ways/<?= ViewEscape::escape($fix->task->value) ?>" hx-target="closest [data-set-order-task]" hx-swap="innerHTML" hx-disabled-elt="this" hx-indicator="closest [data-set-order-task]"
                                data-tooltip="<?= ViewEscape::escape($fix->taskTip) ?>"><?= $fetchBusy ?> Write .plexmatch Files</button>
                    <?php endif; ?>
                </span>
            <?php endif; ?>
            <div class="list-toolbar__end so-toolbar__end">
                <?php if ($preview->readAt !== null): ?><?php $compact = false; require __DIR__ . '/read.php'; ?><?php endif; ?>
                <?php if ($show !== null && $mode === SetEpisodeOrderController::SET): ?>
                    <button type="button" class="btn btn--sm" data-action="set-episode-order.new-orders" data-tooltip="Fetches the series' orders from TMDB and TVDB again and asks <?= ViewEscape::escape($preview->server) ?> to refresh the series."><?= Icon::EpisodeOrder->html() ?> Look for New Orders</button>
                <?php endif; ?>
                <a class="btn btn--sm" href="/ui/title/<?= (int) $preview->titleId ?>/set-episode-order.csv?<?= ViewEscape::escape($query) ?>" download><?= Icon::Export->html() ?> Export Table as CSV</a>
            </div>
        </div>
        <div class="so-scroll">
            <?php $libraryInToolbar = true; require __DIR__ . '/episodes.php'; ?>
        </div>
        <?php if ($fix !== null && $fix->step !== ''): ?>
            <?php // A step in the server, under the list in the Shown as Wrong view, which app/set-episode-order shows.?>
            <?= Callout::html(ViewEscape::escape($fix->step), CalloutTone::Guide, Icon::Guide, small: true, attributes: ['data-set-order-in-filter' => 'shown', 'hidden' => true]) ?>
        <?php endif; ?>
        <?php if ($show !== null && count($preview->shows) > 1 && !$show->numbersByFile && !$plan->isSame()): ?>
            <?php // What Set Order changes in every library, beside the footer, once New Order differs from Order Now.?>
            <?= Callout::open(CalloutTone::Warning, Icon::StatusWarning, small: true) ?>
                <span><?= OptionName::html('Set Order') ?> changes the order in <?= count($preview->shows) === 2 ? 'both' : 'all' ?> libraries, <span class="option-name"><?= ViewEscape::name(ListWords::joined($preview->libraries())) ?></span>. <?= LearnMore::html(HelpSubject::EpisodeOrderTwoLibraries->topic(), $helpTopics ?? null, count($preview->shows) === 2 ? 'What does a series in two libraries mean?' : 'What does a series in several libraries mean?') ?></span>
            <?= Callout::close() ?>
        <?php endif; ?>
    <?php elseif ($preview->readAt !== null): ?>
        <div class="so-read-line">
            <?php $compact = false; require __DIR__ . '/read.php'; ?>
            <?php if ($show !== null && $mode === SetEpisodeOrderController::SET): ?>
                <button type="button" class="btn btn--sm" data-action="set-episode-order.new-orders" data-tooltip="Fetches the series' orders from TMDB and TVDB again and asks <?= ViewEscape::escape($preview->server) ?> to refresh the series."><?= Icon::EpisodeOrder->html() ?> Look for New Orders</button>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

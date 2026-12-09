<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\ListWords;
use App\Web\Config\Icon;
use App\Web\Controllers\SetEpisodeOrderController;
use App\Web\Help\HelpSubject;
use App\Web\Presenters\Badge;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\EpisodeOrderFix;
use App\Web\Presenters\EpisodeOrderWayAction;
use App\Web\Presenters\LearnMore;
use App\Web\Presenters\OrderPreview;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * One series of the Set Episode Order in Media Servers dialog: its order, the orders Plex offers, and each episode
 * before and after. Choosing an order draws it again.
 *
 * On the order the server shows the series in now, which an Episode Matching card opens it on to show
 * the files the server shows as the wrong episode, the list shows every episode as the server shows it
 * now, with those files tinted in the warning tone, and the top of the series counts them and says what
 * fixes them: an order the server lists that has every file at its own number, with a button that
 * chooses it, or that none does and what to do in the server instead. `app/set-episode-order` scrolls
 * the first such file into view.
 *
 * @var OrderPreview $preview
 * @var EpisodeOrderFix|null $fix What fixes the files the server shows wrong, on the order it shows now.
 * @var string $serverName The name of the media server's connection, which the count names.
 * @var string $mode One of the controller's dialogs.
 * @var string $connection
 * @var bool $allowed Whether the connection lets the app set orders.
 * @var bool|null $fetchOrders Whether the series' other orders were never fetched where the dialog cannot list the order, which offers their fetch.
 * @var DateFormatter|null $dateFormatter
 * @var int $now
 */
$dateFormatter = $dateFormatter ?? null;
$now = $now ?? time();
$optionName = static fn(string $text): string => '<span class="option-name">' . ViewEscape::escape($text) . '</span>';
$show = $preview->shows[0] ?? null;
$plan = $preview->plan;
$fix = ($fix ?? null) instanceof EpisodeOrderFix ? $fix : null;
$serverName = isset($serverName) && is_string($serverName) && $serverName !== '' ? $serverName : $preview->server;
// The order the server shows the series in now, where the list says what the server shows of each file.
$orderNow = $mode === SetEpisodeOrderController::SET && $preview->showsOrderNow();
$shown = $plan !== null && $mode === SetEpisodeOrderController::SET && ($orderNow || !$plan->isSame());
$query = http_build_query(['connection' => $connection, 'wish' => $preview->wish()], '', '&', PHP_QUERY_RFC3986);
?>
<div class="so-stack so-one" data-set-order-read data-set-order-order="<?= ViewEscape::escape($preview->wish()) ?>"<?= $preview->preservesWatchHistory() ? ' data-set-order-preserve' : '' ?><?= $preview->canBeSet() ? '' : ' data-set-order-blocked' ?><?= $preview->kept ? ' data-set-order-kept' : '' ?><?= $orderNow ? ' data-set-order-now' : '' ?>>
    <?php if ($orderNow): ?>
        <?php
        $wrongNow = $preview->shownWrongCount();
        $fixHtml = match (true) {
            $fix === null || $wrongNow === 0 => '',
            $fix->order !== ''               => $optionName($fix->order) . ViewEscape::escape($fix->sentences[0] ?? ''),
            default                          => ViewEscape::escape(implode(' ', $fix->sentences)),
        };
        $hintsBusy = Icon::BusySpinner->html('fa-spin pm-busy');
        $choose = match (true) {
            $fix === null || $wrongNow === 0 => '',
            $fix->wish !== ''                => '<button type="button" class="btn btn--sm btn--primary" data-action="set-episode-order.choose-order" data-set-order-choose="' . ViewEscape::escape($fix->wish) . '">' . ViewEscape::escape($fix->setLabel) . '</button>',
            // The run's line takes the button's place, and the card is drawn again once the run ends.
            $fix->writesHints                => '<span data-set-order-hints><button type="button" class="btn btn--sm btn--primary btn--holds-press" hx-post="/ui/title/' . (int) $preview->titleId . '/episode-ways/' . EpisodeOrderWayAction::WritePlexmatch->value . '" hx-target="closest [data-set-order-hints]" hx-swap="innerHTML" hx-disabled-elt="this" hx-indicator="closest [data-set-order-hints]" data-tooltip="Starts Write .plexmatch Files on this series">' . $hintsBusy . ' Write Files</button></span>',
            default                          => '',
        };
        ?>
        <?= Callout::html(
            '<span data-set-order-now-count>' . ViewEscape::escape($preview->shownWrongSentence($serverName)) . '</span>' . ($fixHtml === '' ? '' : ' <span data-set-order-now-fix>' . $fixHtml . '</span>'),
            $wrongNow > 0 ? CalloutTone::Warning : CalloutTone::Info,
            $wrongNow > 0 ? Icon::StatusWarning : Icon::StatusInfo,
            small: true,
            trailing: $choose,
        ) ?>
    <?php endif; ?>
    <?php if (($fetchOrders ?? false) === true && $mode === SetEpisodeOrderController::SET): ?>
        <?php $fetchBusy = Icon::BusySpinner->html('fa-spin pm-busy'); ?>
        <?php // It stands in place of the problem, which says the same, and the fetch runs only when a person presses the button, after which app/set-episode-order reads the series again.?>
        <?= Callout::html(
            ViewEscape::escape('Tabularr has not fetched the other episode orders of this series yet, so it cannot list the episodes ' . $preview->server . ' shows in this order. Fetch Other Orders fetches them, as the series\' card does, and counts your files in each.'),
            CalloutTone::Info,
            Icon::StatusInfo,
            small: true,
            trailing: '<button type="button" class="btn btn--sm btn--holds-press" data-action="set-episode-order.fetch-orders" data-set-order-fetch="' . (int) $preview->titleId . '" data-tooltip="Asks TMDB and TVDB for every other episode order of this series and counts your files in each">' . $fetchBusy . ' Fetch Other Orders</button>',
            attributes: ['data-set-order-unfetched' => true],
        ) ?>
    <?php elseif ($preview->problem !== ''): ?>
        <?= Callout::html(ViewEscape::escape($preview->problem), CalloutTone::Warning, Icon::StatusWarning, small: true) ?>
    <?php endif; ?>
    <?php if ($show !== null && count($preview->shows) > 1 && !$show->numbersByFile): ?>
        <?= Callout::open(CalloutTone::Warning, small: true) ?>
            <span>Plex keeps one order for a series on the whole server, so it changes in <?= count($preview->shows) === 2 ? 'both' : 'all' ?> of its libraries, <span class="option-name"><?= ViewEscape::name(ListWords::joined($preview->libraries())) ?></span>. They share watch marks, and the marks in one move until Plex has refreshed the series there. Tabularr asks Plex for that refresh. <?= LearnMore::html(HelpSubject::EpisodeOrderTwoLibraries->topic(), $helpTopics ?? null, count($preview->shows) === 2 ? 'What does a series in two libraries mean?' : 'What does a series in several libraries mean?') ?></span>
        <?= Callout::close() ?>
    <?php endif; ?>
    <?php if ($show !== null && $preview->groupsMissing && $mode === SetEpisodeOrderController::SET): ?>
        <div data-set-order-refresh>
            <?= Callout::open(CalloutTone::Info, small: true) ?>
                <div class="callout-body">Plex lists only TMDB's aired order for this series. It adds TMDB's other orders when it refreshes a series<?php if ($show->refreshedAt !== null && $dateFormatter !== null): ?>, and it last refreshed this one on <?= ViewEscape::escape($dateFormatter->absolute($show->refreshedAt)) ?><?php endif; ?>.</div>
                <?php if ($allowed): ?>
                    <button type="button" class="btn btn--sm" data-recheck="set-order-refresh" hx-post="/ui/title/<?= (int) $preview->titleId ?>/set-episode-order/refresh" hx-vals="<?= ViewEscape::jsonAttribute(['connection' => $connection]) ?>" hx-target="closest [data-set-order-refresh]" hx-swap="innerHTML"><?= Icon::Rescan->html() ?> Refresh in Plex</button>
                <?php endif; ?>
            <?= Callout::close() ?>
        </div>
    <?php endif; ?>
    <?php if ($preview->absoluteMovesMarks() && $mode === SetEpisodeOrderController::SET): ?>
        <?= Callout::html(ViewEscape::escape('Emby keeps a watched mark on the episode number, and in Absolute the files of later seasons take the numbers of season one, so their watched marks move to other files and Emby hides some of the files as duplicates. Setting Aired again brings them back.'), CalloutTone::Warning, Icon::StatusWarning, small: true) ?>
    <?php endif; ?>
    <?php if ($preview->best !== '' && $mode === SetEpisodeOrderController::SET): ?>
        <?= Callout::html($optionName($preview->best) . ' has every file at the same episode number, but ' . ViewEscape::escape($preview->server) . ' does not offer it, so it cannot be set. ' . $optionName('Set in Tabularr') . ' in the Episode Matching area of Metadata Matches still has Tabularr follow it.' . ($preview->server === 'Plex' ? ' ' . LearnMore::html(HelpSubject::EpisodeOrderNotOffered->topic(), $helpTopics ?? null, 'Why does Plex not offer this order?') : ''), CalloutTone::Warning, Icon::StatusWarning, small: true) ?>
    <?php endif; ?>
    <?php if ($show !== null): ?>
        <?php // The strip shares the list's columns, so each setting stands over the column it changes: Order Now over the column of what the server shows now, and New Order over what it will show.?>
        <div class="so-plan">
            <div class="so-plan__cell so-plan__series">
                <span class="so-plan__label">In <?= ViewEscape::escape($preview->server) ?></span>
                <span class="so-plan__value"<?= ValueTitle::attribute(implode(', ', $preview->libraries())) ?>><?= ViewEscape::escape(implode(', ', $preview->libraries())) ?></span>
                <span class="so-plan__help"><?= ViewEscape::escape(CountFormatter::withNoun($show->episodes, 'episode', 'episodes')) ?></span>
            </div>
            <div class="so-plan__cell so-plan__now">
                <span class="so-plan__label">Order Now</span>
                <span class="so-plan__value"<?= ValueTitle::attribute($show->orderText($show->orderId)) ?>><?= ViewEscape::escape($show->orderNameFirst($show->orderId)) ?></span>
                <?php if ($show->stoppedOffering()): ?><span class="so-plan__help"><?= ViewEscape::escape(OrderPreview::STOPPED) ?></span><?php endif; ?>
            </div>
            <div class="so-plan__cell so-plan__new">
                <?php if ($mode === SetEpisodeOrderController::SET): ?>
                    <label class="so-plan__label" for="set-episode-order-new-<?= (int) $preview->titleId ?>">New Order</label>
                    <select class="control control--sm so-new" id="set-episode-order-new-<?= (int) $preview->titleId ?>" data-action-change="set-episode-order.series-wish">
                        <?php if ($preview->orderId === null): ?><option value="" selected>Choose…</option><?php endif; ?>
                        <?php foreach ($preview->choices() as $choice): ?>
                            <option value="<?= ViewEscape::escape($choice['value']) ?>"<?= $choice['selected'] ? ' selected' : '' ?>><?= ViewEscape::escape($choice['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php else: ?>
                    <span class="so-plan__label"><?= $mode === SetEpisodeOrderController::UNDO ? 'Order After' : 'New Order' ?></span>
                    <span class="so-plan__value"><?= ViewEscape::escape($preview->orderId === null ? '' : $show->orderNameFirst($preview->orderId)) ?></span>
                <?php endif; ?>
            </div>
        </div>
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
    <?php elseif ($preview->readAt !== null): ?>
        <div class="so-read-line">
            <?php $compact = false; require __DIR__ . '/read.php'; ?>
            <?php if ($show !== null && $mode === SetEpisodeOrderController::SET): ?>
                <button type="button" class="btn btn--sm" data-action="set-episode-order.new-orders" data-tooltip="Fetches the series' orders from TMDB and TVDB again and asks <?= ViewEscape::escape($preview->server) ?> to refresh the series."><?= Icon::EpisodeOrder->html() ?> Look for New Orders</button>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

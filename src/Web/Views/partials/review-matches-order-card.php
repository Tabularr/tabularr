<?php

declare(strict_types=1);

use App\Core\Utils\DateFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\TitleYear;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderPanelAction;
use App\Web\Presenters\EpisodeOrderReach;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\Logo;
use App\Web\Presenters\MatchesArea;
use App\Web\Presenters\MatchesViewName;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\OrderNamedText;
use App\Web\Presenters\OrderPrediction;
use App\Web\Presenters\RowMenu;
use App\Web\Presenters\SiteIdLink;
use App\Web\Presenters\Spinner;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;

/**
 * One series of Metadata Matches' Episode Matching area. Under its title an info callout says only
 * what the season table cannot show: that TVDB lists the series in a random order while files wait,
 * what keeps the closest order from fitting, each kind of file counted apart, why an order could not
 * be fetched, that the newest episode does not fit, and each media server whose order has no row in
 * the table and shows a file as the wrong episode. A card with none of these has no callout, because
 * each media server says what it shows in its own column of the table. A card opens closed, with no
 * row of its season table washed. A click on an order's name opens the card on that order: its row
 * is washed in the accent highlight, and under a heading that names it stands one panel for each
 * place the order has to reach, Tabularr, each media server, .plexmatch Files, the files on disk,
 * and the provider, each saying only Done, a button, Not needed, or Not possible with its reason.
 * A click on the washed name, or on another, closes the card or moves it. A click changes only that
 * order's row and the panels below the table, so everything above the table, the label, the title
 * and its line, the callout, the warning with its Rename in Sonarr, and Compare Episodes, is drawn
 * the same whichever order the card is open on, and Compare Episodes opens on no order.
 *
 * Nothing remembers the order a card is open on but the card itself: the article carries it in
 * `hx-vals` as `card_order`, which every request sent from inside the card inherits, so Set in
 * Tabularr, its Undo, Fetch Other Orders, Hide for This Series, and the redraw when a task
 * ends draw the card again in its own place, open on the same order. The card is a live region
 * (`data-live-morph`) with an id of its own, so each answer patches it in place, and the element
 * that held the focus, the open panels, and the page's scroll stay. A load of the list opens every
 * card closed again, and only such a load moves a card to the view it now belongs to. Until then a
 * card in the view of another group says where its series now belongs, from the group of its view,
 * which `hx-vals` carries as `view_group`. Hide and Unhide draw the card again the same way. On
 * Media Server: No Match the view's group is `server-switch` or `server-needs`, the line over the
 * title names that half, Wrong Order or No Perfect Match, and Hide hides the files the media servers
 * show wrong, which Hidden then lists, after which the page draws itself again. Such a card drawn
 * again says where its series now belongs from the half that lists it now, which the controller
 * reads into `$serverNow`, or that no half lists it any more, while the line over its title and its
 * Hide stay those of the half it stands in until the page is loaded again.
 *
 * What Set in Tabularr or its Undo did is a toast beside the button that now stands in the
 * Tabularr panel, which `app/review-matches-seasons` shows and gives the focus to once the card is
 * in the page. Every button that changes the series marks the card busy while it runs, which
 * disables the button, shows its spinner, and dims the card's other buttons until the answer
 * arrives.
 *
 * Orange marks only a media server that shows files as the wrong episode, and teal everything
 * else that needs a look, as the badges and the marks of the season table do. Such a server's cell
 * in the season table, and its line in the callout where the table has no cell for it, are each a
 * button that opens the dialog of the files the server shows wrong over the page, which changes
 * nothing, so closing it leaves the card, the list, and its scroll as they were.
 *
 * @var EpisodeOrderReviewRow $row
 * @var array{notice: string, failed: bool, undo: array<string, string>|null, at?: string, usedService?: string, used?: string}|null $done What an action did, where the person pressed it, and the order Set in Tabularr chose, or null.
 * @var string|null $cardOrder The order the card is open on, as `service|value`, or null or '' for a closed card.
 * @var string|null $viewGroup The group of the view the card stands in, which `hx-vals` carries as `view_group`, or null or '' outside a view.
 * @var bool|null $inList Whether the list draws the card, which says no move, because the stored grouping it is drawn from places the series.
 * @var string|null $serverNow The half of Media Server: No Match that lists the series now, `switch` or `needs`, '' when neither half lists it, or null when it was not read or could not be read.
 * @var EpisodeOrderReach $panel One panel, as the loop below draws each.
 */

$done ??= null;
$viewGroup = isset($viewGroup) && is_string($viewGroup) ? $viewGroup : '';
// A card drawn again after the page loaded, whose series now belongs in another stored group, stays in its place until the page is loaded again, and says so.
$viewedGroup = EpisodeOrderGroup::tryFrom($viewGroup);
// On Media Server: No Match the line over the title names the half of the page, and Hide hides the files the media servers show wrong.
$serverHalf = str_starts_with($viewGroup, 'server-') ? EpisodeOrderGroup::tryFrom(substr($viewGroup, strlen('server-'))) : null;
$movedTo = !($inList ?? false) && $viewedGroup !== null && $viewedGroup->isStored() && $viewedGroup !== $row->group ? MatchesViewName::group($row->group) : '';
// A card of Media Server: No Match drawn again names the half that lists its series now, or says that neither half lists it any more.
$serverNow = isset($serverNow) && is_string($serverNow) && !($inList ?? false) && $serverHalf !== null ? $serverNow : $serverHalf?->value;
$serverMovedTo = EpisodeOrderGroup::tryFrom($serverNow ?? '');
$movedLine = match (true) {
    $movedTo !== '' => 'This series now belongs in ' . $movedTo . ', and it moves there when the page is loaded again.',
    $serverHalf === null || $serverNow === $serverHalf->value => '',
    $serverMovedTo !== null && $serverMovedTo->offersWays() => 'This series now belongs in ' . MatchesViewName::half(MatchesArea::Servers, $serverMovedTo) . ', and it moves there when the page is loaded again.',
    default => 'This series is no longer listed in ' . MatchesViewName::noMatch(MatchesArea::Servers) . ', and it leaves the page when the page is loaded again.',
};
$group = $row->group;
// A media server's line in the callout that says it shows files as the wrong episode opens the dialog of the files that server shows wrong, which changes nothing.
$wrongTip = static fn(string $type): string => sprintf('Shows the files %s shows wrong, and what puts them right.', $type !== '' ? $type : 'the media server');
$noCountTip = static fn(string $type): string => sprintf('Shows what %s shows of this series.', $type !== '' ? $type : 'the media server');
// A server still applying a new order, or not read since files were renamed, says so with no count, in plain text, and opens the same dialog, which says the same.
$wrongButton = static fn(string $text, string $connection, string $type, bool $noCount = false): string => $connection === ''
    ? ViewEscape::escape($text)
    : '<button type="button" class="btn btn--link btn--inline" hx-get="' . ViewEscape::escape('/partials/title/' . (int) $row->titleId . '/server-shows-wrong?' . http_build_query(['connection' => $connection], '', '&', PHP_QUERY_RFC3986)) . '" hx-target="#task-log-modal-anchor" hx-swap="innerHTML"'
        . ' data-tooltip="' . ViewEscape::escape($noCount ? $noCountTip($type) : $wrongTip($type)) . '">' . ($noCount ? ViewEscape::escape($text) : '<span class="pm-reach__wrong">' . ViewEscape::escape($text) . '</span>') . '</button>';
$cardDates = isset($dateFormatter) && $dateFormatter instanceof DateFormatter ? $dateFormatter : new DateFormatter();
$card = $row->lineOf(isset($cardOrder) && is_string($cardOrder) ? $cardOrder : '');
$cardLine = $card === null ? null : $row->lines[$card];
$cardKey = $card === null ? '' : $row->cardOrderOf($card);
$panels = $card === null ? [] : $row->reaches($card, $cardDates);
// What the season table cannot show: why no order fits, why an order could not be fetched, the newest episode, and each media server the table has no cell for, whose sentence opens the dialog of the files that server shows wrong.
$reason = OrderNamedText::joined($row->reason(), $row->noteText());
$wrongOnServers = $row->wrongOnServers();
$nextEpisode = $row->nextEpisodeWarning($cardDates);
// A button that changes the series: htmx disables it and marks the card busy until the answer arrives.
$busy = ' hx-disabled-elt="this" hx-indicator="closest [data-match-target]"';
$spinner = Icon::BusySpinner->html('fa-spin pm-busy');
// What Set in Tabularr or its Undo did is a toast beside the button that stands in the Tabularr panel.
$undoVals = ($done['undo'] ?? null) === null ? '' : (Json::encodeValue($done['undo']) ?? '{}');
$doneAttrs = $done === null ? '' : ' data-done-notice="' . ViewEscape::escape($done['notice']) . '" data-done-tone="' . ($done['failed'] ? 'error' : 'success') . '" data-on-mount="review-matches.done-toast"';
$inTabularr = $done !== null && ($done['at'] ?? '') === 'panel' && array_any($panels, static fn(EpisodeOrderReach $one): bool => $one->place === EpisodeOrderReach::TABULARR);
$seriesRuns = $row->runs;
$cardOrders = array_map(static fn(int $index): string => $row->cardOrderOf($index), array_keys($row->lines));
?>
<article id="episode-card-<?= (int) $row->titleId ?>" class="card card--sm pm-row pm-row--episodes" data-live-morph data-match-target data-match-title="<?= (int) $row->titleId ?>" data-episode-card hx-vals="<?= ViewEscape::escape(Json::encodeValue(['card_order' => $cardKey, 'view_group' => $viewGroup]) ?? '{}') ?>">
    <header class="pm-row-head"<?= RowMenu::row('review-title', TitleYear::name($row->title, $row->year)) ?><?= RowMenu::paths([['path' => $row->folder, 'folder' => true]]) ?>>
        <span class="media-panel-poster<?= $row->poster === '' ? ' media-panel-poster--empty' : '' ?> pm-poster">
            <?php if ($row->poster !== ''): ?>
                <img src="<?= ViewEscape::escape($row->poster) ?>" alt="" loading="lazy" width="60" height="90" data-action-error="detail-panel.poster-fallback">
            <?php else: ?>
                <?= Icon::Title->html() ?>
            <?php endif; ?>
        </span>
        <div class="pm-row-id">
            <p class="pm-label<?= $serverHalf !== null || $group->offersWays() ? ' pm-label--needs' : '' ?>"><?= ViewEscape::escape($serverHalf?->label() ?? $row->label()) ?></p>
            <h2 class="pm-row-title"><?= ViewEscape::escape(TitleYear::name($row->title, $row->year)) ?></h2>
            <p class="pm-row-folder"><span data-tooltip="The title's folder"><?= ViewEscape::name($row->folder) ?></span></p>
            <p class="pm-row-facts">
                <?php foreach ($row->factTexts(withFit: false) as $fact): ?>
                    <span><?= $fact->namedHtml() ?></span>
                <?php endforeach; ?>
                <?php if ($row->tmdbId !== ''): ?><span><?= SiteIdLink::withCopy('TMDB', $row->tmdbId, $row->tmdbUrl) ?></span><?php endif; ?>
                <?php if ($row->tvdbId !== ''): ?><span><?= SiteIdLink::withCopy('TVDB', $row->tvdbId, $row->tvdbUrl) ?></span><?php endif; ?>
            </p>
        </div>
        <div class="pm-row-actions">
            <?php if ($row->lines !== []): ?>
                <?php // Compare Episodes opens blank and waits for the person to choose an order, so it names none, whichever order the card is open on.?>
                <button type="button" class="btn btn--sm" data-row-action="compare" hx-get="/partials/title/<?= (int) $row->titleId ?>/episode-compare"
                        hx-target="#task-log-modal-anchor" hx-swap="innerHTML" data-tooltip="Shows each file of this series with the episode Tabularr matched it to, in the order you choose"><?= Icon::CompareVersions->html() ?> Compare Episodes</button>
            <?php endif; ?>
            <?php if ($row->toChoose !== []): ?>
                <?php // Choose Episodes opens on the files Sonarr does not manage that wait for a person, and like Compare Episodes on no order, whichever order the card is open on.?>
                <button type="button" class="btn btn--sm" data-row-action="choose" hx-get="/partials/title/<?= (int) $row->titleId ?>/choose-episodes?<?= ViewEscape::escape(http_build_query(['entries' => implode(',', $row->toChoose)], '', '&', PHP_QUERY_RFC3986)) ?>"
                        hx-target="#task-log-modal-anchor" hx-swap="innerHTML" data-tooltip="Opens the files Sonarr does not manage whose episode Tabularr is not sure of">Choose Episodes…</button>
            <?php endif; ?>
            <?php if ($row->canFetchOrders): ?>
                <button type="button" class="btn btn--sm btn--holds-press" data-row-action="fetch-orders" hx-post="/ui/title/<?= (int) $row->titleId ?>/episode-orders/fetch"
                        hx-target="closest [data-match-target]" hx-swap="outerHTML"<?= $busy ?> data-tooltip="Asks TMDB and TVDB for every other episode order of this series and counts your files in each"><?= $spinner ?> Fetch Other Orders</button>
            <?php endif; ?>
            <?php if ($serverHalf !== null): ?>
                <button type="button" class="btn btn--sm" data-row-action="hide" data-row-icon="hide-hidden" hx-post="/ui/title/<?= (int) $row->titleId ?>/wrong-episodes/hide" hx-vals='{"from":"review"}'
                        hx-target="closest [data-match-target]" hx-swap="outerHTML" data-tooltip="Hides the wrong files from Media Server Matching and notifications while the server shows them so">Hide</button>
            <?php elseif ($group !== EpisodeOrderGroup::Fits): ?>
                <button type="button" class="btn btn--sm" data-row-action="hide" data-row-icon="<?= $group === EpisodeOrderGroup::Hidden ? 'preview' : 'hide-hidden' ?>" hx-post="/ui/title/<?= (int) $row->titleId ?>/episode-orders/<?= $group === EpisodeOrderGroup::Hidden ? 'unhide' : 'hide' ?>" hx-vals='{"from":"review"}'
                        hx-target="closest [data-match-target]" hx-swap="outerHTML"><?= $group === EpisodeOrderGroup::Hidden ? 'Unhide' : 'Hide' ?></button>
            <?php endif; ?>
        </div>
    </header>
    <?php if ((string) $reason !== '' || $wrongOnServers !== []): ?>
        <?= Callout::open(CalloutTone::Info, Icon::StatusInfo, small: true, attributes: ['data-card-reason' => true]) ?>
            <span><?= $reason->namedHtml() ?><?php foreach ($wrongOnServers as $serverWrong): ?><?= (string) $reason !== '' || $serverWrong !== $wrongOnServers[0] ? ' ' : '' ?><span data-card-wrong<?= ($serverWrong['renamed'] ?? false) ? ' data-reads-waiting' : '' ?>><?= $wrongButton($serverWrong['text'], $serverWrong['connection'], $serverWrong['type'], $serverWrong['noCount'] ?? false) ?></span>.<?php endforeach; ?></span>
        <?= Callout::close() ?>
    <?php endif; ?>
    <?php if ($movedLine !== ''): ?>
        <?= InlineStatus::html($movedLine, StatusTone::Neutral, small: true, attributes: ['data-card-moved' => true]) ?>
    <?php endif; ?>
    <?php if ($done !== null && !$inTabularr): ?>
        <?php // Where the pressed button has no place on the card drawn again, the toast stands in the corner, with the Undo here.?>
        <div class="pm-done">
            <?php if ($undoVals !== ''): ?>
                <button type="button" class="btn btn--sm btn--holds-press" data-row-action="undo-use" hx-post="/ui/title/<?= (int) $row->titleId ?>/episode-orders/undo-use" hx-vals="<?= ViewEscape::escape($undoVals) ?>"
                        hx-target="closest [data-match-target]" hx-swap="outerHTML"<?= $busy ?><?= $doneAttrs ?>><?= $spinner ?> Undo</button>
            <?php else: ?>
                <span hidden<?= $doneAttrs ?>></span>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php $namedOtherwise = $row->namedOtherwiseWarning(); ?>
    <?php if ($namedOtherwise !== ''): ?>
        <?php // Files named for other episodes than Sonarr's are put right in Sonarr first, so Rename in Sonarr stands beside the warning, names no order, and says beside it that its task is queued.?>
        <div class="pm-named-otherwise" data-named-otherwise>
            <?= InlineStatus::html($namedOtherwise, StatusTone::Warning, small: true, attributes: ['data-tooltip' => $row->namedOtherwiseReason()]) ?>
            <button type="button" class="btn btn--sm" data-row-action="rename-in-manager" hx-get="/partials/title/<?= (int) $row->titleId ?>/rename-in-sonarr"
                    hx-target="#task-log-modal-anchor" hx-swap="innerHTML" data-tooltip="Shows the file names Sonarr would give the files named for other episodes">Rename in Sonarr…</button>
            <?php // When the old names are right, as after TVDB reordered a season, the files move to the episodes their names give instead, which this dialog does in one step.?>
            <button type="button" class="btn btn--sm" data-row-action="reorder-files" hx-get="/partials/title/<?= (int) $row->titleId ?>/reorder-files"
                    hx-target="#task-log-modal-anchor" hx-swap="innerHTML" data-tooltip="Moves each file in Sonarr to the episode you set it to and renames it">Reorder Files…</button>
        </div>
    <?php endif; ?>
    <?php $namedInTabularr = $row->namedInTabularrNotice(); ?>
    <?php if ($namedInTabularr !== ''): ?>
        <?php // A series no media manager manages is renamed by Tabularr, so Reorder Files stands beside the notice of the files named for other episodes, and only while it shows.?>
        <div class="pm-named-otherwise" data-named-in-tabularr>
            <?= InlineStatus::html($namedInTabularr, StatusTone::Warning, small: true, attributes: ['data-tooltip' => $row->namedInTabularrReason()]) ?>
            <button type="button" class="btn btn--sm" data-row-action="reorder-files" hx-get="/partials/title/<?= (int) $row->titleId ?>/reorder-files"
                    hx-target="#task-log-modal-anchor" hx-swap="innerHTML" data-tooltip="Renames each file to the episode you set it to">Reorder Files…</button>
        </div>
    <?php endif; ?>
    <?php // Each run that renames files of the series or writes its .plexmatch, from the run's own record, so a redraw, a reload, and a second open page keep the line until the run ends.?>
    <div class="pm-reach__status" data-card-runs><?php require __DIR__ . '/series-runs.php'; ?></div>
    <?php
    $seasonTable = $row->seasonTable();
    $seasonTitleId = $row->titleId;
    $seasonPicks = true;
    $seasonCardLine = $card;
    $seasonCardOrders = $cardOrders;
    require __DIR__ . '/review-matches-seasons.php';
    ?>
    <?php if ($nextEpisode !== ''): ?>
        <div class="pm-next-episode">
            <?= InlineStatus::html($nextEpisode, StatusTone::Warning, small: true) ?>
            <button type="button" class="btn btn--sm btn--holds-press" data-row-action="hide-next-episode" hx-post="/ui/title/<?= (int) $row->titleId ?>/next-episode/hide"
                    hx-target="closest [data-match-target]" hx-swap="outerHTML"<?= $busy ?>><?= $spinner ?> Hide for This Series</button>
        </div>
    <?php endif; ?>
    <?php if ($row->withoutEpisodeNumber !== []): ?>
        <?php // A file a scan could place on no episode, because its name holds no episode number, waits for a person to rename it.?>
        <h3 class="pm-section-head">Files Without an Episode Number</h3>
        <ul class="pm-unnumbered" data-files-without-episode-number>
            <?php foreach ($row->filesWithoutEpisodeNumber() as $unnumbered): ?>
                <li class="pm-unnumbered__file">
                    <span class="pm-unnumbered__mark"><?= Icon::EpisodeFilesOnDisk->html() ?></span>
                    <div>
                        <p class="pm-unnumbered__name"><span data-tooltip="<?= ViewEscape::escape($unnumbered['path']) ?>"><?= ViewEscape::name($unnumbered['shown']) ?></span></p>
                        <p class="pm-unnumbered__why"><?= OptionName::marked(EpisodeOrderReviewRow::withoutEpisodeNumberSentence()) ?></p>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if ($cardLine !== null): ?>
        <h3 class="pm-section-head">What <?= ViewEscape::name($cardLine->name()) ?> Would Do</h3>
        <ul class="pm-reach" data-card-panels>
            <?php foreach ($panels as $panel): ?>
                <li class="pm-reach__panel is-<?= ViewEscape::escape($panel->state) ?>" data-reach="<?= ViewEscape::escape($panel->place) ?>">
                    <div class="pm-reach__head">
                        <p class="pm-reach__place">
                            <span class="pm-reach__icon"><?= match ($panel->place) {
                                EpisodeOrderReach::TABULARR => '<span class="pm-users__logo pm-users__logo--tabularr"><span class="logo" aria-hidden="true"></span></span>',
                                EpisodeOrderReach::SERVER, EpisodeOrderReach::MANAGER => Logo::html($panel->logo),
                                EpisodeOrderReach::PLEXMATCH => Icon::EpisodePlexmatchFiles->html(),
                                EpisodeOrderReach::FILES => Icon::EpisodeFilesOnDisk->html(),
                                default => Logo::html($panel->name === 'TVDB' ? 'tvdb' : 'tmdb'),
                            } ?></span>
                            <span class="pm-reach__name"><?= ViewEscape::name($panel->name) ?></span>
                        </p>
                        <div class="pm-reach__state">
                            <?php if ($panel->state === EpisodeOrderReach::DONE): ?>
                                <?= Badge::html('Done', BadgeTone::Success, icon: Icon::StatusCompleted) ?>
                            <?php elseif ($panel->state === EpisodeOrderReach::IN_USE): ?>
                                <?php // The order is set on the server, which does not show every file right or is still applying it, so the chip says Set with no count, and only Done has the check.?>
                                <?= Badge::html($panel->stateWords(), BadgeTone::Info, icon: Icon::EpisodeOrder) ?>
                            <?php elseif ($panel->state === EpisodeOrderReach::WORKING): ?>
                                <?= Badge::open(BadgeTone::Neutral, attributes: ['data-order-waiting' => true]) . Spinner::html() . 'Working' . Badge::close() ?>
                            <?php elseif ($panel->state !== EpisodeOrderReach::ACTION): ?>
                                <?php if ($panel->action !== EpisodeOrderPanelAction::FetchOrders): ?>
                                    <?= Badge::html($panel->stateWords(), match ($panel->state) { EpisodeOrderReach::NOT_NEEDED, EpisodeOrderReach::NOT_YET, EpisodeOrderReach::NOT_KNOWN, EpisodeOrderReach::NOT_READ => BadgeTone::Neutral, default => BadgeTone::Info }) ?>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php $tabularrPanel = $panel->place === EpisodeOrderReach::TABULARR; ?>
                            <?php if ($tabularrPanel && $inTabularr && $undoVals !== ''): ?>
                                <button type="button" class="btn btn--sm btn--holds-press" data-row-action="undo-use" hx-post="/ui/title/<?= (int) $row->titleId ?>/episode-orders/undo-use" hx-vals="<?= ViewEscape::escape($undoVals) ?>"
                                        hx-target="closest [data-match-target]" hx-swap="outerHTML"<?= $busy ?><?= $doneAttrs ?>><?= $spinner ?> Undo</button>
                            <?php elseif ($panel->action === EpisodeOrderPanelAction::UseOrder): ?>
                                <button type="button" class="btn btn--sm btn--holds-press btn--primary" data-row-action="use-order" hx-post="/ui/title/<?= (int) $row->titleId ?>/episode-orders/use" hx-vals="<?= ViewEscape::escape(Json::encodeValue(['from' => 'review', 'at' => 'panel', 'service' => $cardLine->service, 'order' => $cardLine->value]) ?? '{}') ?>"
                                        hx-target="closest [data-match-target]" hx-swap="outerHTML"<?= $busy ?><?= $inTabularr ? $doneAttrs : '' ?> data-tooltip="<?= ViewEscape::escape('Numbers ' . $cardLine->provider . '\'s episodes of this series by this order in Tabularr') ?>"><?= $spinner ?> Set in Tabularr</button>
                            <?php elseif ($tabularrPanel && $inTabularr): ?>
                                <span hidden<?= $doneAttrs ?>></span>
                            <?php endif; ?>
                            <?php if ($panel->action === EpisodeOrderPanelAction::SetInPlex): ?>
                                <button type="button" class="btn btn--sm btn--primary" data-row-action="set-in-plex" data-action="set-episode-order.open-dialog" data-set-order-mode="set" data-set-order-titles="<?= (int) $row->titleId ?>" data-set-order-wish="<?= ViewEscape::escape($panel->wish) ?>"<?= $panel->connection !== '' ? ' data-set-order-connection="' . ViewEscape::escape($panel->connection) . '"' : '' ?>><?= ViewEscape::escape($panel->setLabel()) ?></button>
                            <?php elseif ($panel->action === EpisodeOrderPanelAction::WritePlexmatch && $panel->off !== ''): ?>
                                <?php // A run found no line, so the button is off and says why. It is `aria-disabled` rather than `disabled`, so the keyboard still reaches it and a screen reader reads the reason.?>
                                <button type="button" class="btn btn--sm" aria-disabled="true" data-tooltip="<?= ViewEscape::escape($panel->off) ?>">Write .plexmatch Files</button>
                            <?php elseif ($panel->action === EpisodeOrderPanelAction::WritePlexmatch): ?>
                                <button type="button" class="btn btn--sm btn--holds-press" hx-post="/ui/title/<?= (int) $row->titleId ?>/episode-panels/<?= ViewEscape::escape($panel->action->value) ?>"
                                        hx-target="next .pm-reach__status" hx-swap="innerHTML"<?= $busy ?> data-tooltip="Starts Write .plexmatch Files on this series"><?= $spinner ?> Write .plexmatch Files</button>
                            <?php elseif ($panel->action === EpisodeOrderPanelAction::Rename && $panel->off !== ''): ?>
                                <?php // Sonarr manages the series, so the rename is off and says when it turns on. It is `aria-disabled` rather than `disabled`, so the keyboard still reaches it and a screen reader reads the reason.?>
                                <button type="button" class="btn btn--sm" aria-disabled="true" data-tooltip="<?= ViewEscape::escape($panel->off) ?>">Rename Files to Episode Order…</button>
                            <?php elseif ($panel->action === EpisodeOrderPanelAction::Rename): ?>
                                <button type="button" class="btn btn--sm btn--holds-press" hx-post="/ui/title/<?= (int) $row->titleId ?>/episode-panels/<?= ViewEscape::escape($panel->action->value) ?>"
                                        hx-target="next .pm-reach__status" hx-swap="innerHTML"<?= $busy ?>
                                        hx-confirm="<?= ViewEscape::escape('Rename Files to Episode Order renames the files of ' . TitleYear::name($row->title, $row->year) . ' to the episode numbers of the order Tabularr uses for it, and saves their watch history first.') ?>"
                                        data-confirm-title="Rename Files to Episode Order" data-confirm-ok="Rename" data-confirm-variant="warning"
                                        data-confirm-detail="Undo in the task's history gives the files their old names back." data-tooltip="Starts Rename Files to Episode Order on this series"><?= $spinner ?> Rename Files to Episode Order…</button>
                            <?php elseif ($panel->action === EpisodeOrderPanelAction::FetchOrders): ?>
                                <button type="button" class="btn btn--sm btn--holds-press" data-row-action="fetch-orders" hx-post="/ui/title/<?= (int) $row->titleId ?>/episode-orders/fetch"
                                        hx-target="closest [data-match-target]" hx-swap="outerHTML"<?= $busy ?> data-tooltip="Asks TMDB and TVDB for every other episode order of this series and counts your files in each"><?= $spinner ?> Fetch Other Orders</button>
                            <?php elseif ($panel->action === EpisodeOrderPanelAction::RefreshInPlex): ?>
                                <button type="button" class="btn btn--sm btn--holds-press" data-row-action="refresh-in-plex" hx-post="/ui/title/<?= (int) $row->titleId ?>/set-episode-order/refresh" hx-vals="<?= ViewEscape::jsonAttribute(['connection' => $panel->connection, 'from' => 'card']) ?>"
                                        hx-target="next .pm-reach__status" hx-swap="innerHTML"<?= $busy ?> data-tooltip="<?= ViewEscape::escape('Asks ' . $panel->name . ' to read the episodes and orders of this series again') ?>"><?= $spinner ?> Refresh in Plex</button>
                            <?php elseif ($panel->action === EpisodeOrderPanelAction::OpenInManager): ?>
                                <?php // Only Sonarr manages a series, so its button names it, and Rename in Sonarr stands beside the warning above the table, which a panel never repeats.?>
                                <a class="btn btn--sm" href="<?= ViewEscape::escape($panel->url) ?>" target="_blank" rel="noreferrer noopener" data-tooltip="Opens this series in Sonarr"><?= Icon::OpenOnSite->html() ?> Open in Sonarr</a>
                            <?php elseif ($panel->action === EpisodeOrderPanelAction::CorrectOnSite): ?>
                                <a class="btn btn--sm" href="<?= ViewEscape::escape($panel->url) ?>" target="_blank" rel="noreferrer noopener" data-tooltip="<?= ViewEscape::escape($panel->linkLabel) ?>"><?= Icon::OpenOnSite->html() ?> <?php if ($panel->name === 'TVDB'): ?>Open on TVDB<?php else: ?>Open on TMDB<?php endif; ?></a>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php if (in_array($panel->action, [EpisodeOrderPanelAction::WritePlexmatch, EpisodeOrderPanelAction::Rename, EpisodeOrderPanelAction::RefreshInPlex], true) && $panel->off === ''): ?><span class="pm-reach__status" data-reach-status></span><?php endif; ?>
                    <?php if ($panel->warn !== ''): ?><p class="pm-reach__warn"><?= Icon::StatusWarning->html() ?> <?= ViewEscape::escape($panel->warn) ?></p><?php endif; ?>
                    <?php if ($panel->predicts): ?>
                        <?php // A card asks a server nothing, so the count comes from the read the Set dialog kept, until it arrives the panel says no read is kept, and each read of the dialog asks again.?>
                        <p class="pm-reach__why" hx-get="<?= ViewEscape::escape(OrderPrediction::url($row->titleId, $panel->connection, $panel->wish, $panel->name)) ?>" hx-trigger="<?= ViewEscape::escape('load, ' . OrderPrediction::readEvent($row->titleId, $panel->connection) . ' from:body') ?>" hx-target="this" hx-swap="outerHTML" data-live-morph><?= ViewEscape::escape(OrderPrediction::notKept($panel->name)) ?></p>
                    <?php elseif ($panel->why !== ''): ?>
                        <p class="pm-reach__why"><?= ViewEscape::escape($panel->why) ?></p>
                    <?php endif; ?>
                    <?php if ($panel->instruction !== ''): ?><p class="pm-reach__why"><?= ViewEscape::escape($panel->instruction) ?></p><?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</article>

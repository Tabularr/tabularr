<?php

declare(strict_types=1);

use App\Core\Utils\DateFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\TitleYear;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\EpisodeOrderWay;
use App\Web\Presenters\EpisodeOrderWayAction;
use App\Web\Presenters\EpisodeOrderWayState;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\LineParts;
use App\Web\Presenters\MatchesViewName;
use App\Web\Presenters\ReviewMatchesQuery;
use App\Web\Presenters\RowMenu;
use App\Web\Presenters\SiteIdLink;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;

/**
 * One series of Metadata Matches' Episode Matching area: its season table, the ways out in the
 * order to try them, and what each media server shows of it. The list draws one per series, and
 * Set in Tabularr and its Undo draw it again in place, so Set in Plex stays one click away after
 * Set in Tabularr. The Undo stands where the pressed Set in Tabularr button stood, the button of the
 * ways out or the item of the order's menu, and after the Undo the Set in Tabularr button is back.
 * Where the card drawn again lists no way out, because the series now shows right, it keeps the row
 * of the way that was pressed, saying it is done, with the Undo in its button's place. What either
 * did is a toast beside the button that now stands in that place, which `app/review-matches-seasons`
 * shows and gives the focus to once the card is in the page.
 *
 * Every button that changes the series marks the card busy while it runs, which disables the
 * button, shows its spinner, and dims the card's other buttons until the answer arrives.
 *
 * Orange marks only a media server that shows files as the wrong episode, and teal everything
 * else that needs a look, as the badges, the marks of the season table, and the best way do.
 *
 * Fetch Other TMDB Orders stands beside Compare Episodes while TMDB's other orders of the series
 * were never fetched or one failed, and the warning of a next episode a media server will not
 * match by its number stands under the season table with Hide for This Series. Each draws the card
 * again with what it did, because the series' Order tab only shows its orders.
 *
 * @var EpisodeOrderReviewRow $row
 * @var array{notice: string, failed: bool, undo: array<string, string>|null, at?: string, usedService?: string, used?: string}|null $done What Use or its Undo did, where the person pressed it, `way` or `menu`, and the order Use chose, or null.
 * @var EpisodeOrderWay $way One way out, as the loops below draw each.
 * @var string $wayIconHtml the icon of one way out, which Icon::html() draws from the enum's own constants
 */

$done ??= null;
$group = $row->group;
// The files a media server shows wrong are listed under Order Pending while their series waits under Episode Matching.
$wrongView = in_array($group, EpisodeOrderGroup::waiting(), true) ? ReviewMatchesQuery::WRONG_WAITING : ReviewMatchesQuery::WRONG;
$wrongName = MatchesViewName::qualified($wrongView);
$best = $row->best();
/** @var list<EpisodeOrderWay> $ways */
$ways = $row->ways();
$useVals = Json::encodeValue(['from' => 'review', 'at' => 'way', 'service' => $best->service ?? '', 'order' => $best->value ?? '']) ?? '{}';
$seasonTable = $row->seasonTable();
$serverNote = $row->serverNote();
$cardDates = isset($dateFormatter) && $dateFormatter instanceof DateFormatter ? $dateFormatter : new DateFormatter();
$switchReason = $row->switchReason($cardDates);
$nextEpisode = $row->nextEpisodeWarning($cardDates);
// A button that changes the series: htmx disables it and marks the card busy until the answer arrives.
$busy = ' hx-disabled-elt="this" hx-indicator="closest [data-match-target]"';
$spinner = Icon::BusySpinner->html('fa-spin pm-busy');
// What Use or its Undo did is a toast beside the button that stands where the pressed one did.
$doneAt = $done['at'] ?? '';
$undoVals = ($done['undo'] ?? null) === null ? '' : (Json::encodeValue($done['undo']) ?? '{}');
$doneAttrs = $done === null ? '' : ' data-done-notice="' . ViewEscape::escape($done['notice']) . '" data-done-tone="' . ($done['failed'] ? 'error' : 'success') . '" data-on-mount="review-matches.done-toast"';
$useWay = $ways[0] ?? null;
$wayUndo = $undoVals !== '' && $doneAt !== 'menu' && $useWay !== null;
$wayUse = $useWay !== null && $best !== null && in_array(EpisodeOrderWayAction::UseOrder, $useWay->actions, true);
$seasonDoneIndex = $doneAt !== 'menu' ? null : array_find_key($seasonTable['rows'], static fn(array $line): bool => $line['service'] !== '' && $line['service'] === ($done['usedService'] ?? '') && $line['value'] === ($done['used'] ?? ''));
$placed = $seasonDoneIndex !== null || ($doneAt !== 'menu' && ($wayUndo || $wayUse));
// Set in Tabularr pressed in the ways out of a series whose card now lists none keeps that way's row with its Undo.
/** @var EpisodeOrderLine|null $usedLine The order Set in Tabularr chose, for the way out that says it is done. */
$usedLine = $done === null ? null : array_find($row->lines, static fn(EpisodeOrderLine $line): bool => $line->service === ($done['usedService'] ?? '') && $line->value === ($done['used'] ?? ''));
$keptWay = !$placed && $doneAt !== 'menu' && $undoVals !== '' && $ways === [] && $usedLine !== null;
?>
<article class="card card--sm pm-row pm-row--episodes" data-match-target data-match-title="<?= (int) $row->titleId ?>">
    <header class="pm-row-head"<?= RowMenu::row('review-title', TitleYear::name($row->title, $row->year)) ?><?= RowMenu::paths([['path' => $row->folder, 'folder' => true]]) ?>>
        <span class="media-panel-poster pm-poster">
            <?php if ($row->poster !== ''): ?>
                <img src="<?= ViewEscape::escape($row->poster) ?>" alt="" loading="lazy" width="60" height="90" data-action-error="detail-panel.poster-fallback">
            <?php else: ?>
                <?= Icon::Title->html() ?>
            <?php endif; ?>
        </span>
        <div class="pm-row-id">
            <p class="pm-label<?= $group->offersWays() ? ' pm-label--needs' : '' ?>"><?= ViewEscape::escape($row->label()) ?></p>
            <h2 class="pm-row-title"><?= ViewEscape::escape(TitleYear::name($row->title, $row->year)) ?></h2>
            <p class="pm-row-folder"><span data-tooltip="The title's folder"><?= ViewEscape::name($row->folder) ?></span></p>
            <p class="pm-row-facts">
                <?php foreach ($row->factTexts() as $fact): ?>
                    <span><?= $fact->namedHtml() ?></span>
                <?php endforeach; ?>
                <?php if ($row->tmdbId !== ''): ?><span><?= SiteIdLink::withCopy('TMDB', $row->tmdbId, $row->tmdbUrl) ?></span><?php endif; ?>
                <?php if ($row->tvdbId !== ''): ?><span><?= SiteIdLink::withCopy('TVDB', $row->tvdbId, $row->tvdbUrl) ?></span><?php endif; ?>
            </p>
        </div>
        <div class="pm-row-actions">
            <?php if ($row->lines !== []): ?>
                <button type="button" class="btn btn--sm" data-row-action="compare" hx-get="/partials/title/<?= (int) $row->titleId ?>/episode-compare?service=<?= ViewEscape::escape(rawurlencode($best->service ?? '')) ?>&amp;order=<?= ViewEscape::escape(rawurlencode($best->value ?? '')) ?>"
                        hx-target="#task-log-modal-anchor" hx-swap="innerHTML"><?= Icon::CompareVersions->html() ?> Compare Episodes</button>
            <?php endif; ?>
            <?php if ($row->canFetchOrders): ?>
                <button type="button" class="btn btn--sm btn--holds-press" data-row-action="fetch-orders" hx-post="/ui/title/<?= (int) $row->titleId ?>/episode-orders/fetch"
                        hx-target="closest [data-match-target]" hx-swap="outerHTML"<?= $busy ?> data-tooltip="Asks TMDB for every other episode order of this series and counts your files in each"><?= $spinner ?> Fetch Other TMDB Orders</button>
            <?php endif; ?>
            <?php if ($ways === [] && $row->serverOrder !== '' && $group !== EpisodeOrderGroup::Fits): ?>
                <button type="button" class="btn btn--sm" data-row-action="set-in-plex" data-action="set-episode-order.open-dialog" data-set-order-mode="set" data-set-order-titles="<?= (int) $row->titleId ?>" data-set-order-wish="<?= $group === EpisodeOrderGroup::Ended ? 'pin' : '' ?>">Set in Plex…</button>
            <?php endif; ?>
            <?php if ($group !== EpisodeOrderGroup::Fits): ?>
                <button type="button" class="btn btn--sm" data-row-action="hide" data-row-icon="<?= $group === EpisodeOrderGroup::Hidden ? 'preview' : 'hide-hidden' ?>" hx-post="/ui/title/<?= (int) $row->titleId ?>/episode-orders/<?= $group === EpisodeOrderGroup::Hidden ? 'unhide' : 'hide' ?>" hx-vals='{"from":"review"}'
                        hx-target="closest [data-match-target]" hx-swap="outerHTML"><?= $group === EpisodeOrderGroup::Hidden ? 'Unhide' : 'Hide' ?></button>
            <?php endif; ?>
        </div>
    </header>
    <?php if ($done !== null && !$placed && !$keptWay): ?>
        <?php // Where the pressed button has no place on the card drawn again, the Undo, or the toast alone, stands here.?>
        <div class="pm-done">
            <?php if ($undoVals !== ''): ?>
                <button type="button" class="btn btn--sm btn--holds-press" data-row-action="undo-use" hx-post="/ui/title/<?= (int) $row->titleId ?>/episode-orders/undo-use" hx-vals="<?= ViewEscape::escape($undoVals) ?>"
                        hx-target="closest [data-match-target]" hx-swap="outerHTML"<?= $busy ?><?= $doneAttrs ?>><?= $spinner ?> Undo</button>
            <?php else: ?>
                <span hidden<?= $doneAttrs ?>></span>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php
    $seasonUsedSource = $row->orderSource;
    $seasonTitleId = $row->titleId;
    $seasonOrderMenus = true;
    $seasonDoneAttrs = $seasonDoneIndex === null ? '' : $doneAttrs;
    $seasonUndoVals = $seasonDoneIndex === null ? '' : $undoVals;
    require __DIR__ . '/review-matches-seasons.php';
    ?>
    <?php if ($row->orderDoubt() !== ''): ?>
        <?= InlineStatus::html($row->orderDoubt(), StatusTone::Neutral, small: true) ?>
    <?php endif; ?>
    <?php if ($row->note() !== ''): ?>
        <?= InlineStatus::markupHtml($row->noteText()->namedHtml(), StatusTone::Neutral, small: true) ?>
    <?php endif; ?>
    <?php if ($nextEpisode !== ''): ?>
        <div class="pm-next-episode">
            <?= InlineStatus::html($nextEpisode, StatusTone::Warning, small: true) ?>
            <button type="button" class="btn btn--sm btn--holds-press" data-row-action="hide-next-episode" hx-post="/ui/title/<?= (int) $row->titleId ?>/next-episode/hide"
                    hx-target="closest [data-match-target]" hx-swap="outerHTML"<?= $busy ?>><?= $spinner ?> Hide for This Series</button>
        </div>
    <?php endif; ?>
    <?php if ($row->withoutEpisodeNumber !== []): ?>
        <?php // A file a scan could place on no episode, because its name holds no episode number, waits for a person to rename it.?>
        <h3 class="pm-ways-head">Files Without an Episode Number</h3>
        <ul class="pm-ways" data-files-without-episode-number>
            <?php foreach ($row->filesWithoutEpisodeNumber() as $unnumbered): ?>
                <li class="pm-way is-best">
                    <span class="pm-way__mark"><?= Icon::EpisodeWayRename->html() ?></span>
                    <div>
                        <p class="pm-way__name"><span data-tooltip="<?= ViewEscape::escape($unnumbered['path']) ?>"><?= ViewEscape::name($unnumbered['shown']) ?></span></p>
                        <p class="pm-way__why"><?= ViewEscape::escape(EpisodeOrderReviewRow::withoutEpisodeNumberSentence()) ?></p>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php foreach ($ways === [] ? [] : [['Ways Out, in the Order to Try Them', array_slice($ways, 0, 1)], ['If That Is Not Enough', array_slice($ways, 1)]] as [$waysHead, $waysPart]): ?>
        <?php if ($waysPart !== []): ?>
            <h3 class="pm-ways-head"><?= ViewEscape::escape($waysHead) ?></h3>
            <ol class="pm-ways">
                <?php foreach ($waysPart as $way): ?>
                    <li class="pm-way<?= $way->state === EpisodeOrderWayState::Best ? ' is-best' : ($way->state === EpisodeOrderWayState::Out ? ' is-out' : '') ?>">
                        <?php $wayIconHtml = $way->icon->html(); ?>
                        <span class="pm-way__mark"><?= $wayIconHtml ?></span>
                        <div>
                            <p class="pm-way__name"><span class="parts"><?= LineParts::htmlOf([ViewEscape::name($way->name) . ($way->order === '' ? '' : ': <span class="pm-way__order">' . ViewEscape::name($way->order) . '</span>'), $way->state === EpisodeOrderWayState::Best ? Badge::html('Closest', BadgeTone::Accent, small: true, attributes: ['data-tooltip' => 'The TMDB order with the most files at the same episode number']) : ($way->mark !== '' ? Badge::html($way->mark, small: true) : '')]) ?></span></p>
                            <?php $why = $way->whyText(); ?><p class="pm-way__why"><?= $why->namedHtml() ?></p>
                        </div>
                        <?php $undoHere = $wayUndo && $way === $useWay; ?>
                        <?php if ($way->actions !== [] || $undoHere): ?>
                            <div class="pm-way__act">
                                <?php if ($undoHere): ?>
                                    <button type="button" class="btn btn--sm btn--holds-press" data-row-action="undo-use" hx-post="/ui/title/<?= (int) $row->titleId ?>/episode-orders/undo-use" hx-vals="<?= ViewEscape::escape($undoVals) ?>"
                                            hx-target="closest [data-match-target]" hx-swap="outerHTML"<?= $busy ?><?= $doneAttrs ?>><?= $spinner ?> Undo</button>
                                <?php endif; ?>
                                <?php foreach ($way->actions as $action): ?>
                                    <?php $primary = $way->state === EpisodeOrderWayState::Best && $action === $way->actions[count($way->actions) - 1] ? ' btn--primary' : ''; ?>
                                    <?php // The Undo stands in the Use button's place, which until the fetch ends still lists the order as not in use.?>
                                    <?php if ($action === EpisodeOrderWayAction::UseOrder && $undoHere): ?>
                                    <?php elseif ($action === EpisodeOrderWayAction::UseOrder && $best !== null): ?>
                                        <button type="button" class="btn btn--sm btn--holds-press<?= $primary ?>" data-row-action="use-order" hx-post="/ui/title/<?= (int) $row->titleId ?>/episode-orders/use" hx-vals="<?= ViewEscape::escape($useVals) ?>"
                                                hx-target="closest [data-match-target]" hx-swap="outerHTML"<?= $busy ?><?= $way === $useWay && !$wayUndo && $doneAt !== 'menu' ? $doneAttrs : '' ?> data-tooltip="<?= ViewEscape::escape('Numbers ' . $best->provider . '\'s episodes by ' . $best->label . ' in Tabularr') ?>"><?= $spinner ?> Set in Tabularr</button>
                                    <?php elseif ($action === EpisodeOrderWayAction::SetInPlex): ?>
                                        <button type="button" class="btn btn--sm<?= $primary ?>" data-row-action="set-in-plex" data-action="set-episode-order.open-dialog" data-set-order-mode="set" data-set-order-titles="<?= (int) $row->titleId ?>" data-set-order-wish="best">Set in Plex…</button>
                                    <?php elseif ($action === EpisodeOrderWayAction::WritePlexmatch): ?>
                                        <button type="button" class="btn btn--sm btn--holds-press<?= $primary ?>" hx-post="/ui/title/<?= (int) $row->titleId ?>/episode-ways/<?= ViewEscape::escape($action->value) ?>"
                                                hx-target="next .pm-way__status" hx-swap="innerHTML"<?= $busy ?>><?= $spinner ?> <?= $way->state === EpisodeOrderWayState::Out ? 'Write Them Anyway' : 'Write .plexmatch Files' ?></button>
                                    <?php elseif ($action === EpisodeOrderWayAction::EpisodeGroups): ?>
                                        <a class="btn btn--sm<?= $primary ?>" href="<?= ViewEscape::escape($row->episodeGroupsUrl()) ?>" target="_blank" rel="noreferrer noopener" data-tooltip="Opens the Episode Groups section of the series' edit page on TMDB, which asks you to sign in first"><?= Icon::OpenOnSite->html() ?> TMDB's Episode Groups</a>
                                    <?php elseif ($action === EpisodeOrderWayAction::Rename): ?>
                                        <button type="button" class="btn btn--sm btn--holds-press<?= $primary ?>" hx-post="/ui/title/<?= (int) $row->titleId ?>/episode-ways/<?= ViewEscape::escape($action->value) ?>"
                                                hx-target="next .pm-way__status" hx-swap="innerHTML"<?= $busy ?>
                                                hx-confirm="<?= ViewEscape::escape('Rename Files to Episode Order renames the files of ' . TitleYear::name($row->title, $row->year) . ' to the numbers of the order Tabularr uses for it, and saves their watch history first.') ?>"
                                                data-confirm-title="Rename Files to Episode Order" data-confirm-ok="Rename" data-confirm-variant="warning"
                                                data-confirm-detail="Undo in the task's history gives the files their old names back."><?= $spinner ?> Rename Files to Episode Order…</button>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                                <span class="pm-way__status"></span>
                            </div>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>
    <?php endforeach; ?>
    <?php if ($keptWay && $usedLine !== null): ?>
        <h3 class="pm-ways-head">Ways Out, in the Order to Try Them</h3>
        <ol class="pm-ways">
            <li class="pm-way is-best">
                <span class="pm-way__mark"><?= Icon::EpisodeWayUseOrder->html() ?></span>
                <div>
                    <p class="pm-way__name"><?= ViewEscape::name('Set Episode Order in Tabularr') ?>: <span class="pm-way__order"><?= ViewEscape::name($usedLine->name()) ?></span></p>
                    <p class="pm-way__why"><?= ViewEscape::escape('Done. Tabularr numbers ' . $usedLine->provider . '\'s episodes by ' . $usedLine->name() . ' now.') ?></p>
                </div>
                <div class="pm-way__act">
                    <button type="button" class="btn btn--sm btn--holds-press" data-row-action="undo-use" hx-post="/ui/title/<?= (int) $row->titleId ?>/episode-orders/undo-use" hx-vals="<?= ViewEscape::escape($undoVals) ?>"
                            hx-target="closest [data-match-target]" hx-swap="outerHTML"<?= $busy ?><?= $doneAttrs ?>><?= $spinner ?> Undo</button>
                </div>
            </li>
        </ol>
    <?php endif; ?>
    <h3 class="pm-ways-head">What Each Media Server Shows</h3>
    <?php if ($row->servers === []): ?>
        <p class="pm-server-note">No media server shows this series.</p>
    <?php else: ?>
        <ul class="pm-shows">
            <?php foreach ($row->servers as $server): ?>
                <li>
                    <b><?= ViewEscape::name($server->name) ?></b>
                    <?php if ($server->wrong() === 0): ?>
                        <span class="pm-shows__right"><?= Icon::StatusCompleted->html('pm-shows__check') ?> <?= ViewEscape::escape($server->sentence()) ?></span>
                    <?php else: ?>
                        <a class="pm-shows__wrong" href="<?= ViewEscape::escape((new ReviewMatchesQuery($wrongView, titleId: $row->titleId))->url()) ?>" data-tooltip="List these files under <?= ViewEscape::escape($wrongName) ?>"><?= Icon::StatusWarning->html() ?> <?= ViewEscape::escape($server->sentence()) ?></a>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if ($switchReason !== ''): ?>
        <p class="pm-server-note"><?= ViewEscape::escape($switchReason) ?></p>
    <?php endif; ?>
    <?php if ($serverNote !== ''): ?>
        <p class="pm-server-note"><?= ViewEscape::escape($serverNote) ?></p>
    <?php endif; ?>
</article>

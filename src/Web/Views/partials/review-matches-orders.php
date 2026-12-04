<?php

declare(strict_types=1);

use App\Core\Utils\Json;
use App\Core\Utils\TitleYear;
use App\MediaServer\EpisodeOrders\OrderChange;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\EpisodeOrderWay;
use App\Web\Presenters\EpisodeOrderWayAction;
use App\Web\Presenters\EpisodeOrderWayState;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ReviewMatchesQuery;
use App\Web\Presenters\RowMenu;
use App\Web\Presenters\SiteIdLink;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;

/**
 * The series of one group of Metadata Matches' Episode Matching area. Each row shows its season table, the
 * ways out in the order to try them, and what each media server shows of it. The view's head,
 * the comparison picker, and the group's buttons are in the toolbar the content partial draws.
 *
 * Orange marks only a media server that shows files as the wrong episode, and teal everything
 * else that needs a look, as the badges, the marks of the season table, and the best way do.
 *
 * @var array{orders: list<EpisodeOrderReviewRow>, changes: list<OrderChange>, groups: array<string, int>} $review
 * @var ReviewMatchesQuery $query
 * @var string $wayIconHtml the icon of one way out, which Icon::html() draws from the enum's own constants
 */

$group = $query->orderGroup();
// The files a media server shows wrong are listed under Waiting for Episode Matching while their series waits under Episode Matching.
$wrongView = in_array($group, EpisodeOrderGroup::waiting(), true) ? ReviewMatchesQuery::WRONG_WAITING : ReviewMatchesQuery::WRONG;
?>
<?php if ($query->search !== '' && $review['changes'] === [] && $review['orders'] === []): ?>
    <?= EmptyState::html('No series in this group matches “' . $query->search . '”.', 'The search looks in each series\' name, year, and folder name. Clear the search field to list every series in this group.', icon: Icon::Search) ?>
<?php elseif ($group === EpisodeOrderGroup::Changed && $review['changes'] === []): ?>
    <?= EmptyState::html('Tabularr set no order in Plex.', 'Set in Plex sets the order of a series, and it is listed here with its undo.', icon: Icon::ReviewMatches) ?>
<?php elseif ($group === EpisodeOrderGroup::Changed): ?>
    <?php $changes = $review['changes']; require __DIR__ . '/review-matches-order-changes.php'; ?>
<?php elseif ($review['orders'] === [] && $group === EpisodeOrderGroup::Hidden): ?>
    <?= EmptyState::html('No series is hidden.', 'Hide a series in its group to put it out of the way.', icon: Icon::ReviewMatches) ?>
<?php elseif ($review['orders'] === []): ?>
    <?= EmptyState::html('No series is in this group.', 'A scan counts how the files of each series fit TMDB\'s orders, and lists here the series of the group.', icon: Icon::ReviewMatches) ?>
<?php else: ?>
    <div class="pm-list">
        <?php foreach ($review['orders'] as $row): ?>
            <?php
            $best = $row->best();
            /** @var list<EpisodeOrderWay> $ways */
            $ways = $row->ways();
            $useVals = Json::encodeValue(['from' => 'review', 'service' => $best->service ?? '', 'order' => $best->value ?? '']) ?? '{}';
            $seasonTable = $row->seasonTable();
            $filesIn = $row->filesIn();
            $serverNote = $row->serverNote();
            ?>
            <article class="card card--sm pm-row pm-row--episodes" data-match-target>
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
                        <p class="pm-row-folder"><span data-tooltip="The title's folder"><?= ViewEscape::escape($row->folder) ?></span></p>
                        <p class="pm-row-facts">
                            <?php foreach ($row->facts() as $fact): ?>
                                <span><?= ViewEscape::escape($fact) ?></span>
                            <?php endforeach; ?>
                            <?= SiteIdLink::siteOnly('TMDB', $row->tmdbId, $row->tmdbUrl) ?>
                            <?= SiteIdLink::siteOnly('TVDB', $row->tvdbId, $row->tvdbUrl) ?>
                        </p>
                    </div>
                    <div class="pm-row-actions">
                        <?php if ($row->lines !== []): ?>
                            <button type="button" class="btn btn--sm" data-row-action="compare" hx-get="/partials/title/<?= (int) $row->titleId ?>/episode-compare?service=<?= ViewEscape::escape(rawurlencode($best->service ?? '')) ?>&amp;order=<?= ViewEscape::escape(rawurlencode($best->value ?? '')) ?>"
                                    hx-target="#task-log-modal-anchor" hx-swap="innerHTML"><?= Icon::CompareVersions->html() ?> Compare Episodes</button>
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
                <?php
                $seasonChips = $row->badges();
                $seasonTitleId = $row->titleId;
                require __DIR__ . '/review-matches-seasons.php';
                ?>
                <?php if ($row->orderDoubt() !== ''): ?>
                    <?= InlineStatus::html($row->orderDoubt(), StatusTone::Neutral, small: true) ?>
                <?php endif; ?>
                <?php if ($row->note() !== ''): ?>
                    <?= InlineStatus::html($row->note(), StatusTone::Neutral, small: true) ?>
                <?php endif; ?>
                <?php if ($ways !== []): ?>
                    <h3 class="pm-ways-head">Ways Out, in the Order to Try Them</h3>
                    <ol class="pm-ways">
                        <?php foreach ($ways as $way): ?>
                            <li class="pm-way<?= $way->state === EpisodeOrderWayState::Best ? ' is-best' : ($way->state === EpisodeOrderWayState::Out ? ' is-out' : '') ?>">
                                <?php $wayIconHtml = $way->icon->html(); ?>
                                <span class="pm-way__mark"><?= $wayIconHtml ?></span>
                                <div>
                                    <p class="pm-way__name"><?= ViewEscape::escape($way->name) ?><?php if ($way->state === EpisodeOrderWayState::Best): ?> <?= Badge::html('Fits this series best', BadgeTone::Accent, small: true) ?><?php endif; ?></p>
                                    <p class="pm-way__why"><?= ViewEscape::escape($way->why()) ?></p>
                                </div>
                                <?php if ($way->actions !== []): ?>
                                    <div class="pm-way__act">
                                        <?php foreach ($way->actions as $action): ?>
                                            <?php $primary = $way->state === EpisodeOrderWayState::Best && $action === $way->actions[count($way->actions) - 1] ? ' btn--primary' : ''; ?>
                                            <?php if ($action === EpisodeOrderWayAction::UseOrder && $best !== null): ?>
                                                <button type="button" class="btn btn--sm<?= $primary ?>" data-row-action="use-order" hx-post="/ui/title/<?= (int) $row->titleId ?>/episode-orders/use" hx-vals="<?= ViewEscape::escape($useVals) ?>"
                                                        hx-target="closest [data-match-target]" hx-swap="outerHTML" data-tooltip="<?= ViewEscape::escape('Number ' . $best->provider . '\'s episodes by ' . $best->label) ?>"><?= ViewEscape::escape('Use ' . $best->name() . ' in Tabularr') ?></button>
                                            <?php elseif ($action === EpisodeOrderWayAction::SetInPlex): ?>
                                                <button type="button" class="btn btn--sm<?= $primary ?>" data-row-action="set-in-plex" data-action="set-episode-order.open-dialog" data-set-order-mode="set" data-set-order-titles="<?= (int) $row->titleId ?>" data-set-order-wish="best">Set in Plex…</button>
                                            <?php elseif ($action === EpisodeOrderWayAction::WritePlexmatch): ?>
                                                <button type="button" class="btn btn--sm<?= $primary ?>" hx-post="/ui/title/<?= (int) $row->titleId ?>/episode-ways/<?= ViewEscape::escape($action->value) ?>"
                                                        hx-target="next .pm-way__status" hx-swap="innerHTML">Write .plexmatch Files</button>
                                            <?php elseif ($action === EpisodeOrderWayAction::EpisodeGroups): ?>
                                                <a class="btn btn--sm<?= $primary ?>" href="<?= ViewEscape::escape($row->episodeGroupsUrl()) ?>" target="_blank" rel="noreferrer noopener" data-tooltip="Opens the Episode Groups section of the series' edit page on TMDB, which asks you to sign in first"><?= Icon::OpenOnSite->html() ?> TMDB's Episode Groups</a>
                                            <?php elseif ($action === EpisodeOrderWayAction::Rename): ?>
                                                <button type="button" class="btn btn--sm<?= $primary ?>" hx-post="/ui/title/<?= (int) $row->titleId ?>/episode-ways/<?= ViewEscape::escape($action->value) ?>"
                                                        hx-target="next .pm-way__status" hx-swap="innerHTML"
                                                        hx-confirm="<?= ViewEscape::escape('Rename to Episode Order renames the files of ' . TitleYear::name($row->title, $row->year) . ' to the numbers of the order Tabularr uses for it, and saves their watch history first.') ?>"
                                                        data-confirm-title="Rename to Episode Order" data-confirm-ok="Rename" data-confirm-variant="warning"
                                                        data-confirm-detail="Undo in the task's history gives the files their old names back.">Rename to Episode Order…</button>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                        <span class="pm-way__status"></span>
                                    </div>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                <?php endif; ?>
                <h3 class="pm-ways-head">What Each Media Server Shows</h3>
                <?php if ($row->servers === []): ?>
                    <p class="pm-server-note">No media server shows this series.</p>
                <?php else: ?>
                    <ul class="pm-shows">
                        <?php foreach ($row->servers as $server): ?>
                            <li>
                                <b><?= ViewEscape::escape($server->name) ?></b>
                                <?php if ($server->wrong() === 0): ?>
                                    <span class="pm-shows__right"><?= Icon::StatusCompleted->html('pm-shows__check') ?> <?= ViewEscape::escape($server->sentence()) ?></span>
                                <?php else: ?>
                                    <a class="pm-shows__wrong" href="<?= ViewEscape::escape((new ReviewMatchesQuery($wrongView, titleId: $row->titleId))->url()) ?>" data-tooltip="<?= $wrongView === ReviewMatchesQuery::WRONG_WAITING ? 'List these files under Waiting for Episode Matching' : 'List these files under Wrong Episodes' ?>"><?= Icon::StatusWarning->html() ?> <?= ViewEscape::escape($server->sentence()) ?></a>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <?php if ($serverNote !== ''): ?>
                    <p class="pm-server-note"><?= ViewEscape::escape($serverNote) ?></p>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

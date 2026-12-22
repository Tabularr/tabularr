<?php

declare(strict_types=1);

use App\Core\Utils\DateFormatter;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\OrderNamedText;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;

/**
 * Where a series stands in its episode orders, on the Order tab: the line that says it, then the
 * season table of its card on Metadata Matches' Episode Matching, drawn by the same partial from the
 * same row, with the On Disk row, every order with how many files it has at their own numbers,
 * the Used By column, the In Plex column where a Plex server holds the series, and the Closest
 * mark. While Tabularr fetches the episodes in
 * the order a person set, or Plex is being set to an order, the app's spinner stands in its icon's
 * place and the tab draws itself again when a task ends. The tab shows and changes
 * nothing, because choosing an order and setting it in Plex happen on Metadata Matches, so its one
 * button opens the No Match page that lists the series, with the series found by its ID: Episode:
 * No Match while the order Tabularr numbers the series by does not have every file, else Media
 * Server: No Match on the half that lists it while a media server shows one of its files as the
 * wrong episode. What a media server shows wrong and what it will not match of the
 * next episode stand above it as warnings.
 *
 * @var int $titleId
 * @var EpisodeOrderReviewRow|null $row The series as its card shows it, or null for a title with no episode files.
 * @var string $wrong What the media servers show wrong, '' when nothing.
 * @var EpisodeOrderGroup|null $serverHalf The half of Media Server: No Match that lists the series, or null while no media server shows a file of it wrong.
 * @var DateFormatter $dates The request's, so a day follows the date format of Settings.
 */

$place = $row?->matchesPlace($serverHalf);
$next = $row?->nextEpisodeWarning($dates) ?? '';
$seriesRuns = $row->runs ?? [];
?>
<?php // While an app is being moved to an order the tab draws itself again when a task ends, so its spinner turns into the app's icon, or the failure's mark, without polling. A run the tab names and a server that says Updating are followed by app/review-matches-refill, as on a card.?>
<div class="eo-block" id="episode-orders-<?= (int) $titleId ?>" data-episode-orders-tab="<?= (int) $titleId ?>"<?= $row?->waits() ? ' hx-get="/partials/title/' . (int) $titleId . '/episode-orders" hx-target="this" hx-disinherit="hx-target" hx-trigger="task-run-ended from:body" hx-swap="outerHTML" data-live-morph' : ($row?->readsRenamed() || $seriesRuns !== [] ? ' data-live-morph' : '') ?>>
    <?php if ($wrong !== ''): ?>
        <?= InlineStatus::html($wrong, StatusTone::Warning) ?>
    <?php endif; ?>
    <?php if ($next !== ''): ?>
        <?= InlineStatus::html($next, StatusTone::Warning) ?>
    <?php endif; ?>
    <?php if ($row === null): ?>
        <?= EmptyState::line('Episode orders are shown for a series with episode files, and this title has none.') ?>
    <?php else: ?>
        <div class="eo-head">
            <p class="eo-standing<?= $row->group->offersWays() ? ' eo-standing--needs' : '' ?>"><?= ViewEscape::escape($row->standing()) ?></p>
            <?php if ($row->detail() !== ''): ?>
                <?php $detail = $row->detailText(); ?>
                <p class="eo-detail"><?= $detail->namedHtml() ?></p>
            <?php endif; ?>
            <?php if ($place !== null): ?>
                <a class="btn btn--sm" href="<?= ViewEscape::escape($place['url']) ?>" data-tooltip="<?= ViewEscape::escape($place['tooltip']) ?>"><?= ViewEscape::escape($place['label']) ?></a>
            <?php endif; ?>
        </div>
        <?php if ($seriesRuns !== []): ?>
            <div data-card-runs><?php require dirname(__DIR__) . '/series-runs.php'; ?></div>
        <?php endif; ?>
        <?php if ($row->lines === []): ?>
            <?= EmptyState::line('No episode order has been compared with the files of this series yet.') ?>
        <?php else: ?>
            <div class="eo-table">
                <?php
                $seasonTable = $row->seasonTable();
                $seasonTitleId = $row->titleId;
                $seasonInfo = true;
                $dateFormatter = $dates;
                require dirname(__DIR__) . '/review-matches-seasons.php';
                ?>
            </div>
        <?php endif; ?>
        <?php if ($row->orderDoubt() !== ''): ?>
            <?= InlineStatus::html($row->orderDoubt(), StatusTone::Neutral, small: true) ?>
        <?php endif; ?>
        <?php foreach ($row->orderFailures as $failure): ?>
            <?= InlineStatus::markupHtml(OrderNamedText::of($failure)->namedHtml(), StatusTone::Warning, small: true) ?>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

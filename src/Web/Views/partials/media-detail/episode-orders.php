<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\Json;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderFit;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\FirstSourceUndo;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\LineParts;
use App\Web\Presenters\ReviewMatchesQuery;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;

/**
 * Every order of a series with how many of its files each has at the same episode number, on the
 * Order tab, and what a media server shows wrong of it. Set in Tabularr has the app follow an
 * order and draws the block again. The two long headings may wrap, so the table keeps to its
 * column beside the provider choices.
 *
 * The tab is one fixed-height pane, so the orders get as much of it as they can: Set in Plex…
 * and Fetch Other TMDB Orders stand side by side beside the title, the legend shares that row
 * while it fits, and each order's bar stands beside its sentence, so a row is as tall as its
 * buttons. With no order compared yet, the two buttons stand on their own.
 *
 * @var int $titleId
 * @var list<EpisodeOrderLine> $lines
 * @var int $specials The specials on disk, which the counts leave out.
 * @var bool $canFetch Whether the provider's other orders were never asked for or one failed.
 * @var list<string> $failures Why orders could not be fetched.
 * @var string $wrong What the media servers show wrong, '' when nothing.
 * @var string $next What the next episode's number will not match, '' when nothing.
 * @var string $notice What the last action did, '' when none ran.
 * @var bool $failed Whether it failed.
 * @var string|null $undo The first source it moved, '' for the default.
 * @var DateFormatter $dates The request's, so a day follows the date format of Settings.
 */

$hasOffers = array_any($lines, static fn(EpisodeOrderLine $line): bool => $line->offered !== '');
$colors = [
    EpisodeOrderFit::Same->value    => 'var(--success)',
    EpisodeOrderFit::Other->value   => 'var(--warning)',
    EpisodeOrderFit::Review->value  => 'var(--info)',
    EpisodeOrderFit::Missing->value => 'var(--danger)',
];
$total = $lines === [] ? 0 : $lines[0]->total();
// The mark compares one provider's orders with each other, so it needs two of them.
$marksBest = static fn(EpisodeOrderLine $line): bool => $line->best && ($line->score->same ?? 0) > 0
    && count(array_filter($lines, static fn(EpisodeOrderLine $other): bool => $other->service === $line->service)) > 1;
$actions = static function () use ($hasOffers, $canFetch, $titleId): void {
    if (!$hasOffers && !$canFetch) {
        return;
    }
    ?>
    <div class="eo-actions">
        <?php if ($hasOffers): ?>
            <button type="button" class="btn btn--link" data-action="set-episode-order.open-dialog" data-set-order-mode="set" data-set-order-titles="<?= (int) $titleId ?>">Set in Plex…</button>
        <?php endif; ?>
        <?php if ($canFetch): ?>
            <button type="button" class="btn btn--link" hx-post="/ui/title/<?= (int) $titleId ?>/episode-orders/fetch" hx-target="closest .eo-block" hx-swap="outerHTML">Fetch Other TMDB Orders</button>
        <?php endif; ?>
    </div>
    <?php
};
?>
<div class="eo-block" id="episode-orders-<?= (int) $titleId ?>">
    <?php if ($wrong !== ''): ?>
        <div class="eo-wrong">
            <?= InlineStatus::html($wrong, StatusTone::Warning) ?>
            <a class="btn btn--link" href="<?= ViewEscape::escape((new ReviewMatchesQuery(ReviewMatchesQuery::WRONG, titleId: (int) $titleId))->url()) ?>">Show Files</a>
            <button type="button" class="btn btn--link" hx-post="/ui/title/<?= (int) $titleId ?>/wrong-episodes/hide" hx-target="closest .eo-block" hx-swap="outerHTML">Hide for This Series</button>
        </div>
    <?php endif; ?>
    <?php if ($next !== ''): ?>
        <div class="eo-wrong">
            <?= InlineStatus::html($next, StatusTone::Warning) ?>
            <?php if ($hasOffers): ?>
                <button type="button" class="btn btn--link" data-action="set-episode-order.open-dialog" data-set-order-mode="set" data-set-order-titles="<?= (int) $titleId ?>">Set in Plex…</button>
            <?php endif; ?>
            <button type="button" class="btn btn--link" hx-post="/ui/title/<?= (int) $titleId ?>/next-episode/hide" hx-target="closest .eo-block" hx-swap="outerHTML">Hide for This Series</button>
        </div>
    <?php endif; ?>
    <?php if ($lines !== []): ?>
        <div class="eo-head">
            <h3 class="eo-title"><?= ViewEscape::escape('Your ' . CountFormatter::withNoun($total, 'Episode', 'Episodes') . ' in Each Order') ?></h3>
            <?php $actions(); ?>
            <p class="eo-legend">
                <?php foreach (EpisodeOrderFit::cases() as $fit): ?>
                    <span class="eo-key" style="--eo-key: <?= ViewEscape::escape($colors[$fit->value]) ?>"><?= ViewEscape::escape($fit === EpisodeOrderFit::Same ? 'Same Episode Number as Your File' : $fit->label()) ?></span>
                <?php endforeach; ?>
                <?php if ($specials > 0): ?>
                    <span class="eo-specials"><?= ViewEscape::escape(CountFormatter::withNoun($specials, 'special is', 'specials are')) ?> not counted.</span>
                <?php endif; ?>
            </p>
        </div>
        <?php if ($notice !== ''): ?>
            <?= InlineStatus::html($notice, $failed ? StatusTone::Error : StatusTone::Success, small: true, attributes: ['role' => 'status']) ?>
            <?= FirstSourceUndo::html($titleId, $undo ?? null) ?>
        <?php endif; ?>
        <table class="data-table data-table--sm eo-orders">
            <thead><tr><th>Order</th><th>Your Episodes</th><th class="data-table__wrap">Not at the Same Episode Number</th><?php if ($hasOffers): ?><th class="data-table__wrap">Plex Offers It</th><?php endif; ?><th class="eo-action"></th><th class="eo-action"></th></tr></thead>
            <tbody>
            <?php foreach ($lines as $line): ?>
                <?php $vals = Json::encodeValue(['from' => 'tab', 'service' => $line->service, 'order' => $line->value]) ?? '{}'; ?>
                <tr>
                    <td><span class="parts"><?= LineParts::htmlOf([ViewEscape::name($line->name()), $marksBest($line) ? Badge::html('Closest', BadgeTone::Success, small: true, attributes: ['data-tooltip' => 'The ' . $line->provider . ' order with the most files at the same episode number']) : '']) ?></span></td>
                    <td>
                        <div class="eo-fit">
                            <strong><?= ViewEscape::escape($line->sentence()) ?></strong>
                            <span class="progress">
                                <?php foreach ($line->parts() as $part): ?>
                                    <span class="progress__segment" style="width: <?= number_format($part['percent'], 2, '.', '') ?>%; --progress-color: <?= ViewEscape::escape($colors[$part['fit']->value]) ?>"></span>
                                <?php endforeach; ?>
                            </span>
                        </div>
                    </td>
                    <td>
                        <div class="eo-rest">
                            <?php foreach ($line->parts() as $part): ?>
                                <?php if ($part['fit'] !== EpisodeOrderFit::Same): ?>
                                    <span class="eo-key" style="--eo-key: <?= ViewEscape::escape($colors[$part['fit']->value]) ?>"><?= ViewEscape::escape($part['text']) ?></span>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                    </td>
                    <?php if ($hasOffers): ?><td><?= ViewEscape::escape($line->offered !== '' ? $line->offered : EpisodeOrderLine::offeredUntil($dates)) ?></td><?php endif; ?>
                    <td class="eo-action">
                        <button type="button" class="btn btn--sm" hx-get="/partials/title/<?= (int) $titleId ?>/episode-compare?service=<?= ViewEscape::escape(rawurlencode($line->service)) ?>&amp;order=<?= ViewEscape::escape(rawurlencode($line->value)) ?>"
                                hx-target="#task-log-modal-anchor" hx-swap="innerHTML">Compare</button>
                    </td>
                    <td class="eo-action">
                        <?php if ($line->inUse): ?>
                            <button type="button" class="btn btn--sm" disabled>In Use</button>
                        <?php else: ?>
                            <button type="button" class="btn btn--sm" hx-post="/ui/title/<?= (int) $titleId ?>/episode-orders/use" hx-vals="<?= ViewEscape::escape($vals) ?>"
                                    hx-target="closest .eo-block" hx-swap="outerHTML">Set in Tabularr</button>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
    <?php if ($lines === [] && !$canFetch && $failures === []): ?>
        <?= EmptyState::line('No episode order has been compared with your files yet.') ?>
    <?php endif; ?>
    <?php foreach ($failures as $failure): ?>
        <?= InlineStatus::html($failure, StatusTone::Warning, small: true) ?>
    <?php endforeach; ?>
    <?php if ($lines === []): ?>
        <?php $actions(); ?>
    <?php endif; ?>
</div>

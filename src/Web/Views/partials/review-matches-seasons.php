<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Web\Presenters\Badge;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\ViewEscape;

/**
 * One series' season table: the series' fit chips and the counts of the marks above it, on one
 * line while they fit, then a row name column of one width that stays in place, and every season
 * in a column of one width, packed to the left, inside a box that scrolls sideways. Each row
 * carries the keys the comparison picker names it by and each cell its count, so
 * `app/review-matches-seasons` marks the cells that differ and writes the counts without asking the
 * server. The name of an order Plex can set for the series opens Set Episode Order in Plex with
 * that order chosen.
 *
 * @var array{seasons: list<int>, rows: list<array{label: string, keys: list<string>, best: bool, cells: list<int>, wish?: string}>} $seasonTable
 * @var string $filesIn The line that says which seasons hold the files, or ''.
 * @var list<array{text: string, tone: \App\Web\Presenters\BadgeTone}> $seasonChips The series' fit chips, which lead the line of the marks, or none.
 * @var int $seasonTitleId The series the orders belong to, which a row that names an order opens the dialog for.
 */
$seasonChips ??= [];
$seasonTitleId ??= 0;
?>
<div class="pm-season-block" data-season-block data-on-mount="review-matches.seasons-mount">
    <p class="pm-season-marks">
        <?php foreach ($seasonChips as $chip): ?><?= Badge::html($chip['text'], $chip['tone'], small: true) ?><?php endforeach; ?>
        <span class="pm-season-marks__pair" data-season-marks></span>
        <?php if ($filesIn !== ''): ?><?= Badge::html($filesIn, small: true) ?><?php endif; ?>
    </p>
    <div class="pm-seasons-box">
        <table class="pm-seasons">
            <thead>
            <tr>
                <th scope="col" class="pm-seasons__name">Episodes in Each Season</th>
                <?php foreach ($seasonTable['seasons'] as $season): ?>
                    <th scope="col"><?= ViewEscape::escape(EpisodeOrderReviewRow::seasonName($season)) ?></th>
                <?php endforeach; ?>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($seasonTable['rows'] as $line): ?>
                <tr data-season-row="<?= ViewEscape::escape(implode(' ', $line['keys'])) ?>" data-season-name="<?= ViewEscape::escape($line['label']) ?>">
                    <th scope="row" class="pm-seasons__name"><?php if (($line['wish'] ?? '') !== '' && $seasonTitleId > 0): ?><button type="button" class="pm-seasons__label pm-seasons__pick" data-action="set-episode-order.open-dialog" data-set-order-mode="set" data-set-order-titles="<?= (int) $seasonTitleId ?>" data-set-order-wish="<?= ViewEscape::escape($line['wish'] ?? '') ?>" data-tooltip="<?= ViewEscape::escape('Opens Set Episode Order in Plex with ' . $line['label'] . ' chosen') ?>"><?= ViewEscape::escape($line['label']) ?></button><?php else: ?><span class="pm-seasons__label"><?= ViewEscape::escape($line['label']) ?></span><?php endif; ?><?php if ($line['best']): ?> <small>Fits Best</small><?php endif; ?> <small class="pm-seasons__tag" data-season-tag></small></th>
                    <?php foreach ($line['cells'] as $index => $count): ?>
                        <td data-season="<?= (int) $seasonTable['seasons'][$index] ?>" data-count="<?= (int) $count ?>"<?= $count === 0 ? ' class="is-none"' : '' ?>><?= $count === 0 ? 'None' : ViewEscape::escape(CountFormatter::format($count)) ?></td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\Json;
use App\Web\Config\Icon;
use App\Web\Help\HelpTip;
use App\Web\Presenters\Badge;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\HelpTipCallout;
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
 * In an Episode Matching card, `$seasonOrderMenus` is true: each order's name is a button with a
 * chevron that opens a menu to use the order in Tabularr, set it in Plex, or compare its episodes,
 * and each row that cannot do one says why. A tip over the table says so until a person hides it.
 * Two columns after the names say how many files each order holds at their own numbers and
 * whether Plex offers it, so a person sees why the best one wins, and which order Plex shows the
 * series in now. The TMDB order Tabularr numbers the series by is tagged Used in Tabularr.
 *
 * @var array{seasons: list<int>, rows: list<array{label: string, keys: list<string>, best: bool, cells: list<int>, wish?: string, fit?: string, fits?: bool, inPlex?: string, plexNow?: string, tvdb?: bool, inUse?: bool, used?: bool, service?: string, value?: string}>} $seasonTable
 * @var string $filesIn The line that says which seasons hold the files, or ''.
 * @var list<array{text: string, tone: \App\Web\Presenters\BadgeTone}> $seasonChips The series' fit chips, which lead the line of the marks, or none.
 * @var int $seasonTitleId The series the orders belong to, which a row that names an order opens the dialog for.
 * @var bool $seasonOrderMenus Whether each order's name opens its menu and the two order columns show.
 */
$seasonChips ??= [];
$seasonTitleId ??= 0;
$seasonOrderMenus ??= false;
$menus = $seasonOrderMenus && $seasonTitleId > 0;
$plexColumn = $menus && array_any($seasonTable['rows'], static fn(array $line): bool => ($line['inPlex'] ?? '') !== '');
$seasonDates = isset($dateFormatter) && $dateFormatter instanceof DateFormatter ? $dateFormatter : new DateFormatter();
?>
<div class="pm-season-block" data-season-block data-on-mount="review-matches.seasons-mount">
    <p class="pm-season-marks">
        <?php foreach ($seasonChips as $chip): ?><?= Badge::html($chip['text'], $chip['tone'], small: true) ?><?php endforeach; ?>
        <span class="pm-season-marks__pair" data-season-marks></span>
        <?php if ($filesIn !== ''): ?><?= Badge::html($filesIn, small: true) ?><?php endif; ?>
    </p>
    <?php if ($menus && HelpTipCallout::of($helpTipCallout ?? null)->shows(HelpTip::EpisodeOrderNames)): ?>
        <?= Callout::html('Click an order\'s name to use it in Tabularr, set it in Plex, or compare its episodes.', CalloutTone::Guide, Icon::Guide, small: true, extra: 'pm-order-tip', tip: HelpTip::EpisodeOrderNames) ?>
    <?php endif; ?>
    <div class="pm-seasons-box">
        <table class="pm-seasons<?= $menus ? ' pm-seasons--orders' : '' ?>">
            <thead>
            <tr>
                <th scope="col" class="pm-seasons__name">Episodes in Each Season</th>
                <?php if ($menus): ?>
                    <th scope="col" class="pm-seasons__fit">Files at Their Own Numbers</th>
                    <?php if ($plexColumn): ?><th scope="col" class="pm-seasons__plex">In Plex</th><?php endif; ?>
                <?php endif; ?>
                <?php foreach ($seasonTable['seasons'] as $season): ?>
                    <th scope="col"><?= ViewEscape::escape(EpisodeOrderReviewRow::seasonName($season)) ?></th>
                <?php endforeach; ?>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($seasonTable['rows'] as $rowIndex => $line): ?>
                <?php
                $wish = $line['wish'] ?? '';
                $tvdbRow = $line['tvdb'] ?? false;
                $menuId = $menus && ($line['service'] ?? '') !== '' ? 'pm-order-menu-' . (int) $seasonTitleId . '-' . (int) $rowIndex : '';
                ?>
                <tr data-season-row="<?= ViewEscape::escape(implode(' ', $line['keys'])) ?>" data-season-name="<?= ViewEscape::escape($line['label']) ?>">
                    <th scope="row" class="pm-seasons__name">
                        <?php if ($menuId !== ''): ?>
                            <button type="button" class="pm-seasons__label pm-seasons__pick pm-seasons__pick--menu" aria-haspopup="menu" aria-expanded="false" aria-controls="<?= ViewEscape::escape($menuId) ?>" data-action="review-matches.order-menu"><span class="pm-seasons__pick-name"><?= ViewEscape::escape($line['label']) ?></span><?= Icon::OpensMenu->html('pm-seasons__caret') ?></button>
                        <?php elseif ($wish !== '' && $seasonTitleId > 0): ?>
                            <button type="button" class="pm-seasons__label pm-seasons__pick" data-action="set-episode-order.open-dialog" data-set-order-mode="set" data-set-order-titles="<?= (int) $seasonTitleId ?>" data-set-order-wish="<?= ViewEscape::escape($wish) ?>" data-tooltip="<?= ViewEscape::escape('Opens Set Episode Order in Plex with ' . $line['label'] . ' chosen') ?>"><?= ViewEscape::escape($line['label']) ?></button>
                        <?php else: ?>
                            <span class="pm-seasons__label"><?= ViewEscape::escape($line['label']) ?></span>
                        <?php endif; ?>
                        <?php if ($line['best']): ?> <small>Fits Best</small><?php endif; ?><?php if ($menus && ($line['used'] ?? false)): ?> <small class="pm-seasons__used">Used in Tabularr</small><?php endif; ?> <small class="pm-seasons__tag" data-season-tag></small>
                    </th>
                    <?php if ($menus): ?>
                        <td class="pm-seasons__fit<?= ($line['fits'] ?? false) ? ' is-all' : '' ?>"><?= ViewEscape::escape($line['fit'] ?? '') ?></td>
                        <?php if ($plexColumn): ?>
                            <td class="pm-seasons__plex<?= ($line['plexNow'] ?? '') !== '' ? ' is-now' : '' ?>"><?= ViewEscape::escape($tvdbRow ? EpisodeOrderLine::tvdbInPlexText($seasonDates, $line['plexNow'] ?? '') : ($line['inPlex'] ?? '')) ?></td>
                        <?php endif; ?>
                    <?php endif; ?>
                    <?php foreach ($line['cells'] as $index => $count): ?>
                        <td data-season="<?= (int) $seasonTable['seasons'][$index] ?>" data-count="<?= (int) $count ?>"<?= $count === 0 ? ' class="is-none"' : '' ?>><?= $count === 0 ? 'None' : ViewEscape::escape(CountFormatter::format($count)) ?></td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php // Each order's menu stands after the table rather than in its row, because the table scrolls sideways and would cut it off, and app/review-matches-seasons places it in the window under the name.?>
    <?php foreach ($menus ? $seasonTable['rows'] : [] as $rowIndex => $line): ?>
        <?php if (($line['service'] ?? '') === '') {
            continue;
        } ?>
        <?php
        $wish = $line['wish'] ?? '';
        $tvdbRow = $line['tvdb'] ?? false;
        ?>
        <div class="menu menu--fixed pm-order-menu" id="<?= ViewEscape::escape('pm-order-menu-' . (int) $seasonTitleId . '-' . (int) $rowIndex) ?>" role="menu" aria-label="<?= ViewEscape::escape($line['label']) ?>" hidden>
            <?php if ($tvdbRow): ?>
            <?php elseif ($line['inUse'] ?? false): ?>
                <div class="menu-item menu-item--described" role="menuitem" aria-disabled="true"><span class="menu-item-label">Use in Tabularr<span class="menu-item-description">Tabularr numbers this series by it already.</span></span></div>
            <?php else: ?>
                <button type="button" class="menu-item" role="menuitem" data-row-action="use-order" hx-post="/ui/title/<?= (int) $seasonTitleId ?>/episode-orders/use"
                        hx-vals="<?= ViewEscape::escape(Json::encodeValue(['from' => 'review', 'service' => $line['service'] ?? '', 'order' => $line['value'] ?? '']) ?? '{}') ?>"
                        hx-target="closest [data-match-target]" hx-swap="outerHTML" hx-indicator="closest [data-match-target]">Use in Tabularr</button>
            <?php endif; ?>
            <?php if ($wish !== ''): ?>
                <button type="button" class="menu-item" role="menuitem" data-action="set-episode-order.open-dialog" data-set-order-mode="set" data-set-order-titles="<?= (int) $seasonTitleId ?>" data-set-order-wish="<?= ViewEscape::escape($wish) ?>">Set in Plex…</button>
            <?php else: ?>
                <div class="menu-item menu-item--described" role="menuitem" aria-disabled="true"><span class="menu-item-label">Set in Plex…<span class="menu-item-description"><?= ViewEscape::escape(match (true) {
                    !$plexColumn => 'No Plex server shows this series.',
                    $tvdbRow => 'Plex stopped offering TVDB\'s orders.',
                    default => 'Plex does not offer this order for the series.',
                }) ?></span></span></div>
            <?php endif; ?>
            <button type="button" class="menu-item" role="menuitem" hx-get="/partials/title/<?= (int) $seasonTitleId ?>/episode-compare?service=<?= ViewEscape::escape(rawurlencode($line['service'] ?? '')) ?>&amp;order=<?= ViewEscape::escape(rawurlencode($line['value'] ?? '')) ?>"
                    hx-target="#task-log-modal-anchor" hx-swap="innerHTML">Compare Episodes</button>
        </div>
    <?php endforeach; ?>
</div>

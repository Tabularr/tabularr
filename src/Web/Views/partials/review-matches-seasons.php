<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\Json;
use App\Web\Config\Icon;
use App\Web\Help\HelpTip;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\EpisodeOrderUser;
use App\Web\Presenters\HelpTipCallout;
use App\Web\Presenters\ViewEscape;

/**
 * One series' season table: on Compare Providers the counts of the comparison's marks above it,
 * then a row name column of one width that stays in place, and every season in a column of one
 * width, packed to the left, inside a box that scrolls sideways. Each row
 * carries the keys the comparison picker names it by and each cell its count, so
 * `app/review-matches-seasons` marks the cells that differ and writes the counts without asking the
 * server. The name of an order Plex can set for the series opens Set Episode Order in Plex with
 * that order chosen.
 *
 * In an Episode Matching card, `$seasonOrderMenus` is true: each order's name is a button with a
 * chevron that opens a menu to use the order in Tabularr, set it in Plex, or compare its episodes,
 * and each row that cannot do one says why. A tip over the table says so until a person hides it.
 * Each order's name is isolated, because a TMDB episode group's name is written by anyone on TMDB
 * and may run right to left. Three columns after the names say which apps use each order, how
 * many files each order holds at their own numbers, TheTVDB's row included, and whether Plex
 * offers it, so a person sees why the best one wins. Used By puts the icon of each app on the row
 * of the order it uses, Tabularr's, Sonarr's, and each media server's, each in a slot of its own
 * that keeps its place on every row, so icons in one row mean the apps agree, and its tooltip
 * says why the app uses that order. The apps whose order has no row are named in a line under the
 * table. The row of the TMDB order Tabularr numbers the series by is in bold, while its Closest
 * tag keeps the normal weight. The card's table draws no marks above it, because its columns and
 * the blue cells say what they would.
 *
 * On a series' Order tab, `$seasonInfo` is true: the table shows the same three columns and the
 * Closest mark as the card's, but each order's name is plain text, with no
 * menu, no tip, and no button, because the tab only shows where the series stands and Metadata
 * Matches is where a person chooses an order. No comparison is marked in it, because the tab has
 * no comparison picker.
 *
 * @var array{seasons: list<int>, rows: list<array{label: string, provider?: string, own?: string, keys: list<string>, best: bool, cells: list<int>, wish?: string, fit?: string, fits?: bool, inPlex?: string, plexNow?: string, usedBy?: list<EpisodeOrderUser|null>, tvdb?: bool, inUse?: bool, used?: bool, service?: string, value?: string}>, elsewhere?: list<EpisodeOrderUser>} $seasonTable
 * @var int $seasonTitleId The series the orders belong to, which a row that names an order opens the dialog for.
 * @var bool $seasonOrderMenus Whether each order's name opens its menu and the two order columns show.
 * @var bool $seasonInfo Whether the two order columns show with no menu or button, on the Order tab.
 * @var int|null $seasonDoneIndex The row whose menu's Set in Tabularr the person pressed, or null.
 * @var string $seasonDoneAttrs The attributes that show what Use or its Undo did as a toast beside that row's name, or ''.
 * @var string $seasonUndoVals What the Undo in that row's menu posts, in place of its Set in Tabularr, or '' for none.
 */
$seasonTitleId ??= 0;
$seasonOrderMenus ??= false;
$seasonInfo ??= false;
$seasonDoneIndex ??= null;
$seasonDoneAttrs ??= '';
$seasonUndoVals ??= '';
$menus = $seasonOrderMenus && $seasonTitleId > 0 && !$seasonInfo;
// The columns of the card, which the Order tab shows too.
$columns = $menus || $seasonInfo;
$plexColumn = $columns && array_any($seasonTable['rows'], static fn(array $line): bool => ($line['inPlex'] ?? '') !== '');
$usersColumn = $columns && ($seasonTable['rows'][0]['usedBy'] ?? []) !== [];
$elsewhere = $columns ? $seasonTable['elsewhere'] ?? [] : [];
$seasonDates = isset($dateFormatter) && $dateFormatter instanceof DateFormatter ? $dateFormatter : new DateFormatter();
?>
<div class="pm-season-block<?= $seasonInfo ? ' pm-season-block--info' : '' ?>"<?= $seasonInfo ? '' : ' data-season-block data-on-mount="review-matches.seasons-mount"' ?>>
    <?php if (!$columns): ?>
        <p class="pm-season-marks" data-season-marks></p>
    <?php endif; ?>
    <?php if ($menus && HelpTipCallout::of($helpTipCallout ?? null)->shows(HelpTip::EpisodeOrderNames)): ?>
        <?= Callout::html('Click an order\'s name to set it in Tabularr or in Plex, or to compare its episodes.', CalloutTone::Guide, Icon::Guide, small: true, extra: 'pm-order-tip', tip: HelpTip::EpisodeOrderNames) ?>
    <?php endif; ?>
    <div class="pm-seasons-box">
        <table class="pm-seasons<?= $columns ? ' pm-seasons--orders' : '' ?>">
            <thead>
            <tr>
                <th scope="col" class="pm-seasons__name">Episodes in Each Season</th>
                <?php if ($columns): ?>
                    <?php if ($usersColumn): ?><th scope="col" class="pm-seasons__users">Used By</th><?php endif; ?>
                    <?php // "as on Disk" stays together, so the heading breaks after "Same Number" in its narrow column.?>
                    <th scope="col" class="pm-seasons__fit">Same Number as&nbsp;on&nbsp;Disk</th>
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
                <tr<?= $columns && ($line['used'] ?? false) ? ' class="is-used"' : '' ?> data-season-row="<?= ViewEscape::escape(implode(' ', $line['keys'])) ?>" data-season-name="<?= ViewEscape::escape($line['label']) ?>">
                    <th scope="row" class="pm-seasons__name">
                        <?php if ($menuId !== ''): ?>
                            <button type="button" class="pm-seasons__label pm-seasons__pick pm-seasons__pick--menu" aria-haspopup="menu" aria-expanded="false" aria-controls="<?= ViewEscape::escape($menuId) ?>" data-action="review-matches.order-menu"<?= $rowIndex === $seasonDoneIndex ? $seasonDoneAttrs : '' ?>><span class="pm-seasons__pick-name"><?php if (($line['provider'] ?? '') !== ''): ?><?= ViewEscape::escape($line['provider'] ?? '') ?> <?php endif; ?><?= ViewEscape::name($line['own'] ?? $line['label']) ?></span><?= Icon::OpensMenu->html('pm-seasons__caret') ?></button>
                        <?php elseif ($wish !== '' && $seasonTitleId > 0 && !$seasonInfo): ?>
                            <button type="button" class="pm-seasons__label pm-seasons__pick" data-action="set-episode-order.open-dialog" data-set-order-mode="set" data-set-order-titles="<?= (int) $seasonTitleId ?>" data-set-order-wish="<?= ViewEscape::escape($wish) ?>" data-tooltip="<?= ViewEscape::escape('Opens Set Episode Order in Plex with ' . $line['label'] . ' chosen') ?>"><?= ViewEscape::name($line['label']) ?></button>
                        <?php else: ?>
                            <span class="pm-seasons__label"><?= ViewEscape::name($line['label']) ?></span>
                        <?php endif; ?>
                        <?php if ($line['best']): ?> <small data-tooltip="The TMDB order with the most files at the same episode number">Closest</small><?php endif; ?> <small class="pm-seasons__tag" data-season-tag></small>
                    </th>
                    <?php if ($columns): ?>
                        <?php if ($usersColumn): ?>
                            <td class="pm-seasons__users"><span class="pm-users"><?php foreach ($line['usedBy'] ?? [] as $user): ?><span class="pm-users__slot"<?= $user === null ? '' : ' data-tooltip="' . ViewEscape::escape($user->why) . '"' ?>><?= $user === null ? '' : $user->appIconHtml() ?></span><?php endforeach; ?></span></td>
                        <?php endif; ?>
                        <td class="pm-seasons__fit<?= ($line['fits'] ?? false) ? ' is-all' : '' ?>"><?= ViewEscape::escape($line['fit'] ?? '') ?></td>
                        <?php if ($plexColumn): ?>
                            <?php $plexTip = $tvdbRow ? EpisodeOrderLine::tvdbInPlexTooltip($seasonDates) : ''; ?>
                            <td class="pm-seasons__plex"<?= $plexTip === '' ? '' : ' data-tooltip="' . ViewEscape::escape($plexTip) . '"' ?>><?= ViewEscape::escape($tvdbRow ? EpisodeOrderLine::tvdbInPlexText($seasonDates) : ($line['inPlex'] ?? '')) ?></td>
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
    <?php if ($elsewhere !== []): ?>
        <ul class="pm-users-elsewhere">
            <?php foreach ($elsewhere as $user): ?>
                <li class="pm-users-elsewhere__item"><?= $user->appIconHtml() ?><span><?= ViewEscape::escape($user->why) ?></span></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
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
            <?php elseif ($rowIndex === $seasonDoneIndex && $seasonUndoVals !== ''): ?>
                <button type="button" class="menu-item" role="menuitem" data-row-action="undo-use" hx-post="/ui/title/<?= (int) $seasonTitleId ?>/episode-orders/undo-use"
                        hx-vals="<?= ViewEscape::escape($seasonUndoVals) ?>"
                        hx-target="closest [data-match-target]" hx-swap="outerHTML" hx-indicator="closest [data-match-target]">Undo Set in Tabularr</button>
            <?php elseif ($line['inUse'] ?? false): ?>
                <div class="menu-item menu-item--described" role="menuitem" aria-disabled="true"><span class="menu-item-label">Set in Tabularr<span class="menu-item-description">Tabularr numbers this series by it already.</span></span></div>
            <?php else: ?>
                <button type="button" class="menu-item" role="menuitem" data-row-action="use-order" hx-post="/ui/title/<?= (int) $seasonTitleId ?>/episode-orders/use"
                        hx-vals="<?= ViewEscape::escape(Json::encodeValue(['from' => 'review', 'at' => 'menu', 'service' => $line['service'] ?? '', 'order' => $line['value'] ?? '']) ?? '{}') ?>"
                        hx-target="closest [data-match-target]" hx-swap="outerHTML" hx-indicator="closest [data-match-target]">Set in Tabularr</button>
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

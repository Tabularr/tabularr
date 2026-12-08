<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\Json;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\EpisodeOrderUser;
use App\Web\Presenters\Logo;
use App\Web\Presenters\ViewEscape;

/**
 * One series' season table: on Compare Providers the counts of the comparison's marks above it,
 * then a row name column of one width that stays in place, and every season in a column of one
 * width, packed to the left, inside a box that scrolls sideways. Each row
 * carries the keys the comparison picker names it by and each cell its count, so
 * `app/review-matches-seasons` marks the cells that differ and writes the counts without asking the
 * server. The name of an order a media server can set for the series opens Set Episode Order on
 * that server with that order chosen, Plex's first.
 *
 * In an Episode Matching card, `$seasonPicks` is true: each order's name is a button that opens
 * the card on that order, which washes its row in the accent highlight, and clicked again closes
 * it, so the order the card's panels are about is the washed row and no row is ever bold. The tip
 * that says so stands once before the first card, in `review-matches-orders.php`. A name that
 * starts with TMDB or TVDB has that provider's small square mark before it, inside the line's own
 * height, so the two providers' orders can be told apart at a glance. Each
 * order's name is isolated, because a TMDB episode group's name is written by anyone on TMDB and
 * may run right to left. The columns after the names say which apps use each order, how many
 * files each order holds at their own numbers, TheTVDB's row included, and whether each media
 * server that holds the series offers it, In Plex and then In Jellyfin or In Emby for each of those
 * servers,
 * so a person sees why the best one wins. Closest on a card or the Order tab is the order of either
 * provider that {@see EpisodeOrderReviewRow::closestOf()} chose, and on Compare Providers, whose rows
 * name no provider, the closest TMDB order. Used By puts the icon of each app on the row of the
 * order it uses, Tabularr's, Sonarr's, and each media server's, side by side and centered in the
 * column in that order with no gap kept for an app that uses another order, so icons in one row
 * mean the apps agree, and each icon's tooltip says why the app uses that order. The apps whose order has no row are named in a line under the table.
 * The card's table draws no marks above it, because its columns and the blue cells say what they
 * would.
 *
 * On a series' Order tab, `$seasonInfo` is true: the table shows the same three columns and the
 * Closest mark as the card's, but each order's name is plain text, with no
 * menu, no tip, and no button, because the tab only shows where the series stands and Metadata
 * Matches is where a person chooses an order. No comparison is marked in it, because the tab has
 * no comparison picker.
 *
 * Each media server's column says what that server shows of the series on the row of the order it
 * uses, in place of whether it offers that order: how many files it shows as the wrong episode and
 * as none, each on a line of its own so a number never wraps apart from its word, All right, or Not
 * read yet. On a card, a cell with wrong files is a button that opens that server's Set Episode
 * Order over the page on the order it shows now, as the note's line for a server does.
 *
 * @var array{seasons: list<int>, rows: list<array{label: string, provider?: string, own?: string, keys: list<string>, best: bool, cells: list<int>, wish?: string, wishConnection?: string, wishServer?: string, fit?: string, fits?: bool, inPlex?: string, plexNow?: string, inDisplay?: list<string>, plexShows?: array{values: list<string>, connection: string, type: string, wrong: bool}|null, displayShows?: list<array{values: list<string>, connection: string, type: string, wrong: bool}|null>, usedBy?: list<EpisodeOrderUser>, tvdb?: bool, inUse?: bool, service?: string, value?: string}>, elsewhere?: list<EpisodeOrderUser>, plexColumn?: bool, displayServers?: list<array{label: string, name: string}>} $seasonTable
 * @var int $seasonTitleId The series the orders belong to, which a row that names an order opens the dialog for.
 * @var bool $seasonPicks Whether each order's name opens the card on it and the order columns show.
 * @var int|null $seasonCardLine The line of the order the card is open on, whose row is washed, or null for a closed card.
 * @var list<string> $seasonCardOrders What a click on each line's name sends, by line.
 * @var bool $seasonInfo Whether the order columns show with no button, on the Order tab.
 */
$seasonTitleId ??= 0;
$seasonPicks ??= false;
$seasonCardLine ??= null;
$seasonCardOrders ??= [];
$seasonInfo ??= false;
$picks = $seasonPicks && $seasonTitleId > 0 && !$seasonInfo;
// The columns of the card, which the Order tab shows too.
$columns = $picks || $seasonInfo;
// In Plex stands while a Plex server shows the series, TheTVDB's rows included, whose words the view gives.
$plexColumn = $columns && (($seasonTable['plexColumn'] ?? false) || array_any($seasonTable['rows'], static fn(array $line): bool => ($line['inPlex'] ?? '') !== ''));
// Each Jellyfin or Emby server that holds the series has a column of its own after In Plex, once a
// sync has stored the orders it offers, and the keys stay the places of the rows' `inDisplay` cells.
$displayColumns = $columns ? array_filter(
    $seasonTable['displayServers'] ?? [],
    static fn(int $column): bool => array_any($seasonTable['rows'], static fn(array $line): bool => ($line['inDisplay'][$column] ?? '') !== ''),
    ARRAY_FILTER_USE_KEY,
) : [];
// Used By is as wide as its widest row, the row with the most apps, so no row's icons reach the next column.
$usersIcons = max([0, ...array_map(static fn(array $line): int => count($line['usedBy'] ?? []), $seasonTable['rows'])]);
$usersColumn = $columns && $usersIcons > 0;
$elsewhere = $columns ? $seasonTable['elsewhere'] ?? [] : [];
// A media server's cell on the row of its order: its values one to a line, each kept whole, and on a card a button to its Set Episode Order where it shows files wrong.
$serverCell = static function (bool $wrong, string $connection, string $type, string ...$values) use ($picks, $seasonTitleId): string {
    $text = implode('<br>', array_map(static fn(string $value): string => ViewEscape::escape(str_replace(' ', "\u{a0}", $value)), $values));
    if (!$wrong) {
        return $text;
    }
    if (!$picks || $connection === '') {
        return '<span class="pm-reach__wrong">' . $text . '</span>';
    }

    return '<button type="button" class="btn btn--link btn--inline" data-action="set-episode-order.open-dialog" data-set-order-mode="set" data-set-order-titles="' . (int) $seasonTitleId . '" data-set-order-wish="now" data-set-order-connection="' . ViewEscape::escape($connection) . '"'
        . ' data-tooltip="' . ViewEscape::escape(sprintf('Shows these files in Set Episode Order in %s, and what fixes them', $type !== '' ? $type : 'Media Servers')) . '" data-server-shows><span class="pm-reach__wrong">' . $text . '</span></button>';
};
$seasonDates = isset($dateFormatter) && $dateFormatter instanceof DateFormatter ? $dateFormatter : new DateFormatter();
?>
<div class="pm-season-block<?= $seasonInfo ? ' pm-season-block--info' : '' ?>"<?= $seasonInfo ? '' : ' data-season-block data-on-mount="review-matches.seasons-mount"' ?>>
    <?php if (!$columns): ?>
        <p class="pm-season-marks" data-season-marks></p>
    <?php endif; ?>
    <div class="pm-seasons-box">
        <table class="pm-seasons<?= $columns ? ' pm-seasons--orders' : '' ?>"<?= $usersColumn ? ' style="--pm-users-icons: ' . $usersIcons . '"' : '' ?>>
            <thead>
            <tr>
                <th scope="col" class="pm-seasons__name">Episodes in Each Season</th>
                <?php if ($columns): ?>
                    <?php if ($usersColumn): ?><th scope="col" class="pm-seasons__users">Used By</th><?php endif; ?>
                    <th scope="col" class="pm-seasons__fit" data-tooltip="How many files on disk have the same season and episode number in this order">Matches on Disk</th>
                    <?php if ($plexColumn): ?><th scope="col" class="pm-seasons__plex">In Plex</th><?php endif; ?>
                    <?php foreach ($displayColumns as $displayColumn): ?><th scope="col" class="pm-seasons__plex" data-tooltip="<?= ViewEscape::escape('Whether ' . $displayColumn['name'] . ' offers each order under Display order') ?>"><?= ViewEscape::escape($displayColumn['label']) ?></th><?php endforeach; ?>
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
                // The first row is On Disk, so the row of line n is row n + 1.
                $lineIndex = $rowIndex - 1;
                $pick = $picks && ($line['service'] ?? '') !== '' ? ($seasonCardOrders[$lineIndex] ?? '') : '';
                $isCard = $picks && $seasonCardLine !== null && $lineIndex === $seasonCardLine;
                // On a card, the mark of the provider an order's name starts with, TMDB's or TVDB's.
                $mark = '';
                if ($picks) {
                    $named = ($line['provider'] ?? '') !== '' ? ($line['provider'] ?? '') . ' ' : $line['label'];
                    $mark = match (true) {
                        str_starts_with($named, 'TMDB ') => Logo::html('tmdb', class: 'pm-seasons__mark'),
                        str_starts_with($named, 'TVDB ') => Logo::html('tvdb', class: 'pm-seasons__mark'),
                        default                          => '',
                    };
                }
                ?>
                <tr<?= $isCard ? ' class="is-card-order"' : ($rowIndex === 0 ? ' class="pm-seasons__disk"' : '') ?> data-season-row="<?= ViewEscape::escape(implode(' ', $line['keys'])) ?>" data-season-name="<?= ViewEscape::escape($line['label']) ?>">
                    <th scope="row" class="pm-seasons__name">
                        <?php // The name and its tags share one line, where a long name ends in an ellipsis and the tags stay whole.?>
                        <span class="pm-seasons__name-line"><?php if ($pick !== ''): ?>
                            <button type="button" class="pm-seasons__label pm-seasons__pick pm-seasons__pick--card" aria-pressed="<?= $isCard ? 'true' : 'false' ?>" hx-get="/partials/title/<?= (int) $seasonTitleId ?>/episode-order-card" hx-vals="<?= ViewEscape::escape(Json::encodeValue(['card_order' => $isCard ? '' : $pick]) ?? '{}') ?>"
                                    hx-target="closest [data-match-target]" hx-swap="outerHTML" hx-sync="closest [data-match-target]:replace" data-action="review-matches.card-order"
                                    data-tooltip="<?= ViewEscape::escape(($isCard ? 'Closes what ' : 'Shows what ') . $line['label'] . ' would do') ?>"><span class="pm-seasons__pick-name"><?= $mark ?><?php if (($line['provider'] ?? '') !== ''): ?><?= ViewEscape::escape($line['provider'] ?? '') ?> <?php endif; ?><?= ViewEscape::name($line['own'] ?? $line['label']) ?></span></button>
                        <?php elseif ($wish !== '' && $seasonTitleId > 0 && !$seasonInfo): ?>
                            <button type="button" class="pm-seasons__label pm-seasons__pick" data-action="set-episode-order.open-dialog" data-set-order-mode="set" data-set-order-titles="<?= (int) $seasonTitleId ?>" data-set-order-wish="<?= ViewEscape::escape($wish) ?>"<?= ($line['wishConnection'] ?? '') !== '' ? ' data-set-order-connection="' . ViewEscape::escape($line['wishConnection'] ?? '') . '"' : '' ?> data-tooltip="<?= ViewEscape::escape('Opens Set Episode Order in ' . (($line['wishServer'] ?? '') !== '' ? $line['wishServer'] ?? '' : 'Plex') . ' with ' . $line['label'] . ' chosen') ?>"><?= $mark ?><?= ViewEscape::name($line['label']) ?></button>
                        <?php else: ?>
                            <span class="pm-seasons__label"<?= mb_strlen($line['label']) > 30 ? ' data-tooltip="' . ViewEscape::escape($line['label']) . '"' : '' ?>><?= $mark ?><?= ViewEscape::name($line['label']) ?></span>
                        <?php endif; ?><?php if ($line['best']): ?> <small data-tooltip="<?= ViewEscape::escape(isset($line['provider']) ? EpisodeOrderReviewRow::CLOSEST_TOOLTIP : 'The TMDB order with the most files at the same episode number') ?>">Closest</small><?php endif; ?> <small class="pm-seasons__tag" data-season-tag></small></span>
                    </th>
                    <?php if ($columns): ?>
                        <?php if ($usersColumn): ?>
                            <td class="pm-seasons__users"><span class="pm-users"><?php foreach ($line['usedBy'] ?? [] as $user): ?><span class="pm-users__app" data-tooltip="<?= ViewEscape::escape($user->why) ?>"><?= $user->appIconHtml() ?></span><?php endforeach; ?></span></td>
                        <?php endif; ?>
                        <td class="pm-seasons__fit<?= ($line['fits'] ?? false) ? ' is-all' : '' ?>"><?= ViewEscape::escape($line['fit'] ?? '') ?></td>
                        <?php if ($plexColumn): ?>
                            <?php $plexTip = $tvdbRow ? EpisodeOrderLine::tvdbInPlexTooltip($seasonDates) : ''; ?>
                            <?php if (($line['plexShows'] ?? null) !== null): ?>
                                <td class="pm-seasons__plex"><?= $serverCell($line['plexShows']['wrong'], $line['plexShows']['connection'], $line['plexShows']['type'], ...$line['plexShows']['values']) ?></td>
                            <?php else: ?>
                                <td class="pm-seasons__plex"<?= $plexTip === '' ? '' : ' data-tooltip="' . ViewEscape::escape($plexTip) . '"' ?>><?= ViewEscape::escape($tvdbRow ? EpisodeOrderLine::tvdbInPlexText($seasonDates) : ($line['inPlex'] ?? '')) ?></td>
                            <?php endif; ?>
                        <?php endif; ?>
                        <?php foreach ($displayColumns as $column => $displayColumn): ?>
                            <?php $shows = $line['displayShows'][$column] ?? null; ?>
                            <td class="pm-seasons__plex"><?= $shows !== null ? $serverCell($shows['wrong'], $shows['connection'], $shows['type'], ...$shows['values']) : ViewEscape::escape($line['inDisplay'][$column] ?? '') ?></td>
                        <?php endforeach; ?>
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
</div>

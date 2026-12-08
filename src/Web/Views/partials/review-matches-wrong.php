<?php

declare(strict_types=1);

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\TitlePage;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\SettingsPath;
use App\Core\Utils\TitleYear;
use App\Library\EpisodeGuard\ShownEpisodeKind;
use App\Library\EpisodeGuard\ShownEpisodeRow;
use App\Web\Config\Icon;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\MiddleCut;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ReviewMatchesQuery;
use App\Web\Presenters\RowMenu;
use App\Web\Presenters\ServiceMark;
use App\Web\Presenters\ViewEscape;

/**
 * The views of Media Server Matching in Metadata Matches: the files a media server shows as another episode or
 * matched to none, and Hidden's list of the files a person hid there, which offers Unhide in place of Hide.
 * The kind toggle and Export Table as CSV are in the toolbar the content partial draws.
 *
 * The table reads as a list of episodes under their series. A heading row names each series once,
 * at the size of a title on Potential Match, with how many files of it the view holds, which `seriesFiles`
 * counts across every page, and Hide All at the right edge, in line with each row's Hide. A series
 * whose files the page's order parts has a heading over each run of them. Each file is one row:
 * its season and episode number in a code token, then the name of the episode the file holds, in
 * bold, over the file's name in small muted type, then what the media server shows, after the
 * server's logo. The file's name stays on one line, cut in the middle with its whole name in the
 * hover, because two files of one episode, such as two copies in two libraries, differ only by
 * it. What the server shows is in orange, the one color kept for a media server that shows files
 * wrong, when it is another episode, and "No episode" in muted italics when the server matched the
 * file to none, with the server and the time Tabularr found it in the hover. Open and Hide are
 * icon buttons with their names in their hovers, so every row is the same height. Every hover is
 * the app's tooltip, `data-tooltip`, and each sentence in one is short.
 *
 * Hide, Hide All, and Unhide swap nothing. Their answer asks `app/review-matches-refill` to draw the
 * same page again in place, so the later rows move up into the place of the rows they took off,
 * and the page before it is drawn when the page shown is now past the last.
 *
 * @var array{wrong: list<array{row: ShownEpisodeRow, link: string}>, seriesFiles?: array<int, int>, groups: array<string, int>, series: string} $review
 * @var ReviewMatchesQuery $query
 * @var \App\Core\Utils\DateFormatter|null $dateFormatter
 */

$dateFormatter = $dateFormatter ?? null;
$hiddenFiles = $query->isHiddenFiles();
$seriesFiles = $review['seriesFiles'] ?? [];
// The page's files in runs of one series, in the page's order.
/** @var list<list<array{row: ShownEpisodeRow, link: string}>> $runs */
$runs = [];
foreach ($review['wrong'] as $item) {
    $last = array_key_last($runs);
    if ($last !== null && $runs[$last][0]['row']->titleId === $item['row']->titleId) {
        $runs[$last][] = $item;
        continue;
    }
    $runs[] = [$item];
}
$hideAllVals = Json::encodeValue(['from' => 'review', 'group' => $query->group]) ?? '{}';
?>
<?php if ($review['series'] !== ''): ?>
    <p class="pm-narrowed" id="review-matches-narrowed">
        <button type="button" class="chip" hx-get="<?= ViewEscape::escape($query->url(['title' => 0], partial: true)) ?>" hx-target="#review-matches" hx-swap="innerHTML" aria-label="<?= ViewEscape::escape('Show the files of every series, not of ' . $review['series'] . ' alone') ?>">Series: <?= ViewEscape::escape($review['series']) ?> <?= Icon::Close->html() ?></button>
    </p>
<?php endif; ?>
<?php if ($review['wrong'] === []): ?>
    <?php
    $shownKind = ShownEpisodeKind::tryFrom($query->group);
    [$emptyTitle, $emptyHint] = match (true) {
        $hiddenFiles && $query->search !== '' => ['No hidden file of a series that matches “' . $query->search . '” is listed here.', 'The search looks in each series\' name, year, and folder name. Clear the search field to list every hidden file.'],
        $hiddenFiles => ['No files are hidden.', 'Hide a file on Media Server: Wrong Episodes or Media Server: Order Pending to put it out of the way while the media server shows it wrong in the same way.'],
        $review['groups'] === [] => ['Shows Another Episode and Not Matched are turned off.', 'Turn one on in the Title Matching section of ' . SettingsPath::Metadata->value . ' to list its files here.'],
        $query->search !== '' => ['No file of a series that matches “' . $query->search . '” is listed here.', 'The search looks in each series\' name, year, and folder name. Clear the search field to list the files of every series.'],
        $review['series'] !== '' && array_sum($review['groups']) === 0 => ['No media server shows a wrong episode of ' . $review['series'] . '.', 'Remove the filter to list the files of every series.'],
        $shownKind !== null => ['No file is listed under ' . $shownKind->label() . '.', ''],
        count($review['groups']) < count(ShownEpisodeKind::cases()) => ['No media server shows a wrong episode of the kind turned on.', 'The Title Matching section of ' . SettingsPath::Metadata->value . ' turns the other kind on.'],
        default => ['No media server shows a wrong episode.', 'A sync holds each episode a media server shows against the one the file holds, and lists here those that differ.'],
    };
    ?>
    <?= EmptyState::html($emptyTitle, $emptyHint, icon: Icon::ReviewMatches) ?>
<?php else: ?>
    <p class="pm-sub"><?= OptionName::html('On Disk') ?> names the episode at the file's season and episode number, as Tabularr matched it on TMDB or TVDB, over the file's name, and <?= OptionName::html('The Media Server Shows') ?> names the episode the media server shows for the file, after the server's logo.</p>
    <div class="card card--flush pm-table-card">
        <table class="data-table data-table--inset data-table--fixed pm-wrong-table">
            <colgroup><col class="pm-wrong-col--episode"><col><col class="pm-wrong-col--shows"><col class="pm-wrong-col--act"></colgroup>
            <thead><tr><th scope="col">Episode</th><th scope="col">On Disk</th><th scope="col">The Media Server Shows</th><th scope="col" class="data-table__actions"><span class="sr-only">Open or Hide the File</span></th></tr></thead>
            <?php foreach ($runs as $run): ?>
                <?php
                $head = $run[0]['row'];
                $seriesName = TitleYear::name($head->title, $head->year);
                ?>
                <tbody class="pm-wrong-series" data-morph-key="series-<?= (int) $head->titleId ?>">
                <tr class="pm-wrong-head">
                    <th colspan="4" scope="rowgroup">
                        <div class="pm-wrong-head__in">
                            <a class="pm-wrong-head__name" href="<?= ViewEscape::escape(TitlePage::path($head->titleId, $head->title)) ?>" data-tooltip="<?= ViewEscape::escape($seriesName) ?>"><?= ViewEscape::name($seriesName) ?></a>
                            <span class="pm-wrong-head__count"><?= ViewEscape::escape(CountFormatter::withNoun($seriesFiles[$head->titleId] ?? count($run), 'file', 'files')) ?></span>
                            <?php if (!$hiddenFiles): ?>
                                <button type="button" class="btn btn--sm btn--ghost pm-wrong-head__hide" hx-post="/ui/title/<?= (int) $head->titleId ?>/wrong-episodes/hide" hx-vals="<?= ViewEscape::escape($hideAllVals) ?>"
                                        hx-target="closest tbody" hx-swap="outerHTML"
                                        data-tooltip="Hide every file of this series listed here"><?= Icon::HideHidden->html() ?> Hide All</button>
                            <?php endif; ?>
                        </div>
                    </th>
                </tr>
                <?php foreach ($run as ['row' => $row, 'link' => $link]): ?>
                    <?php
                    $another = $row->kind === ShownEpisodeKind::Another && $row->shows !== '' && !$row->showsFileName();
                    $found = $dateFormatter !== null ? $dateFormatter->event($row->since) : $row->since;
                    $showsTip = match (true) {
                        $another => $row->connectionName . ' shows ' . $row->shows . '. Found ' . $found . '.',
                        $row->showsFileName() => ConnectionTypeCatalog::label($row->service) . " shows the file's name rather than an episode. Found " . $found . '.',
                        default => $row->connectionName . ' matches the file to no episode. Found ' . $found . '.',
                    };
                    ?>
                    <tr<?= RowMenu::row('review-title', $row->title . ' ' . $row->numberLabel()) ?> data-morph-key="file-<?= (int) $row->rowId ?>">
                        <td><code class="code-token code-token--clip"><span class="pm-wrong-code"><?= ViewEscape::escape($row->numberLabel()) ?></span></code></td>
                        <td>
                            <div class="pm-wrong-disk">
                                <span class="pm-wrong-holds" data-tooltip="<?= ViewEscape::escape($row->holds) ?>"><?= ViewEscape::escape($row->holds) ?></span>
                                <?php if ($row->fileName !== ''): ?>
                                    <span class="pm-wrong-file" data-tooltip="<?= ViewEscape::escape($row->fileName) ?>"><?= MiddleCut::html($row->fileName) ?></span>
                                <?php else: ?>
                                    <span class="pm-wrong-file">The media server names no file Tabularr knows for this episode.</span>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td>
                            <span class="pm-wrong-shows<?= $another ? '' : ' pm-wrong-shows--none' ?>" data-tooltip="<?= ViewEscape::escape($showsTip) ?>">
                                <?= ServiceMark::html($row->service, 'sm') ?>
                                <span class="pm-wrong-shows__text"><?= ViewEscape::escape($another ? $row->shows : 'No episode') ?></span>
                            </span>
                        </td>
                        <td class="data-table__actions">
                            <span class="pm-wrong-act">
                                <?php if ($link !== ''): ?>
                                    <a class="btn btn--sm btn--icon btn--ghost" href="<?= ViewEscape::escape($link) ?>" target="_blank" rel="noreferrer noopener" data-row-action="open"
                                       data-tooltip="<?= ViewEscape::escape('Open in ' . $row->connectionName) ?>" aria-label="<?= ViewEscape::escape('Open in ' . $row->connectionName) ?>"><?= Icon::OpenOnSite->html() ?></a>
                                <?php endif; ?>
                                <?php if ($hiddenFiles): ?>
                                    <button type="button" class="btn btn--sm btn--icon btn--ghost" data-row-action="hide" data-row-icon="preview" hx-post="/ui/wrong-episodes/<?= (int) $row->rowId ?>/unhide" hx-target="closest tr" hx-swap="outerHTML"
                                            data-tooltip="List this file under Media Server Matching again" aria-label="Unhide"><?= Icon::Preview->html() ?></button>
                                <?php else: ?>
                                    <button type="button" class="btn btn--sm btn--icon btn--ghost" data-row-action="hide" data-row-icon="hide-hidden" hx-post="/ui/wrong-episodes/<?= (int) $row->rowId ?>/hide" hx-target="closest tr" hx-swap="outerHTML"
                                            data-tooltip="Hide this file while the server shows it wrong in the same way" aria-label="Hide"><?= Icon::HideHidden->html() ?></button>
                                <?php endif; ?>
                            </span>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            <?php endforeach; ?>
        </table>
    </div>
<?php endif; ?>

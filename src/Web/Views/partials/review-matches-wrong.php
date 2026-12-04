<?php

declare(strict_types=1);

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\TitlePage;
use App\Core\Utils\SettingsPath;
use App\Core\Utils\TitleYear;
use App\Library\EpisodeGuard\ShownEpisodeKind;
use App\Library\EpisodeGuard\ShownEpisodeRow;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\MiddleCut;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ReviewMatchesQuery;
use App\Web\Presenters\RowMenu;
use App\Web\Presenters\ViewEscape;

/**
 * The views of Media Server Episodes in Metadata Matches: the files a media server shows as another episode or
 * matched to none, and Hidden's list of the files a person hid there, which offers Unhide in place of Hide.
 * The kind toggle and Export Table as CSV are in the toolbar the content partial draws. The
 * table's columns keep set widths and short text never wraps, so a narrow window scrolls the
 * table inside its card. The file's name stays on one line, cut in the middle with its whole name
 * in the tooltip, because two files of one episode, such as two copies in two libraries, differ only by
 * it. The Status column holds the kind as a badge, orange, the one color kept for a media server
 * that shows files wrong, with the time Tabularr found it in the badge's tooltip, so It Shows holds
 * only what the server shows, and a file the server matched to no episode says No episode there
 * with the name the server shows in its tooltip. A usual row is one line.
 *
 * @var array{wrong: list<array{row: ShownEpisodeRow, link: string}>, groups: array<string, int>, series: string} $review
 * @var ReviewMatchesQuery $query
 * @var \App\Core\Utils\DateFormatter|null $dateFormatter
 */

$dateFormatter = $dateFormatter ?? null;
$hiddenFiles = $query->isHiddenFiles();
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
        $hiddenFiles => ['No files are hidden.', 'Hide a file on Wrong Episodes or Waiting for Episode Matching to put it out of the way while the media server shows it wrong in the same way.'],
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
    <p class="pm-sub"><?= OptionName::html('File Holds') ?> names the episode at the file's season and episode number, as Tabularr matched it on TMDB or TVDB, and <?= OptionName::html('It Shows') ?> names the episode the media server shows for the file.</p>
    <div class="card card--flush pm-table-card">
        <div class="pm-wrong-frame">
        <table class="data-table data-table--inset data-table--fixed data-table--roomy pm-wrong-table">
            <thead><tr><th class="pm-wrong-col--series">Series</th><th class="pm-wrong-col--episode">Episode</th><th>File</th><th class="pm-wrong-col--holds">File Holds</th><th class="pm-wrong-col--server">Media Server</th><th class="pm-wrong-col--shows">It Shows</th><th class="pm-wrong-col--status">Status</th><th class="data-table__actions pm-wrong-col--act"></th></tr></thead>
            <tbody>
            <?php foreach ($review['wrong'] as ['row' => $row, 'link' => $link]): ?>
                <tr<?= RowMenu::row('review-title', $row->title . ' ' . $row->numberLabel()) ?>>
                    <td><a class="pm-link" href="<?= ViewEscape::escape(TitlePage::path($row->titleId, $row->title)) ?>"><?= ViewEscape::escape(TitleYear::name($row->title, $row->year)) ?></a></td>
                    <td class="data-table__mono"><?= ViewEscape::escape($row->numberLabel()) ?></td>
                    <?php if ($row->fileName !== ''): ?>
                        <td class="pm-wrong-file" title="<?= ViewEscape::escape($row->fileName) ?>"><?= MiddleCut::html($row->fileName) ?></td>
                    <?php else: ?>
                        <td class="data-table__muted" title="The media server names no file Tabularr knows for this episode">Not known</td>
                    <?php endif; ?>
                    <td><?= ViewEscape::escape($row->holds) ?></td>
                    <td><?= ViewEscape::escape($row->connectionName) ?></td>
                    <?php if ($row->showsFileName()): ?>
                        <td><span class="data-table__muted" title="<?= ViewEscape::escape(ConnectionTypeCatalog::label($row->service) . ' shows the file name, ' . $row->shows . ', rather than an episode.') ?>">No episode</span></td>
                    <?php else: ?>
                        <td><?= $row->shows !== '' ? ViewEscape::escape($row->shows) : '<span class="data-table__muted">No episode</span>' ?></td>
                    <?php endif; ?>
                    <td><?= Badge::html($row->kind->label(), BadgeTone::Warning, small: true, attributes: ['title' => 'Tabularr found this ' . ($dateFormatter !== null ? $dateFormatter->event($row->since) : $row->since) . '.']) ?></td>
                    <td class="data-table__actions">
                        <?php if ($link !== ''): ?>
                            <a class="btn btn--sm" href="<?= ViewEscape::escape($link) ?>" target="_blank" rel="noreferrer noopener" data-row-action="open" data-row-label="<?= ViewEscape::escape('Open in ' . $row->connectionName) ?>">Open</a>
                        <?php endif; ?>
                        <?php if ($hiddenFiles): ?>
                            <button type="button" class="btn btn--sm" data-row-action="hide" data-row-icon="preview" hx-post="/ui/wrong-episodes/<?= (int) $row->rowId ?>/unhide" hx-target="closest tr" hx-swap="outerHTML"
                                    title="List this file on Wrong Episodes or Waiting for Episode Matching again">Unhide</button>
                        <?php else: ?>
                            <button type="button" class="btn btn--sm" data-row-action="hide" data-row-icon="hide-hidden" hx-post="/ui/wrong-episodes/<?= (int) $row->rowId ?>/hide" hx-target="closest tr" hx-swap="outerHTML"
                                    title="Keep it off this list while the media server shows it wrong in the same way">Hide</button>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </div>
<?php endif; ?>

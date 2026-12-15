<?php

declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Database\TitleSearch;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\CompareRecordRow;
use App\Web\Presenters\CompareSeasonsRow;
use App\Web\Presenters\CompareSide;
use App\Web\Presenters\CompareTitleRow;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\EpisodeMatchingPlace;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\MatchesMenu;
use App\Web\Presenters\MatchesNote;
use App\Web\Presenters\MatchesViewName;
use App\Web\Presenters\ProviderCredit;
use App\Web\Presenters\ProviderMark;
use App\Web\Presenters\ReviewMatchesQuery;
use App\Web\Presenters\RowMenu;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\SiteIdLink;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;

/**
 * One page of a view of Compare Providers: the switch between the two sides, the view's name,
 * the count of the whole view on the side shown, whatever narrows its rows, and what it lists, its toggles on the left and its search on the right, its table or its
 * season tables, what the view cannot tell, and the pager.
 *
 * The switch is a pair of links, because the Matches list counts the side on screen and the page
 * draws it again. Every table runs across the page and has packed columns of set widths, with one
 * column that takes the room left, so a short text such as an ID never wraps, and a window
 * narrower than the columns scrolls the table inside its card while its buttons stay at the right
 * edge. An ID cell shows only the number, because the heading names the column's site, with a small
 * button after a record's own ID that opens its page there, and an empty one reads "No record".
 *
 * Each button that opens TMDB or TheTVDB opens it in a new tab, at the address
 * {@see \App\MetadataProvider\Support\MetadataProviderTitlePage} gives, and its name is also its
 * tooltip, because below 1,200 pixels the buttons in a table show only their icons.
 *
 * Nothing on the page asks TMDB or TheTVDB anything: every row is read from what a scan keeps.
 *
 * A series of Different Seasons has Open in Episode Matching beside its site buttons, which opens its
 * card on Episode Matching in the same tab, because a series' episode order is changed only there,
 * and a series no view of Episode Matching lists says why under its IDs instead.
 *
 * @var array{titles: list<CompareTitleRow>, records: list<CompareRecordRow>, seasons: list<CompareSeasonsRow>, names: array{other: int, none: int}, undecided: int, total: int, whole?: int, page: int, pages: int, available: bool, error: string, hasType?: string, lacksType?: string} $review
 * @var ReviewMatchesQuery $query
 * @var string $noteHtml each note's HTML, which the note's own code escapes as it builds it, because a
 *      note may end in a link to another view
 */

$side = $query->side;
$has = $side->hasLabel();
$lacks = $side->lacksLabel();
$total = Cast::toInt($review['total']);
$page = Cast::toInt($review['page']);
$view = $query->view;
$searchText = $query->search;
// The provider types of the two sites, which name the logos in the headings of Unlinked Records.
$hasType = Cast::toString($review['hasType'] ?? '');
$lacksType = Cast::toString($review['lacksType'] ?? '');

/**
 * An ID cell: the number as plain text, with a small button after it that opens its record's page
 * on `$site` when it has one, so the number can be selected and copied, or a muted word where
 * there is none.
 */
$idCell = static function (string $id, string $url = '', string $site = '', string $none = 'No record'): string {
    if ($id === '') {
        return '<td class="pm-nowrap pm-links-none">' . ViewEscape::escape($none) . '</td>';
    }

    return '<td class="pm-nowrap pm-links-id">' . SiteIdLink::idThenButton($site, $id, $url) . '</td>';
};

/** A button that opens TMDB or TheTVDB in a new tab, its name also its tooltip. */
$siteButton = static function (string $label, Icon $icon, string $url, bool $fold = true, string $tooltip = ''): string {
    if ($url === '') {
        return '';
    }

    $glyph = match ($icon) {
        Icon::ProviderSiteAdd  => Icon::ProviderSiteAdd->html('button-icon'),
        Icon::ProviderSiteEdit => Icon::ProviderSiteEdit->html('button-icon'),
        Icon::OpenOnSite       => Icon::OpenOnSite->html('button-icon'),
        default                => Icon::ProviderSiteSearch->html('button-icon'),
    };

    $named = $tooltip === '' ? $label : $tooltip;

    return '<a class="' . ($fold ? 'btn btn--sm btn--fold' : 'btn btn--sm') . '" href="' . ViewEscape::escape($url) . '" target="_blank" rel="noreferrer noopener" data-tooltip="' . ViewEscape::escape($named) . '" aria-label="' . ViewEscape::escape($named) . '">'
        . $glyph . '<span class="btn__fold-label">' . ViewEscape::escape($label) . '</span></a>';
};

[$viewLabel, $sentences] = match ($view) {
    ReviewMatchesQuery::COMPARE_RECORDS => [MatchesViewName::label(ReviewMatchesQuery::COMPARE_RECORDS), [
        'Each ' . ($side === CompareSide::Tvdb ? 'series' : 'title') . ' listed here has a match on both sites.',
        'Its ' . $lacks . ' record names no ' . $has . ' record, or names another one.',
        'A record that names another one may be right when Tabularr matched the title to the wrong ' . $has . ' record, so look at both before you edit.',
        'Edit on ' . $lacks . ' opens the page on ' . $lacks . ' for editing the record' . ($side === CompareSide::Tvdb ? '\'s external IDs.' : ', which asks you to sign in first.'),
    ]],
    ReviewMatchesQuery::COMPARE_SEASONS => [MatchesViewName::label(ReviewMatchesQuery::COMPARE_SEASONS), $side === CompareSide::Tvdb ? [
        'Each series listed here has seasons that no TMDB order Tabularr keeps splits as TVDB does.',
        'An episode group on TMDB with the seasons of TVDB gives every Tabularr user an order that matches their files.',
        'TMDB\'s Episode Groups opens the Episode Groups section of the series\' edit page on TMDB, which asks you to sign in first.',
    ] : [
        'Each series listed here has seasons that TVDB splits differently from TMDB.',
        'TVDB\'s Seasons opens the list of the series\' seasons on TVDB.',
    ]],
    default => [MatchesViewName::label(ReviewMatchesQuery::COMPARE_TITLES, side: $side), [
        'Each title listed here has a ' . $has . ' match and no ' . $lacks . ' match.',
        'Search ' . $lacks . ' checks whether ' . $lacks . ' lists it under another name.',
        'Add to ' . $lacks . ' opens the page on ' . $lacks . ' for adding a ' . ($side === CompareSide::Tvdb ? 'title, after its sign-in page.' : 'movie or a series, and the page for a movie asks for its TMDB ID first.'),
        'A scan does not search again for a title whose folder name has not changed, so once ' . $lacks . ' has it, use Search Match on the title\'s card to choose its match.',
    ]],
};
?>
<div class="pm-compare-sides">
    <nav class="segmented-control" aria-label="Which site's titles to compare">
        <?php foreach (CompareSide::cases() as $choice): ?>
            <a class="segmented-control__item<?= $choice === $side ? ' is-active' : '' ?>" href="<?= ViewEscape::escape($query->url(['has' => $choice])) ?>"<?= $choice === $side ? ' aria-current="page"' : '' ?>><?= ViewEscape::escape($choice->label()) ?></a>
        <?php endforeach; ?>
    </nav>
    <p class="pm-aside">This is for people who add data to TMDB or TVDB, so nothing here holds up your library.</p>
</div>
<?php if (!($review['available'] ?? true)): ?>
    <?php $compareNote = MatchesNote::CompareNeedsBoth; ?>
    <?= Callout::html($compareNote->matchesNoteHtml() . ' <a href="' . ViewEscape::escape($compareNote->linkUrl()) . '">' . ViewEscape::escape($compareNote->linkText()) . '</a>.', CalloutTone::Info) ?>
    <?php return; ?>
<?php endif; ?>
<div class="pm-view-head" id="review-matches-head">
    <div>
        <h2 class="pm-view-name"><?= ViewEscape::escape($viewLabel) ?> <span class="pm-view-count" id="review-matches-total"><?= ViewEscape::escape(CountFormatter::format(Cast::toInt($review['whole'] ?? $total))) ?></span></h2>
        <p class="pm-view-sub" id="review-matches-view-sub"><?= ViewEscape::escape(implode(' ', $sentences)) ?></p>
        <?php
        // Every view shows the IDs or the seasons of both sites, so each provider whose terms ask for a direct link wherever its data shows is credited.
        foreach (ConnectionRole::MetadataProvider->types() as $creditedType) {
            $creditUrl = ConnectionTypeCatalog::attributionUrl($creditedType);
            if ($creditUrl !== null && $total > 0) {
                echo '<p class="pm-credit">' . ProviderCredit::html('Metadata', ConnectionTypeCatalog::attributionName($creditedType) ?? '', ConnectionTypeCatalog::attributionLogo($creditedType) ?? '', '', $creditUrl) . '</p>';
            }
        }
        ?>
    </div>
</div>
<?php if ($review['error'] === ''): ?>
    <div class="list-toolbar list-toolbar--pinned pm-toolbar">
        <div class="pm-toolbar__start">
            <?php if ($view === ReviewMatchesQuery::COMPARE_RECORDS): ?>
                <div class="segmented-control" role="group" aria-label="Which records">
                    <?php foreach (['' => ['All', array_sum($review['names'])], 'other' => ['Names Another Record', $review['names']['other']], 'none' => ['Names None', $review['names']['none']]] as $group => [$groupLabel, $groupCount]): ?>
                        <button type="button" class="segmented-control__item" aria-pressed="<?= $group === $query->group ? 'true' : 'false' ?>"
                                hx-get="<?= ViewEscape::escape($query->url(['group' => $group], partial: true)) ?>" hx-target="#review-matches" hx-swap="innerHTML" hx-push-url="<?= ViewEscape::escape($query->url(['group' => $group])) ?>"><?= ViewEscape::escape($groupLabel) ?> <span class="segmented-control__count"><?= ViewEscape::escape(CountFormatter::format($groupCount)) ?></span></button>
                    <?php endforeach; ?>
                </div>
            <?php elseif ($view === ReviewMatchesQuery::COMPARE_SEASONS): ?>
                <?php require __DIR__ . '/review-matches-season-picker.php'; ?>
            <?php endif; ?>
        </div>
        <div class="list-toolbar__end">
            <?= SearchField::open(small: true, extra: 'pm-search') ?>
                <input type="search" id="review-matches-search" class="search-field-input" name="q" value="<?= ViewEscape::escape($searchText) ?>"
                       placeholder="Search names, years, and IDs" aria-label="Search this view by name, year, folder, or ID" maxlength="<?= ViewEscape::escape((string) TitleSearch::MAX_LENGTH) ?>"
                       hx-get="<?= ViewEscape::escape(ReviewMatchesQuery::PARTIAL_PATH) ?>" hx-trigger="input changed delay:300ms, search"
                       hx-include="#review-matches-params" hx-target="#review-matches" hx-swap="innerHTML" hx-sync="this:replace" hx-preserve>
            <?= SearchField::close() ?>
        </div>
        <div id="review-matches-params" hidden>
            <input type="hidden" name="view" value="<?= ViewEscape::escape($view) ?>">
            <input type="hidden" name="group" value="<?= ViewEscape::escape($query->group) ?>">
            <input type="hidden" name="has" value="<?= ViewEscape::escape($side->value) ?>">
            <input type="hidden" name="page_size" value="<?= (int) $query->pageSize ?>">
        </div>
    </div>
<?php endif; ?>
<?php if ($searchText !== ''): ?>
    <p class="pm-found<?= $total > 0 ? '' : ' pm-found--unseen' ?>" id="review-matches-found" role="status"><?= ViewEscape::escape($total > 0 ? CountFormatter::withNoun($total, $view === ReviewMatchesQuery::COMPARE_SEASONS ? 'series matches' : 'title matches', $view === ReviewMatchesQuery::COMPARE_SEASONS ? 'series match' : 'titles match') . ' “' . $searchText . '”.' : 'Nothing matches “' . $searchText . '”.') ?></p>
<?php endif; ?>

<?php if ($review['error'] !== ''): ?>
    <?= InlineStatus::error($review['error']) ?>
<?php elseif ($total === 0 && $searchText !== ''): ?>
    <?= EmptyState::html('Nothing in this view matches “' . $searchText . '”.', 'The search looks in each series or movie title, year, folder name, and ID on TMDB and TVDB.', icon: Icon::Search) ?>
<?php elseif ($total === 0): ?>
    <?= EmptyState::html(match ($view) {
        ReviewMatchesQuery::COMPARE_RECORDS => 'Every ' . $lacks . ' record names the ' . $has . ' record Tabularr matched.',
        ReviewMatchesQuery::COMPARE_SEASONS => 'Every series is split in seasons the same way on both sites.',
        default => 'No title that ' . $has . ' has is missing from ' . $lacks . '.',
    }, 'The next scan brings this view up to date.', icon: Icon::CompareProviders) ?>
<?php elseif ($view === ReviewMatchesQuery::COMPARE_TITLES): ?>
    <?php $addLabel = 'Add to ' . $lacks; ?>
    <div class="pm-list">
        <?php foreach ($review['titles'] as $titleRow): ?>
            <?php $card = $titleRow->match; ?>
            <article class="card card--sm pm-row" data-match-target>
                <p class="pm-row-bar"><?= ViewEscape::escape('Not on ' . $lacks) ?></p>
                <header class="pm-row-head"<?= RowMenu::row('review-title', $titleRow->name()) ?><?= $card !== null ? RowMenu::paths([['path' => $card->titlePath, 'folder' => true]]) : '' ?>>
                    <span class="media-panel-poster<?= $card === null || $card->poster === '' ? ' media-panel-poster--empty' : '' ?> pm-poster">
                        <?php if ($card !== null && $card->poster !== ''): ?>
                            <img src="<?= ViewEscape::escape($card->poster) ?>" alt="" loading="lazy" width="60" height="90" data-action-error="detail-panel.poster-fallback">
                        <?php else: ?>
                            <?= Icon::Title->html() ?>
                        <?php endif; ?>
                    </span>
                    <div class="pm-row-id">
                        <h2 class="pm-row-title"><?= ViewEscape::name($titleRow->name()) ?></h2>
                        <p class="pm-row-folder"><span><?= ViewEscape::escape($titleRow->kindLabel()) ?></span><?php if ($card !== null): ?><span data-tooltip="The title's folder"><?= ViewEscape::name($card->folder) ?></span><?php endif; ?></p>
                        <p class="pm-row-facts">
                            <?php foreach ($card?->facts() ?? [] as $fact): ?>
                                <span><?= ViewEscape::escape($fact) ?></span>
                            <?php endforeach; ?>
                            <?php if ($titleRow->hasId !== ''): ?>
                                <span><?= SiteIdLink::html($has, $titleRow->hasId, $titleRow->hasUrl) ?></span>
                            <?php endif; ?>
                        </p>
                        <?php if ($titleRow->goneHtml !== ''): ?>
                            <?= InlineStatus::markupHtml($titleRow->goneHtml, StatusTone::Warning, small: true, advice: $titleRow->knows) ?>
                        <?php else: ?>
                            <p class="pm-row-knows"><?= ViewEscape::escape($titleRow->knows) ?></p>
                        <?php endif; ?>
                    </div>
                    <div class="pm-row-actions">
                        <?php if ($card !== null): ?>
                            <button type="button" class="btn btn--sm" aria-pressed="false" data-row-action="details" data-action="review-matches.title-details" data-on-mount="review-matches.title-details-mount"
                                    data-tooltip="What Tabularr, TVDB, and TMDB each say of this title">Details</button>
                        <?php endif; ?>
                        <?php if ($titleRow->managerUrl !== ''): ?>
                            <?= $siteButton('Open in ' . $titleRow->managerName, Icon::OpenOnSite, $titleRow->managerUrl, fold: false, tooltip: $titleRow->managerConnection === '' ? '' : 'Open in ' . $titleRow->managerName . ', the connection named ' . $titleRow->managerConnection) ?>
                        <?php endif; ?>
                        <?= $siteButton('Search ' . $lacks, Icon::ProviderSiteSearch, $titleRow->searchUrl, fold: false) ?>
                        <?php if (!$titleRow->namedGone): ?>
                            <?= $siteButton($addLabel, Icon::ProviderSiteAdd, $titleRow->addUrl, fold: false) ?>
                        <?php endif; ?>
                    </div>
                </header>
                <?php if ($card !== null): ?>
                    <?php
                    $row = $card;
                    $comparison = $card->comparison();
                    require __DIR__ . '/review-matches-comparison.php';
                    $titleId = $card->titleId;
                    $service = $card->service;
                    $titleKind = $card->kind->value;
                    $label = $card->label;
                    $names = $card->otherNames;
                    $from = 'review';
                    require __DIR__ . '/provider-match-rematch.php';
                    ?>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </div>
<?php elseif ($view === ReviewMatchesQuery::COMPARE_RECORDS): ?>
    <?php
    $tvdbType = $side === CompareSide::Tvdb ? $hasType : $lacksType;
    $tmdbType = $side === CompareSide::Tvdb ? $lacksType : $hasType;
    $series = $side === CompareSide::Tvdb;
    ?>
    <div class="card card--flush pm-table-card">
        <div class="pm-table-frame pm-table-frame--records">
            <table class="data-table data-table--inset data-table--fixed data-table--pin-actions pm-links">
                <colgroup>
                    <col class="pm-w-title pm-w--grow">
                    <?php if (!$series): ?><col class="pm-w-kind"><?php endif; ?>
                    <col class="pm-w-id"><col class="pm-w-arrow"><col class="pm-w-id">
                    <col class="pm-w-gap">
                    <col class="pm-w-id"><col class="pm-w-arrow"><col class="pm-w-id">
                    <col class="pm-w-act1">
                </colgroup>
                <thead>
                    <tr>
                        <th scope="col" rowspan="2"><?= $series ? 'Series' : 'Title' ?></th>
                        <?php if (!$series): ?><th scope="col" rowspan="2">Kind</th><?php endif; ?>
                        <th scope="colgroup" colspan="3" class="pm-links-pair">Links to TVDB</th>
                        <td class="pm-links-gap" rowspan="2"></td>
                        <th scope="colgroup" colspan="3" class="pm-links-pair">Links to TMDB</th>
                        <th class="data-table__actions" rowspan="2"><span class="sr-only">Edit on <?= ViewEscape::escape($lacks) ?></span></th>
                    </tr>
                    <tr>
                        <th scope="col" class="pm-links-site"><?= ProviderMark::html($tmdbType) ?></th><th scope="col" class="pm-links-arrow"><span class="sr-only">Direction</span></th><th scope="col" class="pm-links-site"><?= ProviderMark::html($tvdbType) ?></th>
                        <th scope="col" class="pm-links-site"><?= ProviderMark::html($tvdbType) ?></th><th scope="col" class="pm-links-arrow"><span class="sr-only">Direction</span></th><th scope="col" class="pm-links-site"><?= ProviderMark::html($tmdbType) ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($review['records'] as $row): ?>
                    <?php [$tvdbLink, $tmdbLink] = $row->links($side); ?>
                    <tr>
                        <td><?= ViewEscape::name($row->name()) ?></td>
                        <?php if (!$series): ?><td class="pm-nowrap"><?= ViewEscape::escape($row->kindLabel()) ?></td><?php endif; ?>
                        <?php foreach ([$tvdbLink, $tmdbLink] as $pairIndex => $link): ?>
                            <?php if ($pairIndex === 1): ?><td class="pm-links-gap"></td><?php endif; ?>
                            <?= $idCell($link['fromId'], $link['fromUrl'], $pairIndex === 0 ? CompareSide::Tmdb->hasLabel() : CompareSide::Tvdb->hasLabel()) ?>
                            <td class="pm-links-arrow"<?= $link['to'] === '' ? '' : ' data-tooltip="' . ViewEscape::escape($link['both'] ? 'Each record names the other' : 'Only this record names the other') . '"' ?>><?= $link['to'] === '' ? '' : ($link['both'] ? Icon::RecordLinkBothWays->html() : Icon::RecordLinkOneWay->html()) ?></td>
                            <?= $idCell($link['to'], '', none: 'Names none') ?>
                        <?php endforeach; ?>
                        <td class="data-table__actions"><?= $row->editUrl !== '' ? $siteButton('Edit on ' . $lacks, Icon::ProviderSiteEdit, $row->editUrl) : $siteButton('Open on ' . $lacks, Icon::OpenOnSite, $row->lacksUrl) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php else: ?>
    <div class="pm-list">
        <?php foreach ($review['seasons'] as $row): ?>
            <article class="card card--sm pm-row">
                <header class="pm-row-head">
                    <span class="media-panel-poster<?= $row->poster === '' ? ' media-panel-poster--empty' : '' ?> pm-poster">
                        <?php if ($row->poster !== ''): ?>
                            <img src="<?= ViewEscape::escape($row->poster) ?>" alt="" loading="lazy" width="60" height="90" data-action-error="detail-panel.poster-fallback">
                        <?php else: ?>
                            <?= Icon::Title->html() ?>
                        <?php endif; ?>
                    </span>
                    <div class="pm-row-id">
                        <h2 class="pm-row-title"><?= ViewEscape::name($row->name()) ?></h2>
                        <p class="pm-row-facts">
                            <?= SiteIdLink::siteOnly('TMDB', $row->tmdbId, $row->tmdbUrl) ?>
                            <?= SiteIdLink::siteOnly('TVDB', $row->tvdbId, $row->tvdbUrl) ?>
                        </p>
                        <?php if ($row->place !== null && !$row->place->listed()): ?>
                            <?= InlineStatus::html($row->place->why, StatusTone::Neutral, small: true) ?>
                        <?php endif; ?>
                    </div>
                    <div class="pm-row-actions">
                        <?php if ($row->place?->listed() === true): ?>
                            <a class="btn btn--sm" href="<?= ViewEscape::escape($row->place->url) ?>" data-tooltip="<?= ViewEscape::escape($row->place->tooltip) ?>"><?= Icon::EpisodeOrder->html('button-icon') ?><?= ViewEscape::escape(EpisodeMatchingPlace::LABEL) ?></a>
                        <?php endif; ?>
                        <?= $siteButton('TMDB\'s Episode Groups', Icon::OpenOnSite, $row->groupsUrl, fold: false) ?>
                        <?= $siteButton('TVDB\'s Seasons', Icon::OpenOnSite, $row->seasonsUrl, fold: false) ?>
                    </div>
                </header>
                <?php
                $seasonTable = $row->seasonTable();
                require __DIR__ . '/review-matches-seasons.php';
                ?>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php if ($review['error'] === '' && $total > 0): ?>
    <?php
    // Each note says one fact. The order the rows come in is how the view works, so it is the
    // tooltip of the view's first note, where a person who wonders about it finds it.
    /** @var list<array{string, string}> $notes Each note's HTML and its tooltip. */
    $notes = [];
    if ($view === ReviewMatchesQuery::COMPARE_TITLES) {
        $notes[] = [
            ViewEscape::escape('A search that found nothing is a strong hint, not proof, that ' . $lacks . ' lacks a title.'),
            $side === CompareSide::Tmdb && ($review['ranked'] ?? false) === true ? 'The best known titles come first, by the number of votes on TMDB.' : '',
        ];
        if ($review['undecided'] > 0) {
            $notes[] = [
                ViewEscape::escape(CountFormatter::withNoun($review['undecided'], 'more title has candidates on ' . $lacks . ', and it waits under', 'more titles have candidates on ' . $lacks . ', and they wait under'))
                    . ' <a href="' . ViewEscape::escape(MatchesMenu::viewUrl(ReviewMatchesQuery::NOT_FOUND, ReviewMatchesQuery::NO_MATCH_CANDIDATES)) . '">' . ViewEscape::escape(MatchesViewName::qualified(ReviewMatchesQuery::NOT_FOUND)) . '</a>.',
                '',
            ];
        }
    } elseif ($view === ReviewMatchesQuery::COMPARE_RECORDS) {
        // A part of the view holds one kind of record, so there only the second order still sorts it.
        $notes[] = [
            ViewEscape::escape($side === CompareSide::Tvdb
                ? 'Only series are listed, because the TMDB record of a movie has no place for a TVDB ID.'
                : 'A change on TVDB shows here once Tabularr fetches the record again.'),
            $query->group === ''
                ? 'The records that name another ' . $has . ' record come first, then the records that name none, and in each of the two parts the records that the title\'s ' . $has . ' record names in return come first, with titles that tie listed by title.'
                : 'The records that the title\'s ' . $has . ' record names in return come first, with titles that tie listed by title.',
        ];
        if (array_filter($review['records'], static fn(CompareRecordRow $record): bool => $record->editUrl === '') !== []) {
            $notes[] = [ViewEscape::escape('Open on ' . $lacks . ' opens a record\'s page where Tabularr does not know its edit page yet.'), 'The record\'s page on ' . $lacks . ' has its own Edit.'];
        }
    } else {
        // The view lists a series by the TMDB order Tabularr uses, so a series whose order that
        // fits best agrees with TheTVDB counts no season, and the tooltip says why it is listed.
        $lastToo = array_filter($review['seasons'], static fn(CompareSeasonsRow $series): bool => $series->differingSeasons() === 0) !== [];
        $notes[] = [
            ViewEscape::escape($side === CompareSide::Tvdb
                ? 'Tabularr keeps TMDB\'s other orders only of a series whose files fit no order, so an order it never read may already split a series as TVDB does.'
                : 'Tabularr reads only TVDB\'s aired order, so it cannot tell whether TVDB\'s DVD, absolute, or alternate order splits these series as TMDB does.'),
            'The series in which the most seasons differ come first, counted between TVDB Aired and Closest TMDB Order, whatever pair the two Compare dropdowns show, and series that tie are listed by series title.'
                . ($lastToo ? ' A series whose seasons differ from TVDB Aired only in the TMDB order Tabularr uses, and not in Closest TMDB Order, comes last, and the badge above its table names that order.' : ''),
        ];
    }
    ?>
    <?php foreach ($notes as [$noteHtml, $noteTip]): ?>
        <p class="pm-aside"<?= $noteTip === '' ? '' : ' role="note" tabindex="0" data-tooltip="' . ViewEscape::escape($noteTip) . '"' ?>><?= Icon::StatusInfo->html() ?> <?= $noteHtml ?></p>
    <?php endforeach; ?>
<?php endif; ?>
<?php
$pagination = [
    'id'              => 'review-matches-pagination',
    'ariaLabel'       => 'Compare Providers pages',
    'page'            => $page,
    'perPage'         => $query->pageSize,
    'total'           => $total,
    'totalPages'      => Cast::toInt($review['pages']),
    'rangeStart'      => ($page - 1) * $query->pageSize + 1,
    'rangeEnd'        => min($total, $page * $query->pageSize),
    'itemSingular'    => $view === ReviewMatchesQuery::COMPARE_SEASONS ? 'series' : 'title',
    'itemPlural'      => $view === ReviewMatchesQuery::COMPARE_SEASONS ? 'series' : 'titles',
    'pageSizeOptions' => array_map(static fn(int $size): array => ['value' => (string) $size, 'label' => (string) $size], SettingsRegistry::METADATA_PROVIDER_REVIEW_PAGE_SIZES),
    'pageSizeName'    => 'page_size',
    'pageSizeComboId' => 'review-matches-page-size',
    'pageSizeAttributes' => [
        'hx-get'     => $query->url(['page' => 1, 'page_size' => null], partial: true),
        'hx-target'  => '#review-matches',
        'hx-swap'    => 'innerHTML',
        'hx-include' => "#review-matches-page-size input[name='page_size']",
        'hx-trigger' => 'change',
    ],
    'pageAttributes' => [
        'hx-get'    => $query->url(['page' => '{page}'], partial: true),
        'hx-target' => '#review-matches',
        'hx-swap'   => 'innerHTML',
    ],
];
?>
<div id="review-matches-pager"><?php require __DIR__ . '/pagination.php'; ?></div>

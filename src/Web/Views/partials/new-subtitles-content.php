<?php

declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageFlags;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleOrder;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\FileIcon;
use App\Web\Presenters\FlagIcon;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\NewSubtitlePageRow;
use App\Web\Presenters\NewSubtitleRowText;
use App\Web\Presenters\NewSubtitlesQuery;
use App\Web\Presenters\NewSubtitlesView;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\AutomaticIcon;

/**
 * One page of New Subtitles: the heading with New Subtitles Settings, the toolbar, the rows
 * grouped by show and season with each movie a group of its own, the pager, and the bar of a
 * selection.
 *
 * It is the page's body on first load and the whole of `GET /partials/new-subtitles`. The
 * toolbar is one form, and a change in it or a pause in the search fetches the content again
 * into `#new-subtitles`, which keeps the focused control by its id. A mark answers into
 * `#new-subtitles-sink` with the marked rows crossed out, each of which replaces itself where it
 * was, so the rows a person has not reached stay where they are. `app/new-subtitles` keeps the
 * selection, its bar, Select All Shown, the More menu, and the remembered filters.
 *
 * @param array{rows: list<NewSubtitlePageRow>, counts: array{all: int, waiting: int, checked: int, ignored: int}, total: int, selectable: int, page: int, pages: int, listing: bool, showsOrigin: bool, showsLanguage: bool, languages: list<string>, moreLanguages: list<string>, languageNames: array<string, string>, alerts: list<array{value: string, label: string, count: int|null, title: string}>, error: string, drawnAt: string} $subtitles
 * @param NewSubtitlesQuery $query  The filters and page shown.
 * @param string            $notice An escaped status line from the action that drew the page.
 */

/** @var array{rows: list<NewSubtitlePageRow>, counts: array{all: int, waiting: int, checked: int, ignored: int}, total: int, selectable: int, page: int, pages: int, listing: bool, showsOrigin: bool, showsLanguage: bool, languages: list<string>, moreLanguages: list<string>, languageNames: array<string, string>, alerts: list<array{value: string, label: string, count: int|null, title: string}>, error: string, drawnAt: string} $subtitles */
/** @var NewSubtitlesQuery $query */
$notice = is_string($notice ?? null) ? $notice : '';
$selectable = $query->isSelectable();
// On All, a list may hold only checked and ignored rows, and then Select All Shown has nothing to take.
$nothingWaits = 'No subtitle on this list waits for a check, so Select All Shown has nothing to select.';
$settingsUrl = AppLink::url(SettingsDestination::Scanning, section: 'new-subtitles');
$settingsLink = '<a href="' . ViewEscape::escape($settingsUrl) . '" class="btn btn--sm btn--ghost ns-settings-link">' . Icon::Settings->html() . ' New Subtitles Settings</a>';
$flags = new LanguageFlags();
$flagImg = static function (string $code, string $name) use ($flags): string {
    $spec = $code === 'none' ? null : AutomaticIcon::LanguageFlag->iconSpec($code, $flags);

    return $spec === null ? '' : (FlagIcon::renderFlagImg($spec, $name, nameBeside: true) ?? '');
};
$languageName = static fn(string $code): string => $subtitles['languageNames'][$code] ?? strtoupper($code);
// A segment's input and the start of its label. The template writes the label's words and
// closes it, so every word in a label is escaped where it is written.
$segmentStart = static function (string $name, string $value, bool $on, bool $multi = false): string {
    $id = 'ns-' . $name . '-' . ($value === '' ? 'all' : $value);

    return '<input type="' . ($multi ? 'checkbox' : 'radio') . '" class="segmented-control__input" id="' . ViewEscape::escape($id) . '" name="' . ViewEscape::escape($multi ? $name . '[]' : $name) . '" value="' . ViewEscape::escape($value) . '"'
        . ($on ? ' checked' : '') . ' data-action-change="new-subtitles.remember">'
        . '<label class="segmented-control__item" for="' . ViewEscape::escape($id) . '">';
};
$moreOn = array_values(array_intersect($query->languages, $subtitles['moreLanguages']));
$statuses = [NewSubtitlesView::All, NewSubtitlesView::Waiting, NewSubtitlesView::Checked, NewSubtitlesView::Ignored];
$statusCombo = ViewEscape::jsonAttribute([
    'name' => 'status',
    'options' => array_map(static fn(NewSubtitlesView $status): array => [
        'value' => $status->value,
        'label' => $status->label(),
        'badge' => CountFormatter::format($subtitles['counts'][$status->value]),
        'title' => $status->description(),
    ], $statuses),
    'value' => $query->status->value,
    'className' => 'combobox--flat',
    'neutralValue' => NewSubtitlesView::Waiting->value,
    'checkmark' => true,
    'ariaLabel' => 'Status',
    'registryId' => 'ns-status',
]);
$orderCombo = ViewEscape::jsonAttribute([
    'name' => 'sort',
    'options' => array_map(static fn(NewSubtitleOrder $order): array => ['value' => $order->value, 'label' => $order->label(), 'title' => $order->description()], NewSubtitleOrder::cases()),
    'value' => $query->order->value,
    'className' => 'combobox--flat',
    'neutralValue' => NewSubtitleOrder::Title->value,
    'checkmark' => true,
    'ariaLabel' => 'Sort',
    'registryId' => 'ns-sort',
]);
$groups = [];
foreach ($subtitles['rows'] as $pageRow) {
    $groups[$pageRow->listing->groupKey()][] = $pageRow;
}
?>
<header class="ns-head" data-page-head>
    <div>
        <h1 class="ns-title">New Subtitles</h1>
        <p class="ns-sub">Each subtitle listed here is one nobody has checked for sync with its video yet. Review it, and mark it as checked when it is in sync, or ignore it when you do not want to check it. A checked subtitle waits again when its video or its file changes from outside Tabularr.</p>
    </div>
    <?= $settingsLink ?>
</header>

<form class="list-toolbar list-toolbar--pinned" id="new-subtitles-filters" role="search" aria-label="Filter New Subtitles"
      hx-get="<?= ViewEscape::escape(NewSubtitlesQuery::PARTIAL_PATH) ?>" hx-target="#new-subtitles" hx-swap="innerHTML"
      hx-trigger="submit, change, input changed delay:400ms from:#ns-search" hx-sync="this:replace">
    <?php // The page size travels with the filters, so every request that sends the form keeps it.?>
    <input type="hidden" name="per_page" value="<?= (int) $query->perPage ?>" data-new-subtitles-page-size>
    <div class="ns-filters">
        <div class="ns-filter" role="group" aria-label="Show">
            <span class="ns-filter-label">Show</span>
            <div class="segmented-control segmented-control--sm">
                <?= $segmentStart('show', '', $query->show === '') ?>All</label>
                <?= $segmentStart('show', NewSubtitlesQuery::SHOW_MOVIES, $query->show === NewSubtitlesQuery::SHOW_MOVIES) ?>Movies</label>
                <?= $segmentStart('show', NewSubtitlesQuery::SHOW_SHOWS, $query->show === NewSubtitlesQuery::SHOW_SHOWS) ?>Shows</label>
            </div>
        </div>
        <?php if ($subtitles['showsOrigin']): ?>
            <div class="ns-filter" role="group" aria-label="Origin">
                <span class="ns-filter-label">Origin</span>
                <div class="segmented-control segmented-control--sm">
                    <?= $segmentStart('origin', '', $query->origin === '') ?>All</label>
                    <?= $segmentStart('origin', NewSubtitlesQuery::ORIGIN_EXTERNAL, $query->origin === NewSubtitlesQuery::ORIGIN_EXTERNAL) ?><?= FileIcon::forFile('subtitle.srt') ?> External</label>
                    <?= $segmentStart('origin', NewSubtitlesQuery::ORIGIN_EMBEDDED, $query->origin === NewSubtitlesQuery::ORIGIN_EMBEDDED) ?><?= Icon::SubtitleEmbedded->html() ?> Embedded</label>
                </div>
            </div>
        <?php endif; ?>
        <?php if ($subtitles['showsLanguage']): ?>
            <div class="ns-filter" role="group" aria-label="Language">
                <span class="ns-filter-label">Language</span>
                <div class="segmented-control segmented-control--sm" data-ns-languages>
                    <?= $segmentStart('languages', '', $query->languages === [], true) ?>All</label>
                    <?php foreach ($subtitles['languages'] as $code): ?>
                        <?= $segmentStart('languages', $code, in_array($code, $query->languages, true), true) ?><?php if ($code === 'none'): ?><?= ViewEscape::escape($languageName($code)) ?><?php else: ?><?= $flagImg($code, $languageName($code)) ?> <span aria-hidden="true"><?= ViewEscape::escape(strtoupper($code)) ?></span><span class="sr-only"><?= ViewEscape::escape($languageName($code)) ?></span><?php endif; ?></label>
                    <?php endforeach; ?>
                </div>
                <?php if ($subtitles['moreLanguages'] !== []): ?>
                    <span class="ns-menu-anchor">
                        <button type="button" class="btn btn--sm ns-more<?= $moreOn === [] ? '' : ' btn--active' ?>" id="ns-more" aria-haspopup="menu" aria-expanded="false" aria-controls="ns-more-menu"
                                data-action="new-subtitles.more" data-tooltip="More languages in this list">
                            More<?php if ($moreOn !== []): ?> <span class="ns-more-count"><?= ViewEscape::escape(count($moreOn)) ?></span><?php endif; ?> <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
                        </button>
                        <div class="menu menu--sm ns-menu" id="ns-more-menu" role="menu" aria-label="More Languages in This List" hidden>
                            <div class="menu-heading">More Languages in This List</div>
                            <div class="menu-search">
                                <?= SearchField::open(small: true, fill: true) ?>
                                <input class="search-field-input" type="search" placeholder="Find a language…" aria-label="Find a language" data-action-input="new-subtitles.find-language" form="ns-no-form">
                                <?= SearchField::close() ?>
                            </div>
                            <?php foreach ($subtitles['moreLanguages'] as $code): ?>
                                <?php $on = in_array($code, $query->languages, true); ?>
                                <input type="checkbox" class="ns-more-input" id="ns-languages-<?= ViewEscape::escape($code) ?>" name="languages[]" value="<?= ViewEscape::escape($code) ?>"<?= $on ? ' checked' : '' ?> hidden>
                                <button type="button" class="menu-item" role="menuitemcheckbox" aria-checked="<?= $on ? 'true' : 'false' ?>" data-action="new-subtitles.more-language" data-code="<?= ViewEscape::escape($code) ?>"
                                        data-name="<?= ViewEscape::escape(strtolower($languageName($code) . ' ' . $code)) ?>">
                                    <i class="<?= Icon::SelectedCheck->classes() ?> menu-item-check" aria-hidden="true"></i>
                                    <?= $code === 'none' ? '<span class="utf-flag-img" aria-hidden="true"></span>' : $flagImg($code, $languageName($code)) ?><span class="menu-item-label"><?= ViewEscape::escape($languageName($code)) ?></span>
                                    <span class="menu-item-meta"><?= ViewEscape::escape($code === 'none' ? '' : strtoupper($code)) ?></span>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    </span>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <div class="ns-filter" role="group" aria-label="Alerts">
            <span class="ns-filter-label">Alerts</span>
            <?php $alerts = $subtitles['alerts'];
            $lazy = true;
            include __DIR__ . '/new-subtitles-alerts.php'; ?>
        </div>
    </div>
    <div class="list-toolbar__end ns-search">
        <div class="ns-find">
            <?= SearchField::open(small: true) ?>
                <input class="search-field-input" type="search" name="q" id="ns-search" value="<?= ViewEscape::escape($query->search) ?>"
                       placeholder="Search titles and files…" aria-label="Search New Subtitles" autocomplete="off">
                <div class="search-field-addon" id="ns-status" data-combo="<?= $statusCombo ?>"></div>
            <?= SearchField::close() ?>
            <div class="ns-filter" role="group" aria-label="Sort">
                <span class="ns-filter-label">Sort</span>
                <div id="ns-sort" data-combo="<?= $orderCombo ?>"></div>
            </div>
        </div>
    </div>
</form>

<div id="new-subtitles-notice" class="ns-notice" aria-live="polite"><?= $notice ?></div>
<?php // How many subtitles arrived while the list holds a selection, which app/new-subtitles fills, and a drawing empties.?>
<div id="new-subtitles-arrivals" class="ns-notice" aria-live="polite"></div>
<?php if (!$subtitles['listing'] && $subtitles['rows'] !== []): ?>
    <?= InlineStatus::html('List New Subtitles is off in New Subtitles Settings, so no new subtitle is listed and the top bar shows no count. The subtitles listed here keep their rows and their checks.', StatusTone::Info) ?>
<?php endif; ?>

<div id="new-subtitles-sink" hidden></div>

<?php if ($subtitles['error'] !== ''): ?>
    <?= InlineStatus::error($subtitles['error']) ?>
<?php // The status counts follow the filters, so only an unfiltered list that counts no row holds no subtitle at all.?>
<?php elseif ($subtitles['rows'] === [] && $subtitles['counts']['all'] === 0 && !$query->isFiltered()): ?>
    <?= EmptyState::open() ?>
        <?= Icon::NewSubtitles->html('empty-state__icon') ?>
        <?= EmptyState::textOpen() ?>
            <p class="empty-state__title">No new subtitle has arrived yet.</p>
            <p class="empty-state__hint">New Subtitles lists each subtitle that arrives from now on, so that the page does not start with every subtitle your libraries already hold. To check the subtitles that a library already holds, use <?= OptionName::html('List Existing Subtitles') ?> in <?= OptionName::html('New Subtitles Settings') ?>.</p>
        <?= EmptyState::textClose() ?>
        <p class="ns-empty-action"><?= $settingsLink ?></p>
    <?= EmptyState::close() ?>
<?php elseif ($subtitles['rows'] === []): ?>
    <?= EmptyState::html(
        $query->isFiltered() ? 'No subtitle matches the filters.' : 'No subtitle is ' . strtolower($query->status->label()) . '.',
        $query->isFiltered() ? 'Choose All in a filter group, or clear the search, to see more subtitles.' : 'Choose another status at the end of the search to see the other subtitles.',
        icon: Icon::NewSubtitles,
    ) ?>
<?php else: ?>
    <div class="ns-list" data-new-subtitles-list data-total="<?= ViewEscape::escape($subtitles['total']) ?>" data-selectable="<?= ViewEscape::escape($subtitles['selectable']) ?>" data-page="<?= ViewEscape::escape($subtitles['page']) ?>" data-pages="<?= ViewEscape::escape($subtitles['pages']) ?>" data-drawn-at="<?= ViewEscape::escape($subtitles['drawnAt']) ?>">
        <div class="ns-colheads-frame<?= $selectable ? '' : ' ns-colheads-frame--plain' ?>"><div class="list-head ns-colheads">
            <span>
                <?php if ($selectable && $subtitles['selectable'] > 0): ?>
                    <label class="checkbox-hit-area"><input type="checkbox" id="ns-select-all" data-action-change="new-subtitles.select-all" aria-label="Select All Shown, every subtitle that matches the filters on every page"><span class="checkbox-hit-area__ring"></span></label>
                <?php elseif ($selectable): ?>
                    <label class="checkbox-hit-area" data-tooltip="<?= ViewEscape::escape($nothingWaits) ?>"><input type="checkbox" id="ns-select-all" disabled aria-label="Select All Shown" aria-describedby="ns-select-all-reason"><span class="checkbox-hit-area__ring"></span></label>
                <?php endif; ?>
            </span>
            <?php if ($selectable): ?>
                <span class="ns-colheads-select" aria-hidden="true"<?= $subtitles['selectable'] > 0 ? '' : ' data-tooltip="' . ViewEscape::escape($nothingWaits) . '"' ?>><span class="list-head__name">Select All Shown</span></span>
                <?php if ($subtitles['selectable'] === 0): ?>
                    <span id="ns-select-all-reason" class="sr-only"><?= ViewEscape::escape($nothingWaits) ?></span>
                <?php endif; ?>
            <?php endif; ?>
            <span class="list-head__name">Video</span>
            <span class="list-head__name">Subtitle</span>
            <span class="list-head__name">Flags</span>
            <span class="list-head__name">Source</span>
            <span class="list-head__name">Alerts</span>
            <span></span>
        </div></div>
        <?php foreach ($groups as $key => $members): ?>
            <?php
            $first = $members[0]->listing;
            $heading = NewSubtitleRowText::group($first);
            ?>
            <section class="card card--flush ns-group" data-new-subtitle-group="<?= ViewEscape::escape($key) ?>" aria-label="<?= ViewEscape::escape($heading) ?>">
                <header class="ns-group-head">
                    <span class="ns-group-check">
                        <?php if ($selectable): ?>
                            <label class="checkbox-hit-area"><input type="checkbox" class="ns-select-group" data-action-change="new-subtitles.select-group"
                                   aria-label="<?= ViewEscape::escape($first->season === null ? 'Select every subtitle of ' . $heading : 'Select the whole season, ' . $heading) ?>"><span class="checkbox-hit-area__ring"></span></label>
                        <?php endif; ?>
                    </span>
                    <span class="ns-group-text">
                        <h2 class="ns-group-title"><?= ViewEscape::escape(NewSubtitleRowText::groupTitle($first)) ?></h2>
                        <?php if (NewSubtitleRowText::groupSub($first) !== ''): ?>
                            <span class="ns-group-sub"><?= ViewEscape::escape(NewSubtitleRowText::groupSub($first)) ?></span>
                        <?php endif; ?>
                    </span>
                    <span class="ns-group-count"><?= ViewEscape::escape(CountFormatter::withNoun(count($members), 'subtitle', 'subtitles')) ?></span>
                </header>
                <?php foreach ($members as $pageRow): ?>
                    <?php $oob = false; require __DIR__ . '/new-subtitles-row.php'; ?>
                <?php endforeach; ?>
            </section>
        <?php endforeach; ?>
    </div>

    <?php
    $pagination = [
        'id'           => 'new-subtitles-pager',
        'ariaLabel'    => 'New Subtitles pages',
        'page'         => $subtitles['page'],
        'perPage'      => $query->perPage,
        'total'        => $subtitles['total'],
        'totalPages'   => $subtitles['pages'],
        'rangeStart'   => $subtitles['total'] === 0 ? 0 : ($subtitles['page'] - 1) * $query->perPage + 1,
        'rangeEnd'     => min($subtitles['total'], $subtitles['page'] * $query->perPage),
        'itemSingular' => 'subtitle',
        'itemPlural'   => 'subtitles',
        // The menu has no request of its own: app/new-subtitles puts the size it picks into the
        // toolbar's form and sends the form, so the filters and the size always travel together.
        'pageSizeOptions' => array_map(static fn(int $size): array => ['value' => (string) $size, 'label' => (string) $size], SettingsRegistry::NEW_SUBTITLES_PAGE_SIZES),
        'pageSizeName'    => 'per_page',
        'pageSizeComboId' => 'new-subtitles-pager-page-size',
        'pageAttributes' => [
            'hx-get'     => NewSubtitlesQuery::PARTIAL_PATH,
            'hx-target'  => '#new-subtitles',
            'hx-swap'    => 'innerHTML',
            'hx-include' => '#new-subtitles-filters',
            'hx-vals'    => '{"page":"{page}"}',
        ],
    ];
    require __DIR__ . '/pagination.php';
    ?>
<?php endif; ?>

<?php if ($selectable): ?>
    <div class="bulk-bar" data-new-subtitles-bulk hidden>
        <input type="hidden" name="all" id="ns-all" value="">
        <strong data-bulk-count aria-live="polite"></strong>
        <button type="button" class="btn" data-action="new-subtitles.clear">Clear</button>
        <span class="bulk-bar-spacer"></span>
        <button type="button" class="btn" data-bulk-post="/ui/new-subtitles/ignore">
            <?= Icon::SubtitleIgnore->html() ?> Ignore
        </button>
        <button type="button" class="btn" data-action="new-subtitles.review-selection"
                data-tooltip="Open Edit Subtitles on the selected subtitles, where Checked moves on from one to the next">
            <?= Icon::SubtitleReview->html() ?> Review
        </button>
        <button type="button" class="btn btn--danger" data-action="new-subtitles.trash" data-bulk-trash
                data-tracks-tooltip="Moves the selected subtitle files to the trash. A track inside a video stays in its video.">
            <?= Icon::DeleteItem->html() ?> Move to Trash
        </button>
        <button type="button" class="btn btn--primary" data-bulk-post="/ui/new-subtitles/check">
            <?= Icon::SubtitleMarkChecked->html() ?> Mark as Checked
        </button>
    </div>
<?php endif; ?>

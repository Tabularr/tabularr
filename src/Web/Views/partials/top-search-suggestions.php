<?php
declare(strict_types=1);

use App\Config\Model\MediaKind;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Web\Config\GeneralSearchTypeCatalog;
use App\Web\Config\Icon;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\JumpLinks;
use App\Web\Presenters\LineParts;
use App\Web\Presenters\ViewEscape;

/**
 * @var array<int, array{
 *     kind?: string,
 *     path?: string,
 *     meta?: string,
 *     entity_type?: string,
 *     id?: int,
 *     media_title_id?: int|null,
 *     title?: string,
 *     display_title?: string,
 *     display_meta?: list<string>,
 *     title_path?: string,
 *     title_name?: string,
 *     nav_path?: string,
 *     nav_file_id?: int,
 *     title_kind?: string|null,
 *     in_library?: bool,
 *     poster?: string,
 *     tvdb_id?: string|null,
 *     tmdb_id?: string|null,
 *     imdb_id?: string|null,
 *     place?: array{label: string, value: string, path: bool}|null,
 *     filter_rules?: list<array{source: string, field: string, operator: string, values: list<string>}>
 * }> $items
 *
 * `title` is the raw entity name the click handler filters by, and the two rendered
 * lines come pre-composed from {@see \App\Web\Presenters\GeneralSearchResultPresenter}.
 * `place` is where a row is, set only on rows that read the same as another row of the list.
 *
 * @var bool|null $fileSearch whether the files whose names hold the query follow in a request of their own
 * @var bool|null $closeSearch whether the close matches of a misspelled query follow in a request of their own
 * @var string|null $part `files` for those files, `close` for those matches, and empty for the first part
 * @var bool|null $followsHits whether the part before them has hits
 * @var bool|null $stopped whether the search stopped at its time limit
 * @var bool|null $topSearchAllLibraries the layout global for `ui.top_search_all_libraries`
 * @var bool|null $jumpKeepsFilterPreset the layout global for `ui.jump_keeps_filter_preset`
 * @var bool|null $titleKeepsFilterPreset the layout global for `ui.title_keeps_filter_preset`
 * @var JumpLinks|null $jumpLinks builds each row's href from the tab state the request sent
 */
$items = $items ?? [];
// Each href is what a middle click or a new tab opens, so it names what the left click keeps
// from the tab and what its jump drops. A title opens the title whatever Search Only Current
// Library and Folder says, and the server gives way on the library when the title lies outside it.
$jumpLinks = ($jumpLinks ?? null) instanceof JumpLinks
    ? $jumpLinks
    : new JumpLinks([], (bool) ($jumpKeepsFilterPreset ?? true), false, false, (bool) ($titleKeepsFilterPreset ?? false));
$searchesAllLibraries = (bool) ($topSearchAllLibraries ?? true);
$lensHref = static function (array $lens) use ($searchesAllLibraries, $jumpLinks): string {
    /** @var array<string, string|null> $lens */
    return $searchesAllLibraries ? $jumpLinks->toAllLibraries($lens) : $jumpLinks->withinPlaces($lens);
};
$query = trim(Cast::toString($query ?? ''));
$hasMore = !empty($has_more);
$shownCount = Cast::toInt($shown_count ?? 0);
$fileSearch = !empty($fileSearch);
$closeSearch = !empty($closeSearch);
$part = Cast::toString($part ?? '');
$isFilePart = $part === 'files';
$isFirstPart = !$isFilePart && $part !== 'close';
$followsHits = !empty($followsHits);
$stopped = !empty($stopped);

if ($query === '') {
    return;
}
?>

<?php if ($isFirstPart): ?>
<a class="search-suggestion-item search-suggestion-search-all is-highlighted"
        role="option"
        href="<?= ViewEscape::escape($lensHref(['q' => $query])); ?>"
        data-action="search-all"
        data-query="<?= ViewEscape::escape($query); ?>">
    <span class="suggestion-poster-frame">
        <span class="suggestion-poster suggestion-poster-fallback">
            <i class="<?= Icon::Search->classes() ?>"></i>
        </span>
    </span>
    <span class="suggestion-text">
        <span class="suggestion-title">Search: <?= ViewEscape::escape($query); ?></span>
    </span>
</a>
<?php elseif ($items !== [] && ($followsHits || !$isFilePart)): ?>
    <div class="search-suggestions-heading" role="presentation"><?= $isFilePart ? 'Files' : 'Similar matches' ?></div>
<?php endif; ?>

<?php if ($items === [] && !$fileSearch && !$stopped && !$followsHits && $part !== 'close'): ?>
    <?= EmptyState::line('No matches.') ?>
<?php endif; ?>

<?php
// Defines $showPath(), so the visible "Scan: <path>" label follows the user's chosen
// path form. The data-path attribute the scan action reads stays in server form.
require __DIR__ . '/_path-display.php';
/** @var callable(string): string $showPath */
?>
<?php foreach ($items as $item): ?>
    <?php if (($item['kind'] ?? '') === 'scan_path'): ?>
        <button class="search-suggestion-item search-suggestion-scan-path"
                type="button"
                role="option"
                data-action="scan-this-path"
                data-path="<?= ViewEscape::path(Cast::toString($item['path'] ?? '')); ?>">
            <span class="suggestion-poster-frame">
                <span class="suggestion-poster suggestion-poster-fallback">
                    <i class="fa-solid fa-magnifying-glass-plus"></i>
                </span>
            </span>
            <span class="suggestion-text">
                <span class="suggestion-title">Scan: <?= ViewEscape::shownPath($showPath(Cast::toString($item['path'] ?? ''))); ?></span>
                <span class="suggestion-meta"><?= ViewEscape::escape(Cast::toString($item['meta'] ?? '')); ?></span>
            </span>
        </button>
        <?php continue; ?>
    <?php endif; ?>
    <?php
    $entityType = Cast::toString($item['entity_type'] ?? 'movie');
    // Album covers, artists and people are square, and posters are not.
    $isSquare = in_array($entityType, [GeneralSearchTypeCatalog::ARTIST, GeneralSearchTypeCatalog::PERSON], true)
        || (GeneralSearchTypeCatalog::titleKindOf($entityType)
            ?? GeneralSearchTypeCatalog::entryKindOf($entityType)
            ?? MediaKind::fromTitleKind($item['title_kind'] ?? null)) === MediaKind::Music;
    $posterClass = 'suggestion-poster' . ($isSquare ? ' suggestion-poster--square' : '');
    $poster = trim(Cast::toString($item['poster'] ?? ''));
    $rules = $item['filter_rules'] ?? [];
    // The rule list is the authority for which action a row carries. A hit that spans
    // many folders, an artist or a person, is expressed as a filter. Every other hit opens
    // its title, and an episode, a track, or a file opens selected inside it. A hit with no
    // title goes to its folder.
    $isFilterHit = $rules !== [];
    $filterRules = Json::encodeDisplayValue($rules) ?? 'null';
    $titleId = Cast::toInt($item['media_title_id'] ?? 0);
    $titleName = Cast::toString($item['title_name'] ?? ($item['title'] ?? ''));
    $titlePath = Cast::toString($item['title_path'] ?? '');
    $navPath = Cast::toString($item['nav_path'] ?? $titlePath);
    $fileId = Cast::toInt($item['nav_file_id'] ?? 0);
    $opensTitle = !$isFilterHit && $titleId > 0 && $titlePath !== '';
    // A pick answers the typed query, so no href carries the tab's search.
    $navigationUrl = match (true) {
        $isFilterHit => $lensHref(['temp_filters' => $filterRules, 'q' => null]),
        $opensTitle => $jumpLinks->toTitle($titleId, $titleName, ['q' => null, 'select_file' => $fileId > 0 ? (string) $fileId : null]),
        $navPath === '' => '/media',
        default => $jumpLinks->toPath($navPath, ['q' => null]),
    };
    $inLibrary = ($item['in_library'] ?? true) !== false;
    $displayTitle = Cast::toString($item['display_title'] ?? '');
    $displayMeta = Cast::toStringList($item['display_meta'] ?? null);
    $place = $item['place'] ?? null;
    ?>
    <a class="search-suggestion-item<?= $inLibrary ? '' : ' is-not-in-library'; ?>"
            role="option"
            href="<?= ViewEscape::escape($navigationUrl); ?>"
            data-action="<?= $isFilterHit ? 'select-suggestion-filter' : 'select-suggestion-title'; ?>"
            data-title-id="<?= $opensTitle ? $titleId : 0; ?>"
            data-title-path="<?= ViewEscape::path($opensTitle ? $titlePath : $navPath); ?>"
            data-title-name="<?= ViewEscape::escape($titleName); ?>"
            data-file-id="<?= $opensTitle ? $fileId : 0; ?>"
            data-file-path="<?= ViewEscape::path($opensTitle && $fileId > 0 ? $navPath : ''); ?>"
            data-title="<?= ViewEscape::escape(Cast::toString($item['title'] ?? '')); ?>"
            data-filter-rules="<?= ViewEscape::jsonAttribute($rules); ?>">
        <span class="suggestion-poster-frame<?= $isSquare ? ' suggestion-poster-frame--square' : ''; ?>">
            <span class="<?= ViewEscape::escape($posterClass . ' suggestion-poster-fallback'); ?>">
                <i class="<?= ViewEscape::escape(GeneralSearchTypeCatalog::icon($entityType)); ?>"></i>
            </span>
            <?php if ($poster !== ''): ?>
                <img class="<?= ViewEscape::escape($posterClass . ' is-pending'); ?>"
                     src="<?= ViewEscape::escape($poster); ?>"
                     alt=""
                     aria-hidden="true"
                     loading="lazy"
                     data-search-poster>
            <?php endif; ?>
        </span>
        <span class="suggestion-text">
            <span class="suggestion-title"><?= ViewEscape::escape($displayTitle !== '' ? $displayTitle : '-'); ?></span>
            <span class="suggestion-meta parts">
                <?= LineParts::html($displayMeta !== [] ? $displayMeta : [GeneralSearchTypeCatalog::label($entityType)]); ?>
                <?php if (is_array($place)): ?>
                    <span><span class="suggestion-label"><?= ViewEscape::escape($place['label']); ?></span> <?= $place['path'] ? ViewEscape::shownPath($showPath($place['value'])) : ViewEscape::name($place['value']); ?></span>
                <?php endif; ?>
                <?php if (!empty($item['tvdb_id'])): ?>
                    <span><span class="suggestion-label">TVDB</span> <span class="suggestion-id"><?= ViewEscape::escape(Cast::toString($item['tvdb_id'])); ?></span></span>
                <?php endif; ?>
                <?php if (!empty($item['tmdb_id'])): ?>
                    <span><span class="suggestion-label">TMDB</span> <span class="suggestion-id"><?= ViewEscape::escape(Cast::toString($item['tmdb_id'])); ?></span></span>
                <?php endif; ?>
                <?php if (!empty($item['imdb_id'])): ?>
                    <span><span class="suggestion-label">IMDb</span> <span class="suggestion-id"><?= ViewEscape::escape(Cast::toString($item['imdb_id'])); ?></span></span>
                <?php endif; ?>
                <?php if (!$inLibrary): ?>
                    <?php // The row still opens, landing on the metadata with an empty file
                          // table. Saying so here is what turns that into an answer instead of
                          // a dead click.?>
                    <span class="suggestion-flag" data-tooltip="No file for this in the library. Opening it shows its metadata with an empty file list.">Not in library</span>
                <?php endif; ?>
            </span>
        </span>
        <span class="suggestion-type-icon"
              aria-label="<?= ViewEscape::escape(GeneralSearchTypeCatalog::label($entityType)); ?>"
              data-tooltip="<?= ViewEscape::escape(GeneralSearchTypeCatalog::label($entityType)) ?>">
            <i class="<?= ViewEscape::escape(GeneralSearchTypeCatalog::icon($entityType)); ?>"></i>
        </span>
    </a>
<?php endforeach; ?>

<?php if ($hasMore): ?>
    <div class="search-suggestions-footer">
        Showing the first <?= ViewEscape::escape(CountFormatter::format($shownCount)); ?> <?= $isFilePart ? 'files' : 'results' ?>. Refine your search to narrow down.
    </div>
<?php endif; ?>

<?php if ($stopped && $isFirstPart): ?>
    <div class="search-suggestions-footer">The search ran out of time. Search again for the rest.</div>
<?php elseif ($stopped): ?>
    <a class="search-suggestion-item"
            role="option"
            href="<?= ViewEscape::escape($lensHref(['q' => $query])); ?>"
            data-action="search-all"
            data-query="<?= ViewEscape::escape($query); ?>">
        <span class="suggestion-poster-frame">
            <span class="suggestion-poster suggestion-poster-fallback">
                <i class="<?= Icon::Search->classes() ?>"></i>
            </span>
        </span>
        <span class="suggestion-text">
            <span class="suggestion-title">More files may match. The table shows them all.</span>
        </span>
    </a>
<?php endif; ?>

<?php if ($fileSearch): ?>
    <div class="search-suggestions-files"
         role="group"
         aria-label="Files"
         hx-get="/media/search"
         hx-trigger="load"
         hx-target="this"
         hx-swap="innerHTML"
         hx-include="closest .top-search-shell"
         hx-vals="<?= ViewEscape::jsonAttribute([
             'part' => 'files',
             'q' => $query,
             'follows' => $items === [] ? '0' : '1',
             'shown' => implode(',', array_column(array_filter($items, static fn(array $item): bool => ($item['entity_type'] ?? '') === GeneralSearchTypeCatalog::FILE), 'id')),
         ]) ?>">
        <?= $items === [] ? EmptyState::loading('Searching files…') : '' ?>
    </div>
<?php endif; ?>

<?php if ($closeSearch): ?>
    <div class="search-suggestions-close"
         role="group"
         aria-label="Similar Matches"
         hx-get="/media/search"
         hx-trigger="load delay:700ms"
         hx-target="this"
         hx-swap="innerHTML"
         hx-include="closest .top-search-shell"
         hx-vals="<?= ViewEscape::jsonAttribute([
             'part' => 'close',
             'q' => $query,
             'shown' => implode(',', array_map(static fn(array $item): string => Cast::toString($item['entity_type'] ?? '') . ':' . Cast::toInt($item['id'] ?? 0), $items)),
         ]) ?>"></div>
<?php endif; ?>

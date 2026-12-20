<?php
declare(strict_types=1);

use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\Config\ServiceIconCatalog;
use App\Connections\Registry\ConnectionRole;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\MediaServer\Support\MediaServerCalendarDay;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\IdNumber;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\LineParts;
use App\Web\Presenters\Logo;
use App\Web\Presenters\MediaDetailTitlePanel;
use App\Web\Presenters\MetadataSourcesLine;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\TitleSources;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The detail sheet: one 220 px pane per tab, under the band.
 *
 * Required by partials/media-detail-panel.php, whose variables it reads. Every pane renders
 * hidden, and app/media-panel-sheet shows the one its tab opens. A pane with `data-pane-src`
 * fetches its body on its first open: Cast, the title's details under Overview, whose totals
 * over every file of the title would slow each row click, the comparison tables, a folder's
 * Totals and Tags. A pane marked `data-columns` holds a comparison, whose own row carries its
 * Columns button, so the tool row holds only Keep Open and Close.
 *
 * @var array<string, string> $tabs
 * @var array<string, mixed> $detail
 * @var array{volume?: int|null, number?: int|null, name?: string, release_date?: string, duration?: float|null, summary?: string}|null $entry
 * @var string $code
 * @var string $memberTerm
 * @var MediaKind|null $kind
 * @var bool $isFileView
 * @var bool $isAlbum
 * @var int $mediaTitleId
 * @var list<array{key: string, label: string, url: string, details: array<string, mixed>, rows: list<array{label: string, value?: string, valueHtml?: string}>, identity_rows: list<array{label: string, value?: string, valueHtml?: string}>, rating_rows: list<array{label: string, value?: string, valueHtml?: string}>, lists: list<array{label: string, values: list<string>}>, links?: list<array{label: string, url: string}>, lines?: list<array{tone: \App\Web\Presenters\StatusTone, text: string, advice?: string, href: string}>, preview?: array{id: int, name: string}}> $sources
 * @var list<array{key: string, label: string, url: string, details: array<string, mixed>}> $linkedSources
 * @var list<string> $lockSources The media servers among them, which may hold locks the app set.
 * @var list<array{label: string, value: string, logo: string}> $ratings
 * @var list<array{label: string, url: string, id: string, logo: string, found_by: string, chip: bool}> $sites
 * @var \App\Web\Presenters\MediaDetailFilePanels|null $filePanels
 * @var string $filePath
 * @var string $folderPath
 * @var callable(string): string $showPath
 * @var callable(string, string, string, string=): string $copySlot
 * @var callable(mixed): string $eventHtml
 * @var callable(mixed): string $dateOnly
 * @var callable(float): string $formatDuration
 * @var callable(int): string $formatBytes
 * @var callable(array<string, mixed>): string $rowValueHtml
 * @var string $runtime
 * @var int $fileSize
 * @var int $mediaId
 * @var callable(string): string $sourceDot
 * @var list<array{key: string, name: string, url: string, tooltip: string}> $metadataNames
 * @var \App\Web\Presenters\MediaFolderSummary|null $folderSummary
 * @var \App\Web\Presenters\MetadataChoicesPanel|null $metadataChoices
 * @var \App\Web\Repositories\AlbumArtistTexts|null $albumArtists
 * @var bool $isVolumeFolder
 * @var bool $hasFolderFiles
 * @var int $libraryId
 * @var string $groupTerm
 */

/** A pane's source under `/partials/title/{id}/files`, with its query. */
$filesSource = static fn(array $query): string => '/partials/title/' . $mediaTitleId . '/files?'
    . http_build_query(array_filter($query, static fn(mixed $value): bool => $value !== '' && $value !== 0));
$kindParam = $kind?->titleKind() ?? '';
// How many values of a source's list show before the rest go behind Show More, because a
// provider's Details can hold hundreds of keywords or other names.
$listShown = 20;

// Each source's overview, with the one the merge picked shown first.
$overviews = TitleSources::overviews($sources, Cast::toString($detail['summary'] ?? ''));
$genres = [];
foreach ($sources as $source) {
    foreach ($source['lists'] as $list) {
        if ($list['label'] === 'Genres' && $list['values'] !== []) {
            $genres = $list['values'];
            break 2;
        }
    }
}
// An album's status is its artist's, which says nothing about the album, so it is left out.
$seriesMeta = array_values(array_filter([
    trim(Cast::toString($detail['studio'] ?? '')),
    $isAlbum ? '' : MediaDetailTitlePanel::status(Cast::toString($detail['status'] ?? '')),
]));

/**
 * The fields the sources can disagree on, each source's value per field. A field where two or
 * more sources hold different values is a difference.
 */
$comparedFields = [
    'Title' => ['title'],
    'Original Title' => ['original_title'],
    'Year' => ['year'],
    'Studio' => ['studio'],
    'Released' => ['release_date', 'originally_available_at'],
    'Content Rating' => ['certification', 'content_rating'],
    'Status' => ['status'],
];
$comparison = [];
foreach ($comparedFields as $field => $keys) {
    $values = [];
    foreach ($sources as $source) {
        $value = '';
        foreach ($keys as $key) {
            $value = trim(Cast::toString($source['details'][$key] ?? ''));
            if ($value !== '') {
                break;
            }
        }
        $values[$source['key']] = match ($key) {
            'originally_available_at' => MediaServerCalendarDay::of($value),
            'release_date' => $dateOnly($value),
            'status' => MediaDetailTitlePanel::status($value),
            default => $value,
        };
    }
    $distinct = array_unique(array_filter($values, static fn(string $value): bool => $value !== ''));
    $comparison[] = ['field' => $field, 'values' => $values, 'differs' => count($distinct) > 1];
}
$differences = array_values(array_filter($comparison, static fn(array $row): bool => $row['differs']));

/** Whether a source is the one a person put first for the title. A provider's key is its logo's, or its type. */
$isFirstSource = static fn(array $source): bool => $metadataChoices !== null && $metadataChoices->first !== ''
    && ($metadataChoices->source === MetadataSource::SERVARR
        ? ConnectionRole::forType(Cast::toString($source['key'] ?? '')) === ConnectionRole::MediaManager
        : in_array($source['key'] ?? '', [$metadataChoices->source, ServiceIconCatalog::logo($metadataChoices->source)], true));
// A movie or a series has metadata provider matches, which the Metadata Matches dialog shows.
$hasMatches = $mediaTitleId > 0 && ($kind === MediaKind::Movie || $kind === MediaKind::Series);
$choicesButton = $metadataChoices === null ? '' : '<button type="button" class="btn btn--link" data-action="metadata-choices.open" data-title-id="' . (int) $metadataChoices->titleId . '">Metadata Choices</button>';

// An episode airs and a track is released.
$datedWord = $isAlbum ? 'released ' : 'aired ';

/**
 * The fact rows of a key and value grid.
 *
 * @param list<array<string, mixed>> $rows
 */
$factsHtml = static function (array $rows) use ($rowValueHtml, $eventHtml): string {
    $html = '';
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        /**
         * @var array<string, mixed> $row
         * @var string $valueHtml the row's value, a time element or markup a presenter escaped
         */
        $valueHtml = isset($row['event']) ? $eventHtml($row['event']) : $rowValueHtml($row);
        if ($valueHtml === '') {
            continue;
        }
        $html .= '<dt>' . ViewEscape::escape(Cast::toString($row['label'] ?? '')) . '</dt><dd>' . $valueHtml . '</dd>';
    }
    return $html;
};
?>
<div class="media-detail__sheet" id="media-detail-sheet" hidden>
    <div class="media-panel-tools media-panel-tools--hang">
        <button type="button" class="btn btn--quiet btn--sm btn--icon" data-action="media-panel.toggle-keep-open"
                aria-pressed="false" data-tooltip="Keeps this sheet open on the tab you used last when you select another row" aria-label="Pin Open">
            <?= Icon::Pin->html() ?>
        </button>
        <button type="button" class="btn btn--quiet btn--sm btn--icon" data-action="media-panel.close-sheet"
                data-tooltip="Close" aria-label="Close">
            <i class="fa-solid fa-chevron-up" aria-hidden="true"></i>
        </button>
    </div>
    <?php // The Metadata line under the tabs, as one line, for while the band has no room for it beside them.?>
    <?php if ($metadataNames !== []): ?>
        <p class="media-detail__sheet-sources"><?= MetadataSourcesLine::partsHtml($metadataNames) ?></p>
    <?php endif; ?>

    <?php /*
        Overview: the episode, the series' overview from each source and the ratings, then the
        title's details. The two are pages the pane snaps between, and the details' heading
        stands at the foot of the first, so neither page shows the other cut off.
    */ ?>
    <?php $albumArtist = $albumArtists?->artist; ?>
    <div class="media-detail__pane<?= $mediaTitleId > 0 ? ' media-detail__pane--pages' : '' ?><?= $albumArtist !== null ? ' media-detail__pane--artist' : '' ?>" id="media-detail-pane-overview" role="tabpanel" aria-labelledby="media-detail-tab-overview" data-pane="overview" hidden>
        <div class="media-detail__columns<?= $albumArtist !== null ? ' media-detail__columns--artist' : '' ?> media-detail__page">
            <?php
            $entryName = Cast::toString($entry['name'] ?? '');
            $entrySummary = Cast::toString($entry['summary'] ?? '');
            ?>
            <?php if ($isFileView && $entryName !== ''): ?>
                <div class="media-detail__block">
                    <div class="media-detail__block-head"><span class="media-detail__eyebrow"><?= ViewEscape::escape($memberTerm !== '' ? $memberTerm : 'Episode') ?></span></div>
                    <h4 class="media-detail__block-title"><?= $copySlot('<span>' . ViewEscape::name($entryName) . '</span>', $entryName, 'Copy the ' . strtolower($memberTerm !== '' ? $memberTerm : 'episode') . ' title') ?></h4>
                    <div class="media-detail__meta"><span class="parts">
                        <?= LineParts::html([
                            $code,
                            $dateOnly($entry['release_date'] ?? '') !== '' ? $datedWord . $dateOnly($entry['release_date'] ?? '') : '',
                            $formatDuration(Cast::toFloat($entry['duration'] ?? 0)),
                        ]) ?>
                    </span></div>
                    <?php if ($entrySummary !== ''): ?>
                        <p class="media-detail__summary"><?= OptionName::marked($entrySummary) ?></p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
            <?php if ($isVolumeFolder && $folderSummary !== null): ?>
                <?php $memberNoun = strtolower($memberTerm !== '' ? $memberTerm : 'file'); ?>
                <div class="media-detail__block">
                    <div class="media-detail__block-head"><span class="media-detail__eyebrow"><?= ViewEscape::escape($groupTerm !== '' ? $groupTerm : 'Folder') ?></span></div>
                    <h4 class="media-detail__block-title"><?= ViewEscape::escape($folderSummary->volumeName !== '' ? $folderSummary->volumeName : trim($groupTerm . ' ' . (int) $folderSummary->volume)) ?></h4>
                    <div class="media-detail__meta"><span class="parts">
                        <?= LineParts::html([
                            CountFormatter::withNoun($folderSummary->fileCount, $memberNoun, $memberNoun . 's'),
                            $folderSummary->airedFrom !== '' ? $datedWord . $folderSummary->airedFrom . ($folderSummary->airedTo !== $folderSummary->airedFrom ? ' to ' . $folderSummary->airedTo : '') : '',
                            $formatDuration($folderSummary->duration),
                        ]) ?>
                    </span></div>
                    <?php if ($folderSummary->volumeSummary !== ''): ?>
                        <p class="media-detail__summary"><?= OptionName::marked($folderSummary->volumeSummary) ?></p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
            <?php // A file without a title has no About block, because no source speaks of it.?>
            <div class="media-detail__block media-detail__block--wide"<?= $mediaTitleId > 0 || $overviews !== [] || $genres !== [] || $seriesMeta !== [] ? '' : ' hidden' ?>>
                <div class="media-detail__block-head">
                    <span class="media-detail__eyebrow"><?= ViewEscape::escape($kind === MediaKind::Series ? 'Series' : 'About') ?></span>
                    <?php // One overview shows whose it is only when its connection is off, so the line under it names a source.?>
                    <?php // A metadata provider that holds the title's record says Matched inside its toggle.?>
                    <?php if (count($overviews) > 1 || ($overviews !== [] && !$overviews[0]['in_use'])): ?>
                        <span class="segmented-control segmented-control--sm" role="group" aria-label="Overview from">
                            <?php foreach ($overviews as $index => $overview): ?>
                                <button type="button" class="segmented-control__item<?= $index === 0 ? ' is-active' : '' ?>"
                                        aria-pressed="<?= $index === 0 ? 'true' : 'false' ?>"
                                        data-action="media-panel.overview-source" data-source="<?= ViewEscape::escape($overview['key']) ?>"><?= ViewEscape::escape($overview['label']) ?><?= $overview['matched'] ? ' ' . Badge::html('Matched', BadgeTone::Success, small: true) : '' ?></button>
                            <?php endforeach; ?>
                        </span>
                    <?php endif; ?>
                    <?php if ($hasMatches): ?>
                        <button type="button" class="btn btn--link media-detail__matches-link" data-action="metadata-matches.open" data-title-id="<?= $mediaTitleId ?>">Metadata Matches…</button>
                    <?php endif; ?>
                </div>
                <?php if ($metadataChoices !== null && $metadataChoices->first !== '' && !$metadataChoices->holds): ?>
                    <?= Callout::html(
                        ViewEscape::escape($metadataChoices->emptyText()),
                        CalloutTone::Warning,
                        Icon::StatusWarning,
                        small: true,
                        extra: 'media-detail__callout',
                        trailing: ($metadataChoices->provider ? '<button type="button" class="btn btn--link" data-action="metadata-matches.open" data-title-id="' . $metadataChoices->titleId . '">Find a Match</button> ' : '') . $choicesButton,
                    ) ?>
                <?php endif; ?>
                <?php foreach ($overviews as $index => $overview): ?>
                    <p class="media-detail__summary media-detail__summary--clamped" data-overview-source="<?= ViewEscape::escape($overview['key']) ?>"<?= $index === 0 ? '' : ' hidden' ?>><?= OptionName::marked($overview['summary']) ?></p>
                    <?php if (!$overview['in_use']): ?>
                        <?php // The line's classes set its display, so a plain wrapper carries `hidden` for the switch.?>
                        <div data-overview-source="<?= ViewEscape::escape($overview['key']) ?>"<?= $index === 0 ? '' : ' hidden' ?>><div class="media-detail__source-lines"><div class="media-detail__source-line"><?= InlineStatus::html(TitleSources::CONNECTION_OFF_LINE, StatusTone::Neutral, small: true) ?></div></div></div>
                    <?php endif; ?>
                <?php endforeach; ?>
                <?php if ($overviews === []): ?>
                    <?= EmptyState::line('No source has an overview of this title.') ?>
                <?php endif; ?>
                <?php if ($genres !== [] || $seriesMeta !== []): ?>
                    <div class="media-detail__genres">
                        <?php foreach ($genres as $genre): ?><?= Badge::html(Cast::toString($genre), small: true) ?><?php endforeach; ?>
                        <?php if ($seriesMeta !== []): ?><span class="media-detail__meta"><span class="parts parts--inline"><?= LineParts::html($seriesMeta) ?></span></span><?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
            <?php if ($albumArtist !== null): ?>
                <?php // What the NFO file of the album's artist says. The band names the artist, so a name stands here only beside others.?>
                <div class="media-detail__block media-detail__block--wide media-detail__block--artist">
                    <div class="media-detail__block-head"><span class="media-detail__eyebrow">Artist</span></div>
                    <?php if ($albumArtists->several): ?>
                        <h4 class="media-detail__block-title"><?= ViewEscape::name($albumArtist->name) ?></h4>
                    <?php endif; ?>
                    <?php if ($albumArtist->dates() !== []): ?>
                        <div class="media-detail__meta"><span class="parts"><?= LineParts::html($albumArtist->dates()) ?></span></div>
                    <?php endif; ?>
                    <?php if ($albumArtist->biography !== ''): ?>
                        <p class="media-detail__summary media-detail__summary--clamped media-detail__summary--lines"><?= ViewEscape::escape($albumArtist->biography) ?></p>
                    <?php endif; ?>
                    <?php if ($albumArtist->genres !== []): ?>
                        <div class="media-detail__genres" data-fold-lines="2">
                            <?php foreach ($albumArtist->genres as $genre): ?><?= Badge::html($genre, small: true) ?><?php endforeach; ?>
                            <?= Badge::html('', small: true, attributes: ['data-fold-more' => true, 'hidden' => true]) ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
            <?php if ($ratings !== []): ?>
                <?php // The tiles name themselves by their logos and labels, so they take no heading and the room it would use.?>
                <div class="media-detail__block media-detail__block--ratings" role="group" aria-label="Ratings">
                    <div class="media-detail__tiles media-detail__tiles--ratings">
                        <?php foreach ($ratings as $entryRating): ?>
                            <span class="stat-tile stat-tile--mark" data-tooltip="<?= ViewEscape::escape($entryRating['label'] . ' ' . $entryRating['value']) ?>">
                                <?php // A logo sits on its brand's dark ground, which is the same in both themes, so the mark looks the same in each.?>
                                <?= Logo::exists($entryRating['logo'])
                                    ? '<span class="media-detail__rating-ground" style="--media-detail-rating-ground: var(--' . ViewEscape::escape($entryRating['logo']) . '-bg)">' . Logo::html($entryRating['logo'], class: 'media-detail__rating-mark') . '</span>'
                                    : Icon::Rating->html('media-detail__rating-mark media-detail__rating-star') ?>
                                <b class="stat-tile__value"><?= ViewEscape::escape($entryRating['value']) ?></b><span class="stat-tile__label"><?= ViewEscape::escape($entryRating['label']) ?></span>
                            </span>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
        <?php if ($mediaTitleId > 0): ?>
            <section class="media-detail__page media-detail__fold" aria-labelledby="media-detail-title-details">
                <h5 class="media-detail__fold-head" id="media-detail-title-details">Title Details</h5>
                <div class="media-detail__lazy" data-pane-src="/partials/title/<?= $mediaTitleId ?>/details">
                    <?= EmptyState::loading('Loading title details…') ?>
                </div>
            </section>
        <?php endif; ?>
    </div>

    <?php if (isset($tabs['file']) && $filePanels !== null): ?>
        <?php // File: the name and the folder over a divider, then the facts and four tiles.?>
        <div class="media-detail__pane" id="media-detail-pane-file" role="tabpanel" aria-labelledby="media-detail-tab-file" data-pane="file" hidden>
            <div class="media-detail__file">
                <div>
                    <div class="media-detail__file-head">
                        <div class="media-detail__file-name"><?= $copySlot('<span class="media-detail__truncate">' . ViewEscape::name(basename($filePath)) . '</span>', basename($filePath), 'Copy the file name') ?></div>
                        <div class="media-detail__file-folder"><?= $copySlot('<i class="fa-solid fa-folder media-detail__folder-icon" aria-hidden="true"></i><span class="media-detail__truncate">' . ViewEscape::shownPath($showPath($folderPath)) . '</span>', $folderPath, 'Copy the folder path') ?></div>
                    </div>
                    <dl class="media-detail__facts media-detail__facts--four">
                        <?= $factsHtml(array_values(array_filter($filePanels->fileRows, static fn(array $row): bool => !in_array($row['label'], ['Name', 'Size', 'Overall bitrate'], true)))) ?>
                        <?= $factsHtml(array_values(array_filter($filePanels->containerRows, static fn(array $row): bool => $row['label'] !== 'Duration'))) ?>
                    </dl>
                </div>
                <div class="media-detail__tiles media-detail__tiles--file">
                    <?php
                    $overallBitrate = '';
                    foreach ($filePanels->fileRows as $row) {
                        if ($row['label'] === 'Overall bitrate') {
                            $overallBitrate = Cast::toString($row['value'] ?? '');
                        }
                    }
                    $tiles = array_filter([
                        'Size' => $fileSize > 0 ? $formatBytes($fileSize) : '',
                        'Duration' => $runtime,
                        'Overall bitrate' => $overallBitrate,
                        'Video' => $filePanels->videoLabel,
                    ], static fn(string $value): bool => $value !== '');
                    ?>
                    <?php foreach ($tiles as $tileLabel => $tileValue): ?>
                        <span class="stat-tile"><b class="stat-tile__value"><?= ViewEscape::escape($tileValue) ?></b><span class="stat-tile__label"><?= ViewEscape::escape($tileLabel) ?></span></span>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <?php if (isset($tabs['file']) && $hasFolderFiles && $folderSummary !== null): ?>
        <?php // A folder's Files: every file under it, of any type, a subfolder at a time.?>
        <div class="media-detail__pane media-detail__pane--flush" id="media-detail-pane-file" role="tabpanel" aria-labelledby="media-detail-tab-file" data-pane="file" data-columns="1" hidden>
            <div class="media-detail__lazy" data-pane-src="<?= ViewEscape::escape($filesSource(['folder' => $folderSummary->path, 'view' => 'files'])) ?>">
                <?= EmptyState::loading('Loading the files…') ?>
            </div>
        </div>
    <?php endif; ?>

    <?php if (isset($tabs['tracks']) && $hasFolderFiles && $folderSummary !== null): ?>
        <?php // A folder's Tracks: what its files hold between them.?>
        <div class="media-detail__pane media-detail__pane--flush" id="media-detail-pane-tracks" role="tabpanel" aria-labelledby="media-detail-tab-tracks" data-pane="tracks" hidden>
            <div class="media-detail__lazy" data-pane-src="<?= ViewEscape::escape($filesSource(['folder' => $folderSummary->path, 'view' => 'totals'])) ?>">
                <?= EmptyState::loading('Loading the totals…') ?>
            </div>
        </div>
    <?php endif; ?>

    <?php if (isset($tabs['tracks']) && $filePanels !== null): ?>
        <?php
        // Tracks: one row per track, the video first, with a filter by kind.
        $trackRows = [];
        foreach ($filePanels->videoTracks as $track) {
            $trackRows[] = ['kind' => 'video', 'kindLabel' => 'Video', ...$track];
        }
        foreach ($filePanels->audioTracks as $track) {
            $trackRows[] = ['kind' => 'audio', 'kindLabel' => 'Audio', ...$track];
        }
        foreach ($filePanels->subtitleTracks as $track) {
            $trackRows[] = ['kind' => 'subtitle', 'kindLabel' => 'Subtitle', ...$track];
        }
        $kindCounts = ['video' => 0, 'audio' => 0, 'subtitle' => 0];
        foreach ($trackRows as $trackRow) {
            $kindCounts[$trackRow['kind']]++;
        }
        $kindFilters = [
            'video' => implode(', ', array_unique(array_column($filePanels->videoTracks, 'label'))),
            'audio' => implode(', ', $filePanels->audioFormats),
            'subtitle' => implode(', ', $filePanels->subtitleFormats),
        ];
        ?>
        <div class="media-detail__pane media-detail__pane--flush" id="media-detail-pane-tracks" role="tabpanel" aria-labelledby="media-detail-tab-tracks" data-pane="tracks" data-track-filter="all" hidden>
            <div class="media-detail__filters" role="group" aria-label="Show tracks">
                <button type="button" class="chip chip--sm" aria-pressed="true" data-action="media-panel.track-filter" data-filter="all">All <?= count($trackRows) ?></button>
                <?php foreach ($kindFilters as $filterKind => $filterLabel): ?>
                    <?php if ($kindCounts[$filterKind] > 0): ?>
                        <button type="button" class="chip chip--sm" aria-pressed="false" data-action="media-panel.track-filter" data-filter="<?= ViewEscape::escape($filterKind) ?>">
                            <?= match ($filterKind) { 'video' => Icon::TrackVideo->html(), 'audio' => Icon::TrackAudio->html(), default => Icon::TrackText->html() } ?> <?= ViewEscape::escape($filterLabel) ?><?= $kindCounts[$filterKind] > 1 ? ' ×' . (int) $kindCounts[$filterKind] : '' ?>
                        </button>
                    <?php endif; ?>
                <?php endforeach; ?>
                <button type="button" class="btn btn--sm media-detail__filters-end" data-action="media-panel.edit-tracks" data-file-id="<?= $mediaId ?>">
                    <?= Icon::EditTracks->html() ?> Edit Tracks
                </button>
            </div>
            <table class="data-table data-table--sm data-table--pan data-table--sticky">
                <thead><tr><th>Kind</th><th>Track</th><th class="data-table__wrap">Details</th><th>Flags</th></tr></thead>
                <tbody>
                <?php foreach ($trackRows as $track): ?>
                    <tr data-track-kind="<?= ViewEscape::escape($track['kind']) ?>">
                        <td><?= ViewEscape::escape($track['kindLabel']) ?></td>
                        <td><?= ViewEscape::escape(Cast::toString($track['label'])) ?></td>
                        <td class="data-table__wrap"><?= ViewEscape::escape(Cast::toString($track['value'])) ?></td>
                        <td><?php foreach ($track['flags'] as $flag): ?><?= Badge::html($flag->title(), $flag->badgeTone(), small: true) ?><?php endforeach; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

    <?php if (isset($tabs['members'])): ?>
        <?php // Episodes or Tracklist: the title's files in this library compared, on a file's own volume.?>
        <div class="media-detail__pane media-detail__pane--flush" id="media-detail-pane-members" role="tabpanel" aria-labelledby="media-detail-tab-members" data-pane="members" data-columns="1" hidden>
            <div class="media-detail__lazy" data-pane-src="<?= ViewEscape::escape($filesSource(['file' => $isFileView ? $mediaId : 0, 'library' => $libraryId, 'kind' => $kindParam])) ?>">
                <?= EmptyState::loading('Loading the ' . strtolower($tabs['members']) . '…') ?>
            </div>
        </div>
    <?php endif; ?>

    <?php if (isset($tabs['order'])): ?>
        <?php // Order: where a series stands in its episode orders, as its card on Episode Matching shows it.?>
        <div class="media-detail__pane" id="media-detail-pane-order" role="tabpanel" aria-labelledby="media-detail-tab-order" data-pane="order" hidden>
            <div class="media-detail__order">
                <?php // What the app's .plexmatch tells Plex, nothing where the app wrote none.?>
                <div class="media-detail__lazy" data-pane-src="/partials/title/<?= $mediaTitleId ?>/plexmatch"></div>
                <div class="media-detail__lazy" data-pane-src="/partials/title/<?= $mediaTitleId ?>/episode-orders">
                    <?= EmptyState::loading('Loading the episode orders…') ?>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <?php if (isset($tabs['sources'])): ?>
        <?php // Sources: one at a time from the list, or only the fields they disagree on.?>
        <div class="media-detail__pane" id="media-detail-pane-sources" role="tabpanel" aria-labelledby="media-detail-tab-sources" data-pane="sources" data-source="<?= ViewEscape::escape($sources[0]['key']) ?>" hidden>
            <div class="media-detail__sources">
                <div class="media-detail__source-list" role="group" aria-label="Source">
                    <?php foreach ($sources as $index => $source): ?>
                        <?php $sourceDiffers = array_filter($differences, static fn(array $row): bool => ($row['values'][$source['key']] ?? '') !== '' && count(array_filter($row['values'], static fn(string $value): bool => $value === ($row['values'][$source['key']] ?? ''))) === 1); ?>
                        <button type="button" class="media-detail__source-item<?= $index === 0 ? ' is-active' : '' ?>" aria-pressed="<?= $index === 0 ? 'true' : 'false' ?>"
                                data-action="media-panel.source" data-source="<?= ViewEscape::escape($source['key']) ?>">
                            <?= $sourceDot($source['key']) ?><?= ViewEscape::escape($source['label']) ?>
                            <?php if (!TitleSources::inUse($source)): ?><span class="media-detail__note">Turned Off</span><?php elseif ($isFirstSource($source)): ?><span class="media-detail__note">First Source</span><?php elseif ($sourceDiffers !== []): ?><span class="media-detail__note"><?= ViewEscape::escape(count($sourceDiffers) . (count($sourceDiffers) === 1 ? ' differs' : ' differ')) ?></span><?php endif; ?>
                        </button>
                    <?php endforeach; ?>
                    <?php if (count($sources) > 1): ?>
                        <button type="button" class="media-detail__source-item" aria-pressed="false" data-action="media-panel.source" data-source="differences">
                            <?= Icon::SourcesDiffer->html() ?> Where They Differ
                        </button>
                    <?php endif; ?>
                </div>
                <div class="media-detail__source-body">
                    <?php foreach ($sources as $index => $source): ?>
                        <div data-source-body="<?= ViewEscape::escape($source['key']) ?>"<?= $index === 0 ? '' : ' hidden' ?>>
                            <?php
                            // The first source's note sits in the head's empty room, to the left of
                            // the source's own button, rather than taking a row of the sheet.
                            ?>
                            <div class="media-detail__block-head">
                                <span class="media-detail__source-name"><?= $sourceDot($source['key']) ?><?= ViewEscape::escape($source['label']) ?></span>
                                <span class="media-detail__block-end media-detail__head-end">
                                    <?php if ($metadataChoices !== null && $isFirstSource($source)): ?>
                                        <span class="media-detail__head-note"><?= Icon::StatusInfo->html() ?><span><?= ViewEscape::escape($metadataChoices->firstText()) ?></span><?= $choicesButton ?></span>
                                    <?php endif; ?>
                                    <?php if ($source['url'] !== ''): ?>
                                        <a href="<?= ViewEscape::escape($source['url']) ?>" class="btn btn--sm" target="_blank" rel="noreferrer noopener">
                                            <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i> Open in <?= ViewEscape::escape($source['label']) ?>
                                        </a>
                                    <?php elseif (($source['preview']['id'] ?? 0) > 0): ?>
                                        <button type="button" class="btn btn--sm btn--cut" data-action="preview.open" data-file-id="<?= (int) $source['preview']['id'] ?>" data-ext="nfo" data-label="<?= ViewEscape::escape($source['preview']['name']) ?>"<?= ValueTitle::attribute('Open ' . $source['preview']['name']) ?>>
                                            <?= Icon::NfoFiles->html() ?> <span class="btn__cut">Open <?= ViewEscape::name($source['preview']['name']) ?></span>
                                        </button>
                                    <?php endif; ?>
                                </span>
                            </div>
                            <?php if (!TitleSources::inUse($source)): ?>
                                <?php // A source whose connection is off says so above its facts, which it keeps showing.?>
                                <?= Callout::html(ViewEscape::escape(TitleSources::CONNECTION_OFF_LINE), CalloutTone::Info, Icon::StatusInfo, small: true, extra: 'media-detail__callout') ?>
                            <?php endif; ?>
                            <?php if (in_array($kind, [MediaKind::Series, MediaKind::Movie], true) && $mediaTitleId > 0 && in_array($source['key'], $lockSources, true)): ?>
                                <?php // What the app locked of it there.?>
                                <div class="media-detail__lazy" data-pane-src="/partials/title/<?= $mediaTitleId ?>/metadata-locks?source=<?= ViewEscape::escape(rawurlencode($source['key'])) ?>"></div>
                            <?php endif; ?>
                            <dl class="media-detail__facts media-detail__facts--three"><?= $factsHtml([...$source['rows'], ...$source['identity_rows'], ...$source['rating_rows']]) ?></dl>
                            <?php foreach ($source['lists'] as $list): ?>
                                <?php // A long list, such as a title's keywords, shows its first values and the rest behind Show More,
                                // and a long value wraps inside its badge rather than widening the pane.?>
                                <?php $shownValues = array_slice($list['values'], 0, $listShown); ?>
                                <?php $moreValues = array_slice($list['values'], $listShown); ?>
                                <div class="media-detail__list">
                                    <span class="media-detail__list-label"><?= ViewEscape::escape($list['label']) ?></span>
                                    <?php foreach ($shownValues as $value): ?><?= Badge::html(Cast::toString($value), small: true, wrap: true) ?><?php endforeach; ?>
                                    <?php if ($moreValues !== []): ?>
                                        <details class="media-detail__name-more"><summary>Show <?= ViewEscape::escape(CountFormatter::format(count($moreValues))) ?> More</summary>
                                            <?php foreach ($moreValues as $value): ?><?= Badge::html(Cast::toString($value), small: true, wrap: true) ?><?php endforeach; ?>
                                        </details>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                            <?php foreach (['Trailers' => $source['trailers'] ?? [], 'Links' => $source['links'] ?? []] as $linksLabel => $links): ?>
                                <?php if ($links !== []): ?>
                                    <div class="media-detail__list">
                                        <span class="media-detail__list-label"><?= ViewEscape::escape($linksLabel) ?></span>
                                        <?php foreach ($links as $link): ?><?php if ($link['url'] === ''): ?><?= Badge::html($link['label'], small: true, wrap: true) ?><?php else: ?><a class="btn btn--link btn--xs" href="<?= ViewEscape::escape($link['url']) ?>" target="_blank" rel="noreferrer noopener"><?= ViewEscape::escape($link['label']) ?></a><?php endif; ?><?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            <?php endforeach; ?>
                            <?php if (($source['lines'] ?? []) !== []): ?>
                                <div class="media-detail__source-lines">
                                    <?php foreach ($source['lines'] as $line): ?>
                                        <div class="media-detail__source-line"><?= InlineStatus::markupHtml(ViewEscape::escape($line['text']), $line['tone'], small: true, advice: $line['advice'] ?? '') ?><?php if ($line['href'] !== ''): ?><a class="btn btn--link btn--xs" href="<?= ViewEscape::escape($line['href']) ?>">Show Files</a><?php endif; ?></div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                    <?php if (count($sources) > 1): ?>
                        <div data-source-body="differences" data-show-every="0" hidden>
                            <div class="media-detail__block-head">
                                <span class="media-detail__eyebrow"><?= count($differences) ?> of <?= count($comparison) ?> fields differ</span>
                                <button type="button" class="btn btn--link btn--xs media-detail__block-end" data-action="media-panel.show-every-field">Show Every Field</button>
                            </div>
                            <table class="data-table data-table--sm data-table--pan">
                                <thead><tr><th>Field</th><?php foreach ($sources as $source): ?><th><?= ViewEscape::escape($source['label']) ?></th><?php endforeach; ?></tr></thead>
                                <tbody>
                                <?php foreach ($comparison as $row): ?>
                                    <tr<?= $row['differs'] ? '' : ' data-same="1"' ?>>
                                        <td class="media-detail__muted"><?= ViewEscape::escape($row['field']) ?></td>
                                        <?php
                                        // The value most sources hold. Two values tied for most mark nothing, as in a comparison table.
                                        $counts = array_count_values(array_filter($row['values'], static fn(string $value): bool => $value !== ''));
                                        $mostHeld = $counts === [] ? [] : array_keys($counts, max($counts), true);
                                        $usual = count($mostHeld) === 1 ? (string) $mostHeld[0] : '';
                                        ?>
                                        <?php foreach ($sources as $source): ?>
                                            <?php $value = $row['values'][$source['key']] ?? ''; ?>
                                            <td<?= $row['differs'] && $usual !== '' && $value !== '' && $value !== $usual ? ' class="media-detail__odd"' : '' ?>><?= ViewEscape::escape($value) ?></td>
                                        <?php endforeach; ?>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <?php if (isset($tabs['cast'])): ?>
        <div class="media-detail__pane" id="media-detail-pane-cast" role="tabpanel" aria-labelledby="media-detail-tab-cast" data-pane="cast" hidden>
            <div class="media-detail__lazy media-detail__cast" data-pane-src="/partials/title/<?= $mediaTitleId ?>/cast">
                <?= EmptyState::loading('Loading the cast…') ?>
            </div>
        </div>
    <?php endif; ?>

    <?php if (isset($tabs['tags'])): ?>
        <div class="media-detail__pane" id="media-detail-pane-tags" role="tabpanel" aria-labelledby="media-detail-tab-tags" data-pane="tags" hidden>
            <div class="media-detail__lazy" data-pane-src="/partials/title/<?= $mediaTitleId ?>/tag-groups">
                <?= EmptyState::loading('Loading the tags…') ?>
            </div>
        </div>
    <?php endif; ?>

    <?php if (isset($tabs['links'])): ?>
        <div class="media-detail__pane" id="media-detail-pane-links" role="tabpanel" aria-labelledby="media-detail-tab-links" data-pane="links" hidden>
            <div class="media-detail__link-lists">
                <?php if ($linkedSources !== []): ?>
                    <div class="media-detail__link-list media-detail__link-list--connections">
                        <h5 class="media-detail__list-heading">Connections</h5>
                        <?php foreach ($linkedSources as $source): ?>
                            <?php $remoteId = trim(Cast::toString($source['details']['remote_id'] ?? $source['details']['title_id'] ?? '')); ?>
                            <div class="media-detail__link-row">
                                <?= $sourceDot($source['key']) ?>
                                <a href="<?= ViewEscape::escape($source['url']) ?>" target="_blank" rel="noreferrer noopener"><?= ViewEscape::escape($source['label']) ?></a>
                                <span class="media-detail__muted"><?= ViewEscape::escape(trim(Cast::toString($source['details']['connection_name'] ?? $source['details']['section_title'] ?? ''))) ?></span>
                                <?= $remoteId !== '' ? $copySlot(IdNumber::html($remoteId), $remoteId, 'Copy the ' . $source['label'] . ' ID') : '<span></span>' ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <?php
                // A site with an ID of its own, then the ones a search by another site's ID finds,
                // such as Trakt and MDBList, which carry no ID to show or copy.
                $siteColumns = [
                    'Sites' => array_values(array_filter($sites, static fn(array $site): bool => $site['found_by'] === '')),
                    'Lookups' => array_values(array_filter($sites, static fn(array $site): bool => $site['found_by'] !== '')),
                ];
                ?>
                <?php foreach ($siteColumns as $heading => $columnSites): ?>
                    <?php if ($columnSites !== []): ?>
                        <div class="media-detail__link-list<?= $heading === 'Lookups' ? ' media-detail__link-list--lookups' : '' ?>">
                            <h5 class="media-detail__list-heading"><?= ViewEscape::escape($heading) ?></h5>
                            <?php foreach ($columnSites as $site): ?>
                                <div class="media-detail__link-row">
                                    <?= Logo::exists($site['logo']) ? Logo::html($site['logo'], class: 'media-detail__logo') : '<span></span>' ?>
                                    <a href="<?= ViewEscape::escape($site['url']) ?>" target="_blank" rel="noreferrer noopener"><?= ViewEscape::escape($site['label']) ?></a>
                                    <span class="media-detail__muted"><?= $site['found_by'] !== '' ? 'By the ' . ViewEscape::escape($site['found_by']) . ' ID' : '' ?></span>
                                    <?= $site['id'] !== '' ? $copySlot(IdNumber::html($site['id']), $site['id'], 'Copy the ' . $site['label'] . ' ID') : '<span></span>' ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>
</div>

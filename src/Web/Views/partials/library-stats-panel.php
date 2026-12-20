<?php
declare(strict_types=1);

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Files\FileTypeService;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Library\Statistics\LibraryStatisticsCalculator;
use App\MediaServer\MediaServerService;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\GrowthChart;
use App\Web\Presenters\GrowthMeasures;
use App\Web\Presenters\LibraryBandSets;
use App\Web\Presenters\LibraryGrowth;
use App\Web\Presenters\LibraryStatsFilterLinks;
use App\Web\Presenters\LineParts;
use App\Web\Presenters\MetadataProviderSourceRows;
use App\Web\Presenters\PosterInitials;
use App\Web\Presenters\Spinner;
use App\Web\Presenters\StateDot;
use App\Web\Presenters\StateDotTone;
use App\Web\Presenters\TitleBackdrop;
use App\Web\Presenters\ViewEscape;
use App\Web\Templating\AssetVersionStamp;

/**
 * The library band: the media panel's idle view.
 *
 * At rest it is a header over one random title's artwork, with the library's name, its three
 * figures and a shelf of the newest titles. A poster on the shelf opens a card about its
 * title on hover, which app/library-band fetches into the peek. Explore Library opens the
 * drawer under the header, a nav of sections whose every value is a filter on the table.
 * Overview and History chart the library's growth from the payload's dated buckets. With the
 * Slim band height, library-stats-panel.css draws the header as one 44 px line, the height of the
 * slim detail band, with the name, the figures, the recent count, and Explore Library, and leaves
 * out the scope and the shelf. The band options button left of Explore Library opens the panel's
 * shared band options menu, which shows only its Band and Sheet sections from here.
 *
 * Variables injected by the controller:
 *
 * @param int|null $libraryId The library on screen, or null for every library.
 * @param string $libraryName Its name.
 * @param string $libraryMediaType The one media type its paths share, or `unknown`.
 * @param array<string, mixed> $stats The statistics payload, with the artwork URLs of the
 *                                    shelf and the backdrop pool spelled by the controller.
 * @param bool $isAllLibraries true when the band covers every library.
 * @param bool $isStale true when the figures are due a recalculation, which starts a
 *                      background run and watches for its answer.
 * @param bool $statsRunActive true while a statistics run is queued or running. Drives the
 *                             "Analyzing Libraries" badge, which is not shown for work that is
 *                             merely due.
 * @param string $headerBackground `fanart`, `banner` or `none`, the detail panel's setting.
 * @param string $recentHref The table filtered to the titles added in the last 30 days, or ''.
 * @param array<int, string> $libraryNames Every library's name by its id, for All Libraries.
 * @param array<string, list<string>> $provider_required_kinds The title kinds each metadata provider
 *                             type is required for, which its Sources row counts.
 */

$libraryId = Cast::toPositiveIntOrNull($libraryId ?? null);
$libraryName = Cast::toString($libraryName ?? '');
/** @var array<string, mixed> $stats */
$stats = is_array($stats ?? null) ? $stats : [];
$isAllLibraries = $isAllLibraries ?? false;
$isStale = $isStale ?? false;
// Whether a statistics run is happening now. Distinct from $isStale, which only says
// one is warranted, and the two are a minute apart. Conflating them puts an
// "Analyzing Libraries" badge on a panel with nothing running behind it.
$statsRunActive = $statsRunActive ?? false;
$headerBackground = Cast::toString($headerBackground ?? 'banner');
$recentHref = Cast::toString($recentHref ?? '');
$libraryMediaType = Cast::toString($libraryMediaType ?? 'unknown');
$isMusicLibrary = MediaKind::fromPathType($libraryMediaType) === MediaKind::Music;

/** @var \App\Core\Utils\ByteFormatter|null $byteFormatter */
$byteFormatter = $byteFormatter ?? null;
$formatBytes = $byteFormatter !== null
        ? $byteFormatter->format(...)
        : static fn(int $bytes): string => '-';
/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */
$dateFormatter = $dateFormatter ?? null;

$titleCount = Cast::toInt($stats['title_count'] ?? 0);
$fileCount = Cast::toInt($stats['file_count'] ?? 0);
$folderCount = Cast::toInt($stats['folder_count'] ?? 0);
$totalSizeBytes = Cast::toInt($stats['total_size_bytes'] ?? 0);
$averageFileSizeBytes = Cast::toInt($stats['average_file_size_bytes'] ?? 0);
$largestFileSizeBytes = Cast::toInt($stats['largest_file_size_bytes'] ?? 0);
$recentTitleCount = Cast::toInt($stats['recently_added_title_count_30d'] ?? 0);
$enrichableFileCount = Cast::toInt($stats['enrichable_file_count'] ?? 0);
$missingMediaInfo = Cast::toInt($stats['missing_mediainfo_count'] ?? 0);
$subtitleCoveragePct = Cast::toInt($stats['subtitle_coverage_pct'] ?? 0);
$missingMediaManagerTitleCount = Cast::toInt($stats['missing_media_manager_title_count'] ?? 0);
$mediaServerCoverage = is_array($stats['media_server_coverage'] ?? null) ? $stats['media_server_coverage'] : [];
$mediaManagerCoverage = is_array($stats['media_manager_coverage'] ?? null) ? $stats['media_manager_coverage'] : [];
$metadataProviderCoverage = $stats['metadata_provider_coverage'] ?? null;
$titleStats = is_array($stats['title_stats'] ?? null) ? $stats['title_stats'] : [];
$trackStats = is_array($stats['track_stats'] ?? null) ? $stats['track_stats'] : [];
$categoryStats = is_array($stats['category_stats'] ?? null) ? $stats['category_stats'] : [];
/**
 * Metadata sources this install can reach
 * ({@see \App\Config\Registry\ProviderAvailability::sourceKeys()}), so the Sources section's
 * fallback rows cannot invent a provider.
 *
 * @var list<string> $enabledProviderServices
 */
$enabledProviderServices = is_array($enabled_provider_services ?? null)
    ? array_values(array_filter($enabled_provider_services, 'is_string'))
    : [];
/**
 * The `media_titles.kind` values each metadata provider type is required for under the Movie
 * Matching and Series Matching settings, which choose the kinds a provider's Sources row counts.
 *
 * @var array<string, list<string>> $providerRequiredKinds
 */
$providerRequiredKinds = [];
foreach (is_array($provider_required_kinds ?? null) ? $provider_required_kinds : [] as $providerType => $requiredKinds) {
    if (is_string($providerType) && is_array($requiredKinds)) {
        $providerRequiredKinds[$providerType] = array_values(array_filter($requiredKinds, 'is_string'));
    }
}

// The header's artwork: the first title of the pool that has any, which is shuffled on every
// render, so each visit opens on a different title. TitleBackdrop orders each title's images
// under the detail panel's setting and ends them on the placeholder, which a library with no
// artwork and the None setting draw alone. The probe tries the images after the first in turn
// when one fails to load, and the backdrop's stylesheet keys a poster's blur on its
// `data-backdrop`.
$backdropPool = is_array($stats['backdrop_titles'] ?? null) ? array_values(array_filter($stats['backdrop_titles'], 'is_array')) : [];
shuffle($backdropPool);
$backdrop = TitleBackdrop::placeholder();
foreach ($backdropPool as $candidateTitle) {
    $candidates = TitleBackdrop::fromLibraryTitle($candidateTitle, $isMusicLibrary, $headerBackground);
    if ($candidates->hasArtwork()) {
        $backdrop = $candidates;
        break;
    }
}
$backdropImages = $backdrop->stamped(AssetVersionStamp::fromServer());
$backdropFirst = $backdropImages[0];

$shelf = is_array($stats['recently_added_titles'] ?? null) ? array_values(array_filter($stats['recently_added_titles'], 'is_array')) : [];
$shelfHasPoster = array_filter($shelf, static fn(array $item): bool => trim(Cast::toString($item['poster'] ?? '')) !== '') !== [];
// With no artwork anywhere and no connection that could bring any, the shelf says where
// posters come from instead of showing a row of blank tiles. MediaInfo and NFO files bring no artwork.
$artworkSources = array_diff($enabledProviderServices, ['mediainfo', 'nfo']);
// Until Update Library Statistics counts the library the payload holds no figures, so the shelf
// and the drawer's place for the Added chart say it is not counted yet and show nothing else,
// rather than state a count that has not run.
$notCountedYet = $isStale && !array_key_exists('file_count', $stats);
$showArtworkHint = !$notCountedYet && !$backdrop->hasArtwork() && !$shelfHasPoster && $artworkSources === [];

$bandSets = new LibraryBandSets($libraryId);
$videoStats = is_array($trackStats['video'] ?? null) ? $trackStats['video'] : [];
$audioStats = is_array($trackStats['audio'] ?? null) ? $trackStats['audio'] : [];
$textStats = is_array($trackStats['text'] ?? null) ? $trackStats['text'] : [];
$videoTotal = Cast::toInt($videoStats['total'] ?? 0);
$audioTotal = Cast::toInt($audioStats['total'] ?? 0);
$textTotal = Cast::toInt($textStats['total'] ?? 0);
$titleSets = [
    $bandSets->dimension('Media Type', $titleStats['kinds'] ?? null, 'title.kinds', $titleCount),
    $bandSets->dimension('Status', $titleStats['statuses'] ?? null, 'title.statuses', $titleCount),
    $bandSets->dimension('Certification', $titleStats['certifications'] ?? null, 'title.certifications', $titleCount),
    $bandSets->dimension('Original Language', $titleStats['original_languages'] ?? null, 'title.original_languages', $titleCount),
    $bandSets->dimension('Release Year', $titleStats['release_years'] ?? null, 'title.release_years', $titleCount),
    $bandSets->dimension('Studio / Network', $titleStats['studios'] ?? null, 'title.studios', $titleCount),
    $bandSets->dimension('Genres', $titleStats['genres'] ?? null, 'title.genres', $titleCount),
];
$videoSets = [
    $bandSets->dimension('Codecs', $videoStats['codecs'] ?? null, 'video.codecs', $videoTotal, 'format'),
    $bandSets->dimension('Resolution', $videoStats['resolutions'] ?? null, 'video.resolutions', $videoTotal),
    $bandSets->dimension('Format Profile', $videoStats['format_profiles'] ?? null, 'video.format_profiles', $videoTotal),
    $bandSets->dimension('Format Level', $videoStats['format_levels'] ?? null, 'video.format_levels', $videoTotal),
    $bandSets->dimension('Aspect Ratio', $videoStats['display_aspect_ratios'] ?? null, 'video.display_aspect_ratios', $videoTotal),
    $bandSets->dimension('Frame Rate', $videoStats['frame_rates'] ?? null, 'video.frame_rates', $videoTotal),
    $bandSets->dimension('Colour Primaries', $videoStats['colour_primaries'] ?? null, 'video.colour_primaries', $videoTotal),
];
$audioSets = [
    $bandSets->dimension('Languages', $audioStats['languages'] ?? null, 'audio.languages', $audioTotal, 'language'),
    $bandSets->dimension('Codecs', $audioStats['codecs'] ?? null, 'audio.codecs', $audioTotal, 'format'),
    $bandSets->dimension('Commercial Name', $audioStats['format_commercials'] ?? null, 'audio.format_commercials', $audioTotal),
    $bandSets->dimension('Channels', $audioStats['channels'] ?? null, 'audio.channels', $audioTotal),
    $bandSets->dimension('Channel Layout', $audioStats['channel_layouts'] ?? null, 'audio.channel_layouts', $audioTotal),
    $bandSets->dimension('Bit Rate Mode', $audioStats['bit_rate_modes'] ?? null, 'audio.bit_rate_modes', $audioTotal),
    $bandSets->dimension('Bit Depth', $audioStats['bit_depths'] ?? null, 'audio.bit_depths', $audioTotal),
    $bandSets->dimension('Sampling Rate', $audioStats['sampling_rates'] ?? null, 'audio.sampling_rates', $audioTotal),
    $bandSets->dimension('Service Kind', $audioStats['service_kinds'] ?? null, 'audio.service_kinds', $audioTotal),
];
$textSets = [
    $bandSets->dimension('Languages', $textStats['languages'] ?? null, 'text.languages', $textTotal, 'language'),
    $bandSets->dimension('Codecs', $textStats['codecs'] ?? null, 'text.codecs', $textTotal, 'format'),
    $bandSets->dimension('Service Kind', $textStats['service_kinds'] ?? null, 'text.service_kinds', $textTotal),
];

// Files and Storage: the size ranges with what they hold, then each file category's
// extensions. A range no file falls into adds no signal, and the ranges sort by their share
// of the files, as every other list here does.
$sizeRows = [];
$sizeMins = [];
foreach (is_array($stats['size_distribution'] ?? null) ? $stats['size_distribution'] : [] as $bucket) {
    $bucketCount = is_array($bucket) ? Cast::toInt($bucket['file_count'] ?? 0) : 0;
    if (!is_array($bucket) || $bucketCount <= 0) {
        continue;
    }
    $sizeRules = [];
    $min = Cast::toInt($bucket['min'] ?? 0);
    if ($min > 0) {
        $sizeRules[] = ['source' => 'file', 'field' => 'file_size', 'operator' => 'gte', 'values' => [$min]];
    }
    if (($bucket['max'] ?? null) !== null) {
        $sizeRules[] = ['source' => 'file', 'field' => 'file_size', 'operator' => 'lt', 'values' => [Cast::toInt($bucket['max'])]];
    }
    $sizeMins[] = $min;
    $sizeRows[] = [
        'label' => Cast::toString($bucket['label'] ?? ''),
        'count' => $bucketCount,
        'note'  => $formatBytes(Cast::toInt($bucket['total_size_bytes'] ?? 0)),
        'rules' => $sizeRules,
    ];
}
array_multisort(array_column($sizeRows, 'count'), SORT_DESC, $sizeMins, SORT_ASC, $sizeRows);
$sizeSet = $bandSets->built('File Size', $sizeRows, $fileCount);
$panelCategories = FileTypeService::getPanelCategories();
$extensionSets = [];
foreach ($categoryStats as $categoryKey => $categoryData) {
    $top = is_array($categoryData) && is_array($categoryData['top10'] ?? null) ? $categoryData['top10'] : [];
    $rows = [];
    foreach (array_slice($top, 0, LibraryStatisticsCalculator::TOP_N, true) as $extension => $count) {
        // Shown in capitals and filtered on the raw key, because the statistics group by
        // LOWER(file_extension), which is what media_files stores.
        $rows[] = [
            'label' => strtoupper((string) $extension),
            'count' => Cast::toInt($count),
            'rules' => [['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => [(string) $extension]]],
        ];
    }
    $extensionSets[] = $bandSets->built(
        Cast::toString($panelCategories[$categoryKey]['label'] ?? $categoryKey),
        $rows,
        is_array($categoryData) ? Cast::toInt($categoryData['count'] ?? 0) : 0,
        'files.extensions.' . $categoryKey,
        count($top),
    );
}

// Sources: how far each connection covers the library. MediaInfo presence is file-grain and
// the rest title-grain, and every presence filter compiles to the EXISTS the calculator
// counts with (LinkedRowFilterConditions::buildPresenceCondition), so a "not linked" or "not
// matched" link lists the titles counted here, at the table's file grain. MediaInfo counts only
// the files the enrichment rules cover, and its missing filter reads the same predicate.
$sourceRows = [];
if ($enrichableFileCount > 0) {
    $sourceRows[] = [
        'group' => 'Files', 'label' => 'MediaInfo', 'color' => 'accent', 'complete' => 'Every one analyzed',
        'total' => $enrichableFileCount, 'linked' => max(0, $enrichableFileCount - $missingMediaInfo),
        'rules' => [['source' => 'general', 'field' => 'analyzed', 'operator' => 'eq', 'values' => ['missing']]],
        'noun' => ['file not analyzed', 'files not analyzed'],
    ];
}
$managerRows = [];
foreach ($mediaManagerCoverage as $arrType => $arrCoverage) {
    if (!is_array($arrCoverage) || Cast::toInt($arrCoverage['total'] ?? 0) <= 0) {
        continue;
    }
    // An *arr covers only the titles of the kind it holds, so its share is of those.
    $kind = Cast::toString($arrCoverage['kind'] ?? '');
    $mediaKind = MediaKind::fromTitleKind($kind);
    $managerRows[] = [
        'group' => 'Media Managers', 'label' => ConnectionTypeCatalog::label((string) $arrType), 'color' => (string) $arrType,
        'total' => Cast::toInt($arrCoverage['total'] ?? 0), 'linked' => Cast::toInt($arrCoverage['linked'] ?? 0),
        'rules' => LibraryStatsFilterLinks::coverageRules('mediamanager_title', false, $kind === '' ? null : $kind),
        'noun' => $mediaKind === null
            ? ['title not linked', 'titles not linked']
            : [strtolower($mediaKind->titleLabel()) . ' not linked', strtolower($mediaKind->titlePluralLabel()) . ' not linked'],
    ];
}
// A payload with no per-*arr coverage falls back to the aggregate, and only on an install
// that has a media manager, since no scan ever covers a provider that was never connected.
// An empty per-*arr coverage is an answer, because the calculator leaves out a media manager
// that is off, so it gets no aggregate row in its place.
if (!isset($stats['media_manager_coverage']) && $titleCount > 0 && in_array('servarr', $enabledProviderServices, true)) {
    $managerRows[] = [
        'group' => 'Media Managers', 'label' => 'Media Manager', 'color' => 'accent',
        'total' => $titleCount, 'linked' => max(0, $titleCount - $missingMediaManagerTitleCount),
        'rules' => LibraryStatsFilterLinks::coverageRules('mediamanager_title', false),
        'noun' => ['title not linked', 'titles not linked'],
    ];
}
// A server joins once it holds one title of the library, so a server the library was never
// synced to does not add a row at nothing.
$serverRows = [];
foreach ($mediaServerCoverage as $serviceKey => $serviceCoverage) {
    $service = MediaServerService::tryFrom((string) $serviceKey);
    if ($service === null || !is_array($serviceCoverage) || Cast::toInt($serviceCoverage['linked'] ?? 0) <= 0) {
        continue;
    }
    $serverRows[] = [
        'group' => 'Media Servers', 'label' => $service->label(), 'color' => $service->value,
        'total' => Cast::toInt($serviceCoverage['total'] ?? 0), 'linked' => Cast::toInt($serviceCoverage['linked'] ?? 0),
        'rules' => LibraryStatsFilterLinks::coverageRules($service->value . '_title', false),
        'noun' => ['title not linked', 'titles not linked'],
    ];
}
// A metadata provider's row counts the kinds the Movie Matching and Series Matching settings
// require it for, as Metadata Matches asks about them, and lists those it has not matched. A
// provider Tabularr cannot ask gets no row. MetadataProviderSourceRows says why.
$providerRows = [];
foreach (MetadataProviderSourceRows::rows($metadataProviderCoverage, $providerRequiredKinds, $enabledProviderServices) as $providerRow) {
    $onlyKind = count($providerRow['kinds']) === 1 ? MediaKind::fromTitleKind($providerRow['kinds'][0]) : null;
    $providerRows[] = [
        'group' => 'Metadata Providers', 'label' => MetadataProviderColumnGroups::typeLabel($providerRow['type']),
        'color' => MetadataProviderColumnGroups::logo($providerRow['type']), 'complete' => 'Every one matched',
        'total' => $providerRow['total'], 'linked' => $providerRow['linked'],
        'rules' => LibraryStatsFilterLinks::coverageRules(MetadataProviderColumnGroups::groupKey($providerRow['type'], 'title'), false, $providerRow['kinds']),
        'noun' => $onlyKind === null
            ? ['title not matched', 'titles not matched']
            : [strtolower($onlyKind->titleLabel()) . ' not matched', strtolower($onlyKind->titlePluralLabel()) . ' not matched'],
    ];
}
$sourceRows = [...$sourceRows, ...$managerRows, ...$serverRows, ...$providerRows];
$hasConnectionLinks = $managerRows !== [] || $serverRows !== [];

$titleNoun = $isMusicLibrary ? GrowthMeasures::ALBUMS : GrowthMeasures::TITLES;

// Overview and History: the growth charts, each library's share and what it added, and the
// leading formats, whose All opens their section. The charts need the date formatter for
// their period names, so a render without one leaves them out.
/** @var array<int, string> $libraryNames */
$libraryNames = is_array($libraryNames ?? null) ? $libraryNames : [];
$growth = $dateFormatter !== null
    ? LibraryGrowth::fromStats($stats, time(), $libraryId, $formatBytes(...), $dateFormatter, $titleNoun)
    : null;
$libraryRows = [];
$libraryMonths = [];
foreach (is_array($stats['libraries'] ?? null) ? $stats['libraries'] : [] as $library) {
    $memberId = is_array($library) ? Cast::toInt($library['library_id'] ?? 0) : 0;
    // A library with nothing in it, such as an emptied one, adds a row of zeros.
    if (!is_array($library) || !isset($libraryNames[$memberId]) || Cast::toInt($library['file_count'] ?? 0) <= 0) {
        continue;
    }
    $libraryRows[] = [
        'label'      => $libraryNames[$memberId],
        'count'      => Cast::toInt($library['title_count'] ?? 0),
        'note'       => $formatBytes(Cast::toInt($library['total_size_bytes'] ?? 0)),
        'library_id' => $memberId,
        'tip'        => 'Show the ' . $libraryNames[$memberId] . ' library',
    ];
    $libraryMonths[] = ['library_id' => $memberId, 'months' => LibraryGrowth::buckets($library['growth_months'] ?? null)];
}
usort($libraryRows, static fn(array $a, array $b): int => $b['count'] <=> $a['count']);
$librariesSet = $isAllLibraries && count($libraryRows) > 1 ? $bandSets->built('Libraries', $libraryRows, $titleCount) : null;
if ($librariesSet !== null) {
    $librariesSet['manage'] = AppLink::url(SettingsDestination::Libraries);
}
$additionRows = $isAllLibraries && $growth !== null ? $growth->libraryAdditions($libraryMonths, $libraryNames) : [];
$additionsSet = count($additionRows) > 1
    ? $bandSets->built('Added in the Last ' . LibraryGrowth::BARS . ' Months', $additionRows, array_sum(array_column($additionRows, 'count')))
    : null;
$overviewColumns = array_values(array_filter([
    array_values(array_filter([
        $bandSets->dimension('Resolution', $videoStats['resolutions'] ?? null, 'video.resolutions', $videoTotal, limit: 4, section: 'video'),
        $bandSets->dimension('Video Codec', $videoStats['codecs'] ?? null, 'video.codecs', $videoTotal, 'format', 4, 'video'),
    ])),
    array_values(array_filter([
        $bandSets->dimension('Audio Languages', $audioStats['languages'] ?? null, 'audio.languages', $audioTotal, 'language', 4, 'audio'),
        $bandSets->dimension('Subtitle Languages', $textStats['languages'] ?? null, 'text.languages', $textTotal, 'language', 4, 'text'),
    ])),
]));
$hasGrowth = $growth !== null && $growth->hasData();
$undatedTitleCount = Cast::toInt($stats['undated_title_count'] ?? 0);
$undatedFileCount = Cast::toInt($stats['undated_file_count'] ?? 0);
$undatedParts = array_filter([
    $undatedTitleCount > 0 ? CountFormatter::withNoun($undatedTitleCount, ...$titleNoun) : '',
    $undatedFileCount > 0 ? CountFormatter::withNoun($undatedFileCount, 'file', 'files') : '',
]);
// Each growth switch, its choices and the one chosen when the band opens.
$measureNames = $growth?->measures()->labels() ?? [];
$growthSwitches = [
    'added'   => [
        ['label' => 'Measure', 'group' => 'measure', 'choices' => $measureNames, 'chosen' => 'titles'],
        ['label' => 'Period', 'group' => 'period', 'choices' => ['week' => 'Weeks', 'month' => 'Months', 'year' => 'Years'], 'chosen' => 'month'],
    ],
    'history' => [
        ['label' => 'Measure', 'group' => 'measure', 'choices' => $measureNames, 'chosen' => 'titles'],
        ['label' => 'Range', 'group' => 'range', 'choices' => ['year' => '1 Year', 'three_years' => '3 Years', 'all' => 'All'], 'chosen' => 'three_years'],
    ],
];

$sections = [
    'overview' => ['label' => 'Overview', 'icon' => Icon::LibraryOverview],
    'history' => ['label' => 'History', 'icon' => Icon::History],
    'titles'  => ['label' => 'Titles', 'icon' => Icon::Title],
    'files'   => ['label' => 'Files and Storage', 'icon' => Icon::Database],
    'video'   => ['label' => 'Video', 'heading' => 'Video Tracks', 'icon' => Icon::TrackVideo],
    'audio'   => ['label' => 'Audio', 'heading' => 'Audio Tracks', 'icon' => Icon::TrackAudio],
    'text'    => ['label' => 'Subtitles', 'heading' => 'Subtitle Tracks', 'icon' => Icon::TrackText],
    'sources' => ['label' => 'Sources', 'icon' => Icon::LibrarySources],
];
$firstSection = array_key_first($sections);
// The drawer has no heading, since its nav marks the section shown, so each section is named
// for a screen reader by its label, or by its longer name where the nav shortens it.
$sectionName = static fn(string $key): string => $sections[$key]['heading'] ?? $sections[$key]['label'];

$libraryPanelUrl = '/partials/library-panel' . ($libraryId !== null ? '?library_ids=' . Cast::toInt($libraryId) : '');
// Carries no library: the run behind "Analyzing Libraries" covers all of them. See
// LibraryStatsController::libraryPanelCompute(). (The panel URL above is scoped because it
// renders one library's figures; the compute is what produces every library's.)
$libraryComputeUrl = '/partials/library-panel/compute';
?>
<section class="library-stats-panel<?= $isMusicLibrary ? ' library-stats-panel--music' : ''; ?>"
         data-library-id="<?= ViewEscape::escape((string) ($libraryId ?? '')) ?>"
         data-library-name="<?= ViewEscape::escape($libraryName) ?>"
         data-media-type="<?= ViewEscape::escape($libraryMediaType); ?>"
         data-on-mount="library-band.mount">
    <div class="library-stats-header">
        <?php if ($isStale): ?>
            <?php /*
                 Three separate things, and conflating them puts a lying spinner on the
                 panel. The first lives here, and the other two on the scope line below:

                   1. the request that starts a recalculation, sent once, a minute late;
                   2. the refresh mechanism that watches for the answer, always present
                      while the figures are stale;
                   3. the spinner, drawn only while a run is under way.

                 The spinner is not part of (2). Drawn there it would appear the moment
                 the panel rendered stale, a full minute before anything was analyzing
                 anything.
            */ ?>

            <?php /*
                 (1) One-shot POST, held back so the heaviest thing the app starts on its
                 own keeps clear of the page load it would compete with. Omitted entirely
                 when a run is already going, so a re-render cannot queue a second one.
                 On completion it asks the panel to re-render, which is what turns the
                 spinner on at the moment the work actually begins rather than a poll
                 interval later. See
                 SettingsRegistry::LIBRARY_STATS_AUTO_LAUNCH_DELAY_SECONDS.
            */ ?>
            <?php if (!$statsRunActive): ?>
                <span hx-post="<?= $libraryComputeUrl; ?>"
                      hx-trigger="load delay:<?= SettingsRegistry::LIBRARY_STATS_AUTO_LAUNCH_DELAY_SECONDS; ?>s"
                      hx-swap="none"
                      data-hx-after-request="htmx.trigger-after"
                      data-trigger-target="#library-stats-watcher"
                      data-trigger-event="libraryStatsReady"
                      style="display:none"
                      aria-hidden="true"></span>
            <?php endif; ?>
        <?php endif; ?>

        <div class="library-stats-clip" aria-hidden="true">
            <div class="library-stats-backdrop" style="background-image:url(<?= ViewEscape::escape($backdropFirst['url']); ?>)"<?= $backdropFirst['look'] !== TitleBackdrop::LOOK_ART ? ' data-backdrop="' . ViewEscape::escape($backdropFirst['look']) . '"' : ''; ?>>
                <?php
                $probeUrl = $backdropFirst['url'];
                $probeNext = array_slice($backdropImages, 1);
                require __DIR__ . '/backdrop-probe.php';
                ?>
            </div>
        </div>

        <?php // Without a strip of posters the shelf is one line, which the stylesheet keeps at the top beside the name.?>
        <div class="library-stats-rest<?= $showArtworkHint || $shelf === [] ? ' library-stats-rest--without-strip' : ''; ?>">
            <div class="library-stats-head">
                <?php // The scope, and the Analyzing Libraries badge beside it while a run is under way.?>
                <div class="library-stats-scope-line">
                    <span class="library-stats-scope"><?= $isAllLibraries ? 'All libraries' : 'Library'; ?></span>
                    <?php if ($isStale): ?>
                        <?php /*
                             (2) The watcher. Mercure pushes `libraryStatsReady` when a run finishes;
                             the interval is the floor for a box with no hub, or for a launch the
                             cool-down refused.

                             It must exist for the whole stale window, spinner or no spinner. It is
                             the only thing listening, so hiding it with the spinner would strand a
                             panel that has no other way to learn the figures are ready.

                             Its interval must stay above the compute delay, because the swap it
                             performs replaces the one-shot POST at the top of the header and
                             restarts that timer, so a poll at or below the delay pre-empts the
                             compute on every cycle and it never runs. It also stays far above the
                             launcher's cool-down, because a fast poll here makes the POST re-fire
                             on every DOM swap and flicker the panel.
                        */ ?>
                        <?php /*
                             The watcher keeps libraryStatsReady to itself with `consume`, because
                             the loader around it reads the panel on the same event, and a refresh
                             fired here would otherwise bubble up and read the panel twice.
                        */ ?>
                        <div id="library-stats-watcher"
                             class="library-stats-activity<?= $statsRunActive ? '' : ' library-stats-activity--idle'; ?>"
                             hx-get="<?= $libraryPanelUrl; ?>"
                             hx-trigger="libraryStatsReady consume, every <?= SettingsRegistry::LIBRARY_STATS_STALE_POLL_SECONDS; ?>s, live-updates-opened from:body"
                             hx-target="#library-stats-panel-loader"
                             hx-swap="innerHTML"
                             <?= $statsRunActive ? 'aria-label="Analyzing library statistics"' : 'aria-hidden="true"'; ?>>
                            <?php /* (3) The spinner, shown only while a run is happening. */ ?>
                            <?php if ($statsRunActive): ?>
                                <?= Badge::open(BadgeTone::Overlay, small: true) ?>
                                    <span class="library-stats-activity-label">Analyzing Libraries</span>
                                    <?= Spinner::html() ?>
                                <?= Badge::close() ?>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
                <h2 class="library-stats-name"><?= ViewEscape::name($libraryName); ?></h2>
                <?php // The figures wait for the first file, so a library nothing was found in yet shows no row of zeros.?>
                <?php if ($fileCount > 0): ?>
                    <div class="library-stats-figures">
                        <span class="library-stats-figure"><b><?= ViewEscape::escape(CountFormatter::format($titleCount)); ?></b> <?= ViewEscape::escape(CountFormatter::noun($titleCount, ...$titleNoun)); ?></span>
                        <span class="library-stats-figure"><b><?= ViewEscape::escape(CountFormatter::format($fileCount)); ?></b> <?= ViewEscape::escape(CountFormatter::noun($fileCount, 'file', 'files')); ?></span>
                        <span class="library-stats-figure"><b><?= ViewEscape::escape($formatBytes($totalSizeBytes)); ?></b> on disk</span>
                    </div>
                <?php endif; ?>
            </div>

            <div class="library-stats-shelf">
                <div class="library-stats-shelf__head">
                    <span class="library-stats-shelf__eyebrow">Recently added</span>
                    <span class="library-stats-shelf__count">
                        <?php if ($notCountedYet): ?>
                            <span class="library-stats-shelf__words">Not counted yet</span>
                        <?php elseif ($recentTitleCount > 0): ?>
                            <span class="library-stats-shelf__words"><?= ViewEscape::escape(CountFormatter::withNoun($recentTitleCount, ...$titleNoun)); ?><span class="library-stats-shelf__since"> in the last 30 days</span></span>
                            <?php if ($recentHref !== ''): ?>
                                <a class="library-stats-shelf__link" data-temp-filter href="<?= ViewEscape::escape($recentHref); ?>"
                                   data-tooltip="Show the files of the titles added in the last 30 days">Show in Table</a>
                            <?php endif; ?>
                        <?php else: ?>
                            <span class="library-stats-shelf__words">Nothing in the last 30 days</span>
                        <?php endif; ?>
                    </span>
                    <?php // The band options a title's band has, which show only Band and Sheet here, so a person can choose Full again without opening a title.?>
                    <span class="library-stats-shelf__tool">
                        <button type="button" class="btn btn--overlay btn--xs btn--icon"
                                data-action="media-panel.toggle-options" data-options-scope="library" aria-haspopup="dialog" aria-expanded="false"
                                aria-controls="media-panel-options" data-tooltip="What the band shows" aria-label="Band options">
                            <?= Icon::Options->html() ?>
                        </button>
                    </span>
                    <span class="library-stats-shelf__explore">
                        <button type="button" class="btn btn--overlay btn--xs"
                                data-action="library-band.toggle-drawer" aria-expanded="false" aria-controls="library-stats-drawer">
                            <?= Icon::ExploreLibrary->html() ?> Explore Library <i class="fa-solid fa-chevron-down library-stats-shelf__chevron" aria-hidden="true"></i>
                        </button>
                    </span>
                </div>
                <?php if ($showArtworkHint): ?>
                    <p class="library-stats-shelf__hint">
                        Posters and artwork come from Plex, Jellyfin, Emby, Sonarr, Radarr, Lidarr, TMDB, or TVDB.
                        <a class="library-stats-shelf__link" href="<?= ViewEscape::escape(AppLink::url(SettingsDestination::Connections)); ?>">Add a connection</a>
                    </p>
                <?php elseif ($shelf !== []): ?>
                    <?php /* The row scrolls sideways under a wheel, a swipe or a step button, which app/library-band shows while there is more that way. */ ?>
                    <div class="library-stats-shelf__strip">
                    <span class="library-stats-shelf__step library-stats-shelf__step--back" hidden>
                        <button type="button" class="btn btn--overlay btn--icon btn--sm" data-action="library-band.shelf-step" data-step="-1"
                                aria-label="Show newer titles" data-tooltip="Show newer titles"><?= Icon::ScrollBack->html() ?></button>
                    </span>
                    <div class="library-stats-shelf__row">
                        <?php foreach ($shelf as $item):
                            $itemId = Cast::toInt($item['id'] ?? 0);
                            $itemTitle = Cast::toString($item['title'] ?? '');
                            $itemPoster = trim(Cast::toString($item['poster'] ?? ''));
                            $itemIsAlbum = MediaKind::fromTitleKind(Cast::toString($item['kind'] ?? '')) === MediaKind::Music;
                            $itemAdded = Cast::toInt($item['added_at'] ?? 0);
                            ?>
                            <button type="button" class="library-stats-shelf__item<?= $itemIsAlbum ? ' library-stats-shelf__item--album' : ''; ?>"
                                    data-action="library-band.open-title"
                                    data-action-enter="library-band.peek-enter" data-action-leave="library-band.peek-leave"
                                    data-title-id="<?= $itemId; ?>"
                                    data-title-path="<?= ViewEscape::path(Cast::toString($item['title_path'] ?? '')); ?>"
                                    data-title-name="<?= ViewEscape::escape($itemTitle); ?>"
                                    aria-label="<?= ViewEscape::escape($itemTitle); ?>">
                                <span class="media-panel-poster<?= $itemIsAlbum ? ' media-panel-poster--square' : ''; ?><?= $itemPoster === '' ? ' media-panel-poster--empty' : ''; ?>">
                                    <?php if ($itemPoster !== ''): ?>
                                        <span class="media-panel-poster__placeholder" aria-hidden="true"><?= Icon::ofNoPoster($itemIsAlbum)->html() ?></span>
                                        <img src="<?= ViewEscape::escape($itemPoster); ?>" alt="" loading="lazy" data-action-error="detail-panel.poster-fallback">
                                    <?php elseif (PosterInitials::initials($itemTitle) !== ''): ?>
                                        <?php // A title with no poster shows its initials on a color drawn from its name.?>
                                        <span class="media-panel-poster__initials" style="--poster-hue: <?= (int) PosterInitials::hue($itemTitle); ?>"><?= ViewEscape::escape(PosterInitials::initials($itemTitle)); ?></span>
                                    <?php else: ?>
                                        <?= Icon::ofNoPoster($itemIsAlbum)->html() ?>
                                    <?php endif; ?>
                                </span>
                                <?php if ($itemAdded > 0 && $dateFormatter !== null): ?>
                                    <?= Badge::html($dateFormatter->compactAge($itemAdded), BadgeTone::Overlay, small: true, extra: 'library-stats-shelf__age') ?>
                                <?php endif; ?>
                            </button>
                        <?php endforeach; ?>
                    </div>
                    <span class="library-stats-shelf__step library-stats-shelf__step--next" hidden>
                        <button type="button" class="btn btn--overlay btn--icon btn--sm" data-action="library-band.shelf-step" data-step="1"
                                aria-label="Show older titles" data-tooltip="Show older titles"><?= Icon::ScrollNext->html() ?></button>
                    </span>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php /* The card a shelf poster opens on hover. app/library-band fills and places it. */ ?>
    <div class="popover popover--flush library-stats-peek" id="library-stats-peek"
         data-action-enter="library-band.peek-enter" data-action-leave="library-band.peek-leave" hidden></div>

    <div class="library-stats-drawer" id="library-stats-drawer" hidden>
        <nav class="library-stats-drawer__nav" aria-label="Library sections">
            <?php foreach ($sections as $sectionKey => $section): $sectionIcon = $section['icon']; ?>
                <button type="button" class="section-nav-item section-nav-item--sm section-nav-item--strip-narrow<?= $sectionKey === $firstSection ? ' is-active' : ''; ?>"
                        data-action="library-band.section" data-section="<?= ViewEscape::escape($sectionKey); ?>"
                        aria-current="<?= $sectionKey === $firstSection ? 'true' : 'false'; ?>">
                    <span class="library-stats-drawer__icon"><i class="<?= $sectionIcon->classes() ?> section-nav-item__icon" aria-hidden="true"></i></span>
                    <span class="section-nav-item__label"><?= ViewEscape::escape($section['label']); ?></span>
                </button>
                <?php if ($sectionKey === 'history'): ?>
                    <hr class="library-stats-drawer__rule">
                <?php endif; ?>
            <?php endforeach; ?>
            <p class="library-stats-drawer__note">Click a value to show only the files that have it in the table below.</p>
        </nav>

        <div class="library-stats-drawer__content">
            <span class="media-panel-tools">
                <button type="button" class="btn btn--quiet btn--sm btn--icon" data-action="media-panel.toggle-keep-open"
                        aria-pressed="false" data-tooltip="Keeps this sheet open on the tab you used last when you select another row" aria-label="Pin Open">
                    <?= Icon::Pin->html() ?>
                </button>
                <button type="button" class="btn btn--quiet btn--sm btn--icon" data-action="library-band.close-drawer"
                        data-tooltip="Close" aria-label="Close">
                    <i class="fa-solid fa-chevron-up" aria-hidden="true"></i>
                </button>
            </span>

            <div class="library-stats-drawer__body">
                <section data-library-section="overview" aria-label="<?= ViewEscape::escape($sectionName('overview')); ?>"<?= $firstSection === 'overview' ? '' : ' hidden'; ?>>
                    <div class="library-stats-grid library-stats-grid--overview">
                        <div class="library-stats-grid__column library-stats-grid__column--growth">
                            <?php if ($growth !== null && $hasGrowth): ?>
                                <section class="library-stats-set library-stats-set--growth" data-growth="added" data-on-mount="growth-chart.mount">
                                    <div class="growth-chart-head">
                                        <h4 class="growth-chart-head__title"><span>Added</span></h4>
                                        <span class="growth-chart-head__switches">
                                            <?php foreach ($growthSwitches['added'] as $switch): ?>
                                                <?= GrowthChart::switchHtml($switch['label'], $switch['group'], $switch['choices'], $switch['chosen']); ?>
                                            <?php endforeach; ?>
                                        </span>
                                    </div>
                                    <?php foreach (array_keys(GrowthMeasures::SLOTS) as $measure): ?>
                                        <?php foreach (LibraryGrowth::PERIODS as $period): ?>
                                            <?= $growth->addedChartHtml($measure, $period, $measure === 'titles' && $period === 'month'); ?>
                                        <?php endforeach; ?>
                                    <?php endforeach; ?>
                                </section>
                            <?php endif; ?>
                            <?php if ($librariesSet !== null): ?>
                                <?= $bandSets->setHtml($librariesSet); ?>
                            <?php endif; ?>
                        </div>
                        <?php foreach ($overviewColumns as $column): ?>
                            <div class="library-stats-grid__column">
                                <?php foreach ($column as $set): ?>
                                    <?= $bandSets->setHtml($set); ?>
                                <?php endforeach; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>

                <section data-library-section="history" aria-label="<?= ViewEscape::escape($sectionName('history')); ?>" hidden>
                    <?php if ($growth !== null && $hasGrowth): ?>
                        <div class="library-stats-grid library-stats-grid--history">
                            <div class="library-stats-grid__column">
                                <section class="library-stats-set" data-growth="history" data-on-mount="growth-chart.mount">
                                    <div class="growth-chart-head">
                                        <h4 class="growth-chart-head__title"><span>The Library Over Time</span></h4>
                                        <span class="growth-chart-head__switches">
                                            <?php foreach ($growthSwitches['history'] as $switch): ?>
                                                <?= GrowthChart::switchHtml($switch['label'], $switch['group'], $switch['choices'], $switch['chosen']); ?>
                                            <?php endforeach; ?>
                                        </span>
                                    </div>
                                    <?php foreach (array_keys(GrowthMeasures::SLOTS) as $measure): ?>
                                        <?php foreach (array_keys(LibraryGrowth::RANGES) as $range): ?>
                                            <?= $growth->historyChartHtml($measure, $range, $measure === 'titles' && $range === 'three_years'); ?>
                                        <?php endforeach; ?>
                                    <?php endforeach; ?>
                                </section>
                            </div>
                            <div class="library-stats-grid__column">
                                <?php if ($additionsSet !== null): ?>
                                    <?= $bandSets->setHtml($additionsSet); ?>
                                <?php endif; ?>
                                <?php $busiest = $growth->busiestMonths(3); ?>
                                <?php if ($busiest !== []): ?>
                                    <section class="library-stats-set">
                                        <h4 class="library-stats-set__head"><span>Busiest Months</span></h4>
                                        <dl class="library-stats-busiest">
                                            <?php foreach ($busiest as $month): ?>
                                                <dt><a data-temp-filter href="<?= ViewEscape::escape($month['href']); ?>"
                                                       data-tooltip="Show the <?= ViewEscape::escape($titleNoun[1]); ?> added in <?= ViewEscape::escape($month['label']); ?>"><?= ViewEscape::escape($month['label']); ?></a></dt>
                                                <dd><?= ViewEscape::escape($month['text']); ?></dd>
                                            <?php endforeach; ?>
                                        </dl>
                                    </section>
                                <?php endif; ?>
                                <?php // The chart's note sits here, so the chart fits the drawer's height without a scroll.?>
                                <p class="library-stats-drawer__note">
                                    The chart counts the <?= ViewEscape::escape($titleNoun[1]); ?> and files in the library now, by the date each was added.
                                    <?php if ($undatedParts !== []): ?>
                                        It leaves out what carries no date: <?= ViewEscape::escape(implode(' and ', $undatedParts)); ?>.
                                    <?php endif; ?>
                                </p>
                            </div>
                        </div>
                    <?php elseif ($notCountedYet): ?>
                        <p class="library-stats-drawer__note">Not counted yet</p>
                    <?php else: ?>
                        <p class="library-stats-drawer__note">Nothing in the library carries an added date yet. A media manager or media server dates each title once it is linked.</p>
                    <?php endif; ?>
                </section>

                <?php
                $sectionColumns = [
                    'titles' => LibraryBandSets::columns($titleSets, 3),
                    'files'  => [...($sizeSet === null ? [] : [[$sizeSet]]), ...LibraryBandSets::columns($extensionSets, $sizeSet === null ? 3 : 2)],
                    'video'  => LibraryBandSets::columns($videoSets, 3),
                    'audio'  => LibraryBandSets::columns($audioSets, 3),
                    'text'   => LibraryBandSets::columns($textSets, 3),
                ];
                $captions = [
                    'titles' => $titleCount > 0 ? [CountFormatter::withNoun($titleCount, ...$titleNoun), CountFormatter::format($recentTitleCount) . ' added in the last 30 days'] : [],
                    'files'  => $fileCount > 0
                        ? [
                            CountFormatter::withNoun($fileCount, 'file', 'files') . ($folderCount > 0 ? ' in ' . CountFormatter::withNoun($folderCount, 'folder', 'folders') : ''),
                            'average ' . $formatBytes($averageFileSizeBytes),
                            'largest ' . $formatBytes($largestFileSizeBytes),
                        ]
                        : [],
                    'video'  => $videoTotal > 0 ? [CountFormatter::withNoun($videoTotal, 'video track', 'video tracks')] : [],
                    'audio'  => $audioTotal > 0 ? [CountFormatter::withNoun($audioTotal, 'audio track', 'audio tracks')] : [],
                    'text'   => $textTotal > 0 ? [CountFormatter::withNoun($textTotal, 'subtitle track', 'subtitle tracks'), $subtitleCoveragePct . '% of titles have subtitles'] : [],
                ];
                ?>
                <?php foreach ($sectionColumns as $sectionKey => $columns): ?>
                    <section data-library-section="<?= ViewEscape::escape($sectionKey); ?>" aria-label="<?= ViewEscape::escape($sectionName($sectionKey)); ?>"<?= $sectionKey === $firstSection ? '' : ' hidden'; ?>>
                        <?php if ($captions[$sectionKey] !== []): ?>
                            <p class="library-stats-drawer__caption"><span class="parts"><?= LineParts::html($captions[$sectionKey]); ?></span></p>
                        <?php endif; ?>
                        <div class="library-stats-grid">
                            <?php foreach ($columns as $column): ?>
                                <div class="library-stats-grid__column">
                                    <?php foreach ($column as $set): ?>
                                        <?= $bandSets->setHtml($set); ?>
                                    <?php endforeach; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </section>
                <?php endforeach; ?>

                <section data-library-section="sources" aria-label="<?= ViewEscape::escape($sectionName('sources')); ?>" hidden>
                    <?php if ($sourceRows !== []): ?>
                        <div class="library-stats-sources">
                            <?php $group = ''; ?>
                            <?php foreach ($sourceRows as $sourceRow):
                                $missing = max(0, $sourceRow['total'] - $sourceRow['linked']);
                                $share = $sourceRow['total'] > 0 ? $sourceRow['linked'] / $sourceRow['total'] * 100 : 0;
                                ?>
                                <?php if ($sourceRow['group'] !== $group): $group = $sourceRow['group']; ?>
                                    <span class="library-stats-sources__group"><?= ViewEscape::escape($group); ?></span>
                                <?php endif; ?>
                                <span class="library-stats-sources__name">
                                    <?= StateDot::html(StateDotTone::Data, attributes: ['style' => '--state-dot-color: var(--' . $sourceRow['color'] . ', var(--accent))']) ?>
                                    <?= ViewEscape::escape($sourceRow['label']); ?>
                                </span>
                                <span class="progress progress--sm"><span class="progress__fill" style="width:<?= round($share, 1); ?>%"></span></span>
                                <span class="library-stats-sources__pct"><?= Cast::toInt(floor($share)); ?>%</span>
                                <?php if ($missing > 0): ?>
                                    <a class="library-stats-sources__missing" data-temp-filter
                                       href="<?= ViewEscape::escape(LibraryStatsFilterLinks::href($sourceRow['rules'], $libraryId)); ?>"><?= ViewEscape::escape(CountFormatter::withNoun($missing, ...$sourceRow['noun'])); ?></a>
                                <?php else: ?>
                                    <span class="library-stats-sources__complete"><?= ViewEscape::escape($sourceRow['complete'] ?? 'Every one linked'); ?></span>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                        <p class="library-stats-drawer__note">
                            <?php if ($hasConnectionLinks): ?>
                                A title that a server leaves out on purpose counts here too, so a count is not always a problem.
                            <?php endif; ?>
                            Click a count to show those titles in the table.
                            <?php if ($hasConnectionLinks): ?>
                                Links are fixed in <?= AppLink::html(SettingsDestination::Connections) ?>.
                            <?php endif; ?>
                        </p>
                    <?php endif; ?>
                </section>
            </div>
        </div>
    </div>
</section><?php // .library-stats-panel

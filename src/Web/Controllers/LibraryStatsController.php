<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Config\Registry\ProviderAvailability;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\FileTypeService;
use App\Library\Libraries\LibraryRepository;
use App\Library\Models\ArtworkKind;
use App\Library\Statistics\LibraryStatisticsCalculator;
use App\Library\Statistics\LibraryStatisticsService;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\RequiredProviders;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\Tasks\System\UpdateLibraryStatisticsTaskLauncher;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\LibraryStatsFilterLinks;
use App\Web\Presenters\MediaInfoBreakdownLabels;
use App\Web\Services\TitleArtwork;
use App\Web\Services\TitleArtworkUrls;
use App\Web\Templating\ViewRenderer;

/**
 * The library statistics panel on the Media Table, its breakdown modal, and the
 * recalculation the Media Table settings page starts.
 *
 * The panel reads the cached statistics and never computes them in a request.
 */
final class LibraryStatsController
{
    public function __construct(
        private readonly LibraryRepository           $libraryRepository,
        private readonly LibraryStatisticsService    $libraryStatisticsService,
        private readonly LibraryStatisticsCalculator $libraryStatisticsCalculator,
        private readonly ViewRenderer                $viewRenderer,
        private readonly ResultHandler               $resultHandler,
        private readonly UpdateLibraryStatisticsTaskLauncher    $updateLibraryStatisticsTaskLauncher,
        private readonly AppSettingsRepository       $appSettingsRepository,
        private readonly LoggerInterface             $logger,
        private readonly LibraryRegistry             $libraryRegistry,
        private readonly Config                      $config,
        private readonly ProviderAvailability        $providerAvailability,
        private readonly TitleArtworkUrls            $titleArtworkUrls,
        private readonly MetadataProviderTitlesRegistry $providerTitles,
    ) {}

    /**
     * HTMX partial: renders the library-stats-panel for the selected library (or "All Libraries").
     * Called via GET /partials/library-panel?library_id=X  (empty = all libraries).
     *
     * Always uses allowStale so the web request never blocks on heavy computation.
     * When the cache is stale the panel renders a spinner that polls until the
     * background task finishes and fresh cache is available.
     */
    public function libraryPanel(Request $request): Response
    {
        // Read library_ids, which is the hidden input's plural name. A single id gives
        // stats for that library, and several or none give the All Libraries view.
        $libraryIdsRaw = trim($request->getStringQuery('library_ids', ''));
        $libraryId = null;
        if ($libraryIdsRaw !== '' && $libraryIdsRaw !== '__all__' && $libraryIdsRaw !== '__none__') {
            $ids = array_values(array_filter(
                array_map(static fn(string $s): int => (int) trim($s), explode(',', $libraryIdsRaw)),
                static fn(int $id): bool => $id > 0,
            ));
            if (count($ids) === 1) {
                $libraryId = $ids[0];
            }
            // With several libraries selected, libraryId stays null and the view is All
            // Libraries.
        }
        $isRefresh = $request->getStringQuery('refresh', '') === '1';

        $ttlResult = $this->appSettingsRepository->getByKey('ui.library_stats_ttl_minutes');
        $ttlRow = [];
        if ($ttlResult->isSuccess()) {
            $ttlRow = $ttlResult->getValue();
        }
        $ttlDefault = SettingsRegistry::defaultInt('ui.library_stats_ttl_minutes');
        $ttlMinutes = is_array($ttlRow) ? max(1, Cast::toInt($ttlRow['value'] ?? $ttlDefault)) : $ttlDefault;

        // When the browser explicitly requests a refresh, launch a background
        // system task instead of computing inline.  The panel will poll for
        // fresh cache and render normally once the task completes.
        //
        // Every library, not just the one on screen: this is the same spinner and the
        // same promise as the compute POST below, so it owes the same answer.
        if ($isRefresh) {
            $this->updateLibraryStatisticsTaskLauncher->launchIfNotActive(null);
        }

        $statsResult = $this->libraryStatisticsService->getStats($libraryId, allowStale: true, ttlSeconds: $ttlMinutes * 60)
            ->log($this->resultHandler, __METHOD__);
        $stats = [];
        if ($statsResult->isSuccess()) {
            $stats = $statsResult->getValue();
        }

        $isStale = !empty($stats['_is_stale']);
        unset($stats['_is_stale']);

        // Friendly format labels are applied to the CACHED breakdown on the way out, never
        // before it is stored: the cache lives for hours, so translating on the way in would
        // leave the panel showing the old vocabulary until the next recalculation.
        if (is_array($stats['track_stats'] ?? null)) {
            $stats['track_stats'] = MediaInfoBreakdownLabels::applyToTrackStats(
                $stats['track_stats'],
                $this->config->settingBool('ui.mediainfo_friendly_labels'),
            );
        }

        // The cached payload names the shelf and backdrop titles, and their images are chosen
        // now, for both lists in one look, because a source may have changed since.
        $shelf = is_array($stats['recently_added_titles'] ?? null) ? $stats['recently_added_titles'] : [];
        $backdrop = is_array($stats['backdrop_titles'] ?? null) ? $stats['backdrop_titles'] : [];
        $artwork = $this->titleArtworkUrls->forTitles(
            array_values(array_unique(array_map(static fn(mixed $title): int => is_array($title) ? Cast::toInt($title['id'] ?? 0) : 0, [...array_values($shelf), ...array_values($backdrop)]))),
            [ArtworkKind::Poster, ArtworkKind::Banner, ArtworkKind::Fanart],
        );
        if (isset($stats['recently_added_titles'])) {
            $stats['recently_added_titles'] = self::withArtwork($shelf, $artwork);
        }
        if (isset($stats['backdrop_titles'])) {
            $stats['backdrop_titles'] = self::backdropPool(self::withArtwork($backdrop, $artwork), self::withArtwork($shelf, $artwork));
        }

        // Show in Table filters on the Title Added field from the start of the window the
        // 30-day count was taken over, so the table lists the titles that count.
        $recentSince = Cast::toInt($stats['recently_added_since'] ?? 0);
        $recentHref = $recentSince > 0
            ? LibraryStatsFilterLinks::href(LibraryStatsFilterLinks::addedRules(false, $recentSince), $libraryId)
            : '';

        // The selected library's name and media type, and every library's name for the
        // All Libraries drawer, which lists each one.
        $libraryName = 'All Libraries';
        $libraryMediaType = 'unknown';
        $libraryNames = [];
        $librariesResult = $this->libraryRepository->listLibraries();
        if ($librariesResult->isSuccess()) {
            foreach ($librariesResult->getValue() as $lib) {
                if (!is_array($lib)) {
                    continue;
                }
                $id = Cast::toInt($lib['id'] ?? 0);
                $libraryNames[$id] = Cast::toString($lib['name'] ?? 'Library');
                if ($id === $libraryId) {
                    $libraryName = $libraryNames[$id];
                    $libraryMediaType = $this->resolveLibraryMediaType(
                        Cast::toString($lib['config_key'] ?? ''),
                    );
                }
            }
        }

        $bgResult = $this->appSettingsRepository->getByKey('ui.show_banner_in_detail');
        $bgRow = [];
        if ($bgResult->isSuccess()) {
            $bgValue = $bgResult->getValue();
            if ($bgValue !== []) {
                $bgRow = $bgValue;
            }
        }
        $bannerDefault = SettingsRegistry::defaultFor('ui.show_banner_in_detail');
        $headerBg = is_array($bgRow) ? trim(Cast::toString($bgRow['value'] ?? $bannerDefault)) : $bannerDefault;

        $html = $this->viewRenderer->render('partials/library-stats-panel.php', [
            'libraryId'        => $libraryId,
            'libraryName'      => $libraryName,
            'stats'            => $stats,
            'isAllLibraries'   => $libraryId === null,
            'isStale'          => $isStale,
            // This says whether a run is happening now rather than whether one is
            // warranted. The panel draws its spinner from it, so a stale panel that has not
            // launched says nothing rather than claiming to be working.
            'statsRunActive'   => $this->updateLibraryStatisticsTaskLauncher->isRunActive(),
            'headerBackground' => $headerBg,
            'libraryMediaType' => $libraryMediaType,
            'recentHref'       => $recentHref,
            'libraryNames'     => $libraryNames,
            // The Sources section keeps an aggregate row for a payload with no per-*arr
            // coverage, and this stops that row naming a provider the install does not have.
            'enabled_provider_services' => $this->providerAvailability->sourceKeys(),
            'provider_required_kinds'   => $this->providerRequiredKinds(),
        ]);

        return Response::html($html);
    }

    /**
     * The `media_titles.kind` values each metadata provider type is required for, read from the
     * Movie Matching and Series Matching settings on every render, so a saved change to either
     * shows in the Sources section without counting the library again.
     *
     * @return array<string, list<string>>
     */
    private function providerRequiredKinds(): array
    {
        $kinds = [];
        foreach (RequiredProviders::fromConfig($this->config)->kindsByType($this->providerTitles, MetadataProviderColumnGroups::types()) as $type => $required) {
            $kinds[$type] = array_map(static fn(MediaKind $kind): string => $kind->titleKind(), $required);
        }

        return $kinds;
    }

    /**
     * Adds each title's `poster`, `banner` and `fanart` address, as {@see TitleArtworkUrls} chose
     * them, '' for a kind no source holds.
     *
     * @param array<mixed> $titles
     * @param array<int, TitleArtwork> $artwork
     * @return list<array<mixed>>
     */
    private static function withArtwork(array $titles, array $artwork): array
    {
        $withUrls = [];
        foreach ($titles as $title) {
            if (!is_array($title)) {
                continue;
            }
            $images = $artwork[Cast::toInt($title['id'] ?? 0)] ?? null;
            foreach (['poster', 'banner', 'fanart'] as $type) {
                $title[$type] = $images?->url($type) ?? '';
            }
            $withUrls[] = $title;
        }

        return $withUrls;
    }

    /**
     * The backdrop's pool: the candidates with a wide image, so the band opens on a backdrop or a
     * banner rather than a blurred poster where the library has one. A library whose candidates have
     * none, as a music library whose albums have only covers, takes the shelf's titles with a wide
     * image, and otherwise the shelf's titles with a cover or a poster, which the band draws blurred.
     *
     * @param list<array<mixed>> $candidates
     * @param list<array<mixed>> $shelf
     * @return list<array<mixed>>
     */
    private static function backdropPool(array $candidates, array $shelf): array
    {
        $wide = static fn(array $title): bool => ($title['fanart'] ?? '') !== '' || ($title['banner'] ?? '') !== '';
        $pool = array_filter($candidates, $wide)
            ?: array_filter($shelf, $wide)
            ?: array_filter($shelf, static fn(array $title): bool => ($title['poster'] ?? '') !== '');

        return array_slice(array_values($pool), 0, LibraryStatisticsCalculator::BACKDROP_POOL_N);
    }

    /**
     * Returns the one media type shared by a configured library's paths.
     */
    private function resolveLibraryMediaType(string $configKey): string
    {
        if ($configKey === '') {
            return MediaKind::UNKNOWN_PATH_TYPE;
        }

        foreach ($this->libraryRegistry->getLibraries() as $library) {
            if ($library->id !== $configKey) {
                continue;
            }

            $kinds = [];
            foreach ($library->paths as $path) {
                $kind = $path->kind();
                if ($kind !== null) {
                    $kinds[$kind->value] = $kind;
                }
            }

            return count($kinds) === 1 ? reset($kinds)->value : MediaKind::UNKNOWN_PATH_TYPE;
        }

        return MediaKind::UNKNOWN_PATH_TYPE;
    }

    /**
     * POST /partials/library-panel/compute
     *
     * Launches an update-library-statistics background task for every library, unless one is
     * already queued or running. The caller polls GET /partials/library-panel for the fresh
     * cache afterwards.
     *
     * It is unscoped, although the launcher can scope a run and a scan does. The panel says
     * it is analyzing libraries while this works, and a person reads that as the whole
     * library set, so a run that refreshed only the library on screen leaves the others
     * stale behind a spinner claiming otherwise. The launch delay makes that worse than
     * academic: switching library inside the wait starts the new panel's own minute, so the
     * figures on screen can be an hour old while the app looks like it just finished
     * analyzing them.
     *
     * The session is closed before the task launch, so other requests from the same browser
     * session, such as the panel's own read that follows this answer and any navigation in a
     * second tab, are not serialized behind the subprocess spawn, which can block for several
     * hundred milliseconds while the worker boots.
     */
    public function libraryPanelCompute(Request $request): Response
    {
        // Release the session lock immediately so the panel's next read and any other tab's
        // requests can proceed without waiting for the subprocess launch below.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        // No library is read from the request. See the note above.
        $this->updateLibraryStatisticsTaskLauncher->launchIfNotActive(null);

        return Response::json(['ok' => true]);
    }

    /** GET /partials/library-stats/breakdown — live modal data, never cached. */
    public function libraryStatsBreakdown(Request $request): Response
    {
        $dimension = trim($request->getStringQuery('dimension', ''));
        $dimensionTitle = $this->libraryStatsDimensionTitle($dimension);
        if ($dimensionTitle === null) {
            $this->logger->notice('Unknown library stats dimension dimension=' . $dimension, LogCategory::forClass(self::class));
            return new Response('Unknown library statistics dimension.', 404, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        $libraryId = $request->getIntQueryOrNull('library_id');
        $scopeName = 'All Libraries';
        if ($libraryId !== null) {
            $scopeName = $this->libraryRepository->loadNameMap()[$libraryId] ?? 'Library ' . $libraryId;
        }

        $breakdown = $this->libraryStatisticsCalculator->computeBreakdown($dimension, $libraryId);
        $breakdownRows = MediaInfoBreakdownLabels::applyToBreakdownRows(
            $dimension,
            $breakdown['rows'],
            $this->config->settingBool('ui.mediainfo_friendly_labels'),
        );
        $html = $this->viewRenderer->render('partials/library-stats-breakdown-modal.php', [
            'dimensionTitle' => $dimensionTitle,
            'dimension' => $dimension,
            // The modal's value links carry the panel's scope, as the tooltip's do,
            // because the numbers beside them are scoped to it.
            'libraryId' => $libraryId,
            'scopeName' => $scopeName,
            'rows' => $breakdownRows,
            'uniqueValues' => $breakdown['unique_values'],
            'baseTotal' => $breakdown['base_total'],
        ]);

        return Response::html($html);
    }

    /** Human labels for the only dimensions the live modal accepts. */
    private function libraryStatsDimensionTitle(string $dimension): ?string
    {
        $title = match ($dimension) {
            'title.kinds' => 'Titles by Media Type',
            'title.statuses' => 'Titles by Status',
            'title.certifications' => 'Titles by Certification',
            'title.original_languages' => 'Titles by Original Language',
            'title.release_years' => 'Titles by Release Year',
            'title.studios' => 'Titles by Studio / Network',
            'title.genres' => 'Titles by Genre',
            'video.codecs' => 'Video Codecs',
            'video.format_profiles' => 'Video Format Profile',
            'video.format_levels' => 'Video Format Level',
            'video.resolutions' => 'Video Resolution',
            'video.display_aspect_ratios' => 'Video Aspect Ratio',
            'video.frame_rates' => 'Video Frame Rate',
            'video.colour_primaries' => 'Video Colour Primaries',
            'audio.languages' => 'Audio Languages',
            'audio.codecs' => 'Audio Codecs',
            'audio.format_commercials' => 'Audio Commercial Name',
            'audio.channels' => 'Audio Channels',
            'audio.channel_layouts' => 'Audio Channel Layout',
            'audio.bit_rate_modes' => 'Audio Bit Rate Mode',
            'audio.bit_depths' => 'Audio Bit Depth',
            'audio.sampling_rates' => 'Audio Sampling Rate',
            'audio.service_kinds' => 'Audio Service Kind',
            'text.languages' => 'Text Languages',
            'text.codecs' => 'Text Codecs',
            'text.service_kinds' => 'Text Service Kind',
            default => null,
        };
        if ($title !== null) {
            return $title;
        }

        $prefix = 'files.extensions.';
        if (!str_starts_with($dimension, $prefix)) {
            return null;
        }

        $category = substr($dimension, strlen($prefix));
        if (!in_array($category, FileTypeService::PANEL_CATEGORIES, true)) {
            return null;
        }

        return ucfirst($category) . ' File Extensions';
    }

    /** Launches a full statistics recalculation from the settings page. */
    public function libraryStatsRecalculate(Request $request): Response
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $launched = $this->updateLibraryStatisticsTaskLauncher->launchIfNotActive(null, bypassCooldown: true);
        $runs = $launched || $this->updateLibraryStatisticsTaskLauncher->isRunActive();
        $message = match (true) {
            $launched => 'The recalculation is queued. The statistics refresh when it ends.',
            $runs => 'A recalculation is already queued or running. The statistics refresh when it ends.',
            default => 'The recalculation could not be queued. The log has the reason.',
        };

        return Response::html($this->viewRenderer->render(
            'partials/settings/media-table/library-stats-recalculate-status.php',
            ['message' => $message, 'failed' => !$runs],
        ));
    }
}

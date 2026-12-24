<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Backup\LibraryList\LibraryListFolder;
use App\Backup\SetAsideFiles;
use App\Config\AppDataRoot;
use App\Config\AppSettingsRepository;
use App\Config\Automatic\AutomaticSettings;
use App\Config\Config;
use App\Config\Deployment\StartedWebServerSize;
use App\Config\Deployment\WebServerSize;
use App\Config\Registry\ProviderAvailability;
use App\Config\SettingsRegistry;
use App\Config\SettingsStoreReader;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\MissingApiKeyText;
use App\Core\Logging\LogCategory;
use App\Core\Logging\Logger;
use App\Core\Logging\LogText;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\Cast;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\LibraryFileCount;
use App\Library\History\LibraryHistoryRepository;
use App\Library\Libraries\LibraryRepository;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaServer\WatchHistory\WatchHistoryReach;
use App\MediaTable\Presets\UiPresetRepository;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Execution\TaskRegistry;
use App\Updates\UpdateSettings;
use App\Web\Config\SettingsDestination;
use App\Web\Config\SettingsPage;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\StatusCallout;
use App\Web\Presenters\VersionTagSettingsPresenter;
use App\Web\Security\CsrfService;
use App\Web\Security\CurrentPasswordCheck;
use App\Web\Services\RestoreReportDialog;
use App\Web\Services\ThemeDiscovery;
use App\Web\Templating\ViewRenderer;
use App\Web\ValueCatalogs\LanguageCatalog;

/**
 * The settings pages that have no controller of their own, each rendered from the stored
 * values its {@see SettingsPage} case declares.
 *
 * Every scalar form on these pages saves through {@see SettingsSaveController}.
 */
class SettingsController
{
    public function __construct(
        private readonly AppSettingsRepository       $appSettingsRepository,
        private readonly UiPresetRepository          $uiPresetRepository,
        private readonly ViewRenderer                $viewRenderer,
        private readonly ResultHandler               $resultHandler,
        private readonly CsrfService                 $csrfService,
        private readonly Logger                      $logger,
        private readonly ThemeDiscovery              $themeDiscovery,
        private readonly LibraryRepository           $libraryRepository,
        private readonly MercureSettings             $mercureSettings,
        private readonly Config                      $config,
        private readonly SettingsStoreReader         $settingsStoreReader,
        private readonly ProviderAvailability        $providerAvailability,
        // It is injected rather than reached for through Config. Config builds its own
        // instance because it predates the container, which is Config's constraint rather
        // than this controller's, and routing every caller through
        // `$config->automaticSettings()` turns Config into a service locator for it.
        private readonly AutomaticSettings           $automaticSettings,
        private readonly VersionTagSettingsPresenter $versionTagSettingsPresenter,
        private readonly TaskRegistry                $taskRegistry,
        private readonly LibraryListFolder           $libraryListFolder,
        private readonly LibraryHistoryRepository    $libraryHistoryRepository,
        private readonly DateFormatterFactory        $dateFormatterFactory,
        private readonly CurrentPasswordCheck        $currentPasswordCheck,
        private readonly RestoreReportDialog         $restoreReportDialog,
        private readonly LibraryFileCount            $libraryFileCount,
        private readonly SubtitleChecks              $subtitleChecks,
        private readonly LanguageCatalog             $languageCatalog,
        private readonly UpdateSettings              $updateSettings,
        private readonly WatchHistoryReach           $watchHistoryReach,
        private readonly SetAsideFiles               $setAsideFiles,
    ) {}

    /**
     * Load values for a list of setting keys from each key's owning store.
     *
     * @param string[] $keys
     * @return array<string, string>
     */
    private function loadSettingsForPage(array $keys): array
    {
        return $this->settingsStoreReader->loadForPage($keys);
    }

    public function generalSettings(Request $request): Response
    {
        $keys = SettingsPage::General->keys();
        $values = $this->loadSettingsForPage($keys);

        $content = $this->viewRenderer->render('pages/settings/general.php', [
            'values'            => $values,
            'defaults'          => SettingsRegistry::definitions(),
            'themes'            => $this->themeDiscovery->discover(),
            // The Finished Output row lists what each task does with a new version.
            'taskDefinitions'   => $this->taskRegistry->all(),
            // It is named in the "Automatic" option's label so the choice is auditable. A
            // dropdown entry reading only "Automatic" gives the user no way to tell what it
            // resolved to, or whether it got it right.
            'automaticTimezone' => $this->automaticSettings->timezone()->value,
            // The read-only Data Directory row. It is a fact about this install, so the page
            // shows it beside the settings rather than sending the reader to Status.
            'dataDir'           => PathNormalizer::forDisplay($this->config->getDataDir()),
            // The Show-advanced switch's own state. Passed to the five pages that have a
            // settings form rather than made a template global: a global would invite
            // reading it on the pages that must not grow the toggle.
            'showAdvancedSettings' => $this->config->settingBool('ui.show_advanced_settings'),
            // From the values the page's fields show, which are read from config.json for this
            // request, so the sentence under each field names the number the field holds.
            'webServerSize'     => WebServerSize::fromSaved(
                $values[WebServerSize::WORKERS_SETTING] ?? SettingsRegistry::defaultFor(WebServerSize::WORKERS_SETTING),
                $values[WebServerSize::THREADS_SETTING] ?? SettingsRegistry::defaultFor(WebServerSize::THREADS_SETTING),
            ),
            // What the running server was started with, from the Caddyfile it loaded, so the
            // Web Server section says when a restart changes it.
            'startedWebServerSize' => StartedWebServerSize::fromServer($_SERVER),
            'workerMode'        => $this->config->fileSettingBool('server.worker_mode'),
            // The Update Channel row of This Install, shown only while this install follows a
            // release feed. The pin, not the resolved channel, seeds the picker, because the
            // resolved one reads `beta` on an unpinned install and would save a pin nobody chose.
            'updatesConfigured' => $this->updateSettings->isConfigured(),
            'channelChoices'    => $this->updateSettings->channelChoices(),
        ]);
        $html = $this->viewRenderer->render('layout.php', [
            'pageTitle'  => 'General settings',
            'activeNav'  => 'general',
            'contentHtml'    => $content,
            'csrfToken'  => $this->csrfService->ensureSessionToken(),
            'mercureUrl' => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]),
        ]);

        return Response::html($html);
    }

    public function mediaTableSettings(Request $request): Response
    {
        $keys = SettingsPage::MediaTable->keys();
        $values = $this->loadSettingsForPage($keys);

        $columnPresets = [];
        $filterPresets = [];
        $stylePresets = [];
        $libraries = [];
        $cpResult = $this->uiPresetRepository->getColumnPresets()->log($this->resultHandler, __METHOD__);
        if ($cpResult->isSuccess()) {
            $columnPresets = $cpResult->getValue()['presets'] ?? [];
        }
        $fpResult = $this->uiPresetRepository->getFilterPresets()->log($this->resultHandler, __METHOD__);
        if ($fpResult->isSuccess()) {
            $filterPresets = $fpResult->getValue()['presets'] ?? [];
        }
        $spResult = $this->uiPresetRepository->getStylePresets()->log($this->resultHandler, __METHOD__);
        if ($spResult->isSuccess()) {
            $stylePresets = $spResult->getValue()['presets'] ?? [];
        }
        $libResult = $this->libraryRepository->listLibraries()->log($this->resultHandler, __METHOD__);
        if ($libResult->isSuccess()) {
            $libraries = $libResult->getValue();
        }

        $content = $this->viewRenderer->render('pages/settings/media-table.php', [
            'values'        => $values,
            'defaults'      => SettingsRegistry::definitions(),
            'columnPresets' => $columnPresets,
            'filterPresets' => $filterPresets,
            'stylePresets'  => $stylePresets,
            'libraries'     => $libraries,
            'listsRead'     => ['column' => $cpResult->isSuccess(), 'filter' => $fpResult->isSuccess(), 'style' => $spResult->isSuccess(), 'library' => $libResult->isSuccess()],
            'client_mounts' => $this->config->getMountMap()->all(),
            'client_filesystem' => $this->config->getMountMap()->clientFilesystem()->value,
            'transcodeDirDefault' => PathNormalizer::forDisplay($this->config->getTranscodeDir()),
            'showAdvancedSettings' => $this->config->settingBool('ui.show_advanced_settings'),
        ]);
        $html = $this->viewRenderer->render('layout.php', [
            'pageTitle'  => 'Media Table Settings',
            'activeNav'  => 'media-table-settings',
            'contentHtml'    => $content,
            'csrfToken'  => $this->csrfService->ensureSessionToken(),
            'mercureUrl' => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]),
        ]);

        return Response::html($html);
    }

    /** GET /settings/scanning renders the global discovery and enrichment policy. */
    public function scanning(Request $request): Response
    {
        $values = $this->settingsStoreReader->loadForPage(SettingsPage::Scanning->keys());
        // A scan starts one lane for each metadata provider whose connection is usable, and
        // two connections of one provider share its lane, so the figure counts the same lanes.
        // The memory kept for the scan is that of a scan of every file the library holds,
        // which is what a first scan or a full Scan & Update walks.
        $providerLanes = count(array_filter(
            ConnectionRole::MetadataProvider->types(),
            fn(string $type): bool => $this->providerAvailability->usableConnections($type) !== [],
        ));
        // A stored count, which the process that changed the files counts again, so a load of this
        // page counts no file.
        $libraryFiles = $this->libraryFileCount->live()->log($this->resultHandler, __METHOD__);
        // The library menu of List Existing Subtitles, in the New Subtitles section.
        $libraries = $this->subtitleChecks->libraries()->log($this->resultHandler, __METHOD__);
        $content = $this->viewRenderer->render('pages/settings/scanning.php', [
            'values' => $values,
            'defaults' => SettingsRegistry::definitions(),
            'automatic' => $this->automaticStateFor(
                ['mediainfo_workers', 'scan.parallel_enrichment_processes'],
                $values,
                ['scan.parallel_enrichment_processes' => $this->automaticSettings->scanLanes($providerLanes, $libraryFiles->isSuccess() ? $libraryFiles->getValue() : 0)],
            ),
            'showAdvancedSettings' => $this->config->settingBool('ui.show_advanced_settings'),
            'newSubtitleLibraries' => $libraries->isSuccess() ? $libraries->getValue() : [],
            'newSubtitleLanguages' => $this->languageCatalog->baseLanguages(),
        ]);
        $html = $this->viewRenderer->render('layout.php', [
            'pageTitle' => 'Scanning Settings',
            'activeNav' => 'scanning',
            'contentHtml' => $content,
            'mercureUrl' => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]),
        ]);

        return Response::html($html);
    }

    /**
     * Per-key state for the "Automatic" control: whether the setting is on Automatic,
     * what Automatic resolves to on this machine, and the number to pre-fill the manual
     * input with.
     *
     * The resolved figure comes from the same
     * {@see \App\Config\Automatic\AutomaticSettings} the runtime consults, so the page
     * cannot promise one value while the app uses another. That is the failure mode a
     * settings page is worst at revealing, because it is the only place anyone checks.
     *
     * The manual input is pre-filled with the resolved value while Automatic is on, so
     * turning it off starts from the number in effect rather than from a blank box.
     * Switching to manual is a decision to pin what you have rather than to guess a
     * replacement.
     *
     * @param list<string> $keys
     * @param array<string, mixed> $values Current stored values for the page.
     * @param array<string, \App\Config\Automatic\AutomaticValue> $resolvedFor A key whose figure depends on what the page knows, such as the scan lanes on the usable metadata providers, resolved by the caller.
     * @return array<string, array{isAuto: bool, resolved: ?\App\Config\Automatic\AutomaticValue, manualValue: string}>
     */
    private function automaticStateFor(array $keys, array $values, array $resolvedFor = []): array
    {
        $state = [];
        foreach ($keys as $key) {
            $stored = Cast::toString($values[$key] ?? SettingsRegistry::defaultFor($key));
            $isAuto = SettingsRegistry::isAutoValue($key, $stored);
            $resolved = $resolvedFor[$key] ?? $this->automaticSettings->forKey($key);

            $state[$key] = [
                'isAuto'      => $isAuto,
                'resolved'    => $resolved,
                'manualValue' => $isAuto ? ($resolved->value ?? '') : $stored,
            ];
        }

        return $state;
    }

    public function taskConfigSettings(Request $request): Response
    {
        $keys = SettingsPage::Tasks->keys();
        $values = $this->loadSettingsForPage($keys);
        // The Encoder Queue Check names every encoder connection it asks.
        $encoderNames = [];
        foreach (ConnectionRole::Processing->types() as $type) {
            foreach ($this->providerAvailability->usableConnections($type) as $connection) {
                $encoderNames[] = $connection->name;
            }
        }

        $content = $this->viewRenderer->render('pages/settings/tasks.php', [
            'values'                => $values,
            'defaults'              => SettingsRegistry::definitions(),
            'taskDefinitions'       => $this->taskRegistry->all(),
            'encoderConnectionNames' => $encoderNames,
            'encoderUnreadyText'     => MissingApiKeyText::clause($this->providerAvailability->keylessConnections(ConnectionRole::Processing->types())),
            'automatic'             => $this->automaticStateFor(['tasks.max_parallel_workers'], $values),
            'tempDirDefault'        => PathNormalizer::forDisplay($this->config->getTempDir()),
            'showAdvancedSettings'  => $this->config->settingBool('ui.show_advanced_settings'),
        ]);
        $html = $this->viewRenderer->render('layout.php', [
            'pageTitle'  => 'Task Settings',
            'activeNav'  => 'task-config',
            'contentHtml'    => $content,
            'csrfToken'  => $this->csrfService->ensureSessionToken(),
            'mercureUrl' => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]),
        ]);

        return Response::html($html);
    }

    /** GET /settings/subtitles, the strings every clean of a subtitle keeps or removes. */
    public function subtitlesSettings(Request $request): Response
    {
        $content = $this->viewRenderer->render('pages/settings/subtitles.php', [
            'values' => $this->loadSettingsForPage(SettingsPage::Subtitles->keys()),
            'defaults' => SettingsRegistry::definitions(),
            'showAdvancedSettings' => $this->config->settingBool('ui.show_advanced_settings'),
        ]);

        return $this->settingsLayout('Subtitles', SettingsDestination::Subtitles->pageId(), $content);
    }

    public function fileNamingSettings(Request $request): Response
    {
        $values = $this->loadSettingsForPage(SettingsPage::FileNaming->keys());
        $sonarrConnections = $this->providerAvailability->usableConnections('sonarr');
        $radarrConnections = $this->providerAvailability->usableConnections('radarr');
        $content = $this->viewRenderer->render('pages/settings/file-naming.php', [
            'values' => $values,
            'defaults' => SettingsRegistry::definitions(),
            'versionTag' => $this->versionTagSettingsPresenter->viewData($values),
            'sonarrConnectionName' => $sonarrConnections === [] ? '' : $sonarrConnections[0]->name,
            'radarrConnectionName' => $radarrConnections === [] ? '' : $radarrConnections[0]->name,
            'longNamesAutomatic' => $this->automaticSettings->longNames(),
            'showAdvancedSettings' => $this->config->settingBool('ui.show_advanced_settings'),
        ]);

        return $this->settingsLayout('File Naming', 'file-naming', $content);
    }

    public function databaseSettings(Request $request): Response
    {
        $keys = SettingsPage::Database->keys();
        $values = $this->loadSettingsForPage($keys);

        $content = $this->viewRenderer->render('pages/settings/database.php', [
            'values'           => $values,
            'defaults'         => SettingsRegistry::definitions(),
            'config'           => $this->config,
            'automatic'        => $this->automaticStateFor(['library_cache_size_mb'], $values),
            'showAdvancedSettings' => $this->config->settingBool('ui.show_advanced_settings'),
        ]);
        $html = $this->viewRenderer->render('layout.php', [
            'pageTitle'  => 'Database Settings',
            'activeNav'  => 'database',
            'contentHtml'    => $content,
            'csrfToken'  => $this->csrfService->ensureSessionToken(),
            'mercureUrl' => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]),
        ]);

        return Response::html($html);
    }

    public function backupsSettings(Request $request): Response
    {
        $values = $this->loadSettingsForPage(SettingsPage::Backups->keys());
        $content = $this->viewRenderer->render('pages/settings/backups.php', [
            'values' => $values,
            'defaults' => SettingsRegistry::definitions(),
            'backupDirDefault' => PathNormalizer::forDisplay($this->config->getDbBackupDir()),
            'currentPasswordNeeded' => $this->currentPasswordCheck->applies(),
            'showAdvancedSettings' => $this->config->settingBool('ui.show_advanced_settings'),
            // The shared schedule modal is on this page too, and its interval field
            // carries the same floor the save is checked against.
            'minimumInterval' => $this->config->settingInt('schedules.minimum_interval_minutes'),
            'restoreReportHtml' => $this->restoreReportDialog->html(),
            'setAsideFiles' => $this->setAsideFiles->all(),
            // The same answer the Save Watch History dialog gives, so the button in the section
            // header is drawn unavailable exactly when the dialog would say no server is there.
            'watchHistoryUnavailable' => $this->watchHistoryReach->unavailableReason(),
            ...$this->libraryListViewValues(),
        ]);

        return $this->settingsLayout('Backups', 'backups', $content);
    }

    /**
     * What the library list rows and the Export Library List dialog show: the folder, a warning
     * about it, today and the earliest day the history can list, as `Y-m-d` in the configured zone.
     *
     * @return array{libraryListDirDefault: string, libraryListDir: string, libraryListWarning: string, libraryListToday: string, libraryListEarliest: string}
     */
    private function libraryListViewValues(): array
    {
        $zone = $this->dateFormatterFactory->create()->timezone();
        $folder = $this->libraryListFolder->path();
        $warning = $this->libraryListFolder->isDefault()
            ? null
            : $this->libraryListFolder->refusal($folder) ?? $this->libraryListFolder->sameDiskWarning($folder);
        $first = $this->libraryHistoryRepository->firstIndexedAt()->log($this->resultHandler, __METHOD__);
        $firstAt = $first->isSuccess() ? $first->getValue() : null;

        return [
            'libraryListDirDefault' => PathNormalizer::forDisplay(AppDataRoot::libraryListDir()),
            'libraryListDir' => PathNormalizer::forDisplay($folder),
            'libraryListWarning' => $warning ?? '',
            'libraryListToday' => (new \DateTimeImmutable('now', $zone))->format('Y-m-d'),
            'libraryListEarliest' => $firstAt === null ? '' : (new \DateTimeImmutable('@' . $firstAt))->setTimezone($zone)->format('Y-m-d'),
        ];
    }

    private function settingsLayout(string $title, string $activeNav, string $content): Response
    {
        $html = $this->viewRenderer->render('layout.php', [
            'pageTitle' => $title,
            'activeNav' => $activeNav,
            'contentHtml' => $content,
            'csrfToken' => $this->csrfService->ensureSessionToken(),
            'mercureUrl' => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]),
        ]);

        return Response::html($html);
    }

    /**
     * The developer page lists the raw app_settings rows and seeds nothing. config.json
     * owns minimum_log_level and the mercure_* keys, so seeding them here creates the
     * shadow rows this page exists to surface.
     *
     * It serves `/settings/developer` and its JSON twin `/ui/settings`, and both are gated
     * on config.json's `development_mode`. See {@see developerSurfaceMissing()}.
     */
    public function developerSettings(Request $request): Response
    {
        if (!$this->config->fileSettingBool('development_mode')) {
            return $this->developerSurfaceMissing($request);
        }

        $settingsResult = $this->appSettingsRepository->listRaw()->log($this->resultHandler, __METHOD__);
        if ($settingsResult->isFailure()) {
            $this->logger->warning('developerSettings failed to list settings error=' . $settingsResult->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($settingsResult)], 500);
        }

        $settings = $settingsResult->getValue();
        if ($request->wantsJson()) {
            return Response::json(['ok' => true, 'data' => $settings]);
        }

        $content = $this->viewRenderer->render('pages/settings/developer.php', [
            'settingGroups' => $this->developerSettingGroups($settings),
            'saved'         => $request->getBoolQuery('saved', false),
        ]);

        $html = $this->viewRenderer->render('layout.php', [
            'pageTitle'  => 'Developer Settings',
            'activeNav'  => 'developer',
            'contentHtml'    => $content,
            'csrfToken'  => $this->csrfService->ensureSessionToken(),
            'mercureUrl' => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]),
        ]);

        return Response::html($html);
    }

    /**
     * Build a diagnostic inventory without exposing a second generic editor for values
     * owned by curated pages. Registered keys are classified from their registry row.
     *
     * @param array<mixed> $rawSettings Repository payload normalized at this boundary.
     * @return array<string, list<array{key: string, value: string, type: string, default: string, store: string, bounds: string}>>
     */
    private function developerSettingGroups(array $rawSettings): array
    {
        $definitions = SettingsRegistry::definitions();
        $rawByKey = [];
        foreach ($rawSettings as $item) {
            if (!is_array($item)) {
                continue;
            }
            $key = Cast::toString($item['key'] ?? '');
            if ($key === '') {
                continue;
            }
            $rawByKey[$key] = [
                'value'      => Cast::toString($item['value'] ?? ''),
                'value_type' => Cast::toString($item['value_type'] ?? 'string'),
            ];
        }
        $fileValues = $this->loadSettingsForPage(SettingsRegistry::fileBackedKeys());
        $groups = [];

        foreach ($definitions as $key => $definition) {
            $isInternal = $definition['internal'] ?? false;
            $group = $isInternal ? 'Internal State' : ucfirst($definition['category']);
            $min = isset($definition['min']) ? Cast::toString($definition['min']) : '';
            $max = isset($definition['max']) ? Cast::toString($definition['max']) : '';
            $bounds = $min !== '' || $max !== '' ? ($min !== '' ? $min : '−∞') . '…' . ($max !== '' ? $max : '∞') : '';
            $groups[$group][] = [
                'key'     => $key,
                'value'   => $definition['store'] === SettingsRegistry::STORE_FILE
                    ? Cast::toString($fileValues[$key] ?? $definition['default'])
                    : Cast::toString($rawByKey[$key]['value'] ?? $definition['default']),
                'type'    => $definition['type'],
                'default' => $definition['default'],
                'store'   => $isInternal ? 'internal state' : ($definition['store'] === SettingsRegistry::STORE_FILE ? 'config.json' : 'app_settings'),
                'bounds'  => $bounds,
            ];
        }

        ksort($groups);
        foreach ($groups as &$items) {
            usort($items, static fn(array $left, array $right): int => $left['key'] <=> $right['key']);
        }
        unset($items);

        return $groups;
    }

    /**
     * The Desktop settings page.
     *
     * This is the one settings page with no store behind it. The page reads and writes both
     * of its controls over the desktop shell's bridge, because both are per-machine,
     * per-user facts about a client rather than about this server. See the view's header
     * and docs/DESKTOP.md "The Desktop app's settings". So this action renders and does
     * nothing else. There is no save endpoint and there must not be one, or the same knob
     * ends up with two owners.
     *
     * It is not gated. The server cannot tell a desktop window from a browser tab, because
     * it renders identical HTML for both and only the page discovers which it is in. A 404
     * here would be a guess, and it would be wrong for the browser tab of a user whose
     * desktop app is on another machine. The view says so instead, and CSS hides the sidebar
     * entry the way it hides the desktop-only context-menu items.
     */
    public function desktopSettings(Request $request): Response
    {
        $content = $this->viewRenderer->render('pages/settings/desktop.php', []);

        $html = $this->viewRenderer->render('layout.php', [
            'pageTitle'  => 'Desktop Settings',
            'activeNav'  => 'desktop',
            'contentHtml'    => $content,
            'csrfToken'  => $this->csrfService->ensureSessionToken(),
            'mercureUrl' => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]),
        ]);

        return Response::html($html);
    }

    /**
     * The response a developer-only route gives on an install that is not a development
     * install: the same 404 the router itself produces for a path that does not exist.
     *
     * It is a 404 rather than a 403. A 403 concedes the page is there and that this caller
     * may not have it, which invites a second look. With the flag off the surface does not
     * exist on this install, and saying so is both the honest answer and the one that leaks
     * nothing. It is not the access-control boundary either, because
     * {@see \App\Web\Security\AuthGuard} rejected the request before the router if there
     * is no session. This decides whether the feature exists.
     *
     * Both response shapes are covered, because the same handler serves the HTML page and
     * the `/ui/settings` JSON twin. A JSON caller getting a login-shaped HTML body back is
     * the failure this mirrors WebKernel's own 404 to avoid.
     */
    private function developerSurfaceMissing(Request $request): Response
    {
        // This is an expected condition rather than a fault, so it is a notice and a probe
        // cannot drown real errors. See the CODING_STANDARDS section on logging HTMX and
        // API error responses.
        $this->logger->notice(
            'Developer surface requested while development_mode is off path='
            . LogText::path($request->getPath()),
            LogCategory::forClass(self::class),
        );

        if ($request->wantsJson()) {
            return Response::json(['ok' => false, 'error' => 'Route not found'], 404);
        }

        $html = $this->viewRenderer->render('layout.php', [
            'pageTitle'  => 'Not Found',
            'activeNav'  => 'none',
            'contentHtml'    => StatusCallout::error('Route not found.'),
            'csrfToken'  => $this->csrfService->ensureSessionToken(),
            'mercureUrl' => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]),
        ]);

        return Response::html($html, 404);
    }
}

<?php

declare(strict_types=1);

namespace App\Kernel\Definitions;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\TitleTags\TitleTagPinStore;
use App\Library\TitleTags\TitleTagReferenceStore;
use App\Library\TitleTags\TitleTagRuleMatcher;
use App\MediaTable\Presets\FilterValueChoicesReader;
use App\MediaTable\Presets\PresetSelectionSettings;
use App\Web\Config\WebSettingsReader;
use App\Web\Controllers\ExtensionGroupsController;
use App\Web\Controllers\FileActionsController;
use App\Web\Controllers\FileDialogController;
use App\Web\Controllers\FileMediaInfoController;
use App\Web\Controllers\FileServeController;
use App\Web\Controllers\FileStreamController;
use App\Web\Controllers\FileSubtitleController;
use App\Web\Controllers\FolderPickerController;
use App\Web\Controllers\ImportController;
use App\Web\Controllers\LibraryController;
use App\Web\Controllers\LibraryMaintenanceController;
use App\Web\Controllers\MediaDetailController;
use App\Web\Controllers\MediaTableController;
use App\Web\Controllers\MediaTablePresetController;
use App\Web\Controllers\MediaTreeController;
use App\Web\Controllers\OnlinePresetController;
use App\Web\Controllers\OpeningRulesController;
use App\Web\Controllers\PathActionController;
use App\Web\Controllers\PathListController;
use App\Web\Controllers\ReleaseInfoController;
use App\Web\Controllers\SelectionTrashController;
use App\Web\Controllers\SettingsBackupController;
use App\Web\Controllers\SettingsController;
use App\Web\Controllers\TaskPartialsController;
use App\Web\Controllers\TasksController;
use App\Web\Controllers\TitleTagController;
use App\Web\Controllers\TrackEditorController;
use App\Web\Controllers\WatchHistoryController;
use App\Web\Repositories\TreeRepository;
use App\Web\Routing\Router;
use App\Web\Security\CsrfGuard;
use App\Web\Security\CsrfService;
use App\Web\Services\CatalogTemplateFieldValueSource;
use App\Web\Services\FileIconService;
use App\Web\Services\FilterVocabularyProvider;
use App\Web\Services\ImportPlanBuilder;
use App\Web\Services\LibraryScanService;
use App\Web\Services\MediaFilterRuleResolver;
use App\Web\Services\MediaRowEnricher;
use App\Web\Services\MediaTableContextResolver;
use App\Web\Services\MediaTablePresetService;
use App\Web\Services\MediaTableService;
use App\Web\Services\ServerFilesystemRoots;
use App\Web\Services\StartupBannerBuilder;
use App\Web\Services\TopbarCounts;
use App\Web\Services\TrackEditor\TrackEditorPresenter;
use App\Web\Services\TrackEditor\TrackEditorSelectionResolver;
use App\Web\Services\TrackEditor\TrackEditPreviewService;
use App\Web\Services\WebRuntimeBootstrapper;
use App\Web\Templating\ViewRenderer;

use function DI\autowire;

use DI\Container;

use function DI\factory;
use function DI\get;

/**
 * The DI definitions for the web layer: App\Web controllers, services and repositories, plus
 * the cross-domain collaborators they wire.
 *
 * It is composition-root data, and only {@see \App\Kernel\Bootstrap} references it. Entries
 * are grouped by the defined class's namespace. See
 * docs/CODING_STANDARDS.md "Dependency Injection".
 *
 * Most entries are a plain {@see autowire()}, and PHP-DI resolves their all-class
 * constructors by type. ViewRenderer keeps an explicit closure, because it takes a
 * filesystem-path scalar the container cannot infer.
 */
final class WebDefinitions
{
    use ResolvesFromContainer;

    /** @return array<string, mixed> */
    public static function definitions(): array
    {
        return [
            \App\Web\Query\TransientCountMemo::class => autowire(),
            // The Set Episode Order dialog asks no server the connection monitor holds unavailable,
            // and PHP-DI skips the optional reach the tests leave out, so it is named here.
            \App\Web\Services\SetEpisodeOrderPreview::class => autowire()
                ->constructorParameter('reach', get(\App\Connections\Registry\ConnectionReach::class)),
            \App\Web\Query\FolderCountLock::class => static fn(): \App\Web\Query\FolderCountLock => \App\Web\Query\FolderCountLock::atDefaultPath(),
            // The shared sets take their locks in a folder of their own, so a request that holds a
            // Folder view's or a Flat view's lock never waits on its own lock file for a set.
            \App\Web\Query\SharedQuerySets::class => autowire()->constructorParameter(
                'lock',
                factory(static fn(): \App\Web\Query\FolderCountLock => new \App\Web\Query\FolderCountLock(AppDataRoot::runtimeDir() . '/' . AppDataRoot::SHARED_SETS_FOLDER)),
            ),
            ViewRenderer::class => factory(function () {
                // __DIR__ is src/Kernel/Definitions and the views live at src/Web/Views, so
                // the path walks up two levels, from Definitions to Kernel to src.
                return new ViewRenderer(dirname(__DIR__, 2) . '/Web/Views');
            }),
            // The settings-search index reads the settings views off disk, so it takes the
            // same directory ViewRenderer does.
            \App\Web\Services\SettingsSearchIndex::class => factory(function () {
                return new \App\Web\Services\SettingsSearchIndex(dirname(__DIR__, 2) . '/Web/Views');
            }),
            // The help pages `tools/build-help.php` writes into `help/` at the program folder's root.
            \App\Web\Help\HelpPages::class => factory(function () {
                return new \App\Web\Help\HelpPages(\App\Config\AppDataRoot::programRoot() . '/help');
            }),
            // Plain autowired definitions whose all-class constructors resolve by type.
            // Each is registered so the container smoke test covers it. See
            // docs/CODING_STANDARDS.md "Dependency Injection".
            Router::class                                     => autowire(),
            CsrfService::class                                => autowire(),
            CsrfGuard::class                                  => autowire()
                ->constructorParameter('loginForm', get(\App\Web\Security\LoginFormToken::class))
                ->constructorParameter('expiredSignInPage', get(\App\Web\Controllers\AuthController::class)),
            FileIconService::class                            => autowire(),
            TreeRepository::class                             => autowire(),
            // PHP-DI skips an optional parameter, and a service left without the waiting values shows
            // a value Tabularr is working out again as current and sorts it among the others.
            MediaTableService::class                        => autowire()
                ->constructorParameter('nfoTitleSource', get(\App\Web\Services\NfoTitleSource::class))
                ->constructorParameter('waitingMediaInfo', get(\App\Web\Repositories\WaitingMediaInfoRepository::class)),
            // PHP-DI skips an optional parameter, and a repository left without the kept orders
            // sorts the whole Flat view again for every page, and one left without the lock counts
            // a filtered view on both workers at once.
            \App\Web\Repositories\MediaTableRepository::class => autowire()
                ->constructorParameter('keptFlatOrders', get(\App\Web\Query\KeptFlatOrders::class))
                ->constructorParameter('countLock', get(\App\Web\Query\FolderCountLock::class)),
            FilterVocabularyProvider::class                   => autowire(),
            TitleTagReferenceStore::class                     => get(\App\MediaTable\Presets\UiPresetRepository::class),
            TitleTagPinStore::class                           => get(\App\Web\Repositories\PathNavRepository::class),
            TitleTagRuleMatcher::class                         => get(\App\Web\Query\MediaTableTitleTagRuleMatcher::class),
            \App\Web\Query\MediaTableTitleTagRuleMatcher::class => autowire(),
            MediaFilterRuleResolver::class                    => autowire()
                ->constructorParameter('titleTagRepository', get(\App\Library\TitleTags\TitleTagRepository::class))
                ->constructorParameter('dateFormatterFactory', get(\App\Core\Utils\DateFormatterFactory::class))
                ->constructorParameter('libraryRegistry', get(\App\Config\Registry\LibraryRegistry::class)),
            // The filter compiler reads the enrichment rules for the MediaInfo missing
            // filter. PHP-DI skips an optional parameter, so each holder of one is named here.
            \App\Web\Query\FilterConditionBuilder::class       => autowire()
                ->constructorParameter('exclusionPolicyFactory', get(\App\Library\Exclusions\ScanExclusionPolicyFactory::class)),
            \App\Web\Query\MediaTableQueryBuilder::class       => autowire()
                ->constructorParameter('filterConditionBuilder', get(\App\Web\Query\FilterConditionBuilder::class)),
            \App\Web\Query\FolderGroupQueryBuilder::class      => autowire()
                ->constructorParameter('filterConditionBuilder', get(\App\Web\Query\FilterConditionBuilder::class)),
            \App\Web\Query\StyleWhenQueryBuilder::class        => autowire(),
            \App\Web\Services\StyleWhenMatcher::class          => autowire(),
            // The lock files under the runtime directory, which take a path scalar.
            \App\Web\Query\PreparedSortFiles::class            => autowire()
                ->constructorParameter('folder', factory(static fn(): string => \App\Web\Query\PreparedSortFiles::defaultFolder())),
            \App\ImageCache\PosterFetchLane::class            => static fn(): \App\ImageCache\PosterFetchLane => \App\ImageCache\PosterFetchLane::atDefaultPath(),
            \App\Web\Services\ChangedFolderScanLock::class     => static fn(): \App\Web\Services\ChangedFolderScanLock => \App\Web\Services\ChangedFolderScanLock::atDefaultPath(),
            \App\Web\Services\CliViewerTurn::class             => static fn(): \App\Web\Services\CliViewerTurn => \App\Web\Services\CliViewerTurn::atDefaultPath(),
            MediaRowEnricher::class                           => autowire(),
            \App\Web\Services\MediaRowColumnResolver::class   => autowire(),
            \App\Web\Services\SourceGroupVisibility::class    => get(\App\Web\Services\MediaServerGroupVisibility::class),
            \App\Library\Extensions\ExtensionGroups::class    => get(\App\Library\Extensions\ExtensionGroupService::class),
            CatalogTemplateFieldValueSource::class            => autowire(),
            \App\Library\Rename\TemplateFieldValueSource::class => get(CatalogTemplateFieldValueSource::class),
            MediaTableContextResolver::class                  => autowire()
                ->constructorParameter('titleTagRepository', get(\App\Library\TitleTags\TitleTagRepository::class)),
            FilterValueChoicesReader::class                 => autowire(),
            MediaTablePresetService::class                  => autowire(),
            TrackEditorSelectionResolver::class               => autowire(),
            \App\Web\Services\MixedEditSelectionResolver::class => autowire(),
            \App\Web\Services\StagedOutputNote::class        => autowire(),
            TrackEditorPresenter::class                       => autowire(),
            // One provider per ValueCatalog case. ValueCatalogRegistryTest fails a case with
            // no provider or with two.
            \App\Web\ValueCatalogs\ValueCatalogRegistry::class => autowire()
                ->constructorParameter('providers', [
                    get(\App\Web\ValueCatalogs\LanguageCatalogProvider::class),
                    get(\App\Web\ValueCatalogs\AudioLanguageCatalogProvider::class),
                    get(\App\Web\ValueCatalogs\SubtitleLanguageCatalogProvider::class),
                    get(\App\Web\ValueCatalogs\SubtitleFormatCatalogProvider::class),
                    get(\App\Web\ValueCatalogs\TrackRoleCatalogProvider::class),
                    get(\App\Web\ValueCatalogs\AudioCodecCatalogProvider::class),
                    get(\App\Web\ValueCatalogs\ChannelLayoutCatalogProvider::class),
                    get(\App\Web\ValueCatalogs\VideoFormatLevelCatalogProvider::class),
                    get(\App\Web\ValueCatalogs\StreamingServiceCatalogProvider::class),
                    get(\App\Web\ValueCatalogs\ExtensionCatalogProvider::class),
                    get(\App\Web\ValueCatalogs\FileTypeCatalogProvider::class),
                    get(\App\Web\ValueCatalogs\ConnectionCatalogProvider::class),
                    get(\App\Web\ValueCatalogs\LibraryCatalogProvider::class),
                    get(\App\Web\ValueCatalogs\TitleTagCatalogProvider::class),
                    get(\App\Web\ValueCatalogs\ReleaseGroupCatalogProvider::class),
                ]),
            \App\Web\Services\SubtitleManager\SubtitleActionRules::class => autowire(),
            \App\Web\Services\SubtitleManager\SubtitleTreePresenter::class => autowire(),
            \App\Web\Services\SubtitleManager\SubtitleTreeService::class => autowire(),
            \App\Web\Services\SubtitleManager\SubtitleSourceDetailsReader::class => autowire(),
            \App\Web\Services\SubtitleManager\SubtitleViewState::class => autowire(),
            \App\Web\Presenters\TaskDefinitionPresenter::class => autowire()
                ->constructorParameter('uiPresetRepository', get(\App\MediaTable\Presets\UiPresetRepository::class))
                ->constructorParameter('resultHandler', get(ResultHandler::class))
                ->constructorParameter('connectionPreflight', get(\App\Tasks\Execution\TaskConnectionPreflight::class))
                ->constructorParameter('config', get(\App\Config\Config::class))
                ->constructorParameter('taskNeeds', get(\App\Tasks\Execution\TaskNeeds::class))
                ->constructorParameter('cache', get(\App\Core\Cache\VersionedCache::class)),
            \App\Web\Presenters\LogViewerToolbar::class        => autowire(),
            TrackEditPreviewService::class                    => autowire(),
            \App\Web\Services\TrackEditor\TrackPresetResultPresenter::class => autowire(),
            \App\Web\Services\TrackEditor\TrackPresetResultService::class => autowire(),
            \App\Web\Services\TrackEditor\TrackPresetSampleFiles::class => autowire(),
            PresetSelectionSettings::class                    => autowire(),
            // The settings picker's roots. The data root is a value rather than a
            // dependency so the enumeration a test drives is the same one production uses.
            ServerFilesystemRoots::class                      => factory(function (Container $container): ServerFilesystemRoots {
                // A request asks every root through the guard, so a silent share is left out.
                $rootGuard = self::resolve($container, \App\Core\Files\UnreachableRootGuard::class);

                return new ServerFilesystemRoots(
                    self::resolve($container, LibraryPathGuard::class)->bounded($rootGuard),
                    self::resolve($container, Config::class),
                    AppDataRoot::resolve(),
                    null,
                    $rootGuard,
                );
            }),
            ImportPlanBuilder::class                          => autowire(),
            \App\Web\Services\PathActionPlanBuilder::class => autowire(),
            WebRuntimeBootstrapper::class                     => autowire(),
            TopbarCounts::class                               => autowire(),
            StartupBannerBuilder::class                       => autowire(),
            LibraryScanService::class                         => autowire(),
            \App\Web\Services\SupportExportListing::class     => autowire(),
            WebSettingsReader::class                          => autowire()
                ->constructorParameter('config', get(Config::class)),
            MediaTableController::class                     => autowire(),
            MediaDetailController::class                      => autowire(),
            \App\Web\Controllers\FolderEventsController::class => autowire(),
            MediaTreeController::class                        => autowire(),
            MediaTablePresetController::class               => autowire(),
            OnlinePresetController::class                   => autowire(),
            \App\Web\Controllers\PresetBrowserController::class => autowire(),
            LibraryController::class                          => autowire(),
            \App\Web\Controllers\WorkFolderController::class  => autowire(),
            \App\Web\Controllers\NoticeController::class      => autowire(),
            \App\Web\Controllers\MediaLocationController::class => autowire(),
            \App\Web\Controllers\ConnectionsController::class => autowire(),
            \App\Web\Controllers\LibraryStatsController::class => autowire(),
            LibraryMaintenanceController::class               => autowire(),
            ImportController::class                           => autowire(),
            SettingsController::class                         => autowire(),
            \App\Web\Controllers\SettingsSaveController::class => autowire(),
            \App\Web\Controllers\SettingsToolsController::class => autowire(),
            \App\Web\Controllers\SettingsDirectoryController::class => autowire(),
            \App\Web\Controllers\SystemMemoryController::class => autowire(),
            SettingsBackupController::class                   => autowire(),
            \App\Web\Controllers\SettingsLogsController::class => autowire(),
            \App\Web\Controllers\SettingsStatusController::class => autowire(),
            \App\Web\Controllers\SettingsSearchController::class => autowire(),
            \App\Web\Services\SettingsSearchScope::class      => autowire(),
            \App\Web\Services\SettingsValueLabels::class      => autowire(),
            ExtensionGroupsController::class                  => autowire(),
            \App\Web\Controllers\ExclusionPreviewController::class => autowire(),
            \App\Web\Controllers\NewSubtitlesSettingsController::class => autowire(),
            OpeningRulesController::class                     => autowire(),
            WatchHistoryController::class                     => autowire(),
            \App\Web\Controllers\PlexProviderController::class => autowire(),
            \App\Web\Controllers\PlexProviderSettingsController::class => autowire(),
            TaskPartialsController::class                     => autowire()
                ->constructorParameter('reportUnits', get(\App\Tasks\Execution\History\JobReportUnitRepository::class))
                ->constructorParameter('dryRunFoundFiles', get(\App\Tasks\Execution\DryRunFoundFiles::class))
                ->constructorParameter('stagedCopyVideos', get(\App\Tasks\Staging\StagedCopyVideos::class))
                ->constructorParameter('recordNames', get(\App\Web\Repositories\RunInfoRecordNames::class)),
            // The found files are optional only so that a test of something else may leave them out.
            TasksController::class                            => autowire()
                ->constructorParameter('dryRunFoundFiles', get(\App\Tasks\Execution\DryRunFoundFiles::class)),
            TitleTagController::class                         => autowire(),
            \App\Web\Controllers\TitleTagPageController::class => autowire(),
            \App\Web\Controllers\TaskPresetPageController::class => autowire(),
            \App\Web\Controllers\TriggerController::class    => autowire(),
            // The data root's tasks folder, which the page lists and never loads from.
            \App\Web\Controllers\ScriptTaskController::class => autowire()
                ->constructorParameter('folder', factory(static fn(): \App\Core\DataFolder\HandFilledFolder => new \App\Core\DataFolder\HandFilledFolder(\App\Config\AppDataRoot::tasksDir()))),
            \App\Web\Controllers\TitleTagSyncController::class => autowire(),
            \App\Web\Controllers\TitleTagEditorController::class => autowire(),
            \App\Web\Controllers\StagedFilesController::class => autowire(),
            \App\Web\Controllers\StagedFilesPageController::class => autowire(),
            TrackEditorController::class                      => autowire(),
            ReleaseInfoController::class                      => autowire(),
            \App\Web\Controllers\SubtitleManagerController::class => autowire(),
            \App\Web\Controllers\TrackPresetController::class => autowire(),
            \App\Auth\ApiTokenRepository::class               => autowire(),
            \App\Auth\ApiTokenService::class                  => autowire(),
            \App\Web\Api\ApiAuthGuard::class                  => autowire(),
            \App\Web\Api\CallerPathTranslator::class           => autowire(),
            \App\Web\Controllers\TriggerHookController::class => autowire(),
            \App\Web\Api\HeldCalls\HeldCallStore::class => static fn(): \App\Web\Api\HeldCalls\HeldCallStore => new \App\Web\Api\HeldCalls\HeldCallStore(),
            \App\Web\Api\HeldCalls\HeldCallGate::class => autowire(),
            \App\Web\Setup\SetupTriggerUrlDuty::class => autowire()
                ->constructorParameter('setupTriggers', self::deferred(\App\Web\Setup\SetupTriggers::class)),
            \App\Web\Runtime\SaveDuringCompactionGate::class => autowire(),
            // The hooks' routes are made the first time a call waits, see HeldCallsDuty.
            \App\Web\Api\HeldCalls\HeldCallsDuty::class => static fn(Container $container): \App\Web\Api\HeldCalls\HeldCallsDuty => new \App\Web\Api\HeldCalls\HeldCallsDuty(
                self::resolve($container, \App\Web\Api\HeldCalls\HeldCallStore::class),
                self::resolve($container, \App\Core\Background\WorkPause::class),
                static function () use ($container): \App\Web\Routing\Router {
                    $router = new \App\Web\Routing\Router();
                    \App\Web\Routing\HookRoutes::register($router, self::resolve($container, \App\Web\Controllers\TriggerHookController::class));

                    return $router;
                },
                self::resolve($container, \App\Core\Utils\MonotonicClock::class),
                self::resolve($container, \App\Core\Logging\LoggerInterface::class),
            ),
            // The rename is made only when a killed request left one, see ReorderRenameDuty.
            \App\Web\Services\ReorderRenameDuty::class => autowire()
                ->constructorParameter('rename', factory(static fn(Container $container): \Closure => static fn(): \App\Web\Services\ReorderRename => self::resolve($container, \App\Web\Services\ReorderRename::class))),
            \App\Web\Api\V1\V1Auth::class => autowire(),
            \App\Web\Api\V1\Controllers\SpecController::class => autowire(),
            \App\Web\Api\V1\Controllers\SystemController::class => autowire(),
            \App\Web\Api\V1\Controllers\TasksController::class => autowire(),
            \App\Web\Api\V1\Controllers\JobsController::class => autowire(),
            \App\Web\Api\V1\Controllers\TriggersController::class => autowire(),
            \App\Web\Api\V1\Resources\TaskResource::class => autowire(),
            \App\Web\Api\V1\Resources\JobResource::class => autowire(),
            \App\Web\Api\V1\Resources\TriggerResource::class => autowire(),
            \App\Web\Controllers\ApiTokenController::class    => autowire(),

            // Browser authentication, for Settings, Security and /login.
            //
            // It is the session-based counterpart to ApiAuthGuard above. WebKernel resolves
            // AuthGuard per request and it holds no policy state, so singleton scope is
            // correct in FrankenPHP worker mode.
            \App\Auth\UserRepository::class                      => autowire(),
            \App\Auth\LoginAttemptRepository::class              => autowire(),
            \App\Web\Security\PasswordHasher::class              => autowire(),
            \App\Web\Security\AuthPolicyFactory::class           => autowire(),
            \App\Web\Security\AuthenticationDisabledHealthCheck::class => autowire(),
            \App\Web\Security\PublicRouteRegistry::class         => autowire(),
            \App\Web\Security\SessionAuthenticator::class        => autowire(),
            \App\Web\Security\ReturnUrlSanitizer::class          => autowire(),
            \App\Web\Security\LoginRateLimiter::class            => autowire(),
            \App\Web\Security\CurrentPasswordCheck::class        => autowire(),
            // The signing key is a file under the runtime dir, so every worker signs alike.
            \App\Web\Security\KnownBrowser::class                => factory(function (Container $container): \App\Web\Security\KnownBrowser {
                return new \App\Web\Security\KnownBrowser(
                    AppDataRoot::runtimeDir() . '/' . \App\Web\Security\KnownBrowser::KEY_FILE,
                    self::resolve($container, \App\Auth\UserRepository::class),
                    self::resolve($container, \App\Core\Utils\ResultHandler::class),
                );
            }),
            \App\Web\Security\ApiTokenFingerprint::class        => factory(static fn(): \App\Web\Security\ApiTokenFingerprint => new \App\Web\Security\ApiTokenFingerprint(
                AppDataRoot::runtimeDir() . '/' . \App\Web\Security\ApiTokenFingerprint::KEY_FILE,
            )),
            \App\Web\Setup\AddressCheckCode::class                => factory(function (): \App\Web\Setup\AddressCheckCode {
                return new \App\Web\Setup\AddressCheckCode(AppDataRoot::runtimeDir() . '/' . \App\Web\Setup\AddressCheckCode::KEY_FILE);
            }),
            \App\Web\PlexProvider\PlexProviderKeyFile::class     => factory(static fn(): \App\Web\PlexProvider\PlexProviderKeyFile => new \App\Web\PlexProvider\PlexProviderKeyFile(
                AppDataRoot::plexProviderKeyPath(),
                new \App\Core\Files\PrivateDataFile(),
            )),
            // A connected server keeps its line of Last Asked, so the ids are read when a line has to make room.
            \App\Web\PlexProvider\PlexProviderCallers::class     => factory(static fn(Container $container): \App\Web\PlexProvider\PlexProviderCallers => new \App\Web\PlexProvider\PlexProviderCallers(
                self::resolve($container, \App\Web\PlexProvider\PlexProviderServers::class),
                self::resolve($container, \App\Core\Net\ThisMachineNames::class),
                self::resolve($container, \App\Core\Utils\MonotonicClock::class),
                // The addresses the background runner looked up, so a request never waits for the resolver.
                self::resolve($container, \App\Web\PlexProvider\PlexProviderHostAddresses::class)->addresses(...),
                self::resolve($container, \App\Web\Security\AuthPolicyFactory::class),
                // Read only where the ID a request gives chooses its connection.
                static fn(): array => self::resolve($container, \App\Web\PlexProvider\PlexProviderConnectedServers::class)->idsByConnection(),
                \App\Core\Net\ServerNetworks::containerBlocks(...),
            )),
            \App\Web\PlexProvider\PlexProviderHostAddresses::class => factory(static fn(Container $container): \App\Web\PlexProvider\PlexProviderHostAddresses => new \App\Web\PlexProvider\PlexProviderHostAddresses(
                AppDataRoot::runtimeDir() . '/' . \App\Web\PlexProvider\PlexProviderHostAddresses::FILE_NAME,
                self::resolve($container, \App\Core\Utils\MonotonicClock::class),
            )),
            \App\Web\PlexProvider\PlexProviderHostLookupDuty::class => factory(static fn(Container $container): \App\Web\PlexProvider\PlexProviderHostLookupDuty => new \App\Web\PlexProvider\PlexProviderHostLookupDuty(
                self::resolve($container, \App\Web\PlexProvider\PlexProviderServers::class),
                self::resolve($container, \App\Web\PlexProvider\PlexProviderHostAddresses::class),
                self::resolve($container, \App\Core\Net\ThisMachineNames::class),
                self::resolve($container, \App\Config\Config::class),
                self::resolve($container, \App\Core\Utils\MonotonicClock::class),
                \App\Web\PlexProvider\PlexProviderHostAddresses::lookUp(...),
            )),
            \App\Web\PlexProvider\PlexProviderActivity::class    => factory(static fn(Container $container): \App\Web\PlexProvider\PlexProviderActivity => new \App\Web\PlexProvider\PlexProviderActivity(
                AppDataRoot::runtimeDir() . '/' . \App\Web\PlexProvider\PlexProviderActivity::FILE_NAME,
                null,
                static fn(): array => self::resolve($container, \App\Web\PlexProvider\PlexProviderConnectedServers::class)->ids(),
            )),
            \App\MediaTable\OnlinePresets\OnlinePresetTurn::class => static fn(): \App\MediaTable\OnlinePresets\OnlinePresetTurn => \App\MediaTable\OnlinePresets\OnlinePresetTurn::atDefaultPath(),
            \App\Web\PresetBrowser\LibraryDrawTurn::class => static fn(): \App\Web\PresetBrowser\LibraryDrawTurn => \App\Web\PresetBrowser\LibraryDrawTurn::atDefaultPath(),
            \App\Web\Security\PresetSourceSeal::class            => factory(static fn(): \App\Web\Security\PresetSourceSeal => new \App\Web\Security\PresetSourceSeal(AppDataRoot::runtimeDir() . '/' . \App\Web\Security\PresetSourceSeal::KEY_FILE)),
            \App\Web\Security\DownloadTicket::class              => factory(static fn(): \App\Web\Security\DownloadTicket => new \App\Web\Security\DownloadTicket(AppDataRoot::runtimeDir() . '/' . \App\Web\Security\DownloadTicket::KEY_FILE)),
            \App\Web\Security\LoginFormToken::class              => factory(function (): \App\Web\Security\LoginFormToken {
                return new \App\Web\Security\LoginFormToken(AppDataRoot::runtimeDir() . '/' . \App\Web\Security\LoginFormToken::KEY_FILE);
            }),
            // Issues the browser's Mercure cookie. It autowires, because
            // MercureSettings and LoggerInterface are both container-resolved.
            \App\Web\Security\MercureSubscriberCookie::class => autowire(),
            \App\Auth\LoginAttemptPruner::class                  => autowire(),
            \App\Web\Security\AuthGuard::class                   => autowire(),
            \App\Web\Security\SignInWithoutAccount::class        => autowire(),
            \App\Web\Services\NoAccountPage::class               => autowire(),
            // Asked per request before AuthGuard, and it reads the policy on every call.
            \App\Web\Security\NetworkAccessGuard::class          => autowire(),
            \App\Web\Security\OversizedBodyGuard::class          => autowire(),
            // A file under the runtime dir, because each worker thread has its own objects. It is
            // keyed to the server's launch, which the threads share and the background runner it
            // started names too, so a restart starts a fresh observation and the runner's health
            // notifications read what the server's threads saw.
            \App\Web\Security\UntrustedProxySighting::class      => factory(function (): \App\Web\Security\UntrustedProxySighting {
                return new \App\Web\Security\UntrustedProxySighting(
                    AppDataRoot::runtimeDir() . '/' . \App\Web\Security\UntrustedProxySighting::FILE_NAME,
                    \App\Core\Process\ServerProcess::launchKey(),
                );
            }),
            \App\Web\Security\PlainHttpVisitorSighting::class    => factory(function (): \App\Web\Security\PlainHttpVisitorSighting {
                return new \App\Web\Security\PlainHttpVisitorSighting(
                    AppDataRoot::runtimeDir() . '/' . \App\Web\Security\PlainHttpVisitorSighting::FILE_NAME,
                    \App\Core\Process\ServerProcess::launchKey(),
                );
            }),
            \App\Web\Security\LoopbackRelaySighting::class       => factory(function (): \App\Web\Security\LoopbackRelaySighting {
                return new \App\Web\Security\LoopbackRelaySighting(
                    AppDataRoot::runtimeDir() . '/' . \App\Web\Security\LoopbackRelaySighting::FILE_NAME,
                    \App\Core\Process\ServerProcess::launchKey(),
                );
            }),
            // One per worker, so the names are read once per refresh rather than per request. The names
            // only the resolver gives come from the file the background runner writes, so no request waits for it.
            \App\Core\Net\ThisMachineNames::class                 => factory(function (\App\Core\Utils\MonotonicClock $clock, \App\Core\Net\ThisMachineNamesFile $file): \App\Core\Net\ThisMachineNames {
                return new \App\Core\Net\ThisMachineNames($clock, static fn(): array => [...\App\Core\Net\ThisMachineNames::readLocal(), ...$file->names()]);
            }),
            \App\Core\Net\ThisMachineNamesFile::class             => factory(static fn(): \App\Core\Net\ThisMachineNamesFile => new \App\Core\Net\ThisMachineNamesFile(
                AppDataRoot::runtimeDir() . '/' . \App\Core\Net\ThisMachineNamesFile::FILE_NAME,
            )),
            \App\Core\Net\ThisMachineNamesDuty::class             => factory(static fn(Container $container): \App\Core\Net\ThisMachineNamesDuty => new \App\Core\Net\ThisMachineNamesDuty(
                self::resolve($container, \App\Core\Net\ThisMachineNamesFile::class),
                self::resolve($container, \App\Core\Utils\MonotonicClock::class),
                \App\Core\Net\ThisMachineNames::readResolved(...),
            )),
            \App\Web\Security\LoopbackRelay::class               => factory(function (\App\Core\Net\ThisMachineNames $names, \App\Config\Config $config): \App\Web\Security\LoopbackRelay {
                $inContainer = array_filter(\App\Core\Files\FolderAccessAdvice::CONTAINER_MARKERS, file_exists(...)) !== [];

                return new \App\Web\Security\LoopbackRelay($names, $config, $inContainer);
            }),
            \App\Web\Security\LoopbackRelayHealthCheck::class    => autowire(),
            \App\Web\Security\AppHostNames::class                => factory(function (\App\Core\Net\ThisMachineNames $names, \App\Config\Config $config, \App\Core\AppAddress $appAddress): \App\Web\Security\AppHostNames {
                $inContainer = array_filter(\App\Core\Files\FolderAccessAdvice::CONTAINER_MARKERS, file_exists(...)) !== [];

                return new \App\Web\Security\AppHostNames($names, $config, $appAddress, $inContainer);
            }),
            // A file under the runtime dir, so every worker thread lists the same refused names.
            \App\Web\Security\RefusedHostNames::class            => factory(function (): \App\Web\Security\RefusedHostNames {
                return new \App\Web\Security\RefusedHostNames(AppDataRoot::runtimeDir() . '/' . \App\Web\Security\RefusedHostNames::FILE_NAME);
            }),
            // Asked per request right after the network gate, and it reads the names on every call.
            \App\Web\Security\HostNameGuard::class               => autowire(),
            // Files under the runtime dir, so every worker thread reads the same token and code.
            \App\Web\Services\DatabaseRecoveryCodes::class => factory(function (): \App\Web\Services\DatabaseRecoveryCodes {
                return new \App\Web\Services\DatabaseRecoveryCodes(AppDataRoot::runtimeDir());
            }),
            \App\Web\Services\DatabaseRecoveryGate::class => autowire(),
            \App\Auth\RecoveryAccount::class => factory(function (): \App\Auth\RecoveryAccount {
                return \App\Auth\RecoveryAccount::in(AppDataRoot::runtimeDir());
            }),
            \App\Auth\RecoveryAccountInstaller::class => autowire(),
            \App\Web\Security\RemoteAccessNeedsPasswordHealthCheck::class => autowire(),
            \App\Web\Security\RelayedVisitors::class                      => autowire(),
            \App\Web\Security\RelayedVisitorsHealthCheck::class           => autowire(),
            \App\Web\Security\UntrustedProxyHealthCheck::class   => autowire(),
            \App\Web\Security\PlainHttpVisitorsHealthCheck::class => autowire(),
            \App\Web\Security\PlainHttpVisitor::class             => autowire(),
            \App\Core\Net\ServerNetworks::class                  => autowire(),
            \App\Web\Controllers\AuthController::class           => autowire(),
            \App\Web\Controllers\ClaimController::class          => autowire(),
            \App\Web\Controllers\SetupController::class          => autowire(),
            \App\Web\Controllers\SetupLibrariesController::class => autowire(),
            \App\Web\Setup\SetupChecklist::class                 => autowire(),
            \App\Web\Setup\SetupSavedSteps::class                => autowire(),
            \App\Web\Setup\ConnectionStartingPermissions::class  => autowire(),
            \App\Web\Setup\NewInstallLanding::class              => autowire(),
            \App\Web\Controllers\SetupConnectionsController::class => autowire(),
            \App\Web\Setup\SetupConnections::class               => autowire(),
            \App\Web\Controllers\SetupFirstScanController::class => autowire(),
            \App\Web\Setup\FirstScanEstimator::class             => autowire(),
            \App\Web\Setup\FirstScanRuns::class                  => autowire(),
            \App\Web\Setup\SetupSecurityStep::class              => autowire(),
            \App\Web\Setup\SetupSafetyStep::class                => autowire(),
            \App\Web\Security\ClaimGate::class                   => autowire(),
            \App\Config\Deployment\ClaimCodeFile::class          => factory([\App\Config\Deployment\ClaimCodeFile::class, 'atDataRoot']),
            \App\Config\Deployment\ClaimCodeSwitch::class        => factory([\App\Config\Deployment\ClaimCodeSwitch::class, 'forConfig']),
            \App\Config\Deployment\PortChangeNotice::class       => factory([\App\Config\Deployment\PortChangeNotice::class, 'atDataRoot']),
            \App\Web\Setup\SetupWebhookPortMove::class           => autowire(),
            \App\Web\Setup\WebhookPortMoveLock::class            => factory([\App\Web\Setup\WebhookPortMoveLock::class, 'atDataRoot']),
            \App\Web\Setup\SetupWebhookJobs::class               => factory([\App\Web\Setup\SetupWebhookJobs::class, 'atDataRoot']),
            \App\Web\Setup\SetupWebhookJobLauncher::class        => autowire(),
            \App\Web\Setup\SetupWebhookJobRunner::class          => autowire(),
            \App\Web\Setup\SetupWebhookPortHealthCheck::class    => autowire(),
            \App\Web\Setup\UnconfirmedWebhookSaves::class        => factory([\App\Web\Setup\UnconfirmedWebhookSaves::class, 'atDataRoot']),
            \App\Web\Controllers\SecurityController::class       => autowire(),
            \App\Web\Controllers\PowerController::class          => autowire(),
            \App\Web\Controllers\DesktopOpenController::class    => autowire(),
            \App\Web\Controllers\TrayActivityController::class   => autowire(),
            \App\Web\Security\MigrationGateVisitor::class        => autowire(),
            FileActionsController::class                      => autowire(),
            FileServeController::class                        => autowire(),
            FileStreamController::class                       => autowire(),
            FileSubtitleController::class                     => autowire(),
            \App\Web\Controllers\FileCompareController::class => autowire(),
            \App\Web\Controllers\ReceivedSubtitleController::class => autowire(),
            \App\MediaProcessing\Subtitles\Received\ReceivedSubtitleStaging::class => autowire(),
            \App\MediaProcessing\Subtitles\Received\ReceivedSubtitleAnalysis::class => autowire(),
            FileMediaInfoController::class                    => autowire(),
            FileDialogController::class                       => autowire(),
            SelectionTrashController::class                   => autowire(),
            PathActionController::class                       => autowire()->constructorParameter('planDraft', get(\App\Tasks\Jobs\PlanEntryDraft::class)),
            PathListController::class => autowire(),
            FolderPickerController::class                     => autowire(),
        ];
    }
}

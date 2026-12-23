<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Auth\RecoveryAccountInstaller;
use App\Config\AppDataRoot;
use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Core\AppVersion;
use App\Core\Diagnostics\AppMemoryProbe;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Files\WritePolicy;
use App\Core\Health\SystemHealthService;
use App\Core\Lifecycle\InstallShape;
use App\Core\Lifecycle\LaunchLatch;
use App\Core\Logging\ErrorVisibility;
use App\Core\Logging\LogCategory;
use App\Core\Logging\Logger;
use App\Core\Models\Result;
use App\Core\Notices\NoticeRepository;
use App\Core\Process\DesktopOpener;
use App\Core\Process\ProcessSwitch;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\MediaTable\Presets\UiPresetRepository;
use App\Realtime\Mercure\MercureSettings;
use App\Tasks\Execution\TaskCatalogTable;
use App\Tasks\Execution\TaskPresetBuiltInSync;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Naming\GeneratedNameSync;
use App\Tasks\System\FetchOtherOrdersOwed;
use App\Tasks\System\FindTrashFoldersLauncher;
use App\Updates\UpdateService;
use App\Web\Config\PresetMenuDescriptions;
use App\Web\Config\VideoTranscodePrompt;
use App\Web\Help\HelpPages;
use App\Web\Http\Request;
use App\Web\Presenters\HelpTipCallout;
use App\Web\Presenters\MediaRowPresenterFactory;
use App\Web\Presenters\PathDisplay;
use App\Web\Presenters\TaskKeyRoles;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\CsrfService;
use App\Web\Security\LoopbackRelay;
use App\Web\Security\PlainHttpVisitor;
use App\Web\Security\SessionAuthenticator;
use App\Web\Services\KeyboardShortcuts\KeyboardShortcutBindings;
use App\Web\Services\TrackEditor\TrackTemplateCopyFollow;
use App\Web\Templating\ViewRenderer;

class WebRuntimeBootstrapper
{
    /** Where the last booted version is kept, so a change becomes an AppUpdated event. */
    private const string LAST_SEEN_VERSION_KEY = 'app.last_seen_version';

    /** The launch latch key of the "Tabularr started" row, which one worker of a launch claims. */
    private const string STARTED_LATCH_KEY = 'app-started';

    /** The launch latch key of the launch work, which one boot of a launch runs for every worker of it. */
    private const string LAUNCH_WORK_LATCH_KEY = 'launch-work';

    public function __construct(
        private readonly ResultHandler                 $resultHandler,
        private readonly Logger                        $logger,
        private readonly CsrfService                   $csrfService,
        private readonly UiPresetRepository            $uiPresetRepository,
        private readonly ViewRenderer                  $viewRenderer,
        private readonly TaskJobLifecycleRepository    $taskJobLifecycleRepository,
        private readonly ThemeDiscovery                $themeDiscovery,
        private readonly MercureSettings               $mercureSettings,
        private readonly DateFormatterFactory          $dateFormatterFactory,
        private readonly TitlePathResolver             $titlePathResolver,
        private readonly MediaRowPresenterFactory      $mediaRowPresenterFactory,
        private readonly ByteFormatter                 $byteFormatter,
        private readonly AppMemoryProbe                $appMemoryProbe,
        private readonly AuthPolicyFactory             $authPolicyFactory,
        private readonly SessionAuthenticator          $sessionAuthenticator,
        private readonly PathDisplay                   $pathDisplay,
        private readonly SystemHealthService           $systemHealth,
        private readonly UpdateService                 $updates,
        private readonly EventRecorder                 $eventRecorder,
        private readonly AppSettingsRepository         $appSettingsRepository,
        private readonly UnreachableRootGuard          $unreachableRootGuard,
        private readonly WritePolicy                   $writePolicy,
        private readonly NoticeRepository              $notices,
        private readonly TaskCatalogTable              $taskCatalogTable,
        private readonly TaskKeyRoles                  $taskKeyRoles,
        private readonly TaskPresetBuiltInSync         $builtInPresets,
        private readonly GeneratedNameSync             $generatedNames,
        private readonly KeyboardShortcutBindings      $keyboardShortcutBindings,
        private readonly HelpPages                     $helpPages,
        private readonly TopbarCounts                  $topbarCounts,
        private readonly FindTrashFoldersLauncher          $findTrashFolders,
        private readonly FetchOtherOrdersOwed              $fetchOtherOrders,
        private readonly RecoveryAccountInstaller      $recoveryAccount,
        private readonly LoopbackRelay                 $loopbackRelay,
        private readonly StarterPresetSeeder           $starterPresets,
        private readonly TemplateCopyFollow            $templateCopyFollow,
        private readonly TrackTemplateCopyFollow       $trackTemplateCopies,
        private readonly StarterRuleCopyFollow         $starterRuleCopies,
        private readonly DesktopOpener                 $desktopOpener,
        /** One "Tabularr started" row and one run of the launch work for each launch, which the container builds over the data root's runtime folder. */
        private readonly ?LaunchLatch                  $launches = null,
    ) {}

    /**
     * One-time worker boot work. In FrankenPHP worker mode this runs on the very
     * first request a worker handles and never again (WebKernel's `$booted` guard).
     * Anything that must reflect a mid-worker settings change belongs in
     * {@see beginRequest()}, which runs on every request.
     */
    public function bootstrap(): void
    {
        $this->logger->debug('bootstrap', LogCategory::forClass(self::class));

        // Keep env state in sync after DB-backed settings are applied to Config so that
        // spawned task-worker subprocesses inherit the resolved Mercure connection.
        $this->mercureSettings->propagateToEnvironment();

        // The account chosen with Start New Database lands before the first sign-in check,
        // which runs after this boot in the same request.
        $this->recoveryAccount->install()->log($this->resultHandler, __METHOD__);

        // The launch work brings the database in line with this version, which one boot of a launch
        // does for all of them. A worker that Release Idle Memory restarts, or a thread FrankenPHP
        // adds, boots again inside the same launch, and repeating the work there wrote to the
        // database while the other workers served pages. A start of the service, an update, and a
        // restore each begin a new launch, which does the work again. A worker that boots while
        // another runs it waits for it to end.
        $launches = $this->launches ?? new LaunchLatch(AppDataRoot::runtimeDir() . '/' . AppDataRoot::LAUNCH_LATCHES_FOLDER);
        $launches->once(self::LAUNCH_WORK_LATCH_KEY, fn(): bool => $this->runLaunchWork());

        // Orphaned-job reconciliation belongs in beginRequest(), where it throttles
        // itself, rather than here. It self-heals workers that die without marking their
        // job finished, and a boot is the one moment at which nothing can have died yet, so
        // running it here heals only what the previous process left behind and a job
        // orphaned a second after boot sits active forever.

        // The `maintenance` schedule owns task-history pruning, under Settings and then
        // Schedules, so it does not ride on a web request here.

        $this->recordStartupEvents();
    }

    /**
     * The database work of a launch, and whether every part of it finished, so a part that failed
     * runs again at the next boot of the same launch.
     */
    private function runLaunchWork(): bool
    {
        // Seed the system presets. The seed is idempotent and safe against a worker-boot
        // race. See UiPresetRepository::seedSystemPresetsIfMissing().
        //
        // Only rename ships built-in rows. The built-in of every other type is the `__none__`
        // sentinel. See UiPresetDefaults.
        $this->uiPresetRepository->seedSystemPresetsIfMissing('rename');

        $results = [
            // A new install starts with a few templates saved as the user's own presets, once.
            $this->starterPresets->seedIfPending()->log($this->resultHandler, __METHOD__),
            // A copy of a template that nobody changed follows its template when this version ships another form of it.
            $this->templateCopyFollow->follow()->log($this->resultHandler, __METHOD__),
            // So does a saved copy of a track template, an Edit Tracks preset, and of a starter Auto Tagging rule.
            $this->trackTemplateCopies->follow()->log($this->resultHandler, __METHOD__),
            $this->starterRuleCopies->follow()->log($this->resultHandler, __METHOD__),
            // runtime.tasks follows the registry, so a query over jobs can read task labels.
            $this->taskCatalogTable->sync()->log($this->resultHandler, __METHOD__),
            // The built-in task presets follow the tasks that declare them, and every name Tabularr
            // made from a task's label follows the label.
            $this->builtInPresets->sync()->log($this->resultHandler, __METHOD__),
            $this->generatedNames->sync()->log($this->resultHandler, __METHOD__),
        ];

        return array_all($results, static fn(Result $result): bool => $result->isSuccess());
    }

    /**
     * "The application started", and "it started as a different version than last time".
     *
     * Worker mode boots each worker separately, and a worker boots again when the idle memory
     * release restarts it, inside the same launch. So the first worker of a launch records the
     * start, through {@see LaunchLatch}, and a worker that boots later in the launch records
     * nothing, because Tabularr did not start then. A run with no launch id, such as `php -S`,
     * records each boot, and {@see EventType::AppStarted} coalesces those into one row. The
     * version comparison is not part of that, because the stored value moves on the first
     * worker and the later ones see no change and say nothing.
     */
    private function recordStartupEvents(): void
    {

        $version = AppVersion::full();
        $launches = $this->launches ?? new LaunchLatch(AppDataRoot::runtimeDir() . '/' . AppDataRoot::LAUNCH_LATCHES_FOLDER);
        if ($launches->claim(self::STARTED_LATCH_KEY)) {
            $this->eventRecorder->record(
                EventType::AppStarted,
                $version === '' ? 'Tabularr started.' : sprintf('Tabularr started (version %s).', $version),
            );
        }

        if ($version === '') {
            return;
        }

        $stored = $this->appSettingsRepository->getByKey(self::LAST_SEEN_VERSION_KEY)
            ->log($this->resultHandler, __METHOD__);
        if ($stored->isFailure()) {
            return;
        }
        $lastSeen = Cast::toString($stored->getValue()['value'] ?? '');
        if ($lastSeen === $version) {
            return;
        }

        // Claiming the transition uses up its launch below, so a preview on a shared data root
        // leaves both for the next server that runs jobs.
        if ($lastSeen !== '' && ProcessSwitch::Jobs->isOff()) {
            return;
        }

        // The read above is only the candidate value. Several workers can read it
        // together, and this compare-and-set is the authority that lets one of them claim
        // the transition before recording it.
        $claimed = $this->appSettingsRepository->compareAndSetString(
            self::LAST_SEEN_VERSION_KEY,
            $lastSeen,
            $version,
        )->log($this->resultHandler, __METHOD__);
        if ($claimed->isFailure() || !$claimed->getValue()) {
            return;
        }

        // Empty means this install has never recorded a version, which is a first boot
        // rather than an update. The winning worker records only a real transition.
        if ($lastSeen !== '') {
            $this->eventRecorder->record(EventType::AppUpdated, sprintf('Updated to version %s.', $version));
            // A trash copy with no recorded volume is never read as gone, so the copies an
            // older version trashed get their volume now rather than at the next Clean Up Tabularr Data.
            $this->findTrashFolders->launchIfOwed()->log($this->resultHandler, __METHOD__);
            // A version whose scans fetched only the aired order of most series leaves the rest for one run of Fetch Other Orders.
            $this->fetchOtherOrders->markAfterUpdate($lastSeen)->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Per-request setup. It runs on every web request, so anything derived from a
     * database-backed setting reflects a Settings save made in this or any other worker.
     * WebKernel re-hydrates Config from VersionedCache before calling this.
     *
     * This is where the theme and dateFormatter template globals and the logger's minimum
     * level are applied again. Every worker, the one that handled the save included, picks
     * up the change on its next request rather than staying pinned to the boot-time
     * snapshot.
     */
    public function beginRequest(Config $config, string $cspNonce = '', ?Request $request = null): void
    {
        // This request's CSP nonce, for the inline <script> and <style> blocks the layout
        // and the partials carry. It is passed in from WebKernel::handle(), which is the
        // one frame that outlives both this render and the header the policy rides on, and
        // it is never latched on this long-lived object: under worker mode that would hand
        // one visitor's nonce to everybody after them, and a nonce an attacker can predict
        // from a page they were served is not a nonce.
        $this->viewRenderer->setGlobal('cspNonce', $cspNonce);

        // The keys of the tasks a page names by role, for the layout's `#task-keys` map and
        // the partials whose element carries its own task's key.
        $this->viewRenderer->setGlobal('taskKeyRoles', $this->taskKeyRoles);

        // The keyboard shortcut bindings, which the layout reads once per full page.
        $this->viewRenderer->setGlobal('keyboardShortcutBindings', $this->keyboardShortcutBindings);

        // Never emit logger lines into HTML responses for web requests.
        $this->logger->setDirectOutputEnabled(false);

        // config.json-owned keys: read straight off Config, which ConfigSettingsHydrator
        // has just refreshed from the file (CONFIG_GLOBAL). A log-level save propagates
        // through that namespace, not through app_settings.
        $this->logger->setPersistedThresholdByName($config->getMinimumLogLevel());
        $this->logger->setCaptureThresholdByName($config->getTaskLogLevel());

        // Refresh the CSRF session token (reads $_SESSION, different every request).
        $this->csrfService->ensureSessionToken();

        // Reap jobs whose worker is gone. This runs on every request, throttled inside
        // the repository to ORPHANED_JOB_RECONCILE_INTERVAL_SECONDS, rather than at worker
        // boot, where it can only clean up after a previous process. A worker that dies
        // before it can write a status leaves its job active with a dead PID, and nothing
        // else in the app touches that row. Without this, an install whose workers cannot
        // start shows `starting` on the dashboard indefinitely, with no error anywhere.
        $this->taskJobLifecycleRepository->reconcileOrphanedActiveJobs()
            ->log($this->resultHandler, __METHOD__);

        // (Re)inject theme and dateFormatter as template globals from fresh Config.
        $theme = $config->settingString('general.theme');
        if (!$this->themeDiscovery->isValidTheme($theme)) {
            $theme = 'dark';
        }
        $this->viewRenderer->setGlobal('theme', $theme);

        // Built from this request's header and replaced on the next one, so one browser's
        // language never reaches the browser after it. The language is not kept on this object.
        $this->viewRenderer->setGlobal('dateFormatter', $this->dateFormatterFactory->forBrowser((string) $request?->getHeader('Accept-Language', '')));

        // Authoritative title-scope check for folder rows (Edit Tracks eligibility).
        $this->viewRenderer->setGlobal('titlePathResolver', $this->titlePathResolver);

        // This is the media-row cell renderer factory, and the row partials build a
        // per-render presenter from it.
        $this->viewRenderer->setGlobal('mediaRowPresenterFactory', $this->mediaRowPresenterFactory);

        // This is the single byte-size authority, for the partials that render a file or
        // library size.
        $this->viewRenderer->setGlobal('byteFormatter', $this->byteFormatter);

        // App-wide memory reading for the topbar widget. It is injected as the probe
        // rather than a pre-computed number, because the layout renders once per request
        // while the widget is also refreshed out of band, and the probe's own TTL decides
        // when the process table is re-read.
        $this->viewRenderer->setGlobal('appMemoryProbe', $this->appMemoryProbe);

        // The topbar health badge. It is injected as the service rather than a resolved
        // list for the same reason as the memory probe above, because the layout renders
        // once per request and asking the service then is what keeps the badge live. The
        // expensive part, probing every tool across PATH, is cached inside ToolAvailability
        // under the namespace a tool-path save bumps. The boot-error check is a file stat
        // that is not cached, because any process can append to that log at any time.
        $this->viewRenderer->setGlobal('systemHealth', $this->systemHealth);

        // The top bar's two counts. It is injected as the service for the same reason, and a
        // response that renders no layout reads neither.
        $this->viewRenderer->setGlobal('topbarCounts', $this->topbarCounts);

        // Authentication state for the topbar's sign-out control. It is read per request
        // from Config and the session, both request-scoped at call time, and never cached
        // on this long-lived object, which is the rule the other globals here follow.
        // isAuthenticated() is the cheap session-only check, because the authoritative
        // validation already ran in AuthGuard before the router and re-reading the user row
        // here is a second database hit for a tooltip.
        $authPolicy = $this->authPolicyFactory->current();
        $this->viewRenderer->setGlobal('authState', [
            'enabled'  => $authPolicy->isEnabled() && $this->sessionAuthenticator->isAuthenticated(),
            'username' => '',
        ]);

        // Whether the browser reading this page is on the machine the app itself runs on, and
        // that machine can show a file the app opens. A Linux server outside a desktop session
        // cannot, so its pages offer nothing DesktopOpener would only refuse, and a Default
        // Apps rule falls back to its browser choice.
        //
        // It decides what is offered and never what is done. The layout turns it into an
        // `is-local-client` class on <html>, which reveals the three desktop items in the
        // row context menu, play in your own player, Open with, and show in the file
        // manager, to a plain browser tab the way `is-desktop-shell` reveals them inside
        // TabularrShell.exe. LoopbackRelay::isOnThisComputer() says where the browser is, and
        // with no request to read the answer is no. `DesktopOpenController` asks again on every
        // request, because a hidden menu item is a decoration and not a control.
        //
        // It is resolved per request from the policy the auth state above used, and never
        // latched on this long-lived object. Under worker mode one visitor's answer is
        // otherwise handed to everybody who comes after them, which for this flag means
        // offering a LAN browser a menu that starts programs on the server.
        $client = $this->authPolicyFactory->clientAddress($authPolicy);
        $this->viewRenderer->setGlobal(
            'localClient',
            $request !== null
                && $this->loopbackRelay->isOnThisComputer($request, $client)
                && $this->desktopOpener->canShow(),
        );

        // Whether this page reached a visitor from outside the local network unencrypted.
        // The topbar says so on every page, resolved per request for the reason above.
        $this->viewRenderer->setGlobal(
            'servedInClear',
            PlainHttpVisitor::servesInClearUnder($authPolicy, $client, $config->getSecurityAllowedNetworks()),
        );

        // Client-mount map, from the same freshly-hydrated Config. The layout publishes it
        // to JS so the row context menu can offer "copy the path as your client sees it"
        // and hide those actions when no mapping is configured. It is rebuilt every request
        // like the other globals and never memoized on this long-lived object.
        $this->viewRenderer->setGlobal('clientMounts', $config->getMountMap()->all());
        $this->viewRenderer->setGlobal('clientFilesystem', $config->getMountMap()->clientFilesystem()->value);

        // Whether this install shows its developer-facing surfaces, which are the
        // sidebar's Developer entry and the runtime internals in the memory panel. It is
        // resolved per request from the freshly-hydrated Config rather than latched on this
        // long-lived object, because under worker mode an instance property pins whatever
        // config.json said when the worker booted.
        //
        // The call is fileSettingBool() rather than settingBool(), because
        // `development_mode` is store=file and the app_settings reader hands back the
        // registry default of off forever.
        $developmentMode = $config->fileSettingBool('development_mode');
        $this->viewRenderer->setGlobal('developmentMode', $developmentMode);

        // The topics a shipped help page claims, which decide where a help button and a Learn
        // More link draw. The index is kept for the life of the process, so a request costs one
        // stat of it and a read of every page's claims, about 26 µs for 27 pages.
        $helpTopics = $this->helpPages->topics();
        $this->viewRenderer->setGlobal('helpTopics', $helpTopics);

        // The help tips this request renders. A new presenter per request holds the
        // dismissals it reads, so a worker never shows a tip the user dismissed or hides one
        // Show Again brought back. It reads them on its first render and not before.
        $this->viewRenderer->setGlobal('helpTipCallout', HelpTipCallout::fromNotices($this->notices, $this->resultHandler, $helpTopics));

        // Whether the app may change the user's files at all, and the authority that
        // answers the same question for one path.
        //
        // The flag draws the topbar indicator and rides on <body> for the modules that
        // disable a control. The authority is what the media row asks, because a library
        // can be read only on an install that is not. Both are resolved per request from
        // the freshly hydrated Config, like the globals above, since a worker serves many
        // requests and the setting changes between them.
        $this->viewRenderer->setGlobal('libraryReadOnly', $this->writePolicy->isReadOnly());
        $this->viewRenderer->setGlobal('writePolicy', $this->writePolicy);

        // How this installation is supervised, for the few places whose wording is true in
        // one mode only. The power menu says "Quit" rather than "Shut down" in App mode,
        // and the Schedules settings page has to admit that nothing fires while the app is
        // closed. It is null on every non-Windows deployment and every development run, and
        // the views then say nothing extra.
        //
        // It is read per request from the process environment like everything else here. It
        // cannot change under a running worker, because the launcher exported it before PHP
        // started, but latching it on this long-lived object is the mistake the globals
        // above exist to avoid and reading an env var costs nothing.
        $this->viewRenderer->setGlobal('installShape', InstallShape::current());

        // The same flag decides whether PHP's own warnings may be written into the
        // response. It is applied here rather than once at boot for the reason above,
        // because worker mode pins the ini to whatever config.json said at start-up. Then
        // turning development mode on needs a service restart to have any effect, and
        // turning it off leaves a shipped install printing warnings at its users. That is
        // two ini_set() calls per request. See ErrorVisibility for why off loses nothing.
        ErrorVisibility::apply($developmentMode);

        // Whether the sidebar's version link wears a dot saying a newer release exists.
        //
        // The dot sits where someone wondering what version they run already looks. It is
        // not the only mention of an update, because a dot tells nobody what it means, so
        // the top bar's health badge also carries a dismissable reminder, which
        // UpdateAvailableHealthCheck gives from the same status.
        //
        // It reads persisted state only. {@see \App\Updates\UpdateService::status()} never
        // touches the network, so putting it in the layout costs one indexed row read and
        // cannot turn a page render into an outbound HTTP call. It is resolved per request
        // like every other global here, because a memoised "an update is available" on this
        // long-lived object outlives the update itself under worker mode.
        $this->viewRenderer->setGlobal('updateAvailable', $this->updates->status()->isAvailable());

        // The path-display authority, which the Media Table settings page calls "Show
        // paths as", for the views that print a path as text or in a tooltip. It is
        // injected as the service rather than a resolved mode, because it reads
        // `ui.path_display` off the same freshly-hydrated Config at call time, so a save
        // takes effect on the next request in every worker. The layout also publishes the
        // mode to JS for the client-built surfaces, through the `data-path-display`
        // attribute there.
        $this->viewRenderer->setGlobal('pathDisplay', $this->pathDisplay);

        // The bound on filesystem probes, for the views that mark a row as present or
        // missing. A folder page renders one row per directory, so an unreachable share
        // would otherwise cost one network timeout per row. Its `directoryExists()`
        // returns null when the root is not worth probing, and the view shows the row as
        // present, which is the same answer `ui.check_file` off gives.
        $this->viewRenderer->setGlobal('storageProbe', $this->unreachableRootGuard);

        // Whether the folder rows check their directory on disk at all, from the same
        // `ui.check_file` setting the file rows read. It is published as a resolved
        // boolean because the settings-page guard scans view source for a setting key and
        // reads one there as a control that renders it.
        $this->viewRenderer->setGlobal('storageProbeEnabled', $config->settingBool('ui.check_file'));

        // Whether the help panel stays open on a click outside it, which the pin in its header
        // saves. The panel's frame carries it, because every page the panel loads draws a new
        // header, and it is a resolved boolean for the same reason as the one above.
        $this->viewRenderer->setGlobal('helpPanelPinned', $config->settingBool('ui.help_panel_pinned'));

        // Whether a preset menu draws a preset's description under its name, which every page's
        // preset menus read in the browser. It is resolved here, so a stored value Tabularr does
        // not know reads as Automatic in one place.
        $this->viewRenderer->setGlobal('presetMenuDescriptions', PresetMenuDescriptions::fromSetting(
            $config->settingString(PresetMenuDescriptions::SETTING),
        )->value);

        // The two preview-player preferences the client cannot work out for itself:
        // whether it may ask the server for a video conversion, and what volume to open at.
        // They are published as resolved values rather than raw setting strings, so the
        // rule that an unrecognized value means ask, and the percent-to-gain conversion,
        // each keep one owner on this side of the wire. They get the same per-request
        // treatment as every global here, so a save takes effect on the next request in
        // every worker.
        $this->viewRenderer->setGlobal('playerPreferences', [
            'videoTranscode' => VideoTranscodePrompt::fromSetting(
                $config->settingString('ui.player_video_transcode'),
            )->value,
            'defaultVolume'  => max(0, min(100, $config->settingInt('ui.player_default_volume'))) / 100,
            // Passed through as the stored strings: the client hands the resolution
            // straight back as `?vcodec=…` (HlsVideoMode::h264For owns the mapping, on
            // the receiving side where the encode is), and the bitmap mode is just the
            // starting value of a control the browser then remembers for itself.
            'transcodeResolution' => $config->settingString('ui.player_transcode_resolution'),
            'bitmapSubtitleMode'  => $config->settingString('ui.player_bitmap_subtitle_mode'),
        ]);

        // Settings -> Media Table -> Pinned Columns, offered in the table's options menu too.
        //
        // A template global rather than a controller variable because the page and every
        // table fragment fetched under it mark the pinned header cells. It is resolved from
        // the freshly hydrated Config on every request, like the globals above, so a save
        // takes effect on the next request in every worker.
        $this->viewRenderer->setGlobal('tablePinnedColumns', $config->settingBool('ui.table_pinned_columns'));

        // Settings -> General -> Appearance -> "Slim scrollbars". The layout stamps it on
        // <html> as `data-thin-scrollbars`, because `scrollbar-width` is set on `*` and the
        // root element has to be able to opt out of its own rule.
        //
        // A global rather than a controller variable because every page in the app scrolls
        // something, and a scrollbar that changed width between /media and /settings would
        // read as a bug. Resolved per request from the freshly hydrated Config, never
        // latched here.
        $this->viewRenderer->setGlobal('thinScrollbars', $config->settingBool('ui.thin_scrollbars'));

        // Settings -> General -> Appearance -> "Illustrations". The layout hands JavaScript
        // empty pools when it is off, and the task monitor's empty state draws no robot.
        $this->viewRenderer->setGlobal('showIllustrations', $config->settingBool('ui.illustrations'));

        // Settings -> General -> Appearance -> "Tag chips". The layout stamps it on <html>
        // as `data-tag-style`, and tag-chip.css paints every chip from it, so a chip rendered
        // by the server and one built in the browser read the same answer.
        $this->viewRenderer->setGlobal(
            'titleTagStyle',
            $config->settingString('ui.title_tag_style') === 'colorful' ? 'colorful' : 'simple',
        );

        // Last-used top-search type filter. The search box is in the layout, so every page
        // needs the stored value at render time and not only /media. It gets the same
        // per-request treatment as the player preferences above.
        $this->viewRenderer->setGlobal(
            'topSearchTypesStored',
            $config->settingString('ui.top_search_types'),
        );
        // Whether a top search jumps to every library first, and whether a jump and opening a
        // title keep the filter preset. Every page needs them, because a search from another
        // page names the jump in the URL it opens.
        $this->viewRenderer->setGlobal(
            'topSearchAllLibraries',
            $config->settingBool('ui.top_search_all_libraries'),
        );
        $this->viewRenderer->setGlobal(
            'jumpKeepsFilterPreset',
            $config->settingBool('ui.jump_keeps_filter_preset'),
        );
        $this->viewRenderer->setGlobal(
            'titleKeepsFilterPreset',
            $config->settingBool('ui.title_keeps_filter_preset'),
        );
    }
}

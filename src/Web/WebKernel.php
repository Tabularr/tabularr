<?php

declare(strict_types=1);

namespace App\Web;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\ConfigSchemaGate;
use App\Config\Loading\ConfigSettingsHydrator;
use App\Config\Loading\DatabaseDirectoryPreflight;
use App\Core\AppVersion;
use App\Core\Cache\VersionedCache;
use App\Core\Database\DatabaseUnavailable;
use App\Core\Database\ReplaceableDatabase;
use App\Core\Diagnostics\AppMemoryProbe;
use App\Core\Diagnostics\FrankenPhpRuntime;
use App\Core\Diagnostics\FreedHeap;
use App\Core\Files\ServerMemoizedWriteProbe;
use App\Core\Files\WriteProbeStatus;
use App\Core\Http\InputNulByteRefusals;
use App\Core\Lifecycle\ContainerData;
use App\Core\Lifecycle\LaunchLatch;
use App\Core\Logging\LogCategory;
use App\Core\Logging\RequestLogContext;
use App\Core\Net\IpRange;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\TitleNormalizer;
use App\Kernel\Bootstrap;
use App\Realtime\Mercure\Events\MemSummaryEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Api\HeldCalls\HeldCallClasses;
use App\Web\Api\V1\Http\ErrorCode;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\V1Responder;
use App\Web\Controllers\ApiTokenController;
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
use App\Web\Controllers\PathActionController;
use App\Web\Controllers\PathListController;
use App\Web\Controllers\PathNavController;
use App\Web\Controllers\ReceivedSubtitleController;
use App\Web\Controllers\ReleaseInfoController;
use App\Web\Controllers\SelectionTrashController;
use App\Web\Controllers\SettingsBackupController;
use App\Web\Controllers\SettingsController;
use App\Web\Controllers\TaskPartialsController;
use App\Web\Controllers\TasksController;
use App\Web\Controllers\TitleActionController;
use App\Web\Controllers\TitleTagController;
use App\Web\Controllers\UploadController;
use App\Web\Controllers\VersionTagSettingsController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Http\SessionStartFailure;
use App\Web\Presenters\StatusCallout;
use App\Web\Presenters\ViewEscape;
use App\Web\Routing\Router;
use App\Web\Routing\RouteTable;
use App\Web\Runtime\RequestTimingPolicy;
use App\Web\Runtime\SaveDuringCompactionGate;
use App\Web\Runtime\SlowRequestNames;
use App\Web\Security\ApiCors;
use App\Web\Security\ClientAddress;
use App\Web\Security\DesktopShellIpc;
use App\Web\Security\ForwardedProto;
use App\Web\Security\LoopbackRelay;
use App\Web\Security\ResponseHeaderPolicy;
use App\Web\Services\DatabaseRecoveryGate;
use App\Web\Services\HealthResponse;
use App\Web\Services\RestoreOfferGate;
use App\Web\Services\WebRuntimeBootstrapper;
use App\Web\Templating\ViewRenderer;
use DI\Container;

class WebKernel
{
    private readonly Bootstrap $bootstrap;
    /** @var bool Tracks whether the one-time web bootstrap has run (worker-mode safe). */
    private bool $booted = false;
    /** @var int Counts handled requests, which triggers periodic GC in worker mode. */
    private int $requestCount = 0;

    /**
     * Whether this request's session was minted for it, because it arrived without a cookie
     * naming a live one. Such a session nobody signs in to is deleted before the request ends.
     */
    private bool $sessionIsNew = false;
    private const int GC_EVERY_N_REQUESTS = 50;
    /**
     * Whether the database file name check passed. A pass holds for the life of the process,
     * because the open that follows leaves a file under the current name.
     */
    private bool $databaseFileNameChecked = false;

    /**
     * Whether each session save path keeps the files this process creates as its own, kept
     * once a write answers it. See {@see keepsOwnSessionFiles()}.
     *
     * @var array<string, bool>
     */
    private static array $sessionPathOwnership = [];
    /** When this kernel was built, which in worker mode is when the worker started. */
    private readonly float $startedAt;

    /**
     * When this worker began its previous request, on the monotonic clock in seconds, or null
     * before its first, so a slow request's detail line says how long the worker sat idle.
     */
    private ?float $previousRequestAt = null;

    /**
     * The seconds this worker sat idle before the request it serves, or null for its first, which
     * the "Slow request detail" line names. It is set again at the start of every request.
     */
    private ?float $idleBefore = null;

    /**
     * The Unix time in seconds at which this worker took the request it serves, which the
     * "Slow request detail" line compares with the arrival time Caddy stamped on the request, see
     * {@see RequestTimingPolicy::waitedMs()}. It is set again at the start of every request.
     */
    private float $takenAt = 0.0;

    /**
     * The cached Router instance. It is populated once on the first handled request and
     * reused for every later request in FrankenPHP worker mode.
     *
     * Routes are registered once: the route closures and controller objects
     * they capture are created a single time and live for the entire worker
     * lifetime instead of being re-created (and immediately discarded) on every
     * request.  This is safe because:
     *   - Router::dispatch() is read-only with respect to $routes/$dynamicRoutes.
     *   - CsrfService reads $_SESSION at call time, not at construction time, so
     *     a long-lived CsrfService is fully correct.
     *   - All controllers are stateless services; holding them for the worker
     *     lifetime is equivalent to making them singletons.
     */
    private ?Router $cachedRouter = null;

    /** The startup banner's background line when the migration gate refused the database. */
    private const string HELD_AT_MIGRATION_GATE_SUMMARY = 'Background runner not started, because the migration gate refused the database.';

    /** The startup banner's background line while a migration runner reshapes the database. */
    private const string HELD_FOR_MIGRATION_SUMMARY = 'Background runner starts when the database migration finishes.';

    /** The startup banner's background line when the database cannot be opened. */
    private const string HELD_FOR_UNAVAILABLE_DATABASE_SUMMARY = 'Background runner not started, because the database cannot be opened.';

    /** The startup banner's background line when a worktree's preview is held away from the shared database copy. */
    private const string HELD_FOR_SHARED_COPY_SUMMARY = 'Background runner not started, because this preview is held away from the shared database copy.';

    /** The startup banner's background line when the database has only its old file name. */
    private const string HELD_FOR_RENAMED_DATABASE_SUMMARY = 'Background runner not started, because the database file needs its new name.';

    public function __construct(?Bootstrap $bootstrap = null)
    {
        $this->bootstrap = $bootstrap ?? new Bootstrap();
        $this->startedAt = (hrtime(true) / 1_000_000_000);
        // The web tier never migrates inline. A pending migration is handed to a detached
        // bin/migrate.php, and this process goes on to serve the progress page. It cannot
        // do that while blocked inside the migration, and under FrankenPHP worker mode it
        // could not do it at all, because boot happens before the request loop is
        // entered.
        $this->bootstrap->deferMigrationsToRunner();
    }

    /**
     * The one door in, and the two doors out.
     *
     * Every response leaves through {@see ResponseHeaderPolicy}, which is what makes "every
     * response carries the browser defenses" a structural fact rather than a habit each
     * `return` below has to keep. There are two exits and not one because the first runs
     * before the container exists, and so before the trust policy that decides whether
     * `Strict-Transport-Security` may be sent is readable at all. Each mints the nonce its
     * own render is stamped with, because a policy naming a nonce no tag carries refuses
     * the page it is protecting.
     *
     * The session starts inside {@see dispatchRequest()}, past the network gate, so a
     * refused request carries no cookie that names the app.
     */
    public function handle(Request $request): Response
    {
        $this->noteRequestStart();
        $this->ensureWebArgv();

        $schemaRefusal = (new ConfigSchemaGate())->refusal();
        if ($schemaRefusal !== null) {
            return $this->configSchemaResponse($request, $schemaRefusal);
        }

        $renamedDatabase = $this->renamedDatabaseRefusal();
        if ($renamedDatabase !== null) {
            return $this->renamedDatabaseResponse($request, $renamedDatabase);
        }

        $config = $this->bootstrap->initialize([
            'silent'     => true,
            'formatting' => false,
            'write-log-file' => true,
            'log-reasoning' => false,
        ]);
        $container = $this->bootstrap->getContainer();

        /** @var array<string, mixed> $server */
        $server = $_SERVER;

        // A worktree's preview was held away from the shared database copy before anything opened
        // it, so the page that says why answers, and nothing past this line runs.
        $sharedCopy = $this->bootstrap->sharedCopyRefusal();
        if ($sharedCopy !== null) {
            return $this->sharedCopyResponse($request, $sharedCopy);
        }

        // The start stopped before opening a database, so nothing past this line may run. The
        // recovery page answers instead, under the same header policy as every other page.
        $unavailable = $this->bootstrap->databaseUnavailable();
        if ($unavailable !== null) {
            return $this->databaseUnavailableResponse($container, $config, $request, $unavailable, $server);
        }
        if ($this->bootstrap->newerDatabaseRefused()) {
            return $this->newerDatabaseResponse($container, $config, $request, $server);
        }

        // One nonce per request, minted here because this is the only frame that outlives
        // both the render and the header. It is threaded down as an argument rather than
        // held on this long-lived object, which under worker mode would hand one visitor's
        // nonce to everybody after them and turn the policy into a formality.
        $cspNonce = ResponseHeaderPolicy::mintNonce();

        // Every line the request writes names its id. The context outlives the request in
        // worker mode, so it closes in the `finally`, and a line written after this request
        // never carries its id.
        $requestLog = $this->resolve($container, RequestLogContext::class);
        $requestLog->open($request->requestId());
        try {
            $trustedProxies = IpRange::parseList($config->getSecurityTrustedProxies());

            return (new ResponseHeaderPolicy())->apply(
                ApiCors::apply($request, $this->dispatchGuarded($container, $config, $request, $cspNonce), $config->getSecurityApiAllowedOrigins()),
                ForwardedProto::isHttps($server, $trustedProxies),
                $cspNonce,
                DesktopShellIpc::connectSource(
                    (string) $request->getHeader('User-Agent', ''),
                    $this->resolve($container, LoopbackRelay::class)->isOnThisComputer($request, ClientAddress::fromGlobals($server, $trustedProxies)),
                ),
            );
        } finally {
            $this->logInputNulByteRefusals($container);
            $requestLog->close();
        }
    }

    /**
     * Logs the refusal of each text with a NUL byte that the request carried, under the request's
     * log id. {@see Request}, its body, and {@see RequestJson} leave such a text out where they take
     * it in and hold the refusal in {@see InputNulByteRefusals}, because none of them has a log.
     */
    private function logInputNulByteRefusals(Container $container): void
    {
        $refusals = InputNulByteRefusals::take();
        if ($refusals === []) {
            return;
        }
        $resultHandler = $this->resolve($container, \App\Core\Utils\ResultHandler::class);
        foreach ($refusals as $refusal) {
            $refusal->log($resultHandler, __METHOD__);
        }
    }

    /**
     * Sends a response, then runs the work it carries.
     *
     * PHP ends a request whose client left as soon as it writes to it, and the work would go with
     * it, so a response that carries any is sent through to its end.
     */
    public function send(Request $request, Response $response): void
    {
        if ($response->afterSendWork() === []) {
            $response->send();

            return;
        }
        $ignored = ignore_user_abort(true);
        try {
            $response->send();
            $this->runAfterSend($request, $response);
        } finally {
            // The setting outlives the request in worker mode.
            ignore_user_abort((bool) $ignored);
        }
    }

    /**
     * Runs the work a sent response carries, once the client has the whole answer.
     *
     * The session is closed and the client let go first, and the work then runs on this thread
     * under the request's log id, so a busy database or a silent server delays the thread and
     * never the answer or the browser's next request. A throw is logged as one in dispatch is,
     * and the events the work raised are flushed as the request's own are.
     */
    public function runAfterSend(Request $request, Response $response): void
    {
        $work = $response->afterSendWork();
        if ($work === []) {
            return;
        }
        $container = $this->bootstrap->getContainer();
        if (session_status() === PHP_SESSION_ACTIVE) {
            $this->closeSession($container);
        }
        self::releaseClient();
        $requestLog = $this->resolve($container, RequestLogContext::class);
        $requestLog->open($request->requestId());
        try {
            foreach ($work as $step) {
                try {
                    $step();
                } catch (\Throwable $throwable) {
                    $this->resolve($container, \App\Core\Logging\LoggerInterface::class)->error(sprintf(
                        'Unhandled exception after the response was sent: %s in %s:%d',
                        $throwable->getMessage(),
                        $throwable->getFile(),
                        $throwable->getLine(),
                    ), LogCategory::forClass(self::class));
                }
            }
            $this->flushEvents($container);
        } finally {
            $this->logInputNulByteRefusals($container);
            $requestLog->close();
        }
    }

    /**
     * Ends the response for the client while this thread goes on. FrankenPHP and FastCGI end it
     * themselves. The built-in server ends it when the script does, so its output is flushed and
     * the client reads the answer as whole by its Content-Length. A CLI run has no client.
     */
    private static function releaseClient(): void
    {
        foreach (['frankenphp_finish_request', 'fastcgi_finish_request'] as $finish) {
            if (function_exists($finish)) {
                \call_user_func($finish);

                return;
            }
        }
        if (PHP_SAPI === 'cli') {
            return;
        }
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        flush();
    }

    /**
     * Renders the recovery page for a database the start stopped before opening.
     *
     * The page names folders on this computer only to the visitors the update gate shows its
     * failure text to, which {@see \App\Web\Security\MigrationGateVisitor} decides without the
     * database, and a session file that cannot be read counts as no session.
     *
     * It mints its own nonce, because the page renders outside the dispatch frame that mints
     * one for every other response. Config is loaded by now, so the trust list decides
     * `Strict-Transport-Security` as it does on every dispatched page.
     *
     * @param array<string, mixed> $server
     */
    private function databaseUnavailableResponse(
        Container $container,
        Config $config,
        Request $request,
        DatabaseUnavailable $unavailable,
        array $server,
    ): Response {
        $gateNonce = ResponseHeaderPolicy::mintNonce();

        return (new ResponseHeaderPolicy())->apply(
            $this->resolve($container, DatabaseRecoveryGate::class)->response(
                $request,
                $unavailable,
                $gateNonce,
                fn(): bool => $this->resolve($container, \App\Web\Security\MigrationGateVisitor::class)
                    ->mayReadDetails($request, fn(): ?array => $this->gateVisitorSession($container, $request)),
            ),
            ForwardedProto::isHttps($server, IpRange::parseList($config->getSecurityTrustedProxies())),
            $gateNonce,
        );
    }

    /**
     * Answers while the start is held at a database a newer version wrote, which nothing opened.
     *
     * The migration gate answers its status, the health check and JSON, and a browser gets the
     * restore offer in place of the gate's page, which applies the network rule and the host-name
     * check itself. The network rule applies to the rest. Nothing on this path builds a service
     * that opens the database, as {@see \App\Web\Security\HostNameGuard} does through the events
     * it records, so the offer can move the file aside on Windows too.
     *
     * @param array<string, mixed> $server
     */
    private function newerDatabaseResponse(Container $container, Config $config, Request $request, array $server): Response
    {
        $cspNonce = ResponseHeaderPolicy::mintNonce();
        $response = RestoreOfferGate::answers($request)
            ? $this->resolve($container, RestoreOfferGate::class)->response($request, $cspNonce)
            : $this->refuseOutsideTheNetwork($container, $request)
                ?? $this->resolve($container, \App\Web\Services\MigrationGate::class)->blockingResponse($request, $cspNonce)
                ?? HealthResponse::build('too_new', true, null);

        return (new ResponseHeaderPolicy())->apply(
            $response,
            ForwardedProto::isHttps($server, IpRange::parseList($config->getSecurityTrustedProxies())),
            $cspNonce,
        );
    }

    /**
     * Renders the pre-container config schema refusal, which a browser gets as the restore offer.
     *
     * The offer needs the folders the newer config.json names, so it gets a container of its own
     * from {@see Bootstrap::restoreOfferContainer()}, which opens no database, and this process
     * keeps none. The gate applies the network rule and the host-name check first, as the
     * recovery page does.
     */
    private function configSchemaResponse(Request $request, string $message): Response
    {
        if (RestoreOfferGate::answers($request) && $request->getPath() !== '/api/health') {
            $container = $this->bootstrap->restoreOfferContainer([
                'silent'     => true,
                'formatting' => false,
                'write-log-file' => true,
                'log-reasoning' => false,
            ]);
            $cspNonce = ResponseHeaderPolicy::mintNonce();
            $response = $this->resolve($container, RestoreOfferGate::class)->response($request, $cspNonce);

            return (new ResponseHeaderPolicy())->apply($response, $this->isHttpsRequest(), $cspNonce);
        }

        return $this->preContainerRefusalResponse(
            $request,
            $message,
            'config_incompatible',
            'config_schema_incompatible',
            'Configuration version is newer',
            'pages/config-schema.php',
        );
    }

    /**
     * Answers while a worktree's preview is held away from the main checkout's database copy,
     * with the page that names both schemas and the way to try the code anyway. A monitor and a
     * script get a 503, as for the other refusals that wait for a person.
     */
    private function sharedCopyResponse(Request $request, string $message): Response
    {
        return $this->preContainerRefusalResponse(
            $request,
            $message,
            'shared_copy_held',
            'shared_database_copy_held',
            'This preview leaves the shared database copy alone',
            'pages/shared-copy-held.php',
        );
    }

    /**
     * The refusal for a database directory that holds the database under its old file name
     * alone, or null. A pass is remembered, so a worker asks once.
     */
    private function renamedDatabaseRefusal(): ?string
    {
        if ($this->databaseFileNameChecked) {
            return null;
        }

        $refusal = (new DatabaseDirectoryPreflight())->renamedDatabaseForConfigFile(AppDataRoot::configJsonPath());
        $this->databaseFileNameChecked = $refusal === null;

        return $refusal;
    }

    /**
     * Renders the pre-container refusal of a database under its old file name. It answers before
     * the network rule, so only a browser on this computer reads where the folder is.
     */
    private function renamedDatabaseResponse(Request $request, string $message): Response
    {
        /** @var array<string, mixed> $server */
        $server = $_SERVER;

        return $this->preContainerRefusalResponse(
            $request,
            LoopbackRelay::isOnThisComputerBeforeSettings($server) ? $message : DatabaseDirectoryPreflight::renamedDatabaseWithoutFolder(),
            'database_renamed',
            'database_file_renamed',
            'Database file needs its new name',
            'pages/database-renamed.php',
        );
    }

    /**
     * Renders a refusal that answers before the container exists.
     *
     * It mints its own nonce and applies the header policy itself, because it answers
     * before the frame that does both for every other response. Leaving it outside was the
     * one exit that carried none of the browser defenses, and a gate shell rendered with an
     * empty nonce is refused in whole the moment a policy does reach it. The trust list
     * that decides `Strict-Transport-Security` is not readable this early, so the proto is
     * read the way {@see sessionFailureResponse()}'s exit already reads it. The policy wraps
     * every shape the refusal answers in, the health check and JSON included.
     */
    private function preContainerRefusalResponse(
        Request $request,
        string $message,
        string $healthStatus,
        string $errorCode,
        string $pageTitle,
        string $template,
    ): Response {
        $cspNonce = ResponseHeaderPolicy::mintNonce();

        return (new ResponseHeaderPolicy())->apply(
            self::preContainerRefusalBody($request, $message, $healthStatus, $errorCode, $pageTitle, $template, $cspNonce),
            $this->isHttpsRequest(),
            $cspNonce,
        );
    }

    /** The pre-container refusal in the shape the client reads, before the header policy. */
    private static function preContainerRefusalBody(
        Request $request,
        string $message,
        string $healthStatus,
        string $errorCode,
        string $pageTitle,
        string $template,
        string $cspNonce,
    ): Response {
        // Both refusals wait for a person to fix a file, so a monitor sees a 503. The boot
        // probe has not run this early, so the answer carries no storage verdict.
        if ($request->getPath() === '/api/health') {
            return HealthResponse::build($healthStatus, true, null);
        }

        if ($request->wantsJson() || $request->isHtmx() || str_starts_with($request->getPath(), '/api/') || str_starts_with($request->getPath(), '/ui/')) {
            return Response::json([
                'ok'    => false,
                'error' => NameMark::plain($message),
                'code'  => $errorCode,
            ], 503)->withHeader('Cache-Control', 'no-store');
        }

        $renderer = new ViewRenderer(__DIR__ . '/Views');
        $content = $renderer->render($template, [
            'message'  => $message,
            'cspNonce' => $cspNonce,
        ]);
        $html = $renderer->render('layout-gate.php', [
            'pageTitle'      => $pageTitle,
            'contentHtml'    => $content,
            'refreshSeconds' => 0,
            'cspNonce'       => $cspNonce,
        ]);

        return Response::html($html, 503)->withHeader('Cache-Control', 'no-store');
    }

    /**
     * Writes the session and closes it. PHP warns when the write fails, as on a full disk, and
     * development mode would print that warning into the answer, so it goes to the log instead.
     */
    private function closeSession(Container $container): void
    {
        $warning = '';
        set_error_handler(static function (int $level, string $text) use (&$warning): bool {
            $warning .= ($warning === '' ? '' : ' ') . $text;

            return true;
        });
        try {
            session_write_close();
        } finally {
            restore_error_handler();
        }
        if ($warning !== '') {
            $this->resolve($container, \App\Core\Logging\LoggerInterface::class)->warning('The session could not be written: ' . $warning, LogCategory::forClass(self::class));
        }
    }

    /** The 500 for a session that could not be started, in the shape the caller reads. */
    private static function sessionFailureResponse(Request $request): Response
    {
        $message = 'The session could not be started. The log has the reason.';
        if ($request->wantsJson()) {
            return Response::json(['ok' => false, 'error' => $message], 500);
        }

        return Response::html(StatusCallout::error($message), 500);
    }

    /**
     * Dispatch, with the unhandled-exception backstop.
     *
     * Everything past container boot is guarded here rather than in {@see handle()} so the
     * Logger is available to say what went wrong, and so the header policy above applies to
     * the 500 as much as to the page that worked.
     */
    private function dispatchGuarded(
        \DI\Container $container,
        Config $config,
        Request $request,
        string $cspNonce,
    ): Response {
        $afterSend = [];
        $response = $this->dispatchOrFail($container, $config, $request, $cspNonce, $afterSend);
        foreach ($afterSend as $work) {
            $response = $response->afterSend($work);
        }

        return $response;
    }

    /**
     * Dispatches, and answers a 500 for a throw.
     *
     * @param list<\Closure(): void> $afterSend the work the dispatch left for after the response
     */
    private function dispatchOrFail(
        \DI\Container $container,
        Config $config,
        Request $request,
        string $cspNonce,
        array &$afterSend,
    ): Response {
        try {
            return $this->dispatchRequest($container, $config, $request, $cspNonce, $afterSend);
        } catch (\Throwable $throwable) {
            $this->resolve($container, \App\Core\Logging\LoggerInterface::class)->error(sprintf(
                'Unhandled exception: %s in %s:%d',
                $throwable->getMessage(),
                $throwable->getFile(),
                $throwable->getLine(),
            ), LogCategory::forClass(self::class));

            if (self::answersWithProblems($request)) {
                return V1Responder::problem($request, new Problem(ErrorCode::InternalError, 'The request failed. The log names the request ID.'));
            }
            if ($request->wantsJson()) {
                return Response::json([
                    'ok'    => false,
                    'error' => 'Internal server error',
                ], 500);
            }

            return Response::html(
                '<h1>Something Went Wrong</h1><p>The request failed. Load the page again. If it fails again, the log on the server has the reason under request '
                . ViewEscape::escape($request->requestId()) . '.</p>',
                500,
            );
        }
    }

    /**
     * Run the one-time worker bootstrap (config sync, preset seeding) at BOOT, before
     * the worker loop, rather than on whoever happens to send the first request.
     *
     * That work is request-independent, because nothing in
     * {@see WebRuntimeBootstrapper::bootstrap()} reads the request, the session or the
     * user. Leaving it on the first request charges a person for it, under the session
     * lock, and the bill is not small. On a large library,
     * {@see \App\Library\Libraries\LibraryRepository::recomputeMediaFileLibraryAffinity()}
     * inside the config sync took 5.8 seconds. Two workers collided in that one window,
     * with the second sitting the whole 5.8 seconds inside `session_start()` waiting for
     * the first, which is how one stale-lease spawn caught both halves of a two-worker
     * pool at once.
     *
     * Boot has no session and nobody waiting on a response, so the same work costs
     * nothing there. `$this->booted` still guards the request path: if this throws, the
     * caller records the failure and the first request does it after all, which is the
     * pre-existing "slow start, not a lost service" contract.
     */
    public function warmRuntimeBootstrap(): void
    {
        $this->ensureWebArgv();
        if ($this->renamedDatabaseRefusal() !== null) {
            return;
        }
        $this->bootstrap->initialize([
            'silent'     => true,
            'formatting' => false,
            'write-log-file' => true,
            'log-reasoning' => false,
        ]);

        // A deferred migration makes initialize() return early, before the backfills and
        // the hydrator, because everything below reads tables the migration is about to
        // rewrite. On the request path the gate in dispatchRequest() holds this back, and
        // at boot there is no request to gate, so it asks directly. Leaving `booted` false
        // is the point, because the first request re-enters and bootstraps once the
        // migration runner is done. A database below the floor or from a newer release stops
        // initialize() the same way, and only a restart on a replaced database ends that wait.
        if ($this->bootstrap->migrationPending() || $this->bootstrap->databaseRefused()
            || $this->bootstrap->databaseUnavailable() !== null || $this->bootstrap->sharedCopyRefusal() !== null) {
            return;
        }

        $this->resolve($this->bootstrap->getContainer(), WebRuntimeBootstrapper::class)->bootstrap();
        $this->booted = true;

        // The start's events land now. Left to the first request's flush, a worker that waits
        // an hour for one wrote "Application started" an hour late, past the repeat window, as
        // a second row beside the one its sibling workers had already counted.
        $this->flushEvents($this->bootstrap->getContainer());
    }

    /**
     * Work that belongs to a worker but would make a person wait if a page did it first, done at
     * the worker's boot, before it takes a request, which is when nobody waits on it.
     *
     * It runs only when this process will serve many requests: under FrankenPHP with the
     * `server.worker_mode` setting on. Boot runs again on every request under classic FrankenPHP
     * and PHP's built-in server, so there the time would be added to each one. A request it could
     * delay is one another worker of the same server is serving while this one boots, because ICU
     * loads a table for the whole process, which is rare after a start.
     *
     * It compiles the title transliterator and loads ICU's tables for it, which took 84 ms of the
     * first Title Matching page from a newly started worker, see {@see TitleNormalizer::warm()}, loads
     * what it takes to keep a webhook while a package replaces the program's files, see
     * {@see HeldCallClasses}, and builds the router with every controller, see {@see router()}.
     */
    public function warmWorker(): void
    {
        if (!FrankenPhpRuntime::extensionAvailable()) {
            return;
        }

        try {
            if ($this->renamedDatabaseRefusal() !== null
                || !$this->resolve($this->bootstrap->getContainer(), Config::class)->fileSettingBool('server.worker_mode')) {
                return;
            }
            TitleNormalizer::warm();
            HeldCallClasses::load();
            // The router is built here too, once the boot is done, because a worker that waits
            // for a migration boots on its first request instead.
            if ($this->booted) {
                $this->router($this->bootstrap->getContainer());
            }
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // It runs before the worker loop, where anything thrown would stop the worker before
            // FrankenPHP sees it start. A warm that fails leaves the first page to compile the
            // transliterator, as it did before.
        }
    }

    /**
     * Start the background services at boot, before the request loop.
     *
     * The per-request backstop in {@see dispatchRequest()} only runs once a
     * request arrives, so a deployment that receives no HTTP traffic would never
     * start it. web/index.php calls this once per process: it initializes the
     * container, which is idempotent because the first request reuses it, and asks the
     * throttled {@see \App\Core\Background\BackgroundSupervisor} to launch the background
     * runner if its lease is stale.
     *
     * There is one supervisor, because scheduling and filesystem watching share a single
     * process. Whether this host can watch, and whether any library path asks to be
     * watched, do not decide whether to launch anything. The runner starts either way and
     * its watch duty goes dormant.
     *
     * The call is not gated on the execution model, because the supervisor is a container
     * singleton that self-throttles per instance. In classic mode the throttle answers the
     * backstop microseconds later, with no log line, and the process performs one lease
     * read. There is nothing to save by gating it and a whole background tier to lose. See
     * web/index.php for the production incident that proved it.
     *
     * @return string One-line summary of what the supervisor decided, for the caller to report.
     */
    public function ensureBackgroundServices(): string
    {
        $this->ensureWebArgv();
        if ($this->renamedDatabaseRefusal() !== null) {
            return sprintf('background=%s', self::HELD_FOR_RENAMED_DATABASE_SUMMARY);
        }
        $this->bootstrap->initialize([
            'silent'     => true,
            'formatting' => false,
            'write-log-file' => true,
            'log-reasoning' => false,
        ]);
        // A database the migration gate refused gets no runner, because a runner boots against
        // it and exits, and the supervisor would relaunch it for as long as the app waits.
        if ($this->bootstrap->databaseUnavailable() !== null) {
            return sprintf('background=%s', self::HELD_FOR_UNAVAILABLE_DATABASE_SUMMARY);
        }
        if ($this->bootstrap->sharedCopyRefusal() !== null) {
            return sprintf('background=%s', self::HELD_FOR_SHARED_COPY_SUMMARY);
        }
        if ($this->bootstrap->databaseRefused()) {
            return sprintf('background=%s', self::HELD_AT_MIGRATION_GATE_SUMMARY);
        }
        // A pending migration may reshape the lease table, so nothing reads it until the
        // migration runner is done. That runner starts the background runner itself.
        if ($this->bootstrap->migrationPending()) {
            return sprintf('background=%s', self::HELD_FOR_MIGRATION_SUMMARY);
        }

        $container = $this->bootstrap->getContainer();
        $resultHandler = $this->resolve($container, \App\Core\Utils\ResultHandler::class);
        // The Result is held to read its outcome rather than to decide on it. ->log() has
        // already reported a supervisor that could not launch, and this caller says what
        // happened. Holding it is not an unchecked Result, because ->log() marked it
        // handled in the same chain.
        $result = $this->resolve($container, \App\Core\Background\BackgroundSupervisor::class)
            ->ensureRunning()
            ->log($resultHandler, __METHOD__);

        // The supervisor answers its two steady-state cases with an empty message, so the
        // debug log does not repeat them on every request. This banner is read once at boot
        // and has to print something. summarize() holds those words, next to the decision
        // that produced them.
        return sprintf('background=%s', \App\Core\Background\BackgroundSupervisor::summarize($result));
    }

    /**
     * Write the startup banner to the log, once per operating-system process.
     *
     * It is the identity header Plex and Kometa print at boot, for the same reason. After a
     * restart the log answers which build is running, how it is executing, and against
     * which database and config file, without anyone asking the process. web/index.php
     * calls this at boot, before the worker loop rather than from inside it, so a server
     * nobody visits for a week still says what it started as on the day it started.
     *
     * There are two guards. {@see \App\Core\Process\ProcessBootLatch} keeps a FrankenPHP
     * worker pool from printing the banner once per thread. The threads share a process and
     * not a single PHP static, so the marker file is what makes once per boot true. It also
     * makes this safe to call on every request in the one-request-per-execution runtimes,
     * where only the first call in the process gets through.
     *
     * The try and catch is the second guard. A banner is a diagnostic, and a diagnostic
     * that can take down the boot it describes is worse than no banner. Anything that
     * throws here degrades to a warning line and the app carries on serving.
     *
     * It is logged through BootError rather than the Logger. That is the writer the
     * surrounding boot lines in web/index.php use, it reaches app.log, the per-process log
     * and stderr, and it is not subject to the configured log level, so lowering the
     * threshold cannot make the record of what started disappear.
     *
     * @param string $backgroundServices Summary from {@see ensureBackgroundServices()}
     * @return bool Whether this call is the one that wrote the banner. The caller uses
     *         it to keep its own follow-up lines to one per process rather than one per
     *         request, and nothing else may branch on it.
     */
    public function logStartupBanner(string $backgroundServices): bool
    {
        $scriptName = 'index';
        try {
            $this->ensureWebArgv();
            // The banner would boot the container and open the database, so a refused start
            // writes the refusal in its place, once per launch.
            $renamedDatabase = $this->renamedDatabaseRefusal();
            if ($renamedDatabase !== null) {
                if ((new LaunchLatch(AppDataRoot::runtimeDir() . '/' . AppDataRoot::LAUNCH_LATCHES_FOLDER))->claim('database-file-renamed')) {
                    \App\Core\Logging\BootError::log($renamedDatabase, $scriptName);
                }

                return false;
            }
            $config = $this->bootstrap->initialize([
                'silent'     => true,
                'formatting' => false,
                'write-log-file' => true,
                'log-reasoning' => false,
            ]);
            $scriptName = $config->getScriptName();
            // Bootstrap already said why the start stopped, and the banner reads the database.
            if ($this->bootstrap->databaseUnavailable() !== null) {
                return false;
            }
            // The banner reads the database, so a preview held away from the shared copy writes
            // why in its place, which its console shows.
            $sharedCopy = $this->bootstrap->sharedCopyRefusal();
            if ($sharedCopy !== null) {
                \App\Core\Logging\BootError::log($sharedCopy, $scriptName);

                return false;
            }
            $container = $this->bootstrap->getContainer();

            $pid = getmypid();
            if (!$this->resolve($container, \App\Core\Process\ProcessBootLatch::class)->claim($pid === false ? 0 : $pid)) {
                return false;
            }

            // A database a newer version wrote stays closed, because the restore offer moves it
            // aside and Windows refuses to move a file a connection holds. So this banner names
            // the version and the background services alone, and reads nothing from the database.
            if ($this->bootstrap->newerDatabaseRefused()) {
                $line = sprintf(
                    '%s %s started. A newer version of %s wrote the database, so it stays closed until a person restores the backup the restore offer names or installs the newer version again. Background services %s.',
                    AppVersion::NAME,
                    AppVersion::display(),
                    AppVersion::NAME,
                    $backgroundServices,
                );
                \App\Core\Logging\BootError::logBlock([$line], $scriptName, 'INFO', ContainerData::current() === null ? null : [$line]);

                return true;
            }

            $banner = $this->resolve($container, \App\Web\Services\StartupBannerBuilder::class);
            \App\Core\Logging\BootError::logBlock(
                $banner->build($backgroundServices),
                $scriptName,
                'INFO',
                // A container's log ends with what its user needs, so the banner is one line there.
                ContainerData::current() === null ? null : [$banner->summary()],
            );
            $this->logSignInWithoutAccount($container, $config, $scriptName);

            return true;
            // BootError::log() is the reporting here. This catch exists so a failure to
            // describe the boot cannot become a failure to boot.
        } catch (\Throwable $throwable) {
            \App\Core\Logging\BootError::log(
                sprintf(
                    'Startup banner unavailable: %s: %s in %s:%d',
                    $throwable::class,
                    $throwable->getMessage(),
                    $throwable->getFile(),
                    $throwable->getLine(),
                ),
                $scriptName,
                'WARNING',
            );

            // A banner that could not be written is not a slot that was claimed, and the
            // follow-up line has nothing to attach to either. Repeating a failure once per
            // request is how a broken diagnostic becomes a broken log.
            return false;
        }
    }

    /**
     * Writes the steps out of "sign-in is on and no account exists" once per launch, after the
     * banner, when the start finds that state.
     *
     * {@see \App\Web\Security\AuthGuard} logs the same steps on every refused request, but only
     * through the Logger, to app.log. BootError also reaches stderr, which is the system journal
     * of a Linux service, a container's log, and the Windows supervisor's log, the places a
     * person who cannot sign in looks first. The launch latch keeps a pool of web workers to one
     * block between them.
     */
    private function logSignInWithoutAccount(\DI\Container $container, Config $config, string $scriptName): void
    {
        if (!$this->resolve($container, \App\Web\Security\SignInWithoutAccount::class)->holds()) {
            return;
        }
        if (!(new LaunchLatch(AppDataRoot::runtimeDir() . '/' . AppDataRoot::LAUNCH_LATCHES_FOLDER))->claim(\App\Web\Security\SignInWithoutAccount::LAUNCH_LATCH_KEY)) {
            return;
        }
        \App\Core\Logging\BootError::logBlock(
            \App\Web\Security\SignInWithoutAccount::logLines(\App\Core\Utils\PathNormalizer::forDisplay($config->getConfigJsonPath())),
            $scriptName,
        );
    }

    /** @param list<\Closure(): void> $afterSend the work this request leaves for after its response */
    private function dispatchRequest(
        \DI\Container $container,
        Config $config,
        Request $request,
        string $cspNonce,
        array &$afterSend,
    ): Response {
        $reqStart = (hrtime(true) / 1_000_000_000);

        // Reset the per-request cache version memo so this worker reads fresh
        // counters every request (pitfall #2: worker-mode memo goes stale).
        /** @var VersionedCache $cache */
        $cache = $container->get(VersionedCache::class);
        $cache->beginRequest();
        // The tally of stored counts this request counts again, which the slow request line reports.
        $this->resolve($container, \App\Core\Database\Changes\SharedCounts::class)->beginRequest();
        // The change counts the probe gives again belong to the database it read them from, which
        // the reopen below may replace, so each request reads them once afresh.
        $this->resolve($container, \App\Core\Database\Changes\ConnectionChangeProbe::class)->forgetCounts();

        // Pick up a database that was restored underneath this worker
        // A restore swaps the file with rename(), which leaves this long-lived process
        // holding the inode it replaced, which is correct, as SqliteFileSwap explains,
        // and useless. Reopening here, before anything reads, is what makes the restore
        // visible to this worker thread, and every other thread and process does the same
        // at its own boundary. The cache reset above comes first, because it must not
        // survive a reopen: the versions it memoises belong to the previous database.
        $this->resolve($container, ReplaceableDatabase::class)->reopenIfReplaced();

        // Migration gate, before anything reads the database
        // It comes first, and that position is the point. Everything below this line
        // touches the schema: the settings hydrator, the worker bootstrap, the two
        // supervisors, and AuthGuard, which reads the `users` table. A gate placed after
        // any of them has already used the database it exists to protect.
        //
        // Reads a state FILE, so it is answerable while a migration holds the writer lock
        // and while the schema is half-applied. Returns null on the overwhelmingly common
        // healthy boot, at the cost of one is_file().
        $migrationBlock = $this->resolve($container, \App\Web\Services\MigrationGate::class)
            ->blockingResponse($request, $cspNonce, fn(): bool => $this->resolve($container, \App\Web\Security\MigrationGateVisitor::class)
                ->mayReadDetails($request, fn(): ?array => $this->gateVisitorSession($container, $request)));
        if ($migrationBlock !== null) {
            // A client outside the network gets the refusal rather than the gate page. The
            // policy is the one Config held at boot, because the hydrator below reads the
            // database the gate is protecting.
            $response = $this->refuseOutsideTheNetwork($container, $request)
                ?? $this->refuseUnknownHostName($container, $request, false)
                ?? $migrationBlock;
            $this->logRequestTiming($container, $reqStart, $request, $response->getStatusCode());

            return $response;
        }

        // Re-hydrate the database-backed settings into Config on every request. It is
        // cheap, because VersionedCache re-reads app_settings only when the APP_SETTINGS
        // namespace was bumped by a save in this or any other worker, and it is what makes
        // a settings change take effect across every FrankenPHP worker without a
        // restart.
        $this->resolve($container, ConfigSettingsHydrator::class)->hydrate($config)
            ->log($this->resolve($container, \App\Core\Utils\ResultHandler::class), __METHOD__);

        // The Tabularr Metadata Provider's address, whose secret part is the caller's only proof. An
        // address that was replaced gets a 404, which is sent below, after the network gate, the
        // host names, and the body's size. Any other address under its path goes on as one that
        // does not exist. See PlexProviderGate.
        $plexProviderGate = $this->resolve($container, \App\Web\PlexProvider\PlexProviderGate::class);
        $formerAddress = $request->secretPath() !== null ? $plexProviderGate->admit($request) : null;

        // Network access, before the session and before every public route
        // It reads the policy the hydrator just refreshed, so a save in another worker
        // applies to this request. A refused request starts no session, so it carries no
        // cookie that names the app, and it never reaches AuthGuard. See NetworkAccessGuard.
        $networkRefusal = $this->refuseOutsideTheNetwork($container, $request);
        if ($networkRefusal !== null) {
            $this->afterRequest($container);
            $this->logRequestTiming($container, $reqStart, $request, $networkRefusal->getStatusCode());

            return $networkRefusal;
        }

        // Host names, right after the network gate
        // A page under a name that resolves to the app is same-origin with it in a browser, so
        // a request under a name that is not the app's own stops here, before the session,
        // the CSRF token and the hub cookie. See HostNameGuard.
        $hostRefusal = $this->refuseUnknownHostName($container, $request, true);
        if ($hostRefusal !== null) {
            $this->afterRequest($container);
            $this->logRequestTiming($container, $reqStart, $request, $hostRefusal->getStatusCode());

            return $hostRefusal;
        }

        // A browser's preflight for the public API carries no credentials, so it is answered
        // here, before the session and the sign-in check, and starts no session. ApiCors
        // grants the call to a listed origin alone.
        if (ApiCors::isPreflight($request)) {
            $preflight = ApiCors::preflight($request, $config->getSecurityApiAllowedOrigins());
            $this->afterRequest($container);
            $this->logRequestTiming($container, $reqStart, $request, $preflight->getStatusCode());

            return $preflight;
        }

        // A body past the limit that holds for every caller. Nothing past this line reads a
        // request with no fields as one that sent none.
        $bodyRefusal = $this->refuseOversizedBody($container, $request);
        if ($bodyRefusal !== null) {
            $this->afterRequest($container);
            $this->logRequestTiming($container, $reqStart, $request, $bodyRefusal->getStatusCode());

            return $bodyRefusal;
        }

        // A call of another app that arrives while a database is compacted or a package replaces
        // the program is kept, or told to come back. See HeldCallGate.
        $held = $this->resolve($container, \App\Web\Api\HeldCalls\HeldCallGate::class)->answer($request);
        if ($held !== null) {
            $this->logRequestTiming($container, $reqStart, $request, $held->getStatusCode());

            return $held;
        }

        // Plex keeps asking an address that was replaced until Add to Plex gives it the new one.
        // Answered here, each request starts no session and meets neither AuthGuard nor CsrfGuard,
        // which would write a warning line for each one where nobody signs in. Last Asked notes it
        // only now, after the guards above let it on.
        if ($formerAddress !== null) {
            $plexProviderGate->noteFormerAddress($request);
            $this->afterRequest($container);
            $this->logRequestTiming($container, $reqStart, $request, $formerAddress->getStatusCode());

            return $formerAddress;
        }

        // A path answered without a session never starts one. `session_start()` with
        // `use_strict_mode` mints a file per cookieless request, and the uptime probe is
        // cookieless by definition, so `/api/health` alone wrote 8,640 files a day into the
        // runtime directory for a route that reads nothing out of them. PublicRouteRegistry
        // owns which paths those are and why.
        $this->sessionIsNew = false;
        if (!$this->resolve($container, \App\Web\Security\PublicRouteRegistry::class)->servedWithoutSession($request)
            && !$this->isClaimPageWithNothingToClaim($container, $request)) {
            try {
                $this->ensureSessionStarted();
            } catch (\RuntimeException $exception) {
                $this->resolve($container, \App\Core\Logging\LoggerInterface::class)->error(
                    'Session initialization failed: ' . $exception->getMessage(),
                    LogCategory::forClass(self::class),
                );
                $sessionFailure = SessionStartFailure::diskIsFull($exception->getMessage(), @disk_free_space((string) ini_get('session.save_path')))
                    ? self::preContainerRefusalBody($request, SessionStartFailure::ADVICE, 'disk_full', 'disk_full', 'The disk is full', 'pages/disk-full.php', $cspNonce)
                    : self::sessionFailureResponse($request);
                $this->afterRequest($container);
                $this->logRequestTiming($container, $reqStart, $request, $sessionFailure->getStatusCode());

                return $sessionFailure;
            }
        }

        $bootstrapper = $this->resolve($container, WebRuntimeBootstrapper::class);
        if (!$this->booted) {
            // One-time worker boot: config sync, preset migration/seeding, orphaned-job
            // reconcile. In worker mode this runs on the very first request only.
            $bootstrapper->bootstrap();
            $this->booted = true;
        }

        // Per-request setup from freshly-hydrated Config: logger level/output, CSRF
        // token, and the theme + dateFormatter template globals. Runs every request so
        // a settings change is reflected immediately, no worker restart required.
        $bootstrapper->beginRequest($config, $cspNonce, $request);

        // The background-runner backstop does not sit here, and that position is what took
        // a live server down. It spawns a process that never exits, and a spawn made
        // while this request still holds the session lock leaks the session descriptor into
        // it forever. It runs below, past releaseSessionLockForSafeMethod(). See
        // ensureBackgroundRunner().

        $router = $this->router($container);

        // The claim gate, before access control
        // A fresh install answers only its claim page until the claim code is entered, so a
        // visitor who reaches it cannot set its password first. It sits past the session and
        // the CSRF token setup, which the claim form needs. See ClaimGate.
        $claimHold = $this->resolve($container, \App\Web\Security\ClaimGate::class)->holdingResponse($request);
        if ($claimHold !== null) {
            // Nobody can be signed in before the claim, and the redirect keeps nothing.
            $this->discardSessionNobodySignedInTo();
            $this->afterRequest($container);
            $this->logRequestTiming($container, $reqStart, $request, $claimHold->getStatusCode());

            return $claimHold;
        }

        // Access control, before anything is routed
        // Deny-by-default: every route is protected unless PublicRouteRegistry names
        // it. Placed here rather than in each controller because there are 200+ route
        // registrations and an opt-in model guarantees a silent miss. The guard is
        // resolved per request (never cached alongside $cachedRouter) so a "disable
        // authentication" save reaches an already-warm worker, which is the state a
        // locked-out owner makes that save from.
        $decision = $this->resolve($container, \App\Web\Security\AuthGuard::class)->guard($request);
        if (!$decision->allowed) {
            // A session that idled out, or whose password changed, ends what its connection
            // dialog held, as a sign-out does.
            $ended = session_status() === PHP_SESSION_ACTIVE
                ? $this->resolve($container, \App\Web\Services\ConnectionSignInSessions::class)->dropAll()
                : null;
            if ($ended !== null) {
                $afterSend[] = $ended;
            }
            $rejection = self::isV1Request($request)
                ? self::rejectV1Unauthenticated($request, $decision)
                : $this->rejectUnauthenticated($container, $request, $decision, $cspNonce);
            $this->discardSessionNobodySignedInTo();
            $this->afterRequest($container);
            $this->logRequestTiming($container, $reqStart, $request, $rejection->getStatusCode());

            return $rejection;
        }

        // The body of a request nobody signed in to send stays at the signed-out limit, and one
        // past it is refused here, undecoded. A request with a token of its own is neither: its
        // body stays undecoded until ApiAuthGuard has accepted the token, on an install that
        // asks for no sign-in too, because NetworkAccessGuard lets such a request in from
        // anywhere. Nobody has proved anything before the claim, whatever sign-in asks for.
        $carriesItsOwnCredential = $this->resolve($container, \App\Web\Security\PublicRouteRegistry::class)->carriesItsOwnCredential($request);
        // A caller of the provider's address is nobody, also where nobody signs in.
        $signedIn = !$carriesItsOwnCredential
            && !$request->hasAcceptedSecretPath()
            && $decision->authenticated
            && !$this->resolve($container, \App\Web\Security\ClaimGate::class)->isPending();
        if ($signedIn) {
            $request->acceptBody();
        } elseif (!$carriesItsOwnCredential) {
            $bodyRefusal = $this->refuseUnreadBody($container, $request);
            if ($bodyRefusal !== null) {
                $this->discardSessionNobodySignedInTo();
                $this->afterRequest($container);
                $this->logRequestTiming($container, $reqStart, $request, $bodyRefusal->getStatusCode());

                return $bodyRefusal;
            }
        }

        // CSRF, on the same deny-by-default terms and in the same place
        // Every request whose method changes something is refused unless it carries the
        // token, and CsrfExemptRouteRegistry is the only allowlist. It runs after AuthGuard
        // rather than before it, so an anonymous caller is told it is anonymous rather than
        // told its token is wrong, and so the session this reads a token out of is one the
        // guard above accepted. It runs before the router for the reason AuthGuard does:
        // a new state-changing route is checked the moment it is registered.
        $csrfFailure = $this->resolve($container, \App\Web\Security\CsrfGuard::class)
            ->failureForRequest($request);
        if ($csrfFailure !== null && self::isV1Request($request)) {
            $csrfFailure = V1Responder::problem($request, new Problem(
                ErrorCode::CsrfFailed,
                "A browser request needs the session's X-CSRF-Token header. A script sends an API token as Authorization: Bearer instead.",
            ));
        }
        if ($csrfFailure !== null) {
            $this->discardSessionNobodySignedInTo();
            $this->afterRequest($container);
            $this->logRequestTiming($container, $reqStart, $request, $csrfFailure->getStatusCode());

            return $csrfFailure;
        }

        // Decoded here rather than by whichever controller reads the first field, so a body this
        // process has no memory for answers before anything acts on it. It follows CSRF, so a
        // page on another site cannot spend the decoding with a signed-in visitor's cookie.
        if ($signedIn) {
            $bodyRefusal = $this->refuseUnreadBody($container, $request);
            if ($bodyRefusal !== null) {
                $this->afterRequest($container);
                $this->logRequestTiming($container, $reqStart, $request, $bodyRefusal->getStatusCode());

                return $bodyRefusal;
            }
        }

        // A save that arrives while Optimize Databases compacts a database is told so before any of
        // it is done, for every page from here. See SaveDuringCompactionGate.
        $unsaved = $this->resolve($container, SaveDuringCompactionGate::class)->answer($request);
        if ($unsaved !== null) {
            $this->afterRequest($container);
            $this->logRequestTiming($container, $reqStart, $request, $unsaved->getStatusCode());

            return $unsaved;
        }

        // The Mercure subscriber token is issued to an authenticated request only. The hub
        // does not run with Caddy's `anonymous`, so a browser needs this cookie to
        // subscribe, and the cookie carries `subscribe: ['*']`, which is every topic the
        // app publishes: task events, file paths and renames.
        //
        // Past the guard is not far enough, and that is what `allowed` alone used to mean
        // here. `AuthGuard` allows the public paths to anybody, so `curl /api/health` with no
        // cookie was answered with a hub token, and an anonymous visitor who could reach
        // the login page could open the hub and read the library going by.
        //
        // The provider's address is no browser's, so it gets none where nobody signs in either.
        if ($decision->authenticated && !$request->hasAcceptedSecretPath()) {
            $this->resolve($container, \App\Web\Security\MercureSubscriberCookie::class)->issue();
        }

        // Mark this worker as active, so the idle auto-release can tell a worker that
        // just served a folder view from one that has been sitting still. Past the
        // guard, because a rejected request is not use of the app and counting it lets an
        // unauthenticated poller keep every cache alive indefinitely. Machine polling never
        // counts, which covers `/api/v1/*`, `/hooks/*`, the release probe itself, and
        // `/api/health`, the uptime probe, and neither does a request an open page sent by
        // itself, such as a live update's refresh, which carries the sent-by-page header, or a
        // picture a page loads, which asks for an image. The policy and its reasons live on
        // WorkerActivity::countsAsActivity().
        //
        // The stamp is the same fact where another process can read it. The scheduler
        // decides a pass on it, and a worker's own clock is not visible outside the
        // worker. See WebTierActivityStamp.
        if (\App\Core\Diagnostics\WorkerActivity::countsAsActivity(
            $request->getPath(),
            $request->getHeader(\App\Core\Diagnostics\WorkerActivity::SENT_BY_PAGE_HEADER),
            $request->getHeader('Accept'),
        )) {
            $this->resolve($container, \App\Core\Diagnostics\WorkerActivity::class)->stampRequest();
            $this->resolve($container, \App\Core\Diagnostics\WebTierActivityStamp::class)->stamp();
        }

        $expired = session_status() === PHP_SESSION_ACTIVE
            ? $this->resolve($container, \App\Web\Services\ConnectionSignInSessions::class)->prune(time())
            : null;
        if ($expired !== null) {
            $afterSend[] = $expired;
        }
        $this->releaseSessionLockForSafeMethod($container, $request);

        $this->ensureBackgroundRunner($container);

        $response = $this->dispatchSettlingOwnWrites($container, $router, $request);
        // A failed sign-in leaves no session behind. A successful one filled it and keeps it.
        if ($request->getPath() === '/login') {
            $this->discardSessionNobodySignedInTo();
        }
        if ($response !== null) {
            $this->afterRequest($container);
            $this->logRequestTiming($container, $reqStart, $request, $response->getStatusCode());
            return $response;
        }

        // A script reads a missing endpoint the way it reads any other refusal, so the
        // public API and the hooks answer problem details here rather than the UI's page.
        if (self::answersWithProblems($request)) {
            $allowed = $router->allowedMethods($request->getPath());
            $missing = $allowed === []
                ? V1Responder::problem($request, new Problem(ErrorCode::NotFound, 'No endpoint has this path.'))
                : V1Responder::problem($request, new Problem(ErrorCode::MethodNotAllowed, sprintf('This path takes %s.', implode(', ', $allowed))))
                    ->withHeader('Allow', implode(', ', $allowed));
            $this->afterRequest($container);
            $this->logRequestTiming($container, $reqStart, $request, $missing->getStatusCode());
            return $missing;
        }

        if ($request->wantsJson()) {
            $notFound = Response::json(['ok' => false, 'error' => 'Route not found'], 404);
            $this->afterRequest($container);
            $this->logRequestTiming($container, $reqStart, $request, $notFound->getStatusCode());
            return $notFound;
        }

        $renderer = $this->resolve($container, ViewRenderer::class);
        $html = $renderer->render('layout.php', [
            'pageTitle'  => 'Not Found',
            'activeNav'  => 'none',
            'contentHtml'    => StatusCallout::error('There is no page at this address.'),
            'mercureUrl' => $this->resolve($container, MercureSettings::class)->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]),
        ]);

        $notFound = Response::html($html, 404);
        $this->afterRequest($container);
        $this->logRequestTiming($container, $reqStart, $request, $notFound->getStatusCode());
        return $notFound;
    }

    /** The 403 for a request {@see \App\Web\Security\NetworkAccessGuard} refuses, or null to go on. */
    private function refuseOutsideTheNetwork(\DI\Container $container, Request $request): ?Response
    {
        return $this->resolve($container, \App\Web\Security\NetworkAccessGuard::class)->refusalFor($request);
    }

    /**
     * The 403 for a request {@see \App\Web\Security\HostNameGuard} refuses, or null to go on.
     *
     * With `$learns`, a request under an unknown name that carries a session cookie has its
     * session read, and a signed-in one adds the name. A request that authenticates with a valid
     * API token on a path that takes one is served and adds nothing. A refused request leaves no
     * session and sends no cookie, whatever reading it started.
     */
    private function refuseUnknownHostName(Container $container, Request $request, bool $learns): ?Response
    {
        $started = false;
        $signedIn = function () use ($container, $request, &$started): bool {
            if ((string) $request->getCookie(self::sessionCookieName(), '') === '' || session_status() === PHP_SESSION_ACTIVE) {
                return false;
            }
            try {
                $this->ensureSessionStarted();
            } catch (\RuntimeException $exception) {
                $this->resolve($container, \App\Core\Logging\LoggerInterface::class)->error(
                    'Session initialization failed: ' . $exception->getMessage(),
                    LogCategory::forClass(self::class),
                );

                return false;
            }
            $started = true;
            $policy = $this->resolve($container, \App\Web\Security\AuthPolicyFactory::class)->current();

            return $this->resolve($container, \App\Web\Security\SessionAuthenticator::class)
                ->authenticate($policy->idleTimeoutMinutes, $policy->maxAgeDays) !== null;
        };

        // A page cannot borrow the secret part of an address any more than it can a token.
        $apiCaller = fn(): bool => $request->hasAcceptedSecretPath()
            || ($this->resolve($container, \App\Web\Security\PublicRouteRegistry::class)->carriesItsOwnCredential($request)
                && $this->resolve($container, \App\Web\Api\ApiAuthGuard::class)->carriesAValidToken($request));

        $refusal = $this->resolve($container, \App\Web\Security\HostNameGuard::class)
            ->refusalFor($request, $learns ? $signedIn : null, $learns ? $apiCaller : null);
        if ($refusal !== null && $started) {
            // A session minted for this request is deleted, and one that existed is left as it was.
            $this->discardSessionNobodySignedInTo();
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_abort();
            }
            if (!headers_sent()) {
                header_remove('Set-Cookie');
            }
        }

        return $refusal;
    }

    /**
     * The session of the visitor of the migration gate or the database recovery page, read and
     * left as it was, or null when the request carries no session cookie or the session cannot
     * be started.
     *
     * {@see \App\Web\Security\MigrationGateVisitor} asks it only of a visitor whose address does
     * not decide, and only for a page that names folders on this computer. Nothing is written, so a page that
     * refreshes itself does not keep a session alive, and a session minted for this request
     * because its cookie named none is deleted again with no cookie sent.
     *
     * @return array<array-key, mixed>|null
     */
    private function gateVisitorSession(Container $container, Request $request): ?array
    {
        if ((string) $request->getCookie(self::sessionCookieName(), '') === '' || session_status() === PHP_SESSION_ACTIVE) {
            return null;
        }
        try {
            $this->ensureSessionStarted();
        } catch (\RuntimeException $exception) {
            $this->resolve($container, \App\Core\Logging\LoggerInterface::class)->error(
                'Session initialization failed: ' . $exception->getMessage(),
                LogCategory::forClass(self::class),
            );

            return null;
        }
        $session = $_SESSION;
        $this->discardSessionNobodySignedInTo();
        // It ends the session unwritten, and does nothing when the discard above ended it.
        session_abort();
        if (!headers_sent()) {
            header_remove('Set-Cookie');
        }

        return $session;
    }

    /** The 413 for a body past the limit that holds for every caller, or null to go on. It decodes nothing. */
    private function refuseOversizedBody(Container $container, Request $request): ?Response
    {
        return self::bodyRefusalFor($request, $this->resolve($container, \App\Web\Security\OversizedBodyGuard::class)->oversizedRefusal($request));
    }

    /** The 413 for a body this caller may not have decoded, or that memory has no room for, or null to go on. */
    private function refuseUnreadBody(Container $container, Request $request): ?Response
    {
        return self::bodyRefusalFor($request, $this->resolve($container, \App\Web\Security\OversizedBodyGuard::class)->refusalFor($request));
    }

    /** The refusal in the shape this path answers, which is problem details on the public API and the hooks. */
    private static function bodyRefusalFor(Request $request, ?Response $response): ?Response
    {
        $refusal = $response !== null && self::answersWithProblems($request) ? $request->bodyRefusal() : null;

        return $refusal === null ? $response : V1Responder::problem($request, \App\Web\Security\OversizedBodyGuard::problemFor($refusal));
    }

    /** Whether the public API answers this request, so a kernel refusal is problem details. */
    private static function isV1Request(Request $request): bool
    {
        return str_starts_with($request->getPath(), \App\Web\Security\PublicRouteRegistry::BEARER_PREFIX);
    }

    /** Whether a missing route or a failure here answers problem details: the public API and the hooks. */
    private static function answersWithProblems(Request $request): bool
    {
        return self::isV1Request($request) || str_starts_with($request->getPath(), \App\Web\Routing\HookRoutes::PREFIX);
    }

    /**
     * The v1 form of {@see rejectUnauthenticated()}: problem details, never a login redirect,
     * because a v1 caller is a script or a page's fetch rather than a navigation.
     */
    private static function rejectV1Unauthenticated(Request $request, \App\Web\Security\AuthDecision $decision): Response
    {
        if ($decision->isThrottled()) {
            return V1Responder::problem($request, new Problem(ErrorCode::Throttled, $decision->reason, [], $decision->retryAfterSeconds));
        }
        if ($decision->isMisconfiguration()) {
            return V1Responder::problem($request, new Problem(ErrorCode::AuthMisconfigured, $decision->reason));
        }

        return V1Responder::problem($request, new Problem(
            ErrorCode::Unauthenticated,
            'Sign in to Tabularr, or send an API token as Authorization: Bearer.',
        ));
    }

    /**
     * Turn a rejected {@see \App\Web\Security\AuthDecision} into the right response for
     * the kind of client that asked. Three shapes reach these routes and each needs a
     * different rejection, or a stale session looks like a bug rather than a logout.
     *
     *  - A full page navigation gets a plain 302 to the login page.
     *  - An HTMX request gets a 401 plus `HX-Redirect`. The browser follows a 302
     *    transparently and swaps the login page into whatever fragment target the control
     *    declared, which puts a login form inside a modal.
     *  - A fetch() or JSON request gets a 401 with a machine-readable `code` and the login
     *    URL, which the global JS handler turns into a navigation.
     *
     * The misconfiguration case, where auth is enabled and there is no account, is a 503
     * rather than a challenge. There is nothing the visitor can do about it, and pointing
     * them at a login page that cannot work is worse than saying so.
     */
    private function rejectUnauthenticated(\DI\Container $container, Request $request, \App\Web\Security\AuthDecision $decision, string $cspNonce): Response
    {
        // A rate-limited Basic attempt gets a 429 rather than another WWW-Authenticate. A
        // challenge tells the browser to pop the prompt again, which is the retry the
        // limiter is refusing. It mirrors the login form's 429.
        if ($decision->isThrottled()) {
            $retryAfter = (string) $decision->retryAfterSeconds;
            if ($request->wantsJson() || $request->isHtmx()) {
                return Response::json(['ok' => false, 'error' => $decision->reason, 'code' => 'throttled'], 429)
                    ->withHeader('Retry-After', $retryAfter);
            }

            return (new Response($decision->reason, 429, ['Content-Type' => 'text/plain; charset=UTF-8']))
                ->withHeader('Retry-After', $retryAfter);
        }

        if ($decision->isMisconfiguration()) {
            if ($request->wantsJson() || $request->isHtmx()) {
                return Response::json(['ok' => false, 'error' => $decision->reason, 'code' => 'auth_misconfigured'], 503);
            }

            return $this->resolve($container, \App\Web\Services\NoAccountPage::class)->response($cspNonce);
        }

        if ($request->isHtmx()) {
            return (new Response('', 401, []))->withHeader('HX-Redirect', $decision->loginUrl);
        }

        if ($request->wantsJson()) {
            return Response::json([
                'ok'        => false,
                'error'     => $decision->reason,
                'code'      => 'unauthenticated',
                'login_url' => $decision->loginUrl,
            ], 401);
        }

        if ($decision->useBasicChallenge) {
            return (new Response('Authentication required.', 401, ['Content-Type' => 'text/plain; charset=UTF-8']))
                ->withHeader('WWW-Authenticate', 'Basic realm="' . AppVersion::NAME . '", charset="UTF-8"');
        }

        return Response::redirect($decision->loginUrl, 302);
    }

    /**
     * Records, at the start of a request, when this worker took it, and how long this worker sat
     * idle since its previous one, for {@see logRequestTiming()}.
     */
    private function noteRequestStart(): void
    {
        $this->takenAt = microtime(true);
        $now = hrtime(true) / 1_000_000_000;
        $this->idleBefore = $this->previousRequestAt === null ? null : $now - $this->previousRequestAt;
        $this->previousRequestAt = $now;
    }

    /**
     * Dispatches the request, and for one that may write, which is any request but a GET or a
     * HEAD, counts again the counts every page shows that read a table this request's own writes
     * changed, before the response goes, so a decision a person made shows in the top bar of the
     * next page. See {@see \App\Core\Database\Changes\OwnWrites}. A GET or a HEAD reads the
     * change marks once and gives them to every kept count it reads until it writes, see
     * {@see \App\Core\Database\Changes\ConnectionChangeProbe::holdingMarks()}.
     */
    private function dispatchSettlingOwnWrites(\DI\Container $container, Router $router, Request $request): ?Response
    {
        $method = strtoupper($request->getMethod());
        if ($method === 'GET' || $method === 'HEAD') {
            return $this->resolve($container, \App\Core\Database\Changes\ConnectionChangeProbe::class)->holdingMarks(static fn(): ?Response => $router->dispatch($request));
        }

        return $this->resolve($container, \App\Core\Database\Changes\OwnWrites::class)->settling(static fn(): ?Response => $router->dispatch($request));
    }

    private function logRequestTiming(\DI\Container $container, float $reqStart, Request $request, int $statusCode): void
    {
        $elapsed = ((hrtime(true) / 1_000_000_000) - $reqStart) * 1000;
        $path = $request->getPath();
        $waited = RequestTimingPolicy::waitedMs($request->getHeader(RequestTimingPolicy::ARRIVED_HEADER), $this->takenAt);
        if (!RequestTimingPolicy::isSlow($path, $elapsed, $waited)) {
            return;
        }

        $query = Cast::toString($_SERVER['QUERY_STRING'] ?? '');
        $uri = $path . ($query !== '' ? '?' . $query : '');
        $logger = $this->resolve($container, \App\Core\Logging\LoggerInterface::class);
        $recounts = $this->resolve($container, \App\Core\Database\Changes\SharedCounts::class);
        // The exact route, time, and status, which the Events row below leaves out, then how
        // long it waited for a busy worker, which worker served it, how long that worker sat
        // idle before it, and the kept values it counted again.
        $logger->log(RequestTimingPolicy::detailLevel(), RequestTimingPolicy::detailMessage(
            $elapsed,
            $request->getMethod(),
            // A sender may still put a token in the query string, and a log keeps none.
            \App\Core\Net\UrlRedactor::redact($uri),
            $statusCode,
            $waited,
            $this->resolve($container, \App\Core\Diagnostics\WorkerActivity::class)->workerId(),
            $this->idleBefore,
            $recounts->recounts(),
            $recounts->recountMilliseconds(),
        ), LogCategory::forClass(self::class));
        $sentence = SlowRequestNames::sentence($request->getMethod(), $path);
        if ($sentence === null) {
            return;
        }
        $logger->log(
            RequestTimingPolicy::eventLevel((hrtime(true) / 1_000_000_000) - $this->startedAt),
            $sentence,
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Lands the events this request or this start buffered. A worker that serves many requests
     * waits only briefly for runtime.db and keeps the events for its next flush while another
     * process holds it, because the flush runs on the thread that answers the next page. A
     * process that serves one request waits the whole busy timeout, because nothing flushes
     * after it, and so does a worker's last flush, see {@see flushEventsBeforeExit()}.
     */
    private function flushEvents(\DI\Container $container): void
    {
        $flusher = $this->resolve($container, \App\Core\Events\EventFlusher::class);
        if (FrankenPhpRuntime::isWorkerMode()) {
            $flusher->flushBetweenRequests();
            return;
        }
        $flusher->flush();
    }

    /**
     * Whether the worker ends its request loop after the request it just answered, which the idle
     * release asks so the worker's memory goes back to the operating system. FrankenPHP then starts
     * the worker's script again.
     */
    public function workerRestartAsked(): bool
    {
        return $this->booted && $this->resolve($this->bootstrap->getContainer(), \App\Core\Diagnostics\WorkerActivity::class)->restartAsked();
    }

    /**
     * Lands the events a worker still holds when its request loop ends, waiting the whole busy
     * timeout for runtime.db, because a flush between requests leaves its events in the buffer
     * while another process holds runtime.db and nothing flushes after this one.
     */
    public function flushEventsBeforeExit(): void
    {
        if (!$this->booted) {
            return;
        }
        $this->resolve($this->bootstrap->getContainer(), \App\Core\Events\EventFlusher::class)->flush();
    }

    /**
     * Per-request cleanup for FrankenPHP worker mode.
     *
     * Logger is a process-level static singleton. See Bootstrap. Every info, warning and
     * error call from every HTTP request appends to $jobLogBuffer, and only a CLI task run
     * consumes that buffer, through run.php calling flushJobLogBuffer(). In the web path it
     * is discarded at the end of each request, or it grows without bound.
     *
     * A full gc_collect_cycles() pass runs every N requests, to break the reference cycles
     * request-scoped objects such as Router closures and factory-created controllers leave
     * behind, which PHP's reference-counting GC would leave alive.
     */
    private function afterRequest(\DI\Container $container): void
    {
        $t0 = (hrtime(true) / 1_000_000_000);
        $this->requestCount++;

        // Discard the web-path log lines, because the job buffer means something only for
        // a CLI run.
        $this->resolve($container, \App\Core\Logging\TaskLogCapture::class)->resetJobBuffer();
        $this->flushEvents($container);

        // A share child kept for later requests exits when it has waited long enough, and this
        // thread reaps it here, so it does not stay a zombie.
        \App\Core\Files\DiskQuestions::endStaleChildren();

        // Publish a mem.summary Mercure event when worker memory has changed by at least
        // 1 MB. A static holds the last published value across requests in FrankenPHP
        // worker mode. It is skipped when Mercure is not configured.
        $this->maybePublishMemSummary($container);

        // Periodic full GC cycle to reclaim any reference-cycle objects.
        if ($this->requestCount % self::GC_EVERY_N_REQUESTS === 0) {
            gc_collect_cycles();
        }
        FreedHeap::giveBack();

        // Info, because a slow cleanup is a fact about this process for someone reading its
        // log, and nothing a person can act on from the Events page.
        $elapsed = ((hrtime(true) / 1_000_000_000) - $t0) * 1000;
        if ($elapsed > 50) {
            $this->resolve($container, \App\Core\Logging\LoggerInterface::class)->debug(
                sprintf('afterRequest took %.0fms (req=%s)', $elapsed, CountFormatter::format($this->requestCount)),
                LogCategory::forClass(self::class),
            );
        }
    }

    /**
     * Publish a Mercure mem.summary event when the app's memory changes by ≥1 MB.
     * The static $lastMb persists for the lifetime of the PHP worker process so
     * changes accumulate correctly in FrankenPHP worker mode.
     *
     * The figure is the app-wide total ({@see AppMemoryProbe}), which also removes a
     * flicker this had while it read `memory_get_usage()`: the configured workers each
     * had their own arena and their own $lastMb, so four unrelated values took turns
     * publishing to one topic and the widget jumped between them. Every worker now
     * observes the same process-level number.
     *
     * It reads what the probe already holds and never asks it to take a fresh reading. On
     * Windows a reading is a PowerShell process-table scan, and paying for one here put it
     * on the critical path of a request that never asked for the number.
     * {@see AppMemoryProbe::cachedSnapshot()} has the measurement and what it cost.
     */
    private function maybePublishMemSummary(\DI\Container $container): void
    {
        static $lastMb = -1.0;
        /** @var float $lastMb */

        $snapshot = $this->resolve($container, AppMemoryProbe::class)->cachedSnapshot();
        if ($snapshot === null) {
            return;
        }

        $currentMb = $snapshot->totalBytes / 1048576;

        // Seed on first call; publish on subsequent ≥1 MB changes.
        if ($lastMb < 0.0) {
            $lastMb = $currentMb;
            return;
        }

        if (abs($currentMb - $lastMb) < 1.0) {
            return;
        }

        $lastMb = $currentMb;

        $formatted = $this->resolve($container, ByteFormatter::class)->formatCompact($snapshot->totalBytes);

        try {
            $publisher = $this->resolve($container, MercurePublisher::class);
            $publisher->publish(MercureTopics::mem(), MemSummaryEvent::make($formatted)->toArray())->log($this->resolve($container, \App\Core\Utils\ResultHandler::class), __METHOD__);
        } catch (\Throwable) {
            // Mercure is not configured, so skip.
            $this->resolve($container, \App\Core\Logging\LoggerInterface::class)->debug('Failed to publish memory summary via Mercure', LogCategory::forClass(self::class));
        }
    }

    /**
     * The router with every controller, built once in a worker and reused for each request after,
     * so a poll or a status check makes no route closures and no controllers.
     *
     * Building it resolves every controller from the container, which took about 550 ms of a new
     * worker's first page on Windows and is the same for every request, so a worker in worker mode
     * builds it in {@see warmWorker()} before it takes a request. A process that serves one request,
     * and a worker that booted while a migration was pending, build it on their first request.
     */
    private function router(Container $container): Router
    {
        if ($this->cachedRouter !== null) {
            return $this->cachedRouter;
        }
        $began = hrtime(true);
        $router = $this->resolve($container, Router::class);
        RouteTable::register(
            $router,
            $this->resolve($container, MediaTableController::class),
            $this->resolve($container, MediaDetailController::class),
            $this->resolve($container, MediaTreeController::class),
            $this->resolve($container, MediaTablePresetController::class),
            $this->resolve($container, LibraryController::class),
            $this->resolve($container, \App\Web\Controllers\ConnectionsController::class),
            $this->resolve($container, \App\Web\Controllers\LibraryStatsController::class),
            $this->resolve($container, LibraryMaintenanceController::class),
            $this->resolve($container, ImportController::class),
            $this->resolve($container, UploadController::class),
            $this->resolve($container, ReceivedSubtitleController::class),
            $this->resolve($container, SettingsController::class),
            $this->resolve($container, \App\Web\Controllers\SettingsSaveController::class),
            $this->resolve($container, \App\Web\Controllers\SettingsToolsController::class),
            $this->resolve($container, \App\Web\Controllers\SettingsDirectoryController::class),
            $this->resolve($container, VersionTagSettingsController::class),
            $this->resolve($container, SettingsBackupController::class),
            $this->resolve($container, ExtensionGroupsController::class),
            $this->resolve($container, \App\Web\Controllers\OpeningRulesController::class),
            $this->resolve($container, \App\Web\Controllers\WatchHistoryController::class),
            $this->resolve($container, TasksController::class),
            $this->resolve($container, TaskPartialsController::class),
            $this->resolve($container, \App\Web\Controllers\MediaArtworkController::class),
            $this->resolve($container, \App\Web\Controllers\PersonPhotoController::class),
            $this->resolve($container, \App\Web\Controllers\IconProxyController::class),
            $this->resolve($container, \App\Web\Controllers\ConnectionPathMappingController::class),
            $this->resolve($container, FileActionsController::class),
            $this->resolve($container, FileServeController::class),
            $this->resolve($container, FileStreamController::class),
            $this->resolve($container, FileSubtitleController::class),
            $this->resolve($container, \App\Web\Controllers\FileCompareController::class),
            $this->resolve($container, FileMediaInfoController::class),
            $this->resolve($container, FileDialogController::class),
            $this->resolve($container, SelectionTrashController::class),
            $this->resolve($container, FolderPickerController::class),
            $this->resolve($container, PathNavController::class),
            $this->resolve($container, PathListController::class),
            $this->resolve($container, PathActionController::class),
            $this->resolve($container, TitleActionController::class),
            $this->resolve($container, \App\Web\Controllers\TriggerHookController::class),
            $this->resolve($container, ApiTokenController::class),
            $this->resolve($container, \App\Web\Controllers\ScheduleController::class),
            $this->resolve($container, \App\Web\Controllers\TaskPresetPageController::class),
            $this->resolve($container, \App\Web\Controllers\TriggerController::class),
            $this->resolve($container, \App\Web\Controllers\ScriptTaskController::class),
            $this->resolve($container, \App\Web\Controllers\TrackEditorController::class),
            $this->resolve($container, \App\Web\Controllers\TrackPresetController::class),
            $this->resolve($container, ReleaseInfoController::class),
            $this->resolve($container, \App\Web\Controllers\SubtitleManagerController::class),
            $this->resolve($container, \App\Web\Controllers\AuthController::class),
            $this->resolve($container, \App\Web\Controllers\PowerController::class),
            $this->resolve($container, \App\Web\Controllers\DesktopOpenController::class),
            $this->resolve($container, \App\Web\Controllers\TrayActivityController::class),
            $this->resolve($container, \App\Web\Controllers\SecurityController::class),
            $this->resolve($container, \App\Web\Controllers\SettingsLogsController::class),
            $this->resolve($container, \App\Web\Controllers\SettingsEventsController::class),
            $this->resolve($container, \App\Web\Controllers\SettingsTrashController::class),
            $this->resolve($container, \App\Web\Controllers\SettingsStatusController::class),
            $this->resolve($container, \App\Web\Controllers\SettingsSearchController::class),
            $this->resolve($container, \App\Web\Controllers\SettingsKeyboardController::class),
            $this->resolve($container, \App\Web\Controllers\SystemMemoryApiController::class),
            $this->resolve($container, \App\Web\Controllers\SystemMemoryController::class),
            $this->resolve($container, \App\Web\Controllers\PlayerPreferencesController::class),
            $this->resolve($container, TitleTagController::class),
            $this->resolve($container, \App\Web\Controllers\TitleTagPageController::class),
            $this->resolve($container, \App\Web\Controllers\TitleTagSyncController::class),
            $this->resolve($container, \App\Web\Controllers\TitleTagEditorController::class),
            $this->resolve($container, \App\Web\Controllers\StagedFilesController::class),
            $this->resolve($container, \App\Web\Controllers\StagedFilesPageController::class),
            $this->resolve($container, \App\Web\Services\MigrationGate::class),
            $this->resolve($container, \App\Web\Controllers\SubtitleApplyController::class),
            $this->resolve($container, \App\Web\Controllers\SubtitlePreviewController::class),
            $this->resolve($container, \App\Web\Controllers\SubtitleWaveformController::class),
            $this->resolve($container, \App\Web\Controllers\SubtitleCueImagesController::class),
            $this->resolve($container, \App\Web\Controllers\WorkFolderController::class),
            $this->resolve($container, \App\Web\Controllers\ValueCatalogController::class),
            $this->resolve($container, \App\Web\Controllers\StyleRangeController::class),
            $this->resolve($container, \App\Web\Controllers\TaskPinsController::class),
            $this->resolve($container, \App\Web\Controllers\MediaTitleFolderChoicesController::class),
            $this->resolve($container, \App\Web\Controllers\MatcherCalibrationController::class),
            $this->resolve($container, \App\Web\Controllers\NoticeController::class),
            $this->resolve($container, \App\Web\Controllers\MediaLocationController::class),
            $this->resolve($container, \App\Web\Api\V1\Controllers\SpecController::class),
            $this->resolve($container, \App\Web\Api\V1\Controllers\SystemController::class),
            $this->resolve($container, \App\Web\Api\V1\Controllers\TasksController::class),
            $this->resolve($container, \App\Web\Api\V1\Controllers\JobsController::class),
            $this->resolve($container, \App\Web\Api\V1\Controllers\TriggersController::class),
            $this->resolve($container, \App\Web\Api\V1\Controllers\JobOutputController::class),
            $this->resolve($container, \App\Web\Api\V1\Controllers\LibraryController::class),
            $this->resolve($container, \App\Web\Api\V1\Controllers\TitleController::class),
            $this->resolve($container, \App\Web\Api\V1\Controllers\VolumeController::class),
            $this->resolve($container, \App\Web\Api\V1\Controllers\FileController::class),
            $this->resolve($container, \App\Web\Api\V1\Controllers\TagController::class),
            $this->resolve($container, \App\Web\Api\V1\Controllers\EventController::class),
            $this->resolve($container, \App\Web\Api\V1\Controllers\ConnectionController::class),
            $this->resolve($container, \App\Web\Api\V1\Controllers\TaskPresetsController::class),
            $this->resolve($container, \App\Web\Api\V1\Controllers\FilterPresetController::class),
            $this->resolve($container, \App\Web\Controllers\HelpController::class),
            $this->resolve($container, \App\Web\Controllers\NotificationController::class),
            $this->resolve($container, \App\Web\Controllers\ProviderMatchController::class),
            $this->resolve($container, \App\Web\Controllers\EpisodeOrderController::class),
            $this->resolve($container, \App\Web\Controllers\MetadataChoicesController::class),
            $this->resolve($container, \App\Web\Controllers\SetEpisodeOrderController::class),
            $this->resolve($container, \App\Web\Controllers\LibraryPathMetadataController::class),
            $this->resolve($container, \App\Web\Controllers\ClaimController::class),
            $this->resolve($container, \App\Web\Controllers\ConnectionAutofillController::class),
            $this->resolve($container, \App\Web\Controllers\ConnectionDataController::class),
            $this->resolve($container, \App\Web\Controllers\SetupController::class),
            $this->resolve($container, \App\Web\Controllers\SetupConnectionsController::class),
            $this->resolve($container, \App\Web\Controllers\SetupFirstScanController::class),
            $this->resolve($container, \App\Web\Controllers\SetupLibrariesController::class),
            $this->resolve($container, \App\Web\Controllers\FolderEventsController::class),
            $this->resolve($container, \App\Web\Controllers\TitleHistoryController::class),
            $this->resolve($container, \App\Web\Controllers\OnlinePresetController::class),
            $this->resolve($container, \App\Web\Controllers\PresetBrowserController::class),
            $this->resolve($container, \App\Web\Controllers\PresetFlowController::class),
            $this->resolve($container, \App\Web\Controllers\ExclusionPreviewController::class),
            $this->resolve($container, \App\Web\Controllers\NewSubtitlesSettingsController::class),
            $this->resolve($container, \App\Web\Controllers\MetadataLockController::class),
            $this->resolve($container, \App\Web\Controllers\PlexProviderController::class),
            $this->resolve($container, \App\Web\Controllers\PlexProviderSettingsController::class),
            $this->resolve($container, \App\Web\Controllers\PlexmatchController::class),
            $this->resolve($container, \App\Web\Controllers\MetadataSettingsController::class),
            $this->resolve($container, \App\Web\Controllers\TitleTagStarterController::class),
            $this->resolve($container, \App\Web\Controllers\TitleTagSetController::class),
            $this->resolve($container, \App\Web\Setup\NewInstallLanding::class),
            $this->resolve($container, \App\Web\Controllers\NewSubtitlesController::class),
            $this->resolve($container, \App\Web\Controllers\TopbarController::class),
            $this->resolve($container, \App\Web\Services\Files\CurrentFile::class),
        );

        $this->cachedRouter = $router;
        $this->resolve($container, \App\Core\Logging\LoggerInterface::class)->debug(
            sprintf('Built the router and its controllers in %d ms.', intdiv(hrtime(true) - $began, 1_000_000)),
            LogCategory::forClass(self::class),
        );

        return $router;
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    private function resolve(Container $c, string $id): object
    {
        /** @var T */
        return $c->get($id);
    }


    private function ensureWebArgv(): void
    {
        if (!isset($GLOBALS['argv']) || !is_array($GLOBALS['argv']) || count($GLOBALS['argv']) === 0) {
            $GLOBALS['argv'] = ['web/index.php'];
        }
    }

    private function ensureSessionStarted(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE && session_id() !== '') {
            return;
        }

        $savePath = $this->resolveWritableSessionSavePath((string) ini_get('session.save_path'));
        if ($savePath !== null && $savePath !== '') {
            session_save_path($savePath);
        }

        if (session_status() !== PHP_SESSION_ACTIVE) {
            $this->applySessionCookiePolicy();
            $incoming = $_COOKIE[session_name()] ?? '';
            // PHP starts a session on a disk with no free block, because it creates the file
            // empty, and loses it when it writes the file at the end, so a new one is refused first.
            if (SessionStartFailure::refusesNewSession(is_string($incoming) ? $incoming : '', @disk_free_space((string) ini_get('session.save_path')))) {
                throw new \RuntimeException('Could not start PHP session (session.save_path=' . ini_get('session.save_path') . '). No space left on device: less than a megabyte is free there.');
            }
            $warning = '';
            set_error_handler(static function (int $level, string $text) use (&$warning): bool {
                $warning .= ($warning === '' ? '' : ' ') . $text;

                return true;
            });
            try {
                $started = session_start();
            } finally {
                restore_error_handler();
            }
            if (!$started || session_id() === '') {
                $path = (string) ini_get('session.save_path');
                throw new \RuntimeException('Could not start PHP session (session.save_path=' . $path . ').' . ($warning === '' ? '' : ' ' . $warning));
            }
            // Strict mode answers an unknown id with a new one, so a changed id is a new session.
            $this->sessionIsNew = !is_string($incoming) || $incoming === '' || $incoming !== session_id();
        }
    }

    /**
     * Whether this request is the claim page of an install already claimed.
     *
     * Its claim form needs a session for its token only while the install waits. Once it is
     * claimed the page is a redirect that keeps nothing, so it starts no session.
     */
    private function isClaimPageWithNothingToClaim(Container $container, Request $request): bool
    {
        return $request->getPath() === \App\Web\Security\ClaimGate::CLAIM_PATH
            && !$this->resolve($container, \App\Web\Security\ClaimGate::class)->isPending();
    }

    /**
     * Deletes a session minted for this request when nobody signed in to it.
     *
     * Every refused request and every sign-in page view would otherwise leave a file, and one
     * client asking fast enough fills the disk with them. A session that existed before this
     * request, or that a sign-in just filled, is kept.
     */
    private function discardSessionNobodySignedInTo(): void
    {
        if (!$this->sessionIsNew || session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        if (isset($_SESSION[\App\Auth\SessionLifetime::KEY_USER_ID])) {
            return;
        }

        $name = session_name();
        $params = session_get_cookie_params();
        session_destroy();
        $_SESSION = [];
        $this->sessionIsNew = false;
        if ($name !== false && !headers_sent()) {
            setcookie($name, '', [
                'expires'  => 1,
                'path'     => $params['path'],
                'domain'   => $params['domain'],
                'secure'   => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'],
            ]);
        }
    }

    /**
     * Drops the PHP session lock before a read-only request is routed.
     *
     * PHP holds one `flock()` on the session file for the whole request. This deployment
     * runs two FrankenPHP worker threads, so a single slow GET stops the app rather than
     * degrading it. The slow request pins one thread and its session lock pins the other
     * inside `session_start()`, and every route, `/api/health` included, queues behind a
     * page nobody is waiting on. That is the shape of the outage where the journal caught
     * both threads dying together, one on the query and
     * one on `session_start()`.
     *
     * Fixing the query that was slow does not fix this. Any later slow read reproduces it,
     * so the amplifier is worth closing on its own.
     *
     * It is safe for GET and HEAD in particular. Closing the session ends writes, and
     * `$_SESSION` stays readable, which is all a render does with it. Everything that
     * writes has already run or cannot run here.
     *
     *  - `AuthGuard` above stamps `last_seen`, before this line.
     *  - Sign-in and sign-out rotate the session, and both `/login` and `/logout` are POST.
     *  - {@see \App\Web\Security\CsrfService::ensureSessionToken()} creates the token if
     *    it is missing and is called during render, after this point, so a first visit
     *    mints a token the close discards and the next POST fails CSRF. Calling it here
     *    forces that one write while the lock is held, and every later call reads the value
     *    it persisted.
     *  - {@see \App\Web\Services\ConnectionSignInSessions::prune()} drops the connection
     *    sign-ins and keys whose hour is up, right before this line, where the drop still
     *    persists. Ending them on their services runs after the response.
     *
     * An unsafe method keeps the lock for its whole request, which is what serializes two
     * concurrent writes to the same session and does not change.
     *
     * The per-controller
     * {@see \App\Web\Controllers\TitleTagController::releaseSessionLock()} pattern stays
     * valid for a POST that does heavy work after its CSRF check. This removes the need to
     * repeat it on every read path.
     */
    private function releaseSessionLockForSafeMethod(Container $container, Request $request): void
    {
        $method = strtoupper($request->getMethod());
        if ($method !== 'GET' && $method !== 'HEAD') {
            return;
        }

        // The sign-in page's form carries a token of its own, so a session minted to show it
        // holds nothing and is deleted rather than kept. So is one of a program that asks for a
        // path nothing answers, as Plex does of a provider's address that was replaced.
        if ($request->getPath() === '/login' || ($this->sessionIsNew && $request->wantsJson() && $this->nothingAnswers($request))) {
            $this->discardSessionNobodySignedInTo();
        }

        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }

        $this->resolve($container, \App\Web\Security\CsrfService::class)->ensureSessionToken();
        $this->closeSession($container);
    }

    /** Whether no route answers the path, as of an address of the Tabularr Metadata Provider that is not its own. */
    private function nothingAnswers(Request $request): bool
    {
        return $request->getPath() === \App\Core\Net\SecretPath::PREFIX
            ? !$request->hasAcceptedSecretPath()
            : $this->cachedRouter?->allowedMethods($request->getPath()) === [];
    }

    /**
     * Per-request backstop that keeps the background runner (scheduling + filesystem
     * watching) alive: launch one if its lease is stale. The supervisor self-throttles
     * at most once per 60 seconds per worker, so this is near-free on the hot request path
     * and the process starts, and self-heals after a crash, with no deployment
     * configuration on any platform, whether a Linux service, Docker or a Windows
     * executable. A host that cannot watch still gets a runner, because the watch duty
     * inside it goes dormant and scheduling carries on.
     *
     * It is called from here, after the session lock is released. This is the one thing on
     * the request path that spawns a process which never exits, and that took a live
     * server down completely. The child inherits the descriptors this process holds, one of
     * which is the session file PHP has an exclusive `flock()` on, and because the lock
     * belongs to the open file description rather than the process, the runner holding an
     * inherited copy keeps it locked forever. Every later request for that session then
     * blocked inside `session_start()`, before any logging, so the server accepted TCP,
     * answered nothing and wrote not one line explaining why.
     *
     * {@see \App\Core\Background\BackgroundLauncher} closes the descriptors in the child,
     * which is the fix that holds for every request method. This placement is the second
     * layer. For GET and HEAD, the requests that wedged the box, there is no lock left to
     * leak by the time this line runs. An unsafe method still holds one, so neither layer
     * is redundant.
     *
     * Being past {@see \App\Web\Security\AuthGuard} follows from that, and a rejected
     * request no longer keeps the runner alive. `/login` is public and reaches this line,
     * so an unattended box sitting on its login screen still self-heals.
     */
    private function ensureBackgroundRunner(Container $container): void
    {
        $resultHandler = $this->resolve($container, \App\Core\Utils\ResultHandler::class);
        $this->resolve($container, \App\Core\Background\BackgroundSupervisor::class)
            ->ensureRunning()
            ->log($resultHandler, __METHOD__);
    }

    /**
     * PHP reads the session-cookie attributes at session_start() time, so they are set
     * here rather than left to php.ini, which defaults `cookie_httponly` to off and sends
     * no SameSite. Both defaults matter more on this deployment than elsewhere, because
     * cookies are scoped by host and never by port, so every service sharing this hostname,
     * such as Sonarr on 8989, Radarr on 7878, Lidarr on 8686 and Grafana, sits in one
     * cookie jar with this app. A non-HttpOnly PHPSESSID is therefore readable by script
     * running on any of them.
     *
     * `secure` is derived rather than pinned on. The app is served over plain HTTP today,
     * and a Secure cookie on an http:// origin is dropped outright, which breaks every
     * session. It turns itself on behind TLS.
     */
    private const string SESSION_COOKIE_NAME = 'tabularr_session';

    /**
     * The session cookie's name on this install: the app's name with eight hex digits of its data
     * root. Two installs on one host name, such as two ports of one machine, keep a session each,
     * because a cookie is scoped by host and never by port, and with one name each install's
     * strict mode would replace the other's session at every visit.
     */
    public static function sessionCookieName(): string
    {
        return self::SESSION_COOKIE_NAME . '_' . AppDataRoot::cookieSuffix();
    }

    private function applySessionCookiePolicy(): void
    {
        // A name of this install's own, rather than PHPSESSID.
        //
        // Cookies on this host are scoped by host and never by port, so every service
        // sharing this hostname sits in one jar with this app. Two of them under one name
        // are one cookie, and whichever wrote last wins: signing in to another PHP service,
        // or opening another install of this app, on the same host would replace this
        // install's session id. SessionAuthenticator already reads session_name() rather
        // than the literal, so this is the only place the name is decided.
        session_name(self::sessionCookieName());

        // Both are read at session_start() and both default the wrong way for this app.
        //
        // use_strict_mode makes PHP refuse a session id it never issued and mint a fresh
        // one instead. Without it, a page on any service in the shared cookie jar can plant
        // an id of its choosing, wait for the user to sign in, and hold a cookie for the
        // authenticated session. SessionAuthenticator::establish() regenerates the id at
        // sign-in, which closes that specific path, and this closes the rest of it.
        //
        // use_only_cookies stops PHP from accepting a session id out of the URL, which
        // would otherwise leak into a Referer, a bookmark, a shared link and the access
        // log.
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');

        // SessionFileSweeper is the one collector of session files, so PHP's own collector
        // stays off.
        //
        // The bundled FrankenPHP loads no php.ini, and PHP's defaults run a collection on
        // one `session_start()` in a hundred that deletes every session idle for 24
        // minutes. A tab that only listens to Mercure sends no request, so under those
        // defaults it loses its session and its CSRF token after 24 quiet minutes.
        ini_set('session.gc_probability', '0');

        // SessionFileSweeper reads each file through SessionDataDecoder, which knows this
        // format alone. It is PHP's default, set here so a php.ini cannot change it.
        ini_set('session.serialize_handler', 'php');

        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'domain'   => '',
            'secure'   => $this->isHttpsRequest(),
            'httponly' => true,
            // Lax, not Strict: the app is navigated to from other tools on the same host
            // and a Strict cookie would drop the session on those top-level links.
            // Cross-site POSTs stay cookie-less either way, which is the CSRF case
            // CsrfService already defends independently.
            'samesite' => 'Lax',
        ]);
    }

    /**
     * It goes through {@see ForwardedProto}, the one reader of `X-Forwarded-Proto` in the
     * app, so this check has a single owner.
     *
     * It takes the variant without the trusted-proxy list. The config schema refusal runs
     * before `Config` exists, and the session cookie keeps `Secure` behind a proxy nobody
     * listed. See that method's docblock for why the residual is bounded.
     */
    private function isHttpsRequest(): bool
    {
        /** @var array<string, mixed> $server */
        $server = $_SERVER;

        return ForwardedProto::isHttpsBeforeTrustPolicyIsReadable($server);
    }

    private function resolveWritableSessionSavePath(string $configuredPath): ?string
    {
        $candidates = [];
        $normalizedConfigured = trim(explode(';', $configuredPath, 2)[0] ?? '');
        if ($normalizedConfigured !== '') {
            $candidates[] = $normalizedConfigured;
        }

        $runtimeSessionsPath = AppDataRoot::runtimeDir() . DIRECTORY_SEPARATOR . AppDataRoot::SESSIONS_FOLDER;
        $candidates[] = $runtimeSessionsPath;

        $tempPath = rtrim((string) sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'scripts-sessions';
        $candidates[] = $tempPath;

        foreach ($candidates as $candidate) {
            if ($this->ensureWritableDirectory($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function ensureWritableDirectory(string $path): bool
    {
        if ($path === '') {
            return false;
        }

        if (!is_dir($path)) {
            if (!@mkdir($path, 0775, true) && !is_dir($path)) {
                return false;
            }
        }

        return $this->keepsOwnSessionFiles($path);
    }

    /**
     * Whether this process can write a file in `$path` and the file stays its own, which PHP's
     * session handler needs to read the file back. An NFS export that squashes every client to
     * one uid fails this while every other write works, and every page then answered 500. It is
     * asked by a write, because is_writable() answers no for a folder on a Windows share that
     * takes writes. A yes, a file another account owns, and a refused delete are kept for the
     * process, because the last two need a permission change, and a refused delete leaves a
     * file each time. A failed write is asked again on the next request, because a full disk or
     * a share that went away comes back without one.
     */
    private function keepsOwnSessionFiles(string $path): bool
    {
        if (isset(self::$sessionPathOwnership[$path])) {
            return self::$sessionPathOwnership[$path];
        }
        $probe = (new ServerMemoizedWriteProbe())->probe($path, requireOwnership: true);
        if ($probe->isWritable() || $probe->status === WriteProbeStatus::NotOwned || $probe->refusesDelete()) {
            self::$sessionPathOwnership[$path] = $probe->isWritable();
        }

        return $probe->isWritable();
    }
}

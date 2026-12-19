<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Database\Migration\MigrationRunnerLauncher;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\MigrationStatus;
use App\Core\Files\AppDiskSpace;
use App\Core\Files\AppStorageVerdict;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogPaths;
use App\Core\Logging\LogText;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\NameMark;
use App\Tools\Provisioning\GoingBack;
use App\Tools\Provisioning\HostPackageManager;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Templating\ViewRenderer;

/**
 * Holds normal traffic back while the schema is being migrated, after a migration failed,
 * or while the database is older than the oldest schema this release migrates.
 *
 * A half-migrated database must not serve. Carrying on means
 * {@see \App\Core\Database\Migration\SchemaMigrator} logs the failed step, leaves
 * `user_version` unstamped and returns, boot continues, and the app serves every request
 * against a schema some of the code no longer matches. A user then sees an app that mostly
 * works, with unexplained 500s from whatever touched the missing column and no way to
 * connect them to the cause. This is the case where refusing is the kinder answer, because
 * a clear page beats a working-looking app that is wrong.
 *
 * It runs first in {@see \App\Web\WebKernel::dispatchRequest()}, before the settings
 * hydrator, the supervisors and {@see \App\Web\Security\AuthGuard}. Each of those reads
 * the database, and the guard reads the `users` table, so a guard-first order touches the
 * schema this gate protects. It also means the gate cannot use anything the app populates
 * per request, so it renders through layout-gate.php, whose only inputs are files on disk.
 *
 * Two routes still answer. `/migration-status` lets the page poll, and `/api/health` lets
 * an external monitor see a degraded but answering service rather than a black hole. While
 * the gate is closed this class serves both itself rather than letting them fall through to
 * the router. Falling through is the entire request pipeline: the settings hydrator, the
 * one-time {@see \App\Web\Services\WebRuntimeBootstrapper} bootstrap, whose config sync
 * and preset seeding are writes, and two supervisors that spawn processes, all of them run
 * against the mid-migration schema and triggered by the gate page's own two-second poll.
 * Serving from here keeps the promise that while gated, nothing but a state file is
 * read. The one thing a held request does besides is ask
 * {@see MigrationRunnerLauncher} for the runner while the state says a migration is running,
 * which reads the migration lock and the record of the last start, and no table.
 */
final class MigrationGate
{
    /** How often the gate page reloads itself when JavaScript is unavailable. */
    private const int META_REFRESH_SECONDS = 10;

    /** Where Try Again on the page of a stopped update posts. */
    public const string TRY_AGAIN_PATH = '/migration-try-again';

    public function __construct(
        private readonly MigrationState    $state,
        private readonly ViewRenderer      $viewRenderer,
        private readonly LoggerInterface   $logger,
        private readonly AppStorageVerdict $storage,
        private readonly MigrationRunnerLauncher $runnerLauncher,
        private readonly AppDiskSpace $disk,
    ) {}

    /**
     * The page this request must get instead of the app, or null to carry on as normal.
     *
     * The nonce is an argument because this gate runs before
     * {@see \App\Web\Services\WebRuntimeBootstrapper::beginRequest()}, which is what
     * publishes the `cspNonce` template global every other page reads. Without it the gate
     * renders `<style nonce="">` against a policy naming a real nonce, the browser refuses
     * the whole cascade, and the page shown when the app is already in trouble arrives as
     * unstyled serif text with its status poll refused too.
     *
     * `$mayReadDetails` says whether this visitor may read the text of a failure, which can
     * name folders on this computer, as {@see \App\Web\Security\MigrationGateVisitor} decides.
     * It is asked only for a page that has such text, and without it nobody reads the text.
     *
     * @param ?\Closure(): bool $mayReadDetails
     */
    public function blockingResponse(Request $request, string $cspNonce, ?\Closure $mayReadDetails = null): ?Response
    {
        $snapshot = $this->state->read();
        if (!$snapshot->status->blocksRequests()) {
            return null;
        }

        // A restore of a backup from an older version hands its migration off once, from a
        // process that is past its start, so nothing else would start a runner that was held
        // back then or that ended before it finished. The launcher looks at the migration lock
        // and at the record of the last start, and starts nothing while either says one is up.
        if ($snapshot->status === MigrationStatus::Running) {
            $revived = $this->runnerLauncher->ensureRunning();
            if ($revived->isFailure()) {
                $this->logger->error($revived->getMessage(), LogCategory::forClass(self::class));
            }
        }

        // The two endpoints that must keep answering are answered here, from the file this
        // method already read, and never by returning null, which sends them through the
        // hydrator, the one-time worker bootstrap and the supervisors. See the class
        // docblock. When the gate is open they are ordinary routes.
        $path = $request->getPath();
        if ($path === '/migration-status') {
            return $this->statusResponse();
        }
        if ($path === '/api/health') {
            return $this->healthResponse();
        }
        // Who may read the text of a failure may also go back or try again, so the page of a
        // stopped update asks once, and only that page asks.
        $mayAct = $snapshot->status === MigrationStatus::Stopped && $mayReadDetails !== null && $mayReadDetails();
        if ($path === self::TRY_AGAIN_PATH && $request->isMethod('POST')) {
            return $this->tryAgain($request, $mayAct);
        }

        // A machine client gets the facts, not a page. HTMX is included: a fragment
        // request that swapped a full gate document into a table cell would be worse
        // than useless, and the JSON at least reaches the console.
        if ($request->wantsJson() || $request->isHtmx() || str_starts_with($path, '/api/') || str_starts_with($path, '/ui/')) {
            // Notice, because the start already reported the state once at warning or above,
            // and an open tab polling the API would otherwise add a warning per request.
            $this->logger->notice(sprintf(
                'Refused %s while migration state is %s (v%d → v%d).',
                LogText::path($path),
                $snapshot->status->value,
                $snapshot->currentVersion,
                $snapshot->targetVersion,
            ), LogCategory::forClass(self::class));

            return Response::json([
                'ok'    => false,
                'error' => match ($snapshot->status) {
                    MigrationStatus::Failed => 'The database schema update failed; Tabularr is not serving requests.',
                    MigrationStatus::Stopped => 'The database schema update stopped after its tries; Tabularr is not serving requests.',
                    MigrationStatus::TooOld => 'The database is older than this release updates; Tabularr is not serving requests.',
                    MigrationStatus::TooNew => 'The database comes from a newer release; Tabularr is not serving requests.',
                    MigrationStatus::NotBackedUp => NameMark::fromStars('*The database was not updated*, because its backup could not be made; Tabularr is not serving requests.'),
                    default                 => 'The database is being updated.',
                },
                'code'  => 'migration_' . $snapshot->status->value,
                'state' => $snapshot->toPublicArray(),
            ], 503);
        }

        // The text of a failure is shown only to a visitor who may read it, and the visitor is
        // asked only when there is text, so the progress page never reads a session.
        $readsError = $snapshot->error !== '' && ($mayAct || ($snapshot->status !== MigrationStatus::Stopped && $mayReadDetails !== null && $mayReadDetails()));
        $goingBack = $mayAct && $snapshot->previousVersion !== '' ? GoingBack::forHost(HostPackageManager::forThisHost()) : null;
        $content = $this->viewRenderer->render('pages/migration.php', [
            'status'        => $snapshot->status->value,
            'stepLine'      => $snapshot->stepLine(),
            'percent'       => $snapshot->progressPercent(),
            'stepLabel'     => $snapshot->stepLabel,
            'error'         => $readsError ? $snapshot->error : '',
            'errorHidden'   => $snapshot->error !== '' && !$readsError,
            'fromVersion'   => $snapshot->currentVersion,
            'targetVersion' => $snapshot->targetVersion,
            'oldestVersion' => $snapshot->oldestVersion,
            'updateBackup'  => $snapshot->updateBackup,
            'backupSkipped' => $snapshot->backupSkipped,
            // A partly updated database goes on without a new backup, so the failure page says
            // when the one it names is no longer where the update left it.
            'updateBackupGone' => $snapshot->status === MigrationStatus::Failed && $snapshot->updateBackup !== ''
                && !is_file(WindowsLongPath::forPhp($snapshot->updateBackup)),
            // The file name rather than a full path: resolving the log directory means
            // reading config, and this page may not depend on the app being able to.
            'logPath'       => LogPaths::mainLogFilename(),
            'cspNonce'      => $cspNonce,
            'tries'         => $snapshot->tries,
            'mayAct'        => $mayAct,
            'previousVersion' => $mayAct ? $snapshot->previousVersion : '',
            'goingBack'     => $goingBack?->instruction($snapshot->previousVersion),
            'tryAgainPath'  => self::TRY_AGAIN_PATH,
            'returnPath'    => self::returnPath($request),
        ]);

        $html = $this->viewRenderer->render('layout-gate.php', [
            'pageTitle'      => match ($snapshot->status) {
                MigrationStatus::Failed => 'Database update failed',
                MigrationStatus::Stopped => 'Database update stopped',
                MigrationStatus::TooOld => 'Database too old',
                MigrationStatus::TooNew => 'Database from a newer release',
                MigrationStatus::NotBackedUp => 'Database not updated',
                default                 => 'Updating the database',
            },
            'contentHtml'        => $content,
            'refreshSeconds' => self::META_REFRESH_SECONDS,
            'cspNonce'       => $cspNonce,
        ]);

        // 503 with Retry-After, so this reads correctly to a reverse proxy and an uptime
        // monitor as well as to a person: the service is temporarily unavailable, not
        // broken and not gone.
        return Response::html($html, 503)
            ->withHeader('Retry-After', (string) self::META_REFRESH_SECONDS)
            ->withHeader('Cache-Control', 'no-store');
    }

    /**
     * Starts the tries of a stopped update again for a visitor who may act on the page, and sends
     * the browser back to the page it was on, which then shows the update running. A post from
     * another site is refused, because the session cookie alone would let it through.
     */
    private function tryAgain(Request $request, bool $mayAct): Response
    {
        $origin = (string) $request->getHeader('Origin', '');
        $site = (string) $request->getHeader('Sec-Fetch-Site', '');
        $sameOrigin = $site !== 'cross-site' && $site !== 'same-site'
            && ($origin === '' || parse_url($origin, PHP_URL_HOST) . (parse_url($origin, PHP_URL_PORT) !== null ? ':' . parse_url($origin, PHP_URL_PORT) : '') === (string) $request->getHeader('Host', ''));
        if (!$mayAct || !$sameOrigin) {
            // The answer has no stylesheet, so it holds the words alone.
            return Response::html(NameMark::plain(NameMark::fromStars('*Try Again* is for a browser that may read why the update stopped.')), 403)->withHeader('Cache-Control', 'no-store');
        }
        if ($this->state->tryAgain()) {
            $this->logger->notice(NameMark::fromStars('A person chose *Try Again* on the page of the stopped update, so the update starts its tries again.'), LogCategory::forClass(self::class));
            $started = $this->runnerLauncher->ensureRunning();
            if ($started->isFailure()) {
                $this->logger->error($started->getMessage(), LogCategory::forClass(self::class));
            }
        }

        return Response::redirect(self::returnPath($request), 303)->withHeader('Cache-Control', 'no-store');
    }

    /** The page the visitor is on, which Try Again comes back to, or the start page. */
    private static function returnPath(Request $request): string
    {
        $back = $request->getStringInput('back', $request->getPath());

        return str_starts_with($back, '/') && !str_starts_with($back, '//') && $back !== self::TRY_AGAIN_PATH && !str_contains($back, '\\') ? $back : '/';
    }

    /** The state as JSON, for the gate page's poll. Reads a file; never the database. */
    public function statusResponse(): Response
    {
        return Response::json($this->state->read()->toPublicArray())
            ->withHeader('Cache-Control', 'no-store');
    }

    /**
     * The health answer, gated or not, built by {@see HealthResponse}, so the route the
     * router serves and the one this gate serves while closed cannot drift.
     *
     * `status` is the gate's state, and anything but `idle` means the app holds requests.
     * `running` ends by itself and answers 200, because a 503 there pages someone for a
     * database upgrade that is proceeding normally. `failed`, `too_old` and `too_new` wait
     * for a person and answer 503. So does a `storage` of `failed`, which means this
     * process's boot could not use the database or runtime directory, including a share that
     * gives the app's files to another account, and a `storage` of `full`, which
     * {@see AppDiskSpace} reads from the disk each time it is asked, so a disk that filled
     * after the start reaches a monitor without a restart. The desktop window, the Windows launcher and
     * the restart overlay open the app on either code when the body names it, which is how
     * the gate page reaches its reader.
     *
     * It carries no version, build or commit, because this route is unauthenticated.
     * `/api/health` is on {@see \App\Web\Security\PublicRouteRegistry}'s allowlist, so
     * anything in this payload is readable by anybody who can reach the port. A version
     * turns the presence of a Tabularr into the presence of a build with a published
     * advisory against it, and the probe does not need one. The overlay reads `launch`, a
     * monitor reads the status code and `status`, and nothing reads a version from here.
     *
     * The token-gated `GET /api/v1/system/status` is where build identity lives, and it
     * carries all three fields.
     *
     * A `version` field can arrive here in passing from an unrelated change, and nothing
     * breaks when a probe answers with more than it was asked for, so
     * {@see \Tests\Unit\Web\Services\MigrationGateTest} fails if any of the three comes
     * back.
     */
    public function healthResponse(): Response
    {
        $status  = $this->state->read()->status;
        $storage = $this->storage->status();
        if ($storage === 'ok' && $this->disk->isFull()) {
            $storage = 'full';
        }

        return HealthResponse::build(
            $status->value,
            $status->needsAction() || $storage !== 'ok',
            $storage,
        );
    }

}

<?php

declare(strict_types=1);

use App\Core\Diagnostics\FrankenPhpRuntime;
use App\Core\Lifecycle\ContainerData;
use App\Core\Logging\BootError;
use App\Core\Process\WindowsStandardHandles;
use App\Core\Utils\Cast;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\StartupFailurePage;
use App\Web\WebKernel;

require_once dirname(__DIR__) . '/vendor/autoload.php';

// The per-process log BootError writes alongside app.log. 'index' is not a guess:
// Config derives the web tier's script name as basename($_SERVER['SCRIPT_NAME']),
// which is 'index' under both FrankenPHP and the built-in server — so the lines
// below land in the same index.log the real Logger uses once the app is up, and an
// operator tailing one file sees the whole story rather than half of it.
$logScript = 'index';

// On Windows a child would otherwise hold the server's redirect logs for as long as it runs.
WindowsStandardHandles::keepFromChildren();

// Boot once — Bootstrap::initialize() is guarded so subsequent calls in the
// worker loop are no-ops. The DI container, DB connections, and all singletons
// are constructed here and reused across every request.
$kernel = new WebKernel();

$handleRequest = static function () use ($kernel, $logScript): void {
    try {
        $request = Request::fromGlobals();
        $response = $kernel->handle($request);
        $kernel->send($request, $response);
        // WebKernel::handle() is guaranteed to return a Response, even if an exception
        // occurs — this catch is for what happens BEFORE it can. A suppression directive
        // used to sit on this line, written when web/ was outside phpstan.neon's `paths`
        // and therefore never evaluated; with the directory analyzed it is reported as
        // unmatched, because there is no error here to suppress.
    } catch (Throwable $throwable) {
        // Pre-bootstrap / catastrophic failure only — no Logger available.
        // WebKernel::handle() catches and logs all post-bootstrap exceptions
        // with the configured Logger.
        //
        // BootError first, always: this branch runs precisely when the app could not
        // reach its own logger, so without it the operator gets a bare "Application
        // Error" page and nothing to explain it. BootError is the floor of the logging
        // stack — dependency-free, never throws, and writes to app.log, index.log and
        // stderr. error_log() would not do: PHP routes it to the SAPI's error log,
        // which under FrankenPHP means the service's stderr, and a systemd unit with
        // `StandardError=null` (this app's) sends that straight to /dev/null.
        BootError::capture($throwable, $logScript);

        $accept = strtolower(Cast::toString($_SERVER['HTTP_ACCEPT'] ?? ''));
        if (str_contains($accept, 'application/json')) {
            $response = Response::json([
                'ok'    => false,
                'error' => 'Tabularr could not start. The details are in the log.',
                'code'  => 'startup_failed',
            ], 500);
        } else {
            // The styled page names the log. It renders from files on disk alone, and the
            // bare page below answers when even that throws.
            try {
                $response = StartupFailurePage::response($logScript);
            } catch (Throwable $pageFailure) {
                BootError::capture($pageFailure, $logScript);
                $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Could not start</title></head><body>'
                    . '<h1>Tabularr could not start</h1><p>The details are in the log.</p></body></html>';
                $response = Response::html($html, 500);
            }
        }
        $response->send();
    } finally {
        // In worker mode the process never dies between requests, so we must
        // close the session after every request to release the session lock and
        // ensure the next request reads the correct session for its user.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }
};

// Start the scheduler and the filesystem watcher. Must never prevent the process
// from serving (and reporting) requests — the per-request backstop in
// WebKernel::dispatchRequest() retries on the first hit if this fails.
//
// Records what the two supervisors decided in $bootServicesSummary, so the worker
// can report at boot what actually happened instead of leaving an operator to infer
// it from the absence of a process.
$bootServicesSummary = 'not attempted';
$startBackgroundServices = static function () use ($kernel, $logScript, &$bootServicesSummary): void {
    static $started = false;
    if ($started) {
        return;
    }
    $started = true;

    try {
        // Before the supervisor, and before the loop: the one-time config sync belongs
        // to boot, not to whoever sends the first request. It ran 5.8s on the live
        // library while holding that request's session lock — see
        // WebKernel::warmRuntimeBootstrap(). Inside this try on purpose: the same
        // "slow start, not a lost service" backstop already covers it.
        $kernel->warmRuntimeBootstrap();
        $bootServicesSummary = $kernel->ensureBackgroundServices();
    } catch (Throwable $throwable) {
        $bootServicesSummary = sprintf('FAILED (%s: %s)', $throwable::class, $throwable->getMessage());
        // WARNING, not ERROR: the backstop in WebKernel::dispatchRequest() retries both
        // supervisors on the first request, so this is a slow start, not a lost service.
        BootError::log(
            sprintf(
                'Background services boot warmup failed: %s: %s in %s:%d',
                $throwable::class,
                $throwable->getMessage(),
                $throwable->getFile(),
                $throwable->getLine(),
            ),
            $logScript,
            'WARNING',
        );
    }
};

// Worker mode is discovered by ASKING FrankenPHP, not by testing a marker it may or
// may not set. If the extension is loaded we attempt the loop; if this process is not
// actually a worker the very first call throws, before serving anything, and we fall
// through to serving one request. See FrankenPhpRuntime for why neither
// function_exists() nor an environment variable can decide this on its own — and for
// why guessing "classic" wrongly is the expensive direction: FrankenPHP kills a worker
// that never reaches frankenphp_handle_request(), and then refuses to start at all.
$servedAsWorker = false;

// Whether THIS execution is the one that wrote the startup banner — i.e. the first in
// this OS process. The follow-up lines below are gated on it so they stay once per
// process in the modes that re-execute this file per request.
$bannerLogged = false;

if (FrankenPhpRuntime::extensionAvailable()) {
    $requestsServed = 0;

    // Everything this closure touches must be named in its `use` list, because a closure
    // does not inherit file scope and the omission is silent.
    //
    // An omitted variable resolves to null. A method call on it throws on the first request,
    // before $requestsServed is incremented, so the catch below reads the Error as "not a
    // worker after all" and leaves the loop. FrankenPHP re-runs the worker script, which ends
    // the same way on its next first request.
    //
    // The app still answers every request through the classic fall-through at the bottom of
    // this file. The only symptoms are one PHP warning, the absence of the boot line below,
    // and ensureBackgroundServices logging several times under one PID.
    //
    // PHPStan reports the omission as `variable.undefined`, and its `paths` include this
    // directory.
    $workerHandler = static function () use (
        &$requestsServed,
        &$bootServicesSummary,
        $handleRequest,
        $startBackgroundServices,
        $logScript
    ): void {
        if ($requestsServed === 0) {
            // Reaching here at all proves this is a worker, whatever the markers said.
            FrankenPhpRuntime::confirmWorkerMode();

            // A no-op in every normal case — the unconditional call below already ran.
            // Kept as the backstop for a build where reaching the loop is somehow the
            // first thing that works.
            $startBackgroundServices();

            // Reporting boot may not endanger boot. Everything in here is diagnostics, and the
            // enclosing catch cannot tell a diagnostic that threw from "this process is not a
            // worker". It only sees an exception on request 0, and it answers by leaving the
            // loop. So the reporting owns its own failure and the loop never learns about it.
            try {
                // Once per worker, from inside the loop: free on the request path, and
                // impossible in classic mode (one request per process would make it a
                // line per request).
                //
                // It settles the one field the boot banner could not fill in. The banner
                // is written before the loop is attempted, and until a request arrives
                // "worker" and "classic" are indistinguishable — see StartupBannerBuilder.
                // The background-services summary rides along because it is the answer to
                // "did the scheduler start with the service, or is it waiting for someone
                // to open the app?". Carrying it here as well as on the banner means a banner
                // that failed to render does not take it down.
                // The env hint's state comes too, because reporting is now the only thing
                // it is good for.
                // A container's stderr leaves it out, because its log ends with what its user needs.
                BootError::logBlock(
                    [sprintf(
                        'Runtime confirmed: FrankenPHP worker mode — long-lived process, state'
                        . ' persists across requests. Background services %s (%s hint %s).',
                        $bootServicesSummary,
                        FrankenPhpRuntime::APP_WORKER_ENV,
                        FrankenPhpRuntime::workerHintPresent() ? 'present' : 'absent',
                    )],
                    $logScript,
                    'INFO',
                    ContainerData::current() === null ? null : [],
                );
            } catch (Throwable $reportingFailure) {
                // BootError::log() IS the report — a second failure here is unreachable
                // in practice (it is dependency-free and never throws) and would still
                // not justify losing the worker.
                BootError::log(
                    sprintf(
                        'Worker boot reporting failed: %s: %s in %s:%d',
                        $reportingFailure::class,
                        $reportingFailure->getMessage(),
                        $reportingFailure->getFile(),
                        $reportingFailure->getLine(),
                    ),
                    $logScript,
                    'WARNING',
                );
            }
        }
        $requestsServed++;
        $handleRequest();
    };

    // Unconditional, and it has to stay that way. FrankenPhpRuntime::workerHintPresent()
    // cannot gate it: Caddy's `env` populates the request environment and a worker's pre-loop
    // run has no request, so getenv() returned false here on a deployed server whose Caddyfile
    // sets `env APP_FRANKENPHP_WORKER 1`. A gated start leaves the process with no scheduler, no
    // queue drain and no idle memory release until the first request arrives.
    //
    // A gate would save nothing. Both supervisors are container singletons that self-throttle
    // per instance, so in classic mode the per-request backstop in
    // WebKernel::dispatchRequest() is answered by the throttle and the process still performs
    // exactly one lease read.
    $startBackgroundServices();

    // Before the loop, so no request waits for it. It does nothing unless worker mode is
    // configured, because this file runs again for every request in classic mode.
    $kernel->warmWorker();

    // The banner belongs here, at boot, before the loop blocks. Written from inside the loop,
    // a service nobody visits for days logs nothing about its own boot until then, and dates
    // the whole block to the first page.
    //
    // This runs before frankenphp_handle_request() has proved anything, so the Runtime line
    // falls back to the marker, which is visible at boot on some builds, such as FrankenPHP
    // 1.12.6, and absent on others. With no marker it says the mode is unobserved. Whichever
    // branch below settles it logs one line naming the mode. Everything else on the banner,
    // the build, paths, database, schema and what the two supervisors just decided, is already
    // fact here.
    $bannerLogged = $kernel->logStartupBanner($bootServicesSummary);

    try {
        // frankenphp_handle_request() blocks until a request arrives, invokes the
        // handler, then returns true to keep looping or false to shut down. The empty
        // while body is intentional — the work happens inside the call.
        while (frankenphp_handle_request($workerHandler)) {
            // Work happens inside the frankenphp_handle_request() call. A worker the idle release
            // asked to restart ends its loop once that answer is sent, and FrankenPHP starts this
            // script again, so the memory the worker held goes back to the operating system. A
            // request that arrives meanwhile waits in FrankenPHP's queue for a worker.
            if ($kernel->workerRestartAsked()) {
                break;
            }
        }
        $servedAsWorker = true;
        $kernel->flushEventsBeforeExit();
    } catch (Throwable $throwable) {
        if ($requestsServed > 0) {
            // A genuine failure of a loop that was working. Let it out: FrankenPHP
            // restarts the worker, and swallowing it here would serve one more request
            // through the classic path and then exit a process that should have lived.
            throw $throwable;
        }

        // Threw before serving anything: not a worker after all, so serve directly.
        // That refusal is proof, and it is the only proof available — see
        // FrankenPhpRuntime, where it settles isWorkerMode() for the whole process.
        FrankenPhpRuntime::confirmClassicMode();

        // Still not a per-request line: $bannerLogged is true only for the execution
        // that claimed the once-per-process latch, and a classic process re-executes
        // this file from the top for every request. It answers the question the banner left
        // open a few microseconds earlier.
        if ($bannerLogged) {
            BootError::log(
                'Runtime confirmed: FrankenPHP classic mode — one request per execution.',
                $logScript,
                'INFO',
            );
        }
    }
}

if (!$servedAsWorker) {
    // Classic mode: this process serves exactly one request and dies. The background
    // services were still offered a start above — the call is unconditional now — and
    // the per-request backstop in WebKernel::dispatchRequest() then finds both
    // supervisors throttled, so the process performs the same single lease read it
    // always did. The scheduler and watcher start and self-heal either way; the only
    // real difference from worker mode is that "boot" here means "a request arrived",
    // so a classic deployment with no HTTP traffic at all still runs no background work.
    //
    // The banner is logged here for the SAPIs that never reached the block above —
    // the built-in dev server and PHP-FPM, which have no FrankenPHP extension and so
    // no boot pass to write it from. Under FrankenPHP this is a no-op: the pre-loop
    // call already claimed the latch.
    //
    // It is NOT the per-request line the rest of this branch is careful to avoid.
    // Every one-request-per-execution runtime here re-executes this script inside a
    // long-lived process, so the latch admits the first execution after the server
    // starts and turns every later one back. That is what puts the banner in front of
    // a developer running `php -S` — the one place it gets read while it is being
    // written — at a cost of one locked file read per request in the modes that are
    // not production.
    $kernel->logStartupBanner($bootServicesSummary);

    $handleRequest();
}

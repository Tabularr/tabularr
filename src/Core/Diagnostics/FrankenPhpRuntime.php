<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

/**
 * Which FrankenPHP execution model this process is running under.
 *
 * `function_exists('frankenphp_handle_request')` does not answer it. The FrankenPHP
 * extension registers that function, so it exists in classic mode too, verified on FrankenPHP
 * 1.12.6 with PHP 8.5.8, where a plain `php_server` with no `worker` block reports the
 * function as present. Calling it there throws
 * `RuntimeException: frankenphp_handle_request() called while not in worker mode`, so a
 * deployment with worker mode off died on every request.
 *
 * An environment marker does not answer it either. `getenv('FRANKENPHP_WORKER')` measured on
 * 1.12.6 as present in worker mode and absent in classic, and the measurement was correct
 * while the conclusion was not: the variable is a FrankenPHP implementation detail rather
 * than a contract, and a build that does not set it turns a running worker deployment into an
 * entry point that never reaches the loop. FrankenPHP kills a worker that has not called
 * `frankenphp_handle_request()`, retries, and then refuses to start at all, with
 * `Error: loading initial config: ... worker web/index.php has not reached
 * frankenphp_handle_request()`. That is the whole server down on one optional variable.
 *
 * The failure directions are not symmetric. Guessing classic while actually a worker takes
 * the site offline, and guessing worker while actually classic throws one catchable
 * exception, so the detector never stands between the server and its request loop.
 *
 * `web/index.php` therefore asks the runtime rather than a marker. It enters the loop
 * whenever the extension is present and falls back to serving one request when the call
 * throws, which works on every FrankenPHP build, because the authority on whether this is a
 * worker is the function whose answer matters. Once the loop is entered it calls
 * {@see self::confirmWorkerMode()}, and from then on this class reports observed fact.
 *
 * The markers are invisible at worker boot, and nothing is gated on them. Measured on a
 * production server on 2026-07-27, with `env APP_FRANKENPHP_WORKER 1` present in the `worker` block of
 * the deployed Caddyfile, {@see self::workerHintPresent()} returned false during the worker
 * script's pre-loop run. Caddy's `env` directive populates the request environment, and a
 * worker's boot pass has no request, so `getenv()` sees nothing until the first request has
 * arrived, which is the moment the hint existed to pre-empt.
 *
 * A gate on that hint held the background-service start shut. The service was restarted at
 * 19:12 and the process logged nothing until a curl at 19:23, so eleven minutes passed with
 * no scheduling, no queue drain and no idle memory release, on a box that looked healthy from
 * every angle. That start is unconditional, and no gate on this hint is added here or
 * anywhere else.
 *
 * What the hint is used for is reporting. {@see self::isWorkerMode()} falls back to it only
 * before the loop has been entered, and every real caller, the memory widget and the settings
 * status panel, asks during a request, by which point {@see self::confirmWorkerMode()} has
 * made the answer observed fact. web/index.php prints the hint's state in its boot line, so a
 * build where it does propagate shows up as evidence rather than as an assumption.
 */
final class FrankenPhpRuntime
{
    /**
     * Set by FrankenPHP for a worker script, on the builds that set it. It is read as a hint,
     * and its absence proves nothing.
     */
    public const string WORKER_ENV = 'FRANKENPHP_WORKER';

    /**
     * Declared by this repository's own `worker` block in the generated Caddyfile, so the
     * hint does not depend on a FrankenPHP version. See Caddyfile.template.
     */
    public const string APP_WORKER_ENV = 'APP_FRANKENPHP_WORKER';

    /**
     * Set once the worker loop has been entered.
     *
     * It is a process-lifetime fact rather than request-scoped state, because a worker is one
     * or is not for as long as it lives, so it is safe on a long-lived object. Anything
     * derived from a request is not, and is never memoized here.
     */
    private static bool $confirmedWorker = false;

    /**
     * Set once the execution model is settled either way, whether the loop was entered or
     * refused before a single request was served.
     *
     * It exists because the boot banner is written before either can have happened. Under
     * FrankenPHP, worker and classic are indistinguishable until the loop is attempted, and
     * the attempt blocks until traffic arrives, so the banner needs a way to say the model is
     * not yet observed instead of picking one of two claims. See
     * {@see \App\Web\Services\StartupBannerBuilder}.
     */
    private static bool $modeObserved = false;

    /**
     * Whether `frankenphp_handle_request()` can be called, which is true under FrankenPHP in
     * either mode and false under CLI, the built-in dev server and PHP-FPM.
     *
     * It is the entry point's gate for attempting the worker loop, and it is not
     * `isWorkerMode()`, because attempting and catching is how the mode is discovered.
     */
    public static function extensionAvailable(): bool
    {
        return function_exists('frankenphp_handle_request');
    }

    /**
     * Records that the worker loop was entered. web/index.php calls it, being the only place
     * that knows it first-hand.
     */
    public static function confirmWorkerMode(): void
    {
        self::$confirmedWorker = true;
        self::$modeObserved = true;
    }

    /**
     * Records that the worker loop was refused before anything was served. web/index.php
     * calls it, as the other half of {@see confirmWorkerMode()}.
     *
     * It is the same standard of proof with the opposite answer.
     * `frankenphp_handle_request()` throwing on the first request is the runtime saying this
     * is not a worker, which outranks the markers. It also settles {@see isWorkerMode()} for
     * the rest of the process, where an inherited hint would otherwise keep claiming a worker
     * pool that is not one.
     */
    public static function confirmClassicMode(): void
    {
        self::$modeObserved = true;
    }

    /**
     * Whether the execution model was established by observation rather than inferred.
     *
     * It is false for one window, from the start of a FrankenPHP process until its first
     * request. The startup banner is written inside that window and reports the uncertainty
     * rather than guessing.
     */
    public static function modeObserved(): bool
    {
        return self::$modeObserved;
    }

    /**
     * True when this process is a FrankenPHP worker serving many requests.
     *
     * It is false under classic FrankenPHP, PHP-FPM, the built-in dev server and CLI, each of
     * which serves one request per process.
     *
     * The callers are reporters, the memory widget and the settings status panel, and what
     * they need is whether a figure covers one request or a long-lived process. Once the loop
     * is running the answer is observed rather than inferred, so those panels cannot describe
     * a classic deployment as a worker pool.
     */
    public static function isWorkerMode(): bool
    {
        if (self::$confirmedWorker) {
            return true;
        }

        // Observation outranks the hint in both directions. A process refused the loop is
        // not a worker, whatever it inherited in its environment.
        if (self::$modeObserved) {
            return false;
        }

        // Before the first request the hint is the fallback. Both signals are required, so
        // an inherited variable cannot make a non-FrankenPHP process report itself as a
        // worker pool.
        return self::extensionAvailable() && self::workerHintPresent();
    }

    /**
     * Whether either marker says this process was started as a worker.
     *
     * Presence is the signal rather than a particular value, so a build that spells the value
     * differently does not turn the hint off.
     *
     * It is for reporting. It measured false at worker boot on the deployment that declares
     * {@see self::APP_WORKER_ENV} in its Caddyfile, as the class docblock records, and no
     * application behavior branches on it.
     */
    public static function workerHintPresent(): bool
    {
        foreach ([self::APP_WORKER_ENV, self::WORKER_ENV] as $name) {
            $value = getenv($name);
            if ($value !== false && $value !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Forgets the confirmation.
     *
     * It is a test seam. Nothing in the application clears it, because a process does not
     * stop being a worker and the flag means nothing once it exits.
     *
     * @internal
     */
    public static function resetConfirmationForTests(): void
    {
        self::$confirmedWorker = false;
        self::$modeObserved = false;
    }
}

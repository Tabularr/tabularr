<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Auth\ApiTokenService;
use App\Config\SettingsRegistry;
use App\Core\Diagnostics\FrankenPhpRuntime;
use App\Core\Diagnostics\MemoryReclaimer;
use App\Core\Diagnostics\WorkerActivity;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\DurationFormatter;
use App\Scheduling\MemoryReleaseReason;
use App\Web\Api\ApiAuthGuard;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * `POST /ui/system/memory/idle-release` is the machine-callable half of the memory
 * release, and the endpoint the idle auto-release fans out to. It is private to the app
 * and takes only the internal `system:memory` token.
 *
 * It is not the settings endpoint with a bearer token.
 * `/ui/system/memory/release` is session-authed behind the topbar button and releases
 * unconditionally, because a human clicked it and the human decided. This one is called by
 * a process guessing the app is idle. It knows nobody has a browser tab open, which is not
 * the same as knowing the worker its request lands on has been quiet.
 * `only_if_idle_seconds` checks the guess against the fact: the serving worker compares
 * the threshold against its own clock, in {@see WorkerActivity}, and refuses if it has
 * served anything more recently. That check happens here, in the process being asked,
 * because it is the only place the answer exists.
 *
 * Omit the parameter and the release is unconditional, which is what the button does and
 * what makes this endpoint usable by hand for diagnostics.
 *
 * The response shape is narrower than the settings endpoint's. A caller here needs to know
 * which worker answered, so it can tell a third worker from the router sending it back,
 * whether it released, and how much. It does not need the mappings and component breakdown
 * the widget renders. The two payloads serve a fanout loop and a panel, and following each
 * other around makes both worse.
 */
class SystemMemoryApiController
{
    public function __construct(
        private readonly ApiAuthGuard     $apiAuthGuard,
        private readonly MemoryReclaimer  $memoryReclaimer,
        private readonly WorkerActivity   $workerActivity,
        private readonly ByteFormatter    $byteFormatter,
        private readonly LoggerInterface  $logger,
    ) {}

    public function release(Request $request): Response
    {
        // The required scope is named explicitly and is the internal one, rather than a
        // check for any scope at all. A token minted for task automation must not drop the
        // web tier's caches.
        $auth = $this->apiAuthGuard->authenticate($request, ApiTokenService::SCOPE_SYSTEM_MEMORY);
        if (!$auth->ok()) {
            // The guard logged it with the address and the route, so there is nothing to
            // add here that the line does not already say.
            return $this->apiAuthGuard->denyResponse($request, $auth);
        }

        $this->hold($this->readHoldMs($request));

        $workerId = $this->workerActivity->workerId();
        $idleSeconds = $this->workerActivity->idleSeconds();
        $threshold = $this->readIdleThreshold($request);

        if ($threshold !== null && $idleSeconds < $threshold) {
            return $this->refusal($workerId, $idleSeconds, MemoryReleaseReason::ACTIVE, sprintf(
                'This worker served a request %s ago, inside the %s idle window.',
                DurationFormatter::elapsed((int) round($idleSeconds)),
                DurationFormatter::elapsed($threshold),
            ));
        }

        // Nothing has happened since the last release, so there is provably nothing new
        // to give back. Without this a caller polling every 30 seconds would re-trim an
        // already-empty worker for as long as the app stays idle. The release is not free,
        // costing a shrink_memory plus a full malloc_trim arena walk, and each pointless
        // run also writes a log line.
        if ($threshold !== null && $this->workerActivity->hasReleasedSinceLastRequest()) {
            return $this->refusal(
                $workerId,
                $idleSeconds,
                MemoryReleaseReason::ALREADY_RELEASED,
                'This worker has already released and has served nothing since.',
            );
        }

        // The worker's own memory is its PHP memory, which PHP's allocator holds for this thread
        // alone. The release's other figures are the whole web server's, because every worker
        // is a thread of the one process, and other workers release at the same moment.
        $ownBefore = memory_get_usage(true);
        $result = $this->memoryReclaimer->reclaim();
        $ownAfter = memory_get_usage(true);
        $this->workerActivity->markReleased();
        // The release gives back the caches, but most of an idle worker's memory goes back to the
        // operating system only when its script ends, so a worker past the idle window restarts
        // once this answer is sent. A release a person asked for answers with what it freed and
        // keeps the worker, because the person may be using the app.
        $restarts = $threshold !== null && FrankenPhpRuntime::isWorkerMode();
        if ($restarts) {
            $this->workerActivity->askRestart();
        }

        $this->logger->debug(sprintf(
            'Idle release on worker %s after %.0fs idle: its own PHP memory went from %s to %s%s. The whole web server went from %s to %s (trim=%s), a reading that every worker releasing at the same moment moves.',
            $workerId,
            $idleSeconds,
            $this->byteFormatter->format($ownBefore),
            $this->byteFormatter->format($ownAfter),
            $restarts ? ', and the worker restarts to give back the rest' : '',
            $result->beforeBytes === null ? 'unknown' : $this->byteFormatter->format($result->beforeBytes),
            $result->afterBytes === null ? 'unknown' : $this->byteFormatter->format($result->afterBytes),
            $result->allocatorTrimmed === null ? 'unavailable: ' . ($result->trimGap->value ?? 'unknown') : ($result->allocatorTrimmed ? 'released' : 'nothing-to-release'),
        ), LogCategory::forClass(self::class));

        return ApiResponder::ok([
            'released'          => true,
            'reason'            => MemoryReleaseReason::RELEASED,
            'worker_id'         => $workerId,
            'idle_seconds'      => round($idleSeconds, 1),
            'own_php_bytes_before' => $ownBefore,
            'own_php_bytes_after'  => $ownAfter,
            'freed_bytes'       => $result->freedBytes(),
            'freed'             => $this->byteFormatter->format($result->freedBytes()),
            'before_bytes'      => $result->beforeBytes,
            'after_bytes'       => $result->afterBytes,
            'allocator_trimmed' => $result->allocatorTrimmed,
            'allocator_trim_gap' => $result->trimGap?->value,
            'restarts'          => $restarts,
            // This tells the caller whether fanning out to further workers means
            // anything. Without worker mode the process dies with the request, so there is
            // one worker and nothing accumulates in it.
            'worker_mode'       => FrankenPhpRuntime::isWorkerMode(),
        ]);
    }

    /**
     * A refusal is a 200, not an error: the caller asked "release if idle", and "not
     * idle" is that question being answered correctly. A 4xx would make an ordinary
     * outcome look like a broken integration in the logs.
     */
    private function refusal(string $workerId, float $idleSeconds, string $reason, string $detail): Response
    {
        return ApiResponder::ok([
            'released'     => false,
            'reason'       => $reason,
            'detail'       => $detail,
            'worker_id'    => $workerId,
            'idle_seconds' => round($idleSeconds, 1),
            'worker_mode'  => FrankenPhpRuntime::isWorkerMode(),
        ]);
    }

    /**
     * Stay busy for `$ms` before answering. It is the fanout's only way to reach a second
     * worker.
     *
     * A worker serves one request at a time, so occupying this one is what makes the
     * probes its siblings received in the same instant land somewhere else. Without it
     * the answer costs about a millisecond and the pool's own routing sends every probe
     * of a round back to whichever worker just finished: measured on a production server
     * 2026-07-27, eight probes per pass for hours, all answered by the same worker, and
     * a second worker that was never asked and never released.
     *
     * It parks a worker, so it is clamped rather than trusted, and the caller sends it
     * only when there is more than one worker to separate. That is also why a hold belongs
     * here rather than in a sleep on the caller's side: the requests have to overlap inside
     * the pool, and only the pool's own occupancy does that.
     */
    private function hold(int $ms): void
    {
        if ($ms > 0) {
            usleep($ms * 1000);
        }
    }

    /**
     * The requested hold in milliseconds, clamped to
     * {@see SettingsRegistry::IDLE_RELEASE_PROBE_HOLD_MAX_MS}. Absent, junk and negative
     * all mean "answer immediately".
     */
    private function readHoldMs(Request $request): int
    {
        $raw = $request->getBodyParam('hold_ms');
        if ($raw === null || $raw === '') {
            $raw = $request->getStringQuery('hold_ms');
        }

        return max(0, min(Cast::toInt($raw), SettingsRegistry::IDLE_RELEASE_PROBE_HOLD_MAX_MS));
    }

    /**
     * The caller's idle threshold in seconds, or null for "release unconditionally".
     *
     * Absent, zero and negative all mean unconditional. A caller that computed a threshold
     * of 0 is asking for no guard, and guarding with 0 is the same thing by a longer route.
     * It is accepted from the query string as well as the JSON body, so the endpoint can be
     * exercised with a bare curl.
     */
    private function readIdleThreshold(Request $request): ?int
    {
        $raw = $request->getBodyParam('only_if_idle_seconds');
        if ($raw === null || $raw === '') {
            $raw = $request->getStringQuery('only_if_idle_seconds');
        }

        $seconds = Cast::toInt($raw);

        return $seconds > 0 ? $seconds : null;
    }
}

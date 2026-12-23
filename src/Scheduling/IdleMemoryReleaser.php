<?php

declare(strict_types=1);

namespace App\Scheduling;

use App\Auth\SystemApiTokenProvider;
use App\Config\Config;
use App\Config\Deployment\ClaimCodeFile;
use App\Config\Deployment\ServedPort;
use App\Config\Deployment\WebServerSize;
use App\Config\SettingsRegistry;
use App\Core\Diagnostics\WebServerMemory;
use App\Core\Diagnostics\WebTierActivityStamp;
use App\Core\Diagnostics\WorkerActivity;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureTopics;
use App\Realtime\Mercure\Presence\CachedMercurePresence;
use App\Realtime\Mercure\Presence\PresenceState;
use App\Realtime\Mercure\Presence\PresenceTopicClass;

/**
 * Gives the web tier's memory back once the app has gone untouched for the idle window.
 *
 * The mechanism and the measurements behind it are in docs/PROCESS_LIFECYCLE.md "Memory in a
 * long-lived process".
 *
 * The idle window on {@see WebTierActivityStamp} decides a pass. Inside the window the
 * pass returns without touching the network. Outside it the fanout goes out and each
 * worker checks the same window against its own clock, which is the guard that protects
 * a hot cache. The stamp is one reading for the whole tier, and FrankenPHP hands a
 * request to whichever worker is free, so an idle tier is not an idle worker.
 *
 * Activity is a person using the app, a page opened, a click, typing, or an action, as
 * {@see WorkerActivity::countsAsActivity()} decides. A subscribed browser is not activity, and
 * neither is a request an open page sends by itself, such as a live update's refresh, which
 * carries {@see WorkerActivity::SENT_BY_PAGE_HEADER}, so a tab left open on a dashboard while a
 * task runs does not hold the release off. Presence survives here only as evidence that the
 * web tier is answering again, which ends a stand-down early.
 *
 * Its line is at info when a worker released or restarts, which is what a person looks for in
 * the log, and at debug when every worker had released already.
 *
 * A pass where nobody answered at all stands the fanout down for
 * {@see SettingsRegistry::IDLE_RELEASE_UNREACHABLE_BACKOFF_SECONDS}. The pass runs on the
 * scheduler's tick, which is one thread that also fires schedules and drains the job
 * queue, so an unanswerable fanout blocks that tick for the length of the timeout. With
 * the web tier unreachable for twelve minutes on 2026-08-21, every 30-second tick spent
 * 15 s in cURL and wrote five log lines. A tier that is down holds no cache to reclaim,
 * so the wait costs nothing. {@see SettingsRegistry::IDLE_RELEASE_TIMEOUT_SECONDS} is
 * sized for a loopback call to this app's own server, where a 212 MB two-worker release
 * measured 232 ms.
 */
class IdleMemoryReleaser
{
    /**
     * When a pass last proved every worker drained, and null while unproven.
     *
     * Instance state is correct here for the reason it is in WorkerActivity. The
     * scheduler is one long-lived process and this is a singleton in its container, so
     * the proof survives as long as the process that established it. A recycled
     * scheduler starts unproven and re-probes once.
     */
    private ?float $poolDrainedAt = null;

    /**
     * The activity stamp as it read when {@see $poolDrainedAt} was recorded, or null when
     * the tier had never stamped. A newer reading means a worker has served something
     * since the proof, so the proof no longer describes the pool.
     */
    private ?int $drainProofActivityAt = null;

    /**
     * When a pass last failed to reach the web tier, and null while it is answering. It
     * follows the instance-state reasoning {@see $poolDrainedAt} follows, and it recovers
     * the same way, because a recycled scheduler tries again.
     */
    private ?float $unreachableAt = null;

    /**
     * Whether the web server may still be starting, which holds until the first pass that asks it.
     * The background runner starts beside the server and its first pass runs before the server
     * listens, so an unanswered first pass is no sign of a server that is down, and a server that
     * has just started holds no memory to give back. A server that is down is reported by the next
     * pass, once the stand-down is over.
     */
    private bool $serverMayBeStarting = true;

    /** @var \Closure(int): void sleeps for the given number of microseconds */
    private readonly \Closure $sleep;

    /** @param (callable(int): void)|null $sleep Sleeps for the given number of microseconds. */
    public function __construct(
        private readonly Config                 $config,
        private readonly CachedMercurePresence  $presence,
        private readonly SystemApiTokenProvider $systemApiTokenProvider,
        private readonly HttpClient             $httpClient,
        private readonly WebTierActivityStamp   $activityStamp,
        private readonly ClaimCodeFile          $claimCode,
        private readonly MonotonicClock         $clock,
        private readonly ByteFormatter          $byteFormatter,
        private readonly WebServerMemory        $webServerMemory,
        private readonly ResultHandler          $resultHandler,
        private readonly LoggerInterface        $logger,
        ?callable                               $sleep = null,
    ) {
        $this->sleep = $sleep === null ? static function (int $microseconds): void {
            usleep($microseconds);
        } : \Closure::fromCallable($sleep);
    }

    /**
     * Releases the web tier's cached memory only when the app looks unused.
     *
     * Safe to call on a short cadence. Every path short-circuits cheaply, and once one
     * pass has drained every worker the fanout goes quiet, so a long idle night costs one
     * TTL-cached presence query per call and one re-probe per
     * {@see SettingsRegistry::IDLE_RELEASE_REPROBE_SECONDS}.
     *
     * @return Result<IdleReleaseOutcome>
     */
    public function releaseIfIdle(): Result
    {
        if (!$this->config->settingBool('memory.auto_release_enabled')) {
            return $this->skip(IdleReleaseOutcome::REASON_DISABLED, 'Idle memory auto-release is disabled.');
        }

        // Classic mode keeps nothing between requests, so there is no cache to reclaim
        // and every call would be overhead. This reads the deployment's own declared
        // shape rather than probing, so the common case costs no HTTP. The endpoint's
        // `worker_mode` field is the backstop for a config.json that disagrees with how
        // the server was started.
        if (!$this->config->fileSettingBool('server.worker_mode')) {
            return $this->skip(
                IdleReleaseOutcome::REASON_NOT_WORKER_MODE,
                'Not a worker deployment — nothing persists between requests to release.',
            );
        }

        // The workers to ask are the ones of the server this data root's rendered Caddyfile
        // names. A data root with none, such as a development data root, would otherwise probe
        // the default port, which is the port of a Tabularr installed on the same computer.
        $port = ServedPort::rendered();
        if ($port === null) {
            return $this->skip(
                IdleReleaseOutcome::REASON_NO_SERVER,
                'No server of this install serves the data root, so there is no worker of its own to ask.',
            );
        }

        // An unclaimed install answers the probe with a redirect to its claim page, and its
        // workers hold no cache, because nobody can open the app.
        if ($this->claimCode->isPending()) {
            return $this->skip(
                IdleReleaseOutcome::REASON_UNCLAIMED,
                'The install waits to be claimed, so its workers hold nothing to release.',
            );
        }

        // Presence decides nothing about releasing. It only ends a stand-down early,
        // because a subscribed browser is a page the web tier just served. Unknown is
        // the hub failing and says nothing about the PHP side, so it must not shorten a
        // stand-down a real outage earned.
        if ($this->presence->presenceOf(MercureTopics::mem(), PresenceTopicClass::Browser) === PresenceState::Present) {
            $this->unreachableAt = null;
        }

        $lastActivityAt = $this->activityStamp->lastActivityAt();

        // A reading newer than the one taken with the drain proof means a worker has
        // served something since, so the proof describes a pool that no longer exists.
        if ($this->poolDrainedAt !== null && $this->activityIsNewerThanProof($lastActivityAt)) {
            $this->poolDrainedAt = null;
            $this->drainProofActivityAt = null;
        }

        $idleSeconds = $this->idleWindowSeconds();
        if ($lastActivityAt !== null && (time() - $lastActivityAt) < $idleSeconds) {
            return $this->skip(
                IdleReleaseOutcome::REASON_RECENT_ACTIVITY,
                'The web tier served something inside the idle window — nothing to reclaim yet.',
            );
        }

        if ($this->poolDrainedAt !== null) {
            if ($this->clock->now() - $this->poolDrainedAt < SettingsRegistry::IDLE_RELEASE_REPROBE_SECONDS) {
                return $this->skip(
                    IdleReleaseOutcome::REASON_DRAINED,
                    'Every worker has already released and nothing has happened since — no fanout.',
                );
            }

            // The proof has aged out. A restart replaces the pool behind the scheduler's
            // back, and its fresh workers stamped nothing this instance saw.
            $this->poolDrainedAt = null;
            $this->drainProofActivityAt = null;
        }

        if ($this->unreachableAt !== null) {
            if ($this->clock->now() - $this->unreachableAt < SettingsRegistry::IDLE_RELEASE_UNREACHABLE_BACKOFF_SECONDS) {
                return $this->skip(
                    IdleReleaseOutcome::REASON_UNREACHABLE,
                    'The web tier could not be reached on the last pass — standing down.',
                );
            }

            // Long enough. One pass goes back on the wire, and a repeat failure restarts
            // the stand-down from there, so a web tier that never comes back costs one
            // blocked call per window rather than one per tick.
            $this->unreachableAt = null;
        }

        $tokenResult = $this->systemApiTokenProvider->memoryReleaseToken()->log($this->resultHandler, __METHOD__);
        if ($tokenResult->isFailure()) {
            return $tokenResult;
        }

        return $this->fanOut($tokenResult->getValue(), $port);
    }

    /**
     * Probe the pool in concurrent rounds until it stops turning up workers we have not
     * met.
     *
     * @return Result<IdleReleaseOutcome>
     */
    private function fanOut(#[\SensitiveParameter] string $token, int $port): Result
    {
        $idleSeconds = $this->idleWindowSeconds();
        $workerCount = max(1, WebServerSize::of($this->config)->workers);

        $url = 'http://127.0.0.1:' . $port . WorkerActivity::RELEASE_PROBE_PATH;

        // One entry per distinct worker, true once it has answered "drained", meaning
        // released in this pass or already released earlier. Those are the answers that
        // prove asking again is pointless. An "active" refusal keeps its worker false,
        // because that worker becomes eligible when its idle window elapses and the
        // fanout has to come back.
        /** @var array<string, bool> $seen */
        $seen = [];
        $released = 0;
        $restarting = 0;
        $errors = 0;
        $probes = 0;
        $settled = false;

        // The web server's memory is read as a whole, before the first probe and once the
        // workers that restart are back, because every worker is a thread of the one process and
        // they release at the same moment, so no worker's own answer can say what the release gave
        // back. Adding up the workers' answers counted the same drop once for each worker.
        $webBefore = $this->webServerMemory->read();

        for ($round = 1; $round <= SettingsRegistry::IDLE_RELEASE_PROBE_ROUNDS; $round++) {
            $known = count($seen);
            $failed = false;

            foreach ($this->probeRound($url, $token, $idleSeconds, $workerCount) as $payload) {
                $probes++;

                if ($payload === null) {
                    // The web tier is unreachable or rejected the call. Retrying inside
                    // this pass would repeat the same failure, and the next tick retries.
                    $errors++;
                    $failed = true;
                    continue;
                }

                $didRelease = ($payload['released'] ?? false) === true;
                $isDrainedAnswer = $didRelease
                    || Cast::toString($payload['reason'] ?? '') === MemoryReleaseReason::ALREADY_RELEASED;

                $workerId = Cast::toString($payload['worker_id'] ?? '');
                if ($workerId !== '') {
                    $seen[$workerId] = $isDrainedAnswer || ($seen[$workerId] ?? false);
                }

                if ($didRelease) {
                    $released++;
                    $restarting += ($payload['restarts'] ?? false) === true ? 1 : 0;
                }

                // The serving process says it is not a worker, whatever config.json
                // claims. There is one of it and it is gone after this response, so
                // there is no pool to cover and the question is settled. Settling it
                // stops the next pass asking again.
                if (($payload['worker_mode'] ?? true) === false) {
                    $settled = true;
                }
            }

            if ($failed || $settled) {
                break;
            }

            // A round settles the question two ways, and the second one matters.
            // The worker count is a setting's claim about the pool, while a
            // round that turns up nobody new is the pool's own answer. Requiring the
            // claim to be reached leaves the fanout probing forever whenever only one of
            // two configured workers can be met.
            if (count($seen) >= $workerCount || count($seen) === $known) {
                $settled = true;
                break;
            }
        }

        // Provably drained only when the round-robin has settled and every worker it
        // reached gave a drained answer. An "active" refusal means someone still has
        // memory to give back once its idle window elapses, so probing continues.
        if ($errors === 0 && $settled && $seen !== [] && !in_array(false, $seen, true)) {
            $this->poolDrainedAt = $this->clock->now();
            $this->drainProofActivityAt = $this->activityStamp->lastActivityAt();
        }

        // Calls failed and no worker identified itself, so the web tier is down,
        // restarting or wedged. The test is "nobody answered" rather than "something
        // failed". A pass where one probe timed out and another came back has reached a
        // live web tier, and standing down on that would silence a pool that is busy.
        $mayBeStarting = $this->serverMayBeStarting;
        $this->serverMayBeStarting = false;
        if ($errors > 0 && $seen === []) {
            $this->unreachableAt = $this->clock->now();
            if ($mayBeStarting) {
                return $this->skip(
                    IdleReleaseOutcome::REASON_UNREACHABLE,
                    'The web tier does not answer yet, so it may still be starting — standing down.',
                );
            }
        }

        $webAfter = null;
        if ($released > 0 && ($restarting === 0 || $this->workersCameBack($url, $token, $idleSeconds, $workerCount, array_keys($seen), $restarting))) {
            $webAfter = $this->webServerMemory->read();
        }

        $outcome = new IdleReleaseOutcome(
            IdleReleaseOutcome::REASON_FANNED_OUT,
            count($seen),
            $released,
            $errors,
            $probes,
            $restarting,
            $webBefore['bytes'] ?? null,
            $webAfter['bytes'] ?? null,
        );

        return $this->report($outcome);
    }

    /**
     * Whether the workers that restart answer again within
     * {@see SettingsRegistry::IDLE_RELEASE_RESTART_WAIT_SECONDS}, asked in rounds like the release.
     *
     * The web server's memory is read again only once they are back, because a worker that is
     * still starting holds less than it will once it serves, and a reading taken a fixed time
     * after the release wrote 229.11 MB on a Debian 13 guest whose workers took 9 s to start,
     * while the server held 249.1 MB once they were back. A restarted worker answers with an ID
     * the release has not met, and it refuses to release, because it started inside the idle
     * window. A request sent while every worker starts waits for one, so each round may take as
     * long as what is left of the wait.
     *
     * @param list<string> $met the IDs of the workers the release met before they restarted
     */
    private function workersCameBack(string $url, #[\SensitiveParameter] string $token, int $idleSeconds, int $workerCount, array $met, int $restarting): bool
    {
        $deadline = $this->clock->now() + SettingsRegistry::IDLE_RELEASE_RESTART_WAIT_SECONDS;
        $back = [];
        while (true) {
            $left = $deadline - $this->clock->now();
            if ($left <= 0) {
                return false;
            }
            foreach ($this->probeRound($url, $token, $idleSeconds, $workerCount, (int) ceil($left)) as $payload) {
                $workerId = Cast::toString($payload['worker_id'] ?? '');
                if ($workerId !== '' && !in_array($workerId, $met, true)) {
                    $back[$workerId] = true;
                }
            }
            if (count($back) >= $restarting) {
                return true;
            }
            ($this->sleep)(SettingsRegistry::IDLE_RELEASE_RESTART_POLL_MS * 1_000);
        }
    }

    /**
     * One round, a release probe per configured worker, all in flight at once.
     *
     * The concurrency is the mechanism rather than an optimization. A worker serves one
     * request at a time, so simultaneous probes spread across the pool while sequential
     * ones are all answered by whichever worker just went free. Measured 2026-07-27,
     * eight sequential probes per pass for hours were every one answered by the same
     * worker of two, so the second worker was never released and the drained damper never
     * latched. The hold in {@see SettingsRegistry::IDLE_RELEASE_PROBE_HOLD_MS} keeps each
     * probe's worker occupied long enough that its siblings cannot collapse onto it in
     * the sub-millisecond spread between them. It is not sent when there is only one
     * worker to separate.
     *
     * @param int $timeoutSeconds how long each probe may take, which the wait for restarted workers raises
     * @return list<array<string, mixed>|null> One entry per probe, null where the call
     *                                         failed or did not come back as the envelope.
     */
    private function probeRound(
        string $url,
        #[\SensitiveParameter]
        string $token,
        int $idleSeconds,
        int $workerCount,
        int $timeoutSeconds = SettingsRegistry::IDLE_RELEASE_TIMEOUT_SECONDS,
    ): array {
        $body = ['only_if_idle_seconds' => $idleSeconds];
        if ($workerCount > 1) {
            $body['hold_ms'] = SettingsRegistry::IDLE_RELEASE_PROBE_HOLD_MS;
        }

        $responses = $this->httpClient->postConcurrent(
            $url,
            $workerCount,
            ['Authorization: Bearer ' . $token],
            $body,
            [
                'connect_timeout' => SettingsRegistry::IDLE_RELEASE_CONNECT_TIMEOUT_SECONDS,
                'timeout'         => $timeoutSeconds,
                // The probe is addressed to this app's own workers.
                'this_app'        => true,
            ],
        );

        $payloads = [];
        foreach ($responses as $response) {
            $payloads[] = $this->readPayload($response);
        }

        return $payloads;
    }

    /**
     * One probe's `data` payload, or null when the call failed or came back as something
     * other than the standard envelope.
     *
     * The payload is nested. The probe answers `{ok, data: {...}, error}`, built by
     * {@see \App\Web\Http\ApiResponder}, so reading `worker_id` off the top
     * level yields null. That reads as an unidentifiable worker and defeats the
     * distinct-worker loop rather than failing.
     *
     * @param array{ok: bool, status: int, body: string, error: ?string, content_type: string} $response
     * @return array<string, mixed>|null
     */
    private function readPayload(array $response): ?array
    {
        if (!$response['ok']) {
            $message = sprintf(
                'Release call failed (http=%d): %s',
                $response['status'],
                $response['error'] ?? 'no error detail',
            );
            // Status 0 is no answer at all, which a server that is still starting gives.
            if ($response['status'] === 0 && $this->serverMayBeStarting) {
                $this->logger->debug($message, LogCategory::forClass(self::class));
            } else {
                $this->logger->warning($message, LogCategory::forClass(self::class));
            }
            return null;
        }

        /** @var mixed $decoded */
        $decoded = Json::decodeValue($response['body'], $jsonError);
        if (!is_array($decoded) || !is_array($decoded['data'] ?? null)) {
            $this->logger->warning('Release call returned a malformed body.', LogCategory::forClass(self::class));
            return null;
        }

        /** @var array<string, mixed> $data */
        $data = $decoded['data'];

        return $data;
    }

    /**
     * Turn a completed fanout into its one log line and its Result.
     *
     * A pass that released nothing logs at debug. On an idle night most passes are that,
     * with every worker already released and nothing served since, and logging them at
     * info would bury the runs that matter under hundreds of identical lines.
     *
     * @return Result<IdleReleaseOutcome>
     */
    private function report(IdleReleaseOutcome $outcome): Result
    {
        if ($outcome->errors > 0 && !$outcome->didRelease()) {
            return Result::runtimeFailure(
                'Could not reach the web tier to release idle memory.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        // The probe count rides along because the pair is the diagnostic. "0 of 1 worker
        // released" says nothing is happening, while "0 of 1 worker, 8 probes" says the
        // fanout spends eight loopback requests asking one worker the same question. A release
        // gives the web server's memory before it and after the restarts, which is what the
        // release gave back.
        $message = sprintf(
            '%s%s, in %s.%s',
            self::releasedLine($outcome->workersReleased, $outcome->workersAsked),
            $outcome->workersRestarting > 0
                ? sprintf(', and %s %s to give the rest back to the system', CountFormatter::withNoun($outcome->workersRestarting, 'worker', 'workers'), $outcome->workersRestarting === 1 ? 'restarts' : 'restart')
                : '',
            CountFormatter::withNoun($outcome->probes, 'probe', 'probes'),
            $outcome->didRelease() ? ' ' . $this->webServerSentence($outcome) : '',
        );

        // A pass that released or restarted a worker is something a person looks for in the log,
        // to see that leaving the app alone gave its memory back, so it is written at info. A
        // pass that found every worker already released is the quiet state of an idle app, which
        // repeats on every tick, so it stays at debug.
        return Result::successWithObject(
            $outcome,
            $message,
            $outcome->didRelease() || $outcome->workersRestarting > 0 ? LogLevel::Info : LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** What the web server held before the release and after it, as one sentence. */
    private function webServerSentence(IdleReleaseOutcome $outcome): string
    {
        if ($outcome->webBytesBefore === null || $outcome->webBytesAfter === null) {
            return 'The web server\'s memory could not be read, so what the release gave back is not known.';
        }

        return sprintf(
            'The web server held %s before the release and %s after %s.',
            $this->byteFormatter->format($outcome->webBytesBefore),
            $this->byteFormatter->format($outcome->webBytesAfter),
            $outcome->workersRestarting > 0 ? 'the restarts' : 'it',
        );
    }

    /** The configured window in seconds, the one number both sides of the release use. */
    private function idleWindowSeconds(): int
    {
        return $this->config->settingInt('memory.auto_release_idle_minutes') * 60;
    }

    /**
     * Whether the tier has served a counted request since the drain proof was taken.
     *
     * A first stamp counts: the proof was taken against a tier that had never stamped, so
     * anything at all is newer than it.
     */
    private function activityIsNewerThanProof(?int $lastActivityAt): bool
    {
        if ($lastActivityAt === null) {
            return false;
        }

        return $this->drainProofActivityAt === null || $lastActivityAt > $this->drainProofActivityAt;
    }

    /**
     * @return Result<IdleReleaseOutcome>
     */
    private function skip(string $reason, string $message): Result
    {
        return Result::successWithObject(
            new IdleReleaseOutcome($reason),
            $message,
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** The opening of the idle release line, the workers that released their caches of those asked. */
    private static function releasedLine(int $released, int $asked): string
    {
        return 'Idle release: ' . $released . ' of ' . CountFormatter::withNoun($asked, 'worker', 'workers') . ' released ' . CountFormatter::noun($released, 'its', 'their') . ' caches';
    }
}

<?php

declare(strict_types=1);

namespace App\Library\Scanner\Parallel;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Files\FileRead;
use App\Core\Files\FolderListing;
use App\Core\Files\PhpErrorMessage;
use App\Core\Logging\ConsoleOutput;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Process\PhpCliCommand;
use App\Core\Process\ProcessEnvironment;
use App\Core\Process\WindowsProcessTree;
use App\Core\Progress\ProgressCount;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\ChangedRows;
use App\Library\ValueObjects\ScanPhase;

/**
 * Spawns the lane children, tails their progress, and makes sure none of them outlives the
 * scan. See docs/LIBRARY_SCAN_CONTRACT.md "Running phases in parallel".
 *
 * The IPC is a scope file in, an NDJSON progress file out, and the parent reading only the
 * bytes it has not read yet. The tracked offset is a correctness requirement, because
 * re-reading a growing file on every poll exhausted memory on a large library.
 *
 *  - Termination escalates. A lane child holds a database connection, so a survivor is worse
 *    than a slow shutdown: TERM, a grace window, then KILL, which is
 *    {@see WindowsProcessTree} on Windows.
 *  - A lane failure is not a scan failure. A non-zero exit degrades: the scan finishes, the
 *    lane's stderr tail is logged, and the next scan picks up what the lane missed through
 *    the probe predicate and the media-server watermarks.
 *  - At most a set number of lanes run at once. The rest wait in order and start as running
 *    ones exit or are stopped for a stall, so every lane still runs in this scan. Each lane
 *    holds its peak memory until it exits, so the limit is what keeps their sum inside a
 *    small machine's memory. A metadata provider's lane starts at once and is not counted,
 *    because it waits on the other lanes' answers and so cannot wait in the queue behind
 *    them. The memory it holds is planned all the same, because
 *    {@see \App\Config\Automatic\AutomaticSettings::scanLanes()} takes one lane's share for
 *    each provider lane before it counts the others.
 *  - A metadata provider's lane also reads an inbox, which {@see post()} appends to, and
 *    {@see join()} can wait for the other lanes while it runs on.
 *  - A metadata provider's lane that has nothing due saves its state and ends its process to
 *    wait, so it holds no memory while media info runs for hours. Its row here stays, marked
 *    ended, and the lane is started again as its next pass when {@see post()} has something to
 *    tell it, when its inbox holds a line posted while the lane was ending, and every
 *    `SCAN_PROVIDER_LANE_SWEEP_SECONDS` while a source still works, which is the sweep the lane
 *    ran in its process before. The events posted to an ended lane are written only once it runs
 *    again, so a scan killed in between leaves no line that no lane reads. An ended lane is not
 *    running, so the stall watchdog never stops one, and one that the scan never started again
 *    is not complete.
 *
 * @phpstan-type LaneChild array{lane: EnrichmentLane, process: resource, stderrFile: string,
 *     pid: int, progressFile: string, inboxFile: string, offset: int, buffer: string,
 *     exitCode: int, counts: array<string, int>, ok: bool, message: string,
 *     mergeTitleIds: list<int>, changedRows: ChangedRows, serverReads: LaneServerReads,
 *     waveTwo: list<WaveTwoPassResult>, fullSyncs: list<int>, startedAt: float, seconds: float, scope: LaneScope, scopeFile: string,
 *     ended: bool, inboxRead: int, endedAt: float, pass: int}
 */
final class LaneSupervisor
{
    /** Env var naming the scope file, mirroring SCRIPTS_MEDIAINFO_WORKER_INPUT. */
    private const string SCOPE_ENV = 'SCRIPTS_SCAN_ENRICH_SCOPE';

    /** Env var that clamps a child's SQLite page cache; read by MainDatabase. */
    private const string CACHE_ENV = 'SCRIPTS_LIBRARY_CACHE_MB';

    /**
     * Env var carrying the parent's memory ceiling, applied by bin/scan-enrich.php.
     *
     * A lane child is a fresh PHP process, so it starts on the CLI php.ini's `memory_limit`
     * rather than the one {@see \App\Tasks\Execution\WorkerMemoryLimit} set on the worker
     * that spawned it. That ceiling is applied with `ini_set()` at runtime and nothing carries
     * it across `proc_open()`.
     *
     * On 2026-08-17 the production Servarr lane died with
     * `Allowed memory size of 134217728 bytes exhausted` while streaming a 38,000-item Radarr
     * catalog, on a worker whose limit was 2048M. The parent re-ran the same sync inline and
     * completed it at a 309.9 MB peak, so the work fits and the child was the only process
     * still on the default. It cost every scan its parallel Servarr pass and reported it only
     * as a warning inside the task log.
     *
     * It is passed as an env var rather than `-d memory_limit=`, because the child is launched
     * through `frankenphp php-cli` in production and this is the handoff its sibling settings
     * use.
     */
    private const string MEMORY_LIMIT_ENV = 'SCRIPTS_SCAN_ENRICH_MEMORY_LIMIT';

    private const string WORKER_SCRIPT = 'bin/scan-enrich.php';

    /** Env var naming which start of a lane its child is, which bin/scan-enrich.php reads. */
    private const string PASS_ENV = 'SCRIPTS_SCAN_ENRICH_PASS';

    /**
     * Live children.
     *
     * @var list<LaneChild>
     */
    private array $children = [];

    /**
     * Lanes waiting for a running one to exit, in the order they start.
     *
     * @var list<array{scope: LaneScope, scopeFile: string}>
     */
    private array $queued = [];

    /**
     * Lanes that were queued and never ran, because they could not start or the scan stopped
     * first, with the reason.
     *
     * @var list<array{lane: EnrichmentLane, message: string}>
     */
    private array $neverStarted = [];

    /** The most lanes running at once. */
    private int $maxRunning = PHP_INT_MAX;

    /** Why {@see $maxRunning} is what it is, for the scan's record. */
    private string $limitReason = '';

    /** The lane worker script, resolved once by {@see spawn()}. */
    private string $script = '';

    /** IPC working directory for this run; removed by {@see shutdown()}. */
    private string $temporaryDirectory = '';

    /** @var array<string, string> Why each provider lane missed something {@see post()} told it, by lane value. */
    private array $missedInbox = [];

    /** True while {@see drain()} runs, so a drain started from its own event callback returns. */
    private bool $draining = false;

    /**
     * The events {@see post()} holds for each ended provider lane until it runs again, by lane value.
     *
     * @var array<string, list<array{type: string, paths: list<string>}>>
     */
    private array $pending = [];

    /** @var array<string, true> The ended provider lanes to start again at the next chance, by lane value. */
    private array $wake = [];

    /** Whether the scanning process itself works for a source now, as wave 2 does. */
    private bool $sourcesWorking = false;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly Config          $config,
        private readonly LoggerInterface $logger,
        private readonly ?ProviderLaneStateRepository $states = null,
        private readonly ?ResultHandler $resultHandler = null,
        /**
         * The scan's run watch, which takes the connections each lane could not read from its
         * summary, so the scan's closing line names them.
         */
        private readonly ?ConnectionRunWatch $runWatch = null,
    ) {}

    /**
     * Prepares one child per scope and starts as many as `$maxRunning` allows, queuing the
     * rest for {@see drain()} to start as running ones exit. A failure to prepare or start
     * the first ones is reported rather than thrown, and the coordinator falls back to
     * running that work sequentially.
     *
     * @param list<LaneScope> $scopes
     * @param string $limitReason One sentence saying where `$maxRunning` came from.
     * @return Result<int> Number of lanes accepted, running and queued.
     */
    public function spawn(array $scopes, string $temporaryDirectory, int $maxRunning = PHP_INT_MAX, string $limitReason = ''): Result
    {
        $this->temporaryDirectory = $temporaryDirectory;
        $this->maxRunning = max(1, $maxRunning);
        $this->limitReason = $limitReason;
        $this->script = rtrim($this->config->getAppDir(), '/\\') . '/' . self::WORKER_SCRIPT;
        if (!is_file($this->script)) {
            return Result::fileNotFoundFailure('Lane worker script missing: ' . $this->script)->withCategory(LogCategory::forClass(self::class));
        }

        // Every scope file is written before any child starts, so a lane that waits in the
        // queue cannot fail later on a write that would have failed now.
        $prepared = [];
        foreach ($scopes as $scope) {
            $scopeFile = $temporaryDirectory . '/lane_' . $scope->lane->value . '_scope.json';
            $encoded = $scope->encode();
            if ($encoded->isFailure()) {
                return $encoded;
            }
            if (@file_put_contents($scopeFile, $encoded->getValue()) === false) {
                return Result::fileSystemFailure('Failed to write lane scope file: ' . LogText::path($scopeFile) . ': ' . PhpErrorMessage::last('the system gave no reason'))->withCategory(LogCategory::forClass(self::class));
            }
            if (@file_put_contents($scope->progressFile, '') === false) {
                return Result::fileSystemFailure('Failed to initialize lane progress file: ' . LogText::path($scope->progressFile) . ': ' . PhpErrorMessage::last('the system gave no reason'))->withCategory(LogCategory::forClass(self::class));
            }
            if ($scope->inboxFile !== '' && @file_put_contents($scope->inboxFile, '') === false) {
                return Result::fileSystemFailure('Failed to initialize lane inbox file: ' . LogText::path($scope->inboxFile) . ': ' . PhpErrorMessage::last('the system gave no reason'))->withCategory(LogCategory::forClass(self::class));
            }
            $prepared[] = ['scope' => $scope, 'scopeFile' => $scopeFile];
        }

        // A scan killed before its end left its lanes' states, and nothing else deletes them.
        foreach ($this->stateKeys($scopes) as $stateKey) {
            $forgotten = $this->states?->forgetRunsOfEndedScans($stateKey);
            if ($forgotten !== null && $this->resultHandler !== null) {
                $forgotten->log($this->resultHandler, __METHOD__);
            }
        }

        foreach ($prepared as $entry) {
            if (!$entry['scope']->lane->isMetadataProvider() && $this->countedRunning() >= $this->maxRunning) {
                $this->queued[] = $entry;
                continue;
            }
            $started = $this->launch($entry['scope'], $entry['scopeFile']);
            if ($started->isFailure()) {
                return $started;
            }
        }

        return Result::successWithInt(count($this->children) + count($this->queued));
    }

    /** How many lanes are running now. */
    public function runningCount(): int
    {
        $running = 0;
        foreach ($this->children as $child) {
            if (self::isRunning($child)) {
                $running++;
            }
        }
        return $running;
    }

    /** How many lanes the limit counts are running now, which leaves out the providers' lanes. */
    private function countedRunning(): int
    {
        $running = 0;
        foreach ($this->children as $child) {
            if (self::isRunning($child) && !$child['lane']->isMetadataProvider()) {
                $running++;
            }
        }
        return $running;
    }

    /** How many lanes are waiting for a running one to exit. */
    public function queuedCount(): int
    {
        return count($this->queued);
    }

    /**
     * One sentence on how many lanes run at once and why, for the scan's record. It is
     * empty when the limit held nothing back.
     */
    public function limitNote(): string
    {
        $lanes = count(array_filter($this->children, static fn(array $child): bool => !$child['lane']->isMetadataProvider())) + count($this->queued) + count($this->neverStarted);
        if ($this->maxRunning >= $lanes) {
            return '';
        }

        return sprintf(
            '%d of the %d lanes run at once and the rest start as those finish (%s).',
            $this->maxRunning,
            $lanes,
            $this->limitReason,
        );
    }

    /**
     * Starts one child, or starts an ended provider lane's next pass in its own row when
     * `$index` names it. The next pass keeps the row's progress offset, so the parent reads on
     * where the last pass stopped, and its counts, which only the last pass's summary sets.
     *
     * @return Result<null>
     */
    private function launch(LaneScope $scope, string $scopeFile, ?int $index = null): Result
    {
        $previous = $index === null ? null : $this->children[$index];
        $pass = $previous === null ? 1 : $previous['pass'] + 1;
        $command = self::command($this->script, $scope->lane);
        // stdout goes to the null device rather than a pipe the parent does not read.
        // A closed pipe kills the child on its first write with EPIPE, and an unread one
        // blocks it once the buffer fills, and the CLI bootstrap does print. Both look
        // the same from here: a lane that starts, exits 0 and reports nothing. stderr goes to
        // a file in the run's folder, because its tail is what the parent logs when a lane
        // degrades. A pipe read only at the lane's exit stops the lane at its next write once
        // full, which is about 4 KB on Windows, where a non-blocking read of it still waits for
        // the lane to exit. A lane booting where library paths are missing writes a warning for
        // each one.
        $stderrFile = $this->temporaryDirectory . '/lane_' . $scope->lane->value . '_stderr.txt';
        // A later pass appends, so the stderr of every pass is kept.
        $descriptors = [
            0 => ['file', self::nullDevice(), 'r'],
            1 => ['file', self::nullDevice(), 'w'],
            2 => ['file', $stderrFile, $pass > 1 ? 'a' : 'w'],
        ];
        $environment = $this->buildEnvironment($scopeFile, $pass);
        if ($environment->isFailure()) {
            return Result::commandFailure(
                'Failed to start the ' . LogText::name($scope->lane->label()) . ' lane: ' . $environment->getMessage(),
            )->withCategory(LogCategory::forClass(self::class));
        }

        $process = @proc_open(
            $command->argv(),
            $descriptors,
            $pipes,
            $this->config->getAppDir(),
            $environment->getValue(),
            ['bypass_shell' => true],
        );

        if (!is_resource($process)) {
            return Result::commandFailure('Failed to start the ' . LogText::name($scope->lane->label()) . ' lane.')->withCategory(LogCategory::forClass(self::class));
        }

        $status = proc_get_status($process);

        if ($previous !== null && $index !== null) {
            $previous['process'] = $process;
            $previous['pid'] = (int) $status['pid'];
            $previous['exitCode'] = 0;
            $previous['ended'] = false;
            $previous['startedAt'] = $this->monotonicClock->now();
            $previous['pass'] = $pass;
            $this->children[$index] = $previous;
            $this->logger->verbose(sprintf(
                '%s lane started again for its pass %d (pid=%d).',
                LogText::name($scope->lane->label()),
                $pass,
                (int) $status['pid'],
            ), LogCategory::forClass(self::class));

            return Result::success();
        }

        $this->children[] = [
            'lane' => $scope->lane,
            'process' => $process,
            'stderrFile' => $stderrFile,
            'pid' => (int) $status['pid'],
            'progressFile' => $scope->progressFile,
            'inboxFile' => $scope->inboxFile,
            'offset' => 0,
            'buffer' => '',
            'exitCode' => 0,
            'counts' => [],
            'ok' => true,
            'message' => '',
            'mergeTitleIds' => [],
            'changedRows' => new ChangedRows(),
            'serverReads' => new LaneServerReads(),
            'waveTwo' => [],
            'fullSyncs' => [],
            'startedAt' => $this->monotonicClock->now(),
            'seconds' => 0.0,
            'scope' => $scope,
            'scopeFile' => $scopeFile,
            'ended' => false,
            'inboxRead' => 0,
            'endedAt' => 0.0,
            'pass' => 1,
        ];

        $this->logger->verbose(sprintf(
            '%s lane started (pid=%d, %s).',
            LogText::name($scope->lane->label()),
            (int) $status['pid'],
            CountFormatter::withNoun(count($scope->titlePaths), 'title folder', 'title folders'),
        ), LogCategory::forClass(self::class));

        return Result::success();
    }

    /**
     * The state keys of the provider lanes' scopes, each once.
     *
     * @param list<LaneScope> $scopes
     * @return list<string>
     */
    private function stateKeys(array $scopes): array
    {
        $keys = [];
        foreach ($scopes as $scope) {
            if ($scope->stateKey !== '') {
                $keys[$scope->stateKey] = true;
            }
        }

        return array_keys($keys);
    }

    /**
     * Starts queued lanes while fewer than the limit run. A lane that cannot start is
     * recorded as not completed, and the scan goes on without it as it does for a lane that
     * exits with an error.
     */
    private function startQueued(): void
    {
        while ($this->queued !== [] && $this->countedRunning() < $this->maxRunning) {
            $entry = array_shift($this->queued);
            $started = $this->launch($entry['scope'], $entry['scopeFile']);
            if ($started->isFailure()) {
                $this->neverStarted[] = ['lane' => $entry['scope']->lane, 'message' => $started->getMessage()];
                $this->logger->warning(sprintf(
                    'The %s lane could not start. The scan continues without it. %s',
                    LogText::name($entry['scope']->lane->label()),
                    $started->getMessage(),
                ), LogCategory::forClass(self::class));
            }
        }
    }

    /**
     * True while any lane is running or waiting in the queue to start, of those `$only` accepts
     * when it is given.
     *
     * @param (\Closure(EnrichmentLane): bool)|null $only
     */
    public function hasRunningChildren(?\Closure $only = null): bool
    {
        foreach ($this->queued as $entry) {
            if ($only === null || $only($entry['scope']->lane)) {
                return true;
            }
        }
        foreach ($this->children as $child) {
            // An ended lane due to start again runs as soon as the next drain starts it.
            $running = self::isRunning($child) || ($child['ended'] && isset($this->wake[$child['lane']->value]));
            if ($running && ($only === null || $only($child['lane']))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tells every running metadata provider lane something through its inbox: that a source
     * answered, which titles the scan found since, or that every source has answered.
     *
     * @param list<string> $titlePaths
     */
    public function post(string $type, array $titlePaths = []): void
    {
        foreach ($this->children as $child) {
            if (!$child['lane']->isMetadataProvider() || $child['inboxFile'] === '') {
                continue;
            }
            if ($child['ended'] && !self::isRunning($child)) {
                // Written once the lane runs again, so no line waits in an inbox that no process reads.
                $this->pending[$child['lane']->value][] = ['type' => $type, 'paths' => $titlePaths];
                $this->wake[$child['lane']->value] = true;
                continue;
            }
            if (self::isRunning($child)) {
                $this->postTo($child, $type, $titlePaths);
            }
        }
        // A drain writes its copy of each child back when it returns, so it starts them itself.
        if (!$this->draining) {
            $this->wakeEndedLanes();
        }
    }

    /**
     * Appends one event to a provider lane's inbox, and keeps a miss beside the children.
     *
     * @param LaneChild $child
     * @param list<string> $titlePaths
     */
    private function postTo(array $child, string $type, array $titlePaths): void
    {
        $posted = (new LaneInbox($child['inboxFile']))->post($type, $titlePaths);
        if ($posted->isFailure()) {
            // A lane that misses its `done` is stopped by the join's stall watchdog. One that
            // missed titles never fetches them, so its outcome is not complete. A drain writes
            // its copy of each child back, so the miss is kept beside the children.
            $this->missedInbox[$child['lane']->value] = $posted->getMessage();
            $this->logger->warning(LogText::name($child['lane']->label()) . ' lane: ' . $posted->getMessage(), LogCategory::forClass(self::class));
        }
    }

    /**
     * Says whether the scanning process itself works for a source now, as wave 2's media manager
     * and media server passes do. While it does, an ended provider lane is started again every
     * `SCAN_PROVIDER_LANE_SWEEP_SECONDS`, as it is while a source lane runs, because the titles
     * those passes answer can be fetched before the passes end.
     */
    public function sourcesWorking(bool $working): void
    {
        $this->sourcesWorking = $working;
    }

    /**
     * Starts each ended provider lane that has something to hear: an event {@see post()} held,
     * a line in its inbox that it never read, or the sweep that is due while a source still
     * works. A lane that cannot start again is not complete, so the scan owes its titles as it
     * does for a lane that died.
     */
    private function wakeEndedLanes(): void
    {
        $sourcesWork = $this->sourcesWorking || $this->countedRunning() > 0;
        $now = $this->monotonicClock->now();
        foreach ($this->children as $index => $child) {
            if (!$child['ended'] || self::isRunning($child)) {
                continue;
            }
            $value = $child['lane']->value;
            $swept = $sourcesWork && ($now - $child['endedAt']) >= SettingsRegistry::SCAN_PROVIDER_LANE_SWEEP_SECONDS;
            if (!isset($this->wake[$value]) && !$swept) {
                continue;
            }
            $events = $this->pending[$value] ?? [];
            unset($this->wake[$value], $this->pending[$value]);
            $started = $this->launch($child['scope'], $child['scopeFile'], $index);
            if ($started->isFailure()) {
                $child['ended'] = false;
                $child['ok'] = false;
                $child['message'] = 'It could not start again: ' . $started->getMessage();
                $this->children[$index] = $child;
                $this->logger->warning(LogText::name($child['lane']->label()) . ' lane could not start again, so the scan owes its titles. ' . $started->getMessage(), LogCategory::forClass(self::class));
                continue;
            }
            foreach ($events as $event) {
                $this->postTo($this->children[$index], $event['type'], $event['paths']);
            }
        }
    }

    /**
     * Reads whatever the children have written since the last call and hands each event to
     * `$onEvent`, then reaps the children that exited and starts queued lanes in their place.
     * It is non-blocking, so the parent can call it from inside its own mediainfo supervision
     * loop, which is where a queued lane starts while the parent still reads mediainfo.
     *
     * A drain started from inside `$onEvent` returns at once. An event reaches the progress
     * reporter, and its publish heartbeat drains the lanes, so the nesting is part of normal
     * running rather than a misuse. The outer drain is already reading every lane. A nested one
     * would forward the same events a second time and reap a lane the outer drain still holds a
     * copy of, and the outer drain saves that copy back when its callback returns.
     *
     * @param callable(EnrichmentLane, ScanPhase, string, int, int, string, float, ?ProgressCount): void $onEvent
     *        (lane, phase, type, done, total, note)
     */
    public function drain(callable $onEvent): void
    {
        if ($this->draining) {
            return;
        }

        $this->draining = true;
        try {
            foreach ($this->children as $index => $child) {
                $this->children[$index] = $this->drainChild($child, $onEvent);
            }
            foreach ($this->reapFinished() as $index) {
                // A lane writes its last line just before it exits, and the read above may have
                // come before it landed. Whether a provider lane ended or finished is in that line.
                $this->children[$index] = $this->drainChild($this->children[$index], $onEvent);
                $this->settleReaped($index);
            }
            $this->wakeEndedLanes();
            $this->startQueued();
        } finally {
            $this->draining = false;
        }
    }

    /**
     * Waits for every child, or every one `$only` accepts, draining them all as they go. It is
     * called after the parent's own lane finishes, and `$tick` lets the caller keep the UI alive
     * while it waits. The lanes `$only` leaves out run on.
     *
     * @param callable(EnrichmentLane, ScanPhase, string, int, int, string, float, ?ProgressCount): void $onEvent
     * @param callable(): void|null $tick
     * @param (\Closure(EnrichmentLane): bool)|null $only
     */
    public function join(callable $onEvent, ?callable $tick = null, ?\Closure $only = null): void
    {
        $lastMovementAt = $this->monotonicClock->now();
        $lastSignature = '';

        while ($this->hasRunningChildren($only)) {
            $this->drain($onEvent);

            $signature = count($this->queued) . '|';
            foreach ($this->children as $child) {
                if ($only === null || $only($child['lane'])) {
                    $signature .= $child['offset'] . ':' . (self::isRunning($child) ? '1' : '0') . '|';
                }
            }
            if ($signature !== $lastSignature) {
                $lastSignature = $signature;
                $lastMovementAt = $this->monotonicClock->now();
            } elseif (($this->monotonicClock->now() - $lastMovementAt) >= SettingsRegistry::SCAN_LANE_STALL_TIMEOUT_SECONDS) {
                // Only the running lanes stalled. The queue keeps its lanes, the next drain
                // starts them in their place, and each gets a full window of its own.
                $this->logger->warning(sprintf(
                    'No lane progress for %s. Terminating the running lanes%s.',
                    DurationFormatter::words((int) SettingsRegistry::SCAN_LANE_STALL_TIMEOUT_SECONDS),
                    $this->queued === [] ? '' : ', and the queued ones start in their place',
                ), LogCategory::forClass(self::class));
                $this->terminateRunning($only);
                if ($this->queued === []) {
                    break;
                }
                $lastMovementAt = $this->monotonicClock->now();
            }

            if ($tick !== null) {
                $tick();
            }
            if ($this->hasRunningChildren($only)) {
                usleep(SettingsRegistry::SCAN_LANE_POLL_INTERVAL_MICROSECONDS);
            }
        }

        // One last pass, so a child's closing summary is not lost to a race between its
        // final write and its exit.
        $this->drain($onEvent);
    }

    /**
     * Outcome per lane, for the scan's own summary log.
     *
     * `mergeTitleIds` are the titles the lane wrote and left for the parent's final merge,
     * `changedRows` the rows the parent announces after it, and `serverReads` what a media
     * server's lane read of each connection, which the parent's settle reads. `waveTwo` is what
     * each pass of a wave 2 lane wrote, in the order it made them, and `fullSyncs` the connections a
     * media manager's lane read in a full sync but for the albums it held back. A lane
     * that died before its summary reports none, and `ok` is then false. `seconds` is how long
     * the lane ran, 0 for one that never exited. A queued lane that never started is reported
     * with `ok` false and exit code -1.
     *
     * @return list<array{lane: EnrichmentLane, ok: bool, exitCode: int, counts: array<string, int>, message: string, mergeTitleIds: list<int>, changedRows: ChangedRows, serverReads: LaneServerReads, waveTwo: list<WaveTwoPassResult>, fullSyncs: list<int>, seconds: float}>
     */
    public function outcomes(): array
    {
        $outcomes = [];
        foreach ($this->children as $child) {
            $missed = $this->missedInbox[$child['lane']->value] ?? null;
            // A lane that ended to wait and never ran again closed none of its passes.
            if ($child['ended'] && $missed === null) {
                $missed = 'It ended its process to wait and was not started again.';
            }
            $outcomes[] = [
                'lane' => $child['lane'],
                'ok' => $child['ok'] && $child['exitCode'] === 0 && $missed === null,
                'exitCode' => $child['exitCode'],
                'counts' => $child['counts'],
                'message' => $child['message'] !== '' ? $child['message'] : ($missed ?? ''),
                'mergeTitleIds' => $child['mergeTitleIds'],
                'changedRows' => $child['changedRows'],
                'serverReads' => $child['serverReads'],
                'waveTwo' => $child['waveTwo'],
                'fullSyncs' => $child['fullSyncs'],
                'seconds' => $child['seconds'],
            ];
        }
        foreach ($this->neverStarted as $lane) {
            $outcomes[] = [
                'lane' => $lane['lane'],
                'ok' => false,
                'exitCode' => -1,
                'counts' => [],
                'message' => $lane['message'],
                'mergeTitleIds' => [],
                'changedRows' => new ChangedRows(),
                'serverReads' => new LaneServerReads(),
                'waveTwo' => [],
                'fullSyncs' => [],
                'seconds' => 0.0,
            ];
        }
        return $outcomes;
    }

    /**
     * Terminates any survivor and removes this run's IPC files.
     *
     * It is called from the scan's `finally`, so it also runs when the parent's own phase
     * threw. It cannot run when the parent is killed outright, which is why each child watches
     * its parent's PID itself.
     */
    public function shutdown(): void
    {
        $this->terminateAll();

        // The scan ends here whichever way it ends, and the states of its ended lanes end with it.
        foreach ($this->stateKeys(array_map(static fn(array $child): LaneScope => $child['scope'], $this->children)) as $stateKey) {
            $forgotten = $this->states?->forgetRun($stateKey);
            if ($forgotten !== null && $this->resultHandler !== null) {
                $forgotten->log($this->resultHandler, __METHOD__);
            }
        }

        if ($this->temporaryDirectory === '' || !is_dir($this->temporaryDirectory)) {
            return;
        }
        error_clear_last();
        $items = @FolderListing::scan($this->temporaryDirectory);
        if ($items === false) {
            $this->logger->verbose('The lane temp folder stays, because it could not be listed: ' . LogText::path($this->temporaryDirectory) . ': ' . PhpErrorMessage::last('the system gave no reason'), LogCategory::forClass(self::class));

            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $this->temporaryDirectory . '/' . $item;
            if (is_file($path)) {
                @unlink($path);
            }
        }
        @rmdir($this->temporaryDirectory);
    }

    /**
     * Kills anything still running and drops the queue. The escalation matters, because a
     * lane child blocked on a remote read ignores a plain terminate and a survivor holds a
     * SQLite connection against a database the next scan wants to write.
     */
    public function terminateAll(): void
    {
        foreach ($this->queued as $entry) {
            $this->neverStarted[] = ['lane' => $entry['scope']->lane, 'message' => 'not started, because the scan stopped its lanes'];
        }
        $this->queued = [];

        $this->terminateRunning();
    }

    /**
     * Kills every running lane, or every one `$only` accepts, and leaves the queue as it is.
     *
     * @param (\Closure(EnrichmentLane): bool)|null $only
     */
    private function terminateRunning(?\Closure $only = null): void
    {
        foreach ($this->children as $index => $child) {
            if (!self::isRunning($child) || ($only !== null && !$only($child['lane']))) {
                continue;
            }

            $this->logger->warning('Terminating the ' . LogText::name($child['lane']->label()) . ' lane (pid=' . $child['pid'] . ').', LogCategory::forClass(self::class));
            @proc_terminate($child['process']);
            usleep(SettingsRegistry::SCAN_LANE_TERMINATE_GRACE_MICROSECONDS);

            $status = proc_get_status($child['process']);
            if ($status['running']) {
                $this->forceKill($child['pid']);
            }

            $child['exitCode'] = @proc_close($child['process']);
            $child['ok'] = false;
            if ($child['message'] === '') {
                $child['message'] = 'terminated';
            }
            $this->children[$index] = $child;
        }
    }

    /** The platform's bit bucket, for a stream nobody reads. */
    private static function nullDevice(): string
    {
        return HostPlatform::current()->isWindows() ? 'NUL' : '/dev/null';
    }

    private function forceKill(int $pid): void
    {
        if ($pid < 1) {
            return;
        }

        if (HostPlatform::current()->isWindows()) {
            WindowsProcessTree::terminate($pid);
            return;
        }

        if (function_exists('posix_kill')) {
            @posix_kill($pid, 9);
        }
    }

    /**
     * True until the lane's process handle is closed, which reaping and terminating both do.
     *
     * The handle is the one record of whether a lane runs. Every copy of a child holds the same
     * handle, so a copy kept across a callback cannot show a closed lane as running, and nothing
     * calls `proc_terminate()` on a process that is already closed.
     *
     * @param LaneChild $child
     */
    private static function isRunning(array $child): bool
    {
        return is_resource($child['process']);
    }

    /** The last 2,000 bytes a lane wrote to stderr, which name why it failed. */
    private static function stderrTail(string $file): string
    {
        $size = @filesize($file);
        if ($size === false || $size === 0) {
            return '';
        }
        $tail = @file_get_contents($file, false, null, max(0, $size - 2000));

        return $tail === false ? '' : $tail;
    }

    /**
     * Closes the handle of each lane that exited and records its exit code, and returns their
     * indexes for {@see settleReaped()}, which runs once their last lines are read.
     *
     * @return list<int>
     */
    private function reapFinished(): array
    {
        $reaped = [];
        foreach ($this->children as $index => $child) {
            if (!self::isRunning($child)) {
                continue;
            }
            $status = proc_get_status($child['process']);
            if ($status['running']) {
                continue;
            }

            $stderr = self::stderrTail($child['stderrFile']);
            $child['exitCode'] = proc_close($child['process']);
            $child['seconds'] += $this->monotonicClock->now() - $child['startedAt'];

            if ($child['exitCode'] !== 0) {
                $child['ok'] = false;
                $tail = trim(substr($stderr, -2000));
                $child['message'] = $tail !== '' ? $tail : 'exited with code ' . $child['exitCode'];
                $this->logger->warning(sprintf(
                    '%s lane exited with code %d. The scan continues without it. %s',
                    LogText::name($child['lane']->label()),
                    $child['exitCode'],
                    $child['message'],
                ), LogCategory::forClass(self::class));
            }

            $this->children[$index] = $child;
            $reaped[] = $index;
        }

        return $reaped;
    }

    /**
     * Decides what a reaped lane's exit was, once its last lines are read. A lane that died is not
     * ended, whatever it wrote. A provider lane whose last line says it ended waits to be started
     * again, and any other clean exit completed.
     */
    private function settleReaped(int $index): void
    {
        $child = $this->children[$index];
        if ($child['exitCode'] !== 0) {
            $child['ended'] = false;
        } elseif ($child['ended']) {
            $child['endedAt'] = $this->monotonicClock->now();
            // The parent may have posted while the lane was ending, after it last read its inbox.
            if (LaneInbox::holdsPast($child['inboxFile'], $child['inboxRead'])) {
                $this->wake[$child['lane']->value] = true;
            }
            $this->logger->verbose(sprintf(
                '%s lane ended its process after its pass %d, to wait until the scan has something to tell it.',
                LogText::name($child['lane']->label()),
                $child['pass'],
            ), LogCategory::forClass(self::class));
        } else {
            $this->logger->verbose(LogText::name($child['lane']->label()) . ' lane completed.', LogCategory::forClass(self::class));
        }
        $this->children[$index] = $child;
    }

    /**
     * @param LaneChild $child
     * @param callable(EnrichmentLane, ScanPhase, string, int, int, string, float, ?ProgressCount): void $onEvent
     * @return LaneChild
     */
    private function drainChild(array $child, callable $onEvent): array
    {
        $handle = @fopen($child['progressFile'], 'rb');
        if ($handle === false) {
            return $child;
        }

        // fstat() on the open handle rather than filesize(), because the child is appending
        // and filesize() answers from the stat cache, which strands events.
        $stat = fstat($handle);
        $size = is_array($stat) ? (int) $stat['size'] : 0;
        if ($child['offset'] > $size) {
            $child['offset'] = 0;
            $child['buffer'] = '';
        }
        if ($size <= $child['offset']) {
            fclose($handle);
            return $child;
        }

        // The child appends under LOCK_EX, which Windows enforces as a byte range lock, so a
        // read during an append fails with errno 13. A shared lock honors the same contract on
        // both platforms, and one the child still holds leaves the bytes for the next poll.
        if (!flock($handle, LOCK_SH | LOCK_NB)) {
            fclose($handle);
            return $child;
        }
        if (fseek($handle, $child['offset']) !== 0) {
            flock($handle, LOCK_UN);
            fclose($handle);
            return $child;
        }
        $delta = FileRead::bytes($handle, $size - $child['offset']);
        flock($handle, LOCK_UN);
        fclose($handle);
        if ($delta === null) {
            return $child;
        }
        // Advance by what was actually read, not by the size stat.
        $child['offset'] += strlen($delta);

        $buffer = $child['buffer'] . $delta;
        $lines = explode("\n", $buffer);
        // The trailing element is whatever follows the last newline, an incomplete line the
        // child is still writing, kept for the next drain.
        $child['buffer'] = (string) array_pop($lines);

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $child = $this->applyEvent($child, $line, $onEvent);
        }

        return $child;
    }

    /**
     * @param LaneChild $child
     * @param callable(EnrichmentLane, ScanPhase, string, int, int, string, float, ?ProgressCount): void $onEvent
     * @return LaneChild
     */
    private function applyEvent(array $child, string $line, callable $onEvent): array
    {
        // Checked rather than thrown and caught, because a torn or truncated line costs one
        // progress update and nothing else.
        /** @var mixed $event */
        $event = Json::decodeValue($line, $jsonError, true, 16);
        if (!is_array($event)) {
            $this->logger->debug('Skipped a lane progress line that is not a JSON object: ' . ($jsonError ?? 'Expected an object.'), LogCategory::forClass(self::class));
            return $child;
        }

        $type = Cast::toString($event['type'] ?? '');
        $phase = ScanPhase::tryFrom(Cast::toString($event['phase'] ?? ''));
        if ($phase === null) {
            return $child;
        }

        /** @var EnrichmentLane $lane */
        $lane = $child['lane'];

        if ($type === 'ended') {
            $child['ended'] = true;
            $child['inboxRead'] = Cast::toInt($event['inbox'] ?? 0);
        }

        if ($type === 'summary') {
            $counts = [];
            if (is_array($event['counts'] ?? null)) {
                /** @var array<array-key, mixed> $rawCounts */
                $rawCounts = $event['counts'];
                foreach ($rawCounts as $key => $value) {
                    $counts[Cast::toString($key)] = Cast::toInt($value);
                }
            }
            $child['counts'] = $counts;
            $child['mergeTitleIds'] = Cast::toPositiveIntList($event['merge'] ?? null);
            $child['changedRows'] = ChangedRows::fromArray($event['changed'] ?? null);
            $child['serverReads'] = LaneServerReads::fromArray($event['servers'] ?? null);
            $this->runWatch?->absorb($event['notRead'] ?? null);
            $child['waveTwo'] = array_values(array_filter(
                array_map(WaveTwoPassResult::fromSaved(...), is_array($event['waveTwo'] ?? null) ? $event['waveTwo'] : []),
                static fn(?WaveTwoPassResult $result): bool => $result !== null,
            ));
            $child['fullSyncs'] = Cast::toPositiveIntList($event['fullSyncs'] ?? null);
            if (($event['ok'] ?? true) !== true) {
                $child['ok'] = false;
                $child['message'] = Cast::toString($event['note'] ?? '');
            }
            // A media server lane's row says what it read as soon as the lane ends, rather than
            // keeping its last note until every lane has joined at the end of the scan.
            if ($phase->mediaServerType() !== null) {
                $onEvent($lane, $phase, 'read', $counts['titles'] ?? 0, $counts['files'] ?? 0, '', 0.0, null);
            }
            return $child;
        }

        $onEvent(
            $lane,
            $phase,
            $type,
            Cast::toInt($event['done'] ?? 0),
            Cast::toInt($event['total'] ?? 0),
            Cast::toString($event['note'] ?? ''),
            // Absent on an event with no within-unit estimate to give. 0.0 means no
            // estimate, and the reporter leaves the current one alone.
            Cast::toFloat($event['fraction'] ?? 0.0),
            // A media server's walk inside one library, for the count cell.
            ProgressCount::fromArray($event['count'] ?? null),
        );

        return $child;
    }

    /**
     * The child's environment, everything this process has plus the variables that make it
     * a lane, with its console silenced.
     *
     * It merges over `getenv()` rather than replacing it, because `TABULARR_DATA_DIR`,
     * `TABULARR_DB_PATH` and the Mercure variables live there, and a child that loses
     * `TABULARR_DATA_DIR` resolves a different data root and enriches an empty database.
     *
     * The console is silenced whatever this process has, because a lane's stdout is the null
     * device. Its records reach the logs through its own sinks.
     *
     * @return Result<array<string, string>>
     */
    private function buildEnvironment(string $scopeFile, int $pass = 1): Result
    {
        $environment = [];
        $environment[ConsoleOutput::ENV_VAR] = '1';
        $environment[self::SCOPE_ENV] = $scopeFile;
        $environment[self::PASS_ENV] = (string) $pass;
        // A lane child queries and does not serve the folder view. The production host
        // configures a 400 MB page cache, and a ceiling costs roughly twice itself in
        // resident memory, so three processes at that size is the profile to avoid. A
        // smaller machine's Automatic cache is smaller still, and the lane takes that.
        $environment[self::CACHE_ENV] = (string) min(SettingsRegistry::SCAN_LANE_CHILD_CACHE_MB, $this->config->getLibraryCacheSizeMb());

        // Sent verbatim in whatever form the parent holds it, '2048M', '-1' or a byte
        // count, because the child hands the same string back to ini_set(), which
        // understands all of them. An empty reading is not sent and the child keeps its own
        // php.ini value.
        $parentLimit = trim((string) ini_get('memory_limit'));
        if ($parentLimit !== '') {
            $environment[self::MEMORY_LIMIT_ENV] = $parentLimit;
        }

        return ProcessEnvironment::forChild($environment);
    }

    /** The env var a lane child reads its scope file path from. */
    public static function scopeEnvName(): string
    {
        return self::SCOPE_ENV;
    }

    /** The env var naming which start of a lane its child is, 1 for the first. */
    public static function passEnvName(): string
    {
        return self::PASS_ENV;
    }

    /** The env var carrying the parent's `memory_limit` to a lane child. */
    public static function memoryLimitEnvName(): string
    {
        return self::MEMORY_LIMIT_ENV;
    }

    /**
     * The command line that starts one lane's child.
     *
     * The lane's connection type follows the script so the process names its lane to anyone
     * reading the process table, which is how the memory widget labels the row. The child
     * does not read it, because its scope arrives through {@see scopeEnvName()}.
     */
    public static function command(string $script, EnrichmentLane $lane): CommandLine
    {
        // PhpCliCommand rather than PHP_BINARY, because under FrankenPHP the latter is
        // the host binary and the child would die on Caddy's argument parser.
        return CommandLine::fromPrefix(PhpCliCommand::prefix())->with($script, $lane->value);
    }
}

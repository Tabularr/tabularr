<?php

declare(strict_types=1);

namespace App\MediaInfo\Worker;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\AbandonedChildren;
use App\Core\Process\MediaToolMemory;
use App\Core\Process\ProcessReadBytes;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\TempPathProvider;
use App\MediaInfo\MediaInfoParseSpeed;

/**
 * Reads files with up to a given number of `mediainfo` processes at once, started straight
 * from this process, and hands each answer back as a payload.
 *
 * Each process reads one file under its own deadline. A process that passes it is ended and
 * its file comes back {@see STATUS_UNREADABLE}, which the caller reads again once the file's
 * folder answers. The phase waits on disk reads rather than on this process, so one PHP
 * process supervising every read costs no time against a PHP worker per slot, and saves the
 * 45 MB each such worker took. docs/MEDIAINFO_READS.md has the measurements.
 */
final class MediaInfoReadPool
{
    /** The status of a payload for a file a run's {@see WorkHold} held, which was not read. */
    public const string STATUS_HELD = 'held';

    /**
     * The status of a payload for a file whose own deadline passed. It is the file's verdict,
     * which {@see \App\MediaInfo\Services\MediaInfoService} stores until the file changes,
     * where `failed` is the run's and is read again by the next scan.
     */
    public const string STATUS_UNREADABLE = 'unreadable';

    /** The longest the loop waits for an answer before it looks at deadlines and the hold. */
    private const float LONGEST_WAIT_SECONDS = 0.25;

    /** The first pause on Windows, which polls, doubling up to {@see WINDOWS_POLL_MAX_MICROSECONDS}. */
    private const int WINDOWS_POLL_FIRST_MICROSECONDS = 1000;

    /** The longest pause on Windows, short against the 25 ms one local read takes there. */
    private const int WINDOWS_POLL_MAX_MICROSECONDS = 8000;

    private readonly HostPlatform $platform;

    /** Numbers each Windows output file within this process. */
    private int $outputFiles = 0;

    /**
     * The level every read of the run under way uses, or null while the run reads at the level
     * the Detailed MediaInfo setting gives each read as it starts.
     */
    private ?MediaInfoParseSpeed $runSpeed = null;

    /**
     * The reads of the run under way, as the pool last handed control to its caller, which
     * {@see servedReadFiles()} looks at while a wait of the caller holds the pool.
     *
     * @var array<int, MediaInfoRead>
     */
    private array $runningReads = [];

    /**
     * When each read of the run under way that ended on its own with an answer ended, by its
     * file, on the monotonic clock, which {@see servedReadFiles()} reads.
     *
     * @var array<string, float>
     */
    private array $servedAt = [];

    /** The seconds one read of the run under way may take, which is how long {@see $servedAt} counts an end. */
    private float $servedWindowSeconds = 0.0;

    /**
     * `$platform` carries a default so PHP-DI leaves it alone, while a test can run the
     * Windows shape, output to a file, on a POSIX host.
     */
    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly LoggerInterface $logger,
        private readonly MediaInfoReadCommand $commands,
        private readonly TempPathProvider $tempPaths,
        ?HostPlatform $platform = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
    }

    /**
     * The files of the run's reads that ended on their own with an answer within the time one
     * read may take, those the pool handed over and those whose process ended since it last looked, for a
     * caller that waits on a share while the pool is held. A read that ends within its time limit
     * proves its share still serves its files, so a late answer of that share is not silence.
     * Two reads at once on a link they fill end together about every half minute while each
     * wait lasts a few seconds, so only counting the reads that end during the wait itself would
     * charge most of those waits. Asking never waits, and the pool still hands each read over
     * itself.
     *
     * @return list<string>
     */
    public function servedReadFiles(): array
    {
        $now = $this->monotonicClock->now();
        $files = [];
        foreach ($this->servedAt as $file => $endedAt) {
            if ($now - $endedAt <= $this->servedWindowSeconds) {
                $files[] = $file;
            }
        }
        foreach ($this->runningReads as $read) {
            $read->readAvailable();
            // Counted before the end is read, because on Linux the count goes when the
            // process is reaped.
            $read->countBytes($now);
            if ($read->hasEnded() && self::endedWithAnAnswer($read)) {
                $files[] = $read->item['filePath'];
            }
        }

        return array_values(array_unique($files));
    }

    /**
     * Forgets the ends {@see $servedAt} holds from before `$before`, oldest first, so a run of
     * many files holds only the ends of the last read's time.
     */
    private function forgetEndsBefore(float $before): void
    {
        foreach ($this->servedAt as $file => $endedAt) {
            if ($endedAt >= $before) {
                return;
            }
            unset($this->servedAt[$file]);
        }
    }

    /**
     * Whether `$read`, which has ended, ended on its own with an answer. A read on a soft mount
     * whose server went silent also ends, with an error, once the mount gives up, and that is
     * no sign the share serves its files.
     */
    private static function endedWithAnAnswer(MediaInfoRead $read): bool
    {
        return $read->termSentAt() === null && $read->exitCode() === 0 && $read->output() !== '';
    }

    /**
     * The seconds one read may take with `$concurrency` reads at once. More reads at once
     * compete for the same disks, so each gets longer, between the base and the ceiling.
     */
    public static function deadlineSeconds(int $concurrency): int
    {
        return min(
            SettingsRegistry::MEDIAINFO_COMMAND_TIMEOUT_MAX_SECONDS,
            max(
                SettingsRegistry::MEDIAINFO_COMMAND_TIMEOUT_BASE_SECONDS,
                $concurrency * SettingsRegistry::MEDIAINFO_COMMAND_TIMEOUT_PER_WORKER_MULTIPLIER,
            ),
        );
    }

    /**
     * Reads `$workItems` with up to `$concurrency` mediainfo processes at once, handing each
     * pass's payloads to `$onPayloads` with the number of reads still running.
     *
     * `$moreWorkItems` is asked for the next files while reads run and the queue holds less than
     * a batch of {@see SettingsRegistry::MEDIAINFO_STAT_ASK_BATCH}, and it is told how many to
     * check, {@see SettingsRegistry::MEDIAINFO_STAT_TOP_UP_FILES} at a time, so the next files are
     * checked while the ones before them are read. No read starts while the producer checks, so
     * each question is short, and a read that ends meanwhile starts the next file as soon as it
     * returns. It is asked the same way when the queue runs dry and a slot is free. It returns
     * `[]` when there is no more work, and is not asked again after that.
     *
     * `$hold` names the files to leave unread. One it holds is not started, and a read of one
     * it comes to hold is ended without waiting, and both come back {@see STATUS_HELD}.
     *
     * `$onQuiet` is handed the file of a read that has run for
     * {@see SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS}, and again each patience after,
     * so the caller can ask that file's share and grow the hold.
     *
     * `$pace` decides how many of the `$concurrency` slots are in use, for a run whose number
     * of reads is Automatic. The pool tells it what finished and how many bytes the reads
     * asked for, and writes down each step it measured and where it settled.
     *
     * `$parseSpeed` is the level every read of the run uses, such as the detailed level for Read
     * Detailed MediaInfo. Without one each read uses the level a scan reads at, which the
     * Detailed MediaInfo setting gives as the read starts.
     *
     * The run fails only when a read cannot start: mediainfo is missing or `proc_open()`
     * refuses. The reads still running then are ended without a payload, so the caller
     * counts every file it holds no payload for as failed.
     *
     * @param array<int, array<string, mixed>> $workItems Each with `mediaFileId`, `filePath`, `sourceSize` and `sourceMtime`.
     * @param (callable(list<array<string, mixed>>, int): void)|null $onPayloads
     * @param (callable(int): array<int, array<string, mixed>>)|null $moreWorkItems
     * `$onPass` is called once on each pass of the loop while reads run, after the payloads are
     * handed over, so a caller that holds what it was handed can write it on time while no read
     * ends.
     *
     * @param (\Closure(string): void)|null $onQuiet
     * @param (\Closure(): void)|null $onPass
     * @return Result<int> The number of payloads handed over.
     */
    public function run(
        array $workItems,
        int $concurrency,
        ?callable $onPayloads = null,
        ?callable $moreWorkItems = null,
        ?WorkHold $hold = null,
        ?\Closure $onQuiet = null,
        ?MediaInfoReadPace $pace = null,
        ?MediaInfoParseSpeed $parseSpeed = null,
        ?\Closure $onPass = null,
    ): Result {
        $this->runSpeed = $parseSpeed;
        try {
            return $this->runAt($workItems, $concurrency, $onPayloads, $moreWorkItems, $hold, $onQuiet, $pace, $onPass);
        } finally {
            $this->runSpeed = null;
        }
    }

    /**
     * {@see run()} at the level {@see $runSpeed} holds.
     *
     * @param array<int, array<string, mixed>> $workItems
     * @param (callable(list<array<string, mixed>>, int): void)|null $onPayloads
     * @param (callable(int): array<int, array<string, mixed>>)|null $moreWorkItems
     * @param (\Closure(string): void)|null $onQuiet
     * @param (\Closure(): void)|null $onPass
     * @return Result<int>
     */
    private function runAt(
        array $workItems,
        int $concurrency,
        ?callable $onPayloads,
        ?callable $moreWorkItems,
        ?WorkHold $hold,
        ?\Closure $onQuiet,
        ?MediaInfoReadPace $pace,
        ?\Closure $onPass,
    ): Result {
        $startedAt = $this->monotonicClock->now();
        AbandonedChildren::reap();
        if (!function_exists('proc_open')) {
            return Result::runtimeFailure('proc_open is not available on this PHP build.');
        }
        $unavailable = $this->commands->unavailable();
        if ($unavailable !== null) {
            return Result::commandFailure($unavailable, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        $concurrency = max(1, $concurrency);
        $limit = min($concurrency, $pace?->limit() ?? $concurrency);
        $deadline = self::deadlineSeconds($limit);
        $this->servedAt = [];
        $this->servedWindowSeconds = (float) $deadline;
        $countsBytes = $pace !== null && ProcessReadBytes::isAvailable($this->platform);
        // The bytes the reads that ended asked for, and how many reads ran to an end, which
        // leaves out the files that were held or not given to mediainfo.
        $bytesOfEnded = 0;
        $readsEnded = 0;
        $killGrace = (float) SettingsRegistry::POSIX_TIMEOUT_KILL_GRACE_SECONDS;
        $queue = array_values($workItems);
        $queued = count($queue);
        $producerSpent = $moreWorkItems === null;
        $holdVersion = $hold?->version() ?? 0;
        /** @var array<int, MediaInfoRead> $reads Running reads, keyed by a number unique to the run. */
        $reads = [];
        $nextKey = 0;
        $handedOver = 0;
        $finished = 0;
        $lastHeartbeatAt = $startedAt;
        $lastHeartbeatFinished = 0;
        $pause = self::WINDOWS_POLL_FIRST_MICROSECONDS;

        $this->logger->verbose(sprintf(
            'Reading %s with up to %s at once, %s each.%s',
            CountFormatter::withNoun($queued, 'file', 'files'),
            CountFormatter::withNoun($concurrency, 'MediaInfo process', 'MediaInfo processes'),
            DurationFormatter::words($deadline),
            $pace === null ? '' : ' ' . $pace->summary(),
        ), LogCategory::forClass(self::class));

        /**
         * The payloads of the reads that ended, handed over once the next reads have started.
         *
         * @var list<array<string, mixed>> $payloads
         */
        $payloads = [];
        try {
            while (true) {
                if ($pace !== null) {
                    $limit = min($concurrency, $pace->limit());
                    // A read keeps the longest limit its run has given, so one started beside
                    // more reads is not ended early when the pace takes a read away.
                    $deadline = max($deadline, self::deadlineSeconds($limit));
                    $this->servedWindowSeconds = (float) $deadline;
                }
                while (count($reads) < $limit) {
                    if ($queue === [] && !$producerSpent && $moreWorkItems !== null) {
                        // With no read running, no read could start while the next files were
                        // made ready, so that time is not the pace of the storage.
                        $producerSpent = $this->askForMore($moreWorkItems, $queue, $queued, $reads === [] ? $pace : null);
                    }
                    $next = array_shift($queue);
                    if ($next === null) {
                        break;
                    }
                    $item = self::workItem($next);
                    if ($hold !== null && $hold->holds($item['filePath'])) {
                        $payloads[] = self::heldPayload($item);
                        $finished++;
                        continue;
                    }
                    $refusal = $this->commands->refusal($item['filePath']);
                    if ($refusal !== null) {
                        $payloads[] = $this->nothingReadPayload($item, 'MediaInfo was not given the file. ' . $refusal);
                        $finished++;
                        // Reading that far into a file takes time, so the running reads are looked
                        // at between two such files, and the payloads are handed over.
                        if ($reads !== []) {
                            break;
                        }
                        $this->deliver($payloads, $onPayloads, 0, $handedOver);
                        $payloads = [];
                        continue;
                    }
                    $started = $this->startRead($item, $countsBytes);
                    if ($started->isFailure()) {
                        $this->deliver($payloads, $onPayloads, count($reads), $handedOver);

                        return $started;
                    }
                    $reads[$nextKey++] = $started->getValue();
                }

                if ($reads === []) {
                    $this->deliver($payloads, $onPayloads, 0, $handedOver);
                    break;
                }

                // The answers of the reads that ended are written only now, while the reads that
                // took their slots run, because a write can wait for a lane's write to end, and
                // the slots stood empty for that wait when the answers were written first.
                $this->runningReads = $reads;
                $this->deliver($payloads, $onPayloads, count($reads), $handedOver);
                $payloads = [];
                if ($onPass !== null) {
                    $onPass();
                }

                // While the reads run, the next files are checked a few at a time until a batch
                // waits, so a read that ends finds the next file checked. Each question holds
                // the loop for no more than a few files take, and the reads go on meanwhile.
                if (!$producerSpent && $moreWorkItems !== null && count($queue) < SettingsRegistry::MEDIAINFO_STAT_ASK_BATCH) {
                    $producerSpent = $this->askForMore($moreWorkItems, $queue, $queued, null);
                }

                if ($pace !== null) {
                    $this->tellPace($pace, $reads, $readsEnded, $bytesOfEnded, $countsBytes);
                }

                $this->wait($reads, $deadline, $killGrace, $pause);

                $now = $this->monotonicClock->now();
                $holdChanged = $hold !== null && $hold->version() !== $holdVersion;
                $holdVersion = $hold?->version() ?? 0;
                $anyEnded = false;
                foreach ($reads as $key => $read) {
                    $read->readAvailable();
                    $read->countBytes($now);
                    if ($read->hasEnded()) {
                        if (self::endedWithAnAnswer($read)) {
                            $this->servedAt[$read->item['filePath']] = $now;
                            $this->forgetEndsBefore($now - $this->servedWindowSeconds);
                        }
                        $bytesOfEnded += $read->bytesAsked();
                        $readsEnded++;
                        $payloads[] = $this->endedPayload($read, $deadline, $now);
                        unset($reads[$key]);
                        $finished++;
                        $anyEnded = true;
                        continue;
                    }
                    if ($holdChanged && $hold !== null && $hold->holds($read->item['filePath'])) {
                        $read->abandon();
                        $payloads[] = self::heldPayload($read->item);
                        unset($reads[$key]);
                        $finished++;
                        $anyEnded = true;
                        continue;
                    }
                    if ($read->wroteTooMuch($now)) {
                        $read->abandon();
                        $payloads[] = $this->nothingReadPayload($read->item, 'MediaInfo wrote more than it may about the file, so it was ended.');
                        unset($reads[$key]);
                        $finished++;
                        $anyEnded = true;
                        continue;
                    }
                    $termSentAt = $read->termSentAt();
                    if ($termSentAt === null && $now - $read->startedAt >= $deadline) {
                        $read->terminate($now);
                        if ($this->platform->isWindows()) {
                            $payloads[] = $this->abandonPastDeadline($read, $deadline);
                            unset($reads[$key]);
                            $finished++;
                            $anyEnded = true;
                        }
                        continue;
                    }
                    if ($termSentAt !== null && $now - $termSentAt >= $killGrace) {
                        $payloads[] = $this->abandonPastDeadline($read, $deadline);
                        unset($reads[$key]);
                        $finished++;
                        $anyEnded = true;
                        continue;
                    }
                    if ($onQuiet !== null && $read->quietFor($now, SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS)) {
                        $this->runningReads = $reads;
                        $onQuiet($read->item['filePath']);
                    }
                }
                $pause = $anyEnded ? self::WINDOWS_POLL_FIRST_MICROSECONDS : min($pause * 2, self::WINDOWS_POLL_MAX_MICROSECONDS);

                $this->runningReads = $reads;
                AbandonedChildren::reap();

                if ($now - $lastHeartbeatAt >= SettingsRegistry::MEDIAINFO_POOL_HEARTBEAT_INTERVAL_SECONDS) {
                    $this->logger->verbose(sprintf(
                        'MediaInfo reads: running=%s queued=%s finished=%s/%s rate=%.2f files/s',
                        CountFormatter::format(count($reads)),
                        CountFormatter::format(count($queue)),
                        CountFormatter::format($finished),
                        CountFormatter::format($queued),
                        ($finished - $lastHeartbeatFinished) / max(0.001, $now - $lastHeartbeatAt),
                    ), LogCategory::forClass(self::class));
                    $lastHeartbeatAt = $now;
                    $lastHeartbeatFinished = $finished;
                }
            }
        } finally {
            $this->runningReads = [];
            $this->servedAt = [];
            // An early return leaves reads running, and none of them may outlive the run.
            foreach ($reads as $read) {
                $read->abandon();
            }
        }

        $elapsed = max(0.001, $this->monotonicClock->now() - $startedAt);
        $this->logger->verbose(sprintf(
            'MediaInfo reads finished: payloads=%s elapsed=%.2fs throughput=%.2f files/s',
            CountFormatter::format($handedOver),
            $elapsed,
            $finished / $elapsed,
        ), LogCategory::forClass(self::class));

        return Result::successWithInt($handedOver, 'MediaInfo reads finished.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Asks the producer for the next {@see SettingsRegistry::MEDIAINFO_STAT_TOP_UP_FILES} files
     * and adds them to the queue, and returns whether it answered nothing, which means no work
     * is left. The time the question took is left out of `$pace`'s step when one is given,
     * because no read ran while it was asked.
     *
     * @param callable(int): array<int, array<string, mixed>> $moreWorkItems
     * @param list<array<string, mixed>> $queue
     */
    private function askForMore(callable $moreWorkItems, array &$queue, int &$queued, ?MediaInfoReadPace $pace): bool
    {
        $askedAt = $this->monotonicClock->now();
        $more = $moreWorkItems(SettingsRegistry::MEDIAINFO_STAT_TOP_UP_FILES);
        $pace?->pause($this->monotonicClock->now() - $askedAt);
        if ($more === []) {
            return true;
        }
        foreach ($more as $item) {
            $queue[] = $item;
        }
        $queued += count($more);
        $this->logger->debug(sprintf(
            'Queue topped up with %s; %s queued in this run.',
            CountFormatter::withNoun(count($more), 'file', 'files'),
            CountFormatter::format($queued),
        ), LogCategory::forClass(self::class));

        return false;
    }

    /**
     * Gives the pace the counts as they are with every free slot filled, and writes down the
     * step it ended and where it settled.
     *
     * @param array<int, MediaInfoRead> $reads
     */
    private function tellPace(MediaInfoReadPace $pace, array $reads, int $readsEnded, int $bytesOfEnded, bool $countsBytes): void
    {
        $now = $this->monotonicClock->now();
        $bytes = $bytesOfEnded;
        $stalled = false;
        foreach ($reads as $read) {
            $bytes += $read->bytesAsked();
            $stalled = $stalled || $read->waitsWithoutReading(
                $now,
                SettingsRegistry::MEDIAINFO_READS_AUTO_STALL_SECONDS,
                SettingsRegistry::MEDIAINFO_READS_AUTO_STALL_SECONDS_UNMEASURED,
            );
        }
        $step = $pace->observe($now, count($reads), $readsEnded, $countsBytes ? $bytes : 0, $stalled);
        if ($step !== null) {
            $this->logger->verbose($step, LogCategory::forClass(self::class));
        }
        $news = $pace->takeNews();
        if ($news !== null) {
            $this->logger->info($news, LogCategory::forClass(self::class));
        }
    }

    /** The level a read started now uses: the run's own, or the one the setting gives. */
    private function speed(): MediaInfoParseSpeed
    {
        return $this->runSpeed ?? $this->commands->parseSpeed();
    }

    /** Why mediainfo is not to be given `$filePath`, or null. Every read outside the pool asks too. */
    public function refusal(string $filePath): ?string
    {
        return $this->commands->refusal($filePath);
    }

    /**
     * Waits until a read has news or the next deadline, kill grace or patience is due, at
     * most {@see LONGEST_WAIT_SECONDS}. On POSIX that is a `stream_select()` on the output
     * pipes, and on Windows a pause between polls.
     *
     * @param array<int, MediaInfoRead> $reads
     */
    private function wait(array $reads, int $deadline, float $killGrace, int $pause): void
    {
        if ($this->platform->isWindows()) {
            usleep($pause);

            return;
        }

        $now = $this->monotonicClock->now();
        $wait = self::LONGEST_WAIT_SECONDS;
        $pipes = [];
        foreach ($reads as $read) {
            $pipe = $read->pipe();
            if ($pipe === null) {
                // Its output ended and the process is exiting, so it is looked at again soon.
                $wait = min($wait, 0.001);
                continue;
            }
            $pipes[] = $pipe;
            $termSentAt = $read->termSentAt();
            $due = $termSentAt === null ? $read->startedAt + $deadline : $termSentAt + $killGrace;
            $wait = min($wait, max(0.0, $due - $now));
        }
        if ($pipes === []) {
            usleep((int) ($wait * 1e6));

            return;
        }
        $write = null;
        $except = null;
        $seconds = (int) $wait;
        // A signal interrupts the wait and answers false, which the next pass treats as no news.
        @stream_select($pipes, $write, $except, $seconds, (int) (($wait - $seconds) * 1e6));
    }

    /**
     * Starts one read, its output on Windows going to a file in this process's temp directory.
     *
     * @param array{mediaFileId: int, filePath: string, sourceSize: int, sourceMtime: int} $item
     * @return Result<MediaInfoRead>
     */
    private function startRead(array $item, bool $countsBytes = false): Result
    {
        $outputPath = null;
        if ($this->platform->isWindows()) {
            $outputPath = rtrim($this->tempPaths->getProcessTempDir(), '/\\')
                . '/mediainfo-read-' . (++$this->outputFiles) . '.json';
        }
        $parseSpeed = $this->speed();

        return MediaInfoRead::start(
            $item,
            $this->commands->forFile($item['filePath'], $parseSpeed),
            $parseSpeed,
            $this->platform,
            $outputPath,
            $this->monotonicClock->now(),
            MediaToolMemory::limitBytes(),
            $countsBytes,
        );
    }

    /**
     * The payload for a read whose process ended. A deadline's TERM makes the file unreadable,
     * and a signal from another hand, such as the OOM killer, fails the run's read of it.
     *
     * @return array<string, mixed>
     */
    private function endedPayload(MediaInfoRead $read, int $deadline, float $now): array
    {
        $item = $read->item;
        if ($read->termSentAt() !== null) {
            return self::unreadablePayload($item, $deadline);
        }
        if ($read->crashed()) {
            return $this->nothingReadPayload($item, 'MediaInfo stopped on an error of its own while it read the file.');
        }
        if ($read->isPastLimit()) {
            return $this->nothingReadPayload($item, 'MediaInfo wrote more than it may about the file.');
        }
        $signal = $read->signal();
        if ($signal !== null) {
            return self::failedPayload($item, sprintf(
                'MediaInfo was ended by signal %d after %s, before its deadline of %s, such as by the OOM killer.',
                $signal,
                DurationFormatter::measuredWords($now - $read->startedAt),
                DurationFormatter::words($deadline),
            ));
        }
        $output = $read->output();
        if ($output === '') {
            return self::failedPayload($item, 'MediaInfo produced empty output, exit=' . ($read->exitCode() ?? -1) . '.');
        }

        return [
            'status'        => 'refreshed',
            'mediaFileId'   => $item['mediaFileId'],
            'filePath'      => $item['filePath'],
            'sourceSize'    => $item['sourceSize'],
            'sourceMtime'   => $item['sourceMtime'],
            'mediainfoJson' => $output,
            'parseSpeed'    => $read->parseSpeed->value,
        ];
    }

    /**
     * The payload for a file mediainfo was not given, or could not be let finish. It reads as an
     * answer that describes nothing, so the caller asks ffprobe and, failing that, records the
     * file as unreadable until it changes.
     *
     * @param array{mediaFileId: int, filePath: string, sourceSize: int, sourceMtime: int} $item
     * @return array<string, mixed>
     */
    private function nothingReadPayload(array $item, string $why): array
    {
        $this->logger->warning($why . ' ' . LogText::path($item['filePath']), LogCategory::forClass(self::class));

        return [
            'status'        => 'refreshed',
            'mediaFileId'   => $item['mediaFileId'],
            'filePath'      => $item['filePath'],
            'sourceSize'    => $item['sourceSize'],
            'sourceMtime'   => $item['sourceMtime'],
            'mediainfoJson' => MediaInfoReadCommand::NOTHING_READ,
            'parseSpeed'    => $this->speed()->value,
        ];
    }

    /**
     * Kills a read its deadline ended and stops waiting for it.
     *
     * @return array<string, mixed>
     */
    private function abandonPastDeadline(MediaInfoRead $read, int $deadline): array
    {
        if (!$read->abandon()) {
            $this->logger->verbose(sprintf(
                'MediaInfo (pid=%d) has not ended after its deadline on %s, and is reaped once it does.',
                $read->pid,
                LogText::path($read->item['filePath']),
            ), LogCategory::forClass(self::class));
        }

        return self::unreadablePayload($read->item, $deadline);
    }

    /**
     * Hands a pass's payloads over, unless there are none.
     *
     * @param list<array<string, mixed>> $payloads
     * @param (callable(list<array<string, mixed>>, int): void)|null $onPayloads
     */
    private function deliver(array $payloads, ?callable $onPayloads, int $running, int &$handedOver): void
    {
        if ($payloads === []) {
            return;
        }
        $handedOver += count($payloads);
        if ($onPayloads !== null) {
            $onPayloads($payloads, $running);
        }
    }

    /**
     * @param array<string, mixed> $item
     * @return array{mediaFileId: int, filePath: string, sourceSize: int, sourceMtime: int}
     */
    private static function workItem(array $item): array
    {
        return [
            'mediaFileId' => Cast::toInt($item['mediaFileId'] ?? 0),
            'filePath'    => Cast::toString($item['filePath'] ?? ''),
            'sourceSize'  => Cast::toInt($item['sourceSize'] ?? 0, 0),
            'sourceMtime' => Cast::toInt($item['sourceMtime'] ?? 0, 0),
        ];
    }

    /**
     * @param array{mediaFileId: int, filePath: string, sourceSize: int, sourceMtime: int} $item
     * @return array<string, mixed>
     */
    private static function heldPayload(array $item): array
    {
        return ['status' => self::STATUS_HELD, 'mediaFileId' => $item['mediaFileId'], 'filePath' => $item['filePath']];
    }

    /**
     * The verdict for a file whose own deadline passed. The stats the read began from travel
     * with it, so the caller stores it only if the file still matches them.
     *
     * @param array{mediaFileId: int, filePath: string, sourceSize: int, sourceMtime: int} $item
     * @return array<string, mixed>
     */
    private static function unreadablePayload(array $item, int $deadline): array
    {
        return [
            'status'      => self::STATUS_UNREADABLE,
            'mediaFileId' => $item['mediaFileId'],
            'filePath'    => $item['filePath'],
            'sourceSize'  => $item['sourceSize'],
            'sourceMtime' => $item['sourceMtime'],
            'error'       => 'MediaInfo timed out after ' . $deadline . ' s',
        ];
    }

    /**
     * @param array{mediaFileId: int, filePath: string, sourceSize: int, sourceMtime: int} $item
     * @return array<string, mixed>
     */
    private static function failedPayload(array $item, string $error): array
    {
        return ['status' => 'failed', 'mediaFileId' => $item['mediaFileId'], 'filePath' => $item['filePath'], 'error' => $error];
    }
}

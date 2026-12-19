<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

use App\Core\Diagnostics\AppMemoryProbe;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;

/**
 * Watches each schema step of an update: it logs the step's peak heap and time beside the
 * memory_limit the update runs under, warns when a step passes half of it, and names the step and
 * the reason when PHP stops the process inside a step.
 *
 * The update runs under PHP's memory_limit, and a step that passes it ends the process with a
 * fatal error, which no `catch` sees and after which the step's transaction is rolled back when
 * the connection closes. Without this the update's state said it was still running, the next try
 * started where the last one ended, and nobody learned which step it was or why. A shutdown
 * function is what PHP runs after such an error, so {@see arm()} registers one, and it hands the
 * step and the reason to the caller, which records the failure. Memory set aside before each step
 * is given back first, so the shutdown function has room to write the record after an error that
 * spent the rest.
 *
 * The warning past half the limit is written while the update goes on, so the log and the Events
 * page of a library that comes close to the limit show it before an update runs out.
 *
 * A step's peak heap is the most memory the update's values held while the step ran, which
 * counts what earlier steps left alive and what the step itself made. It is not the memory PHP
 * holds for them, because PHP keeps the pages of a step's freed rows while a few values made
 * beside them live on, and then every later step reported the figure of the step that made
 * them, and passed half of the limit with it, which named steps that used next to nothing.
 */
final class StepWatch
{
    /** The memory set aside while a step runs, which the shutdown function gives back first. */
    private const int RESERVE_BYTES = 2 * 1024 * 1024;

    /**
     * How far the shutdown function raises the memory_limit after a step ran out of it, so the
     * failure can be recorded. The update's process resolves its event flusher then, to land the
     * error on the Events page, which takes more than the memory set aside, and the step is over
     * and changed nothing, so the room serves only the record.
     */
    private const int RECORD_ROOM_BYTES = 32 * 1024 * 1024;

    /** The errors after which PHP ends the process and runs the shutdown functions. */
    private const array FATAL_TYPES = [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_PARSE];

    private ?MigrationStep $current = null;

    private ?string $reserve = null;

    /** @var (\Closure(MigrationStep, string): void)|null */
    private ?\Closure $onFatal = null;

    /** What the shutdown function reaches the watch through, which {@see disarm()} empties. */
    private ?\stdClass $slot = null;

    /**
     * @param string $memoryLimit The memory_limit as PHP reads it, such as "128M", or "-1" for none.
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly string $memoryLimit,
    ) {}

    /** The watch for this process, under the memory_limit it runs under. */
    public static function forThisProcess(LoggerInterface $logger): self
    {
        return new self($logger, (string) ini_get('memory_limit'));
    }

    /**
     * Hands a step that PHP stopped, and the reason in words, to `$onFatal`, which records the
     * failure. The shutdown function is registered once for this watch and holds it through a
     * slot, because a fatal error can free the objects of the frames it ended before the shutdown
     * functions run, as PHP 8.6 does, so the watch must not depend on the frame of the walk that
     * made it. The walk calls {@see disarm()} when it ends, which empties the slot, so neither the
     * watch with its logger nor the migrator and the database that `$onFatal` holds are kept for
     * the rest of the process.
     *
     * @param \Closure(MigrationStep, string): void $onFatal
     */
    public function arm(\Closure $onFatal): void
    {
        $this->onFatal = $onFatal;
        if ($this->slot === null) {
            $slot = new \stdClass();
            $slot->watch = null;
            $this->slot = $slot;
            register_shutdown_function(static function () use ($slot): void {
                if ($slot->watch instanceof self) {
                    $slot->watch->afterShutdown(error_get_last());
                }
            });
        }
        $this->slot->watch = $this;
    }

    /** Lets go of what {@see arm()} was handed, and of the watch itself, once the walk it watches ended. */
    public function disarm(): void
    {
        $this->onFatal = null;
        $this->current = null;
        if ($this->slot !== null) {
            $this->slot->watch = null;
        }
    }

    /**
     * Runs one step, then logs its peak heap and its time beside the memory_limit, and a warning
     * when the heap passed half of it.
     *
     * @param \Closure(): Result<mixed> $apply
     * @return Result<mixed> What the step returned.
     */
    public function run(MigrationStep $step, \Closure $apply): Result
    {
        $this->current = $step;
        $this->reserve = str_repeat("\0", self::RESERVE_BYTES);
        memory_reset_peak_usage();
        $started = hrtime(true);
        try {
            $result = $apply();
        } finally {
            $this->reserve = null;
            $this->current = null;
        }
        $this->report($step, memory_get_peak_usage(), (hrtime(true) - $started) / 1e9);

        return $result;
    }

    /**
     * What the shutdown function does with the last error of the process: a fatal error inside a
     * step is handed to the caller with its reason, and anything else is left alone.
     *
     * @param array{type: int, message: string, file: string, line: int}|null $error
     */
    public function afterShutdown(?array $error): void
    {
        $step = $this->current;
        if ($step === null || $error === null || !in_array($error['type'], self::FATAL_TYPES, true) || $this->onFatal === null) {
            return;
        }
        // The memory set aside is what the log line and the record are written with, after PHP
        // ran out of its own.
        if ($this->reserve !== null) {
            $this->reserve = null;
        }
        $this->current = null;
        $limit = AppMemoryProbe::parseMemoryLimit($this->memoryLimit);
        if ($this->ranOutOfMemory($error['message']) && $limit !== null && $limit > 0) {
            ini_set('memory_limit', (string) ($limit + self::RECORD_ROOM_BYTES));
        }
        ($this->onFatal)($step, $this->reasonFor($error['message']));
    }

    /**
     * The reason a person reads for a fatal error inside a step. Running out of memory is named
     * with the limit, and any other error keeps PHP's own message after a sentence that says what
     * happened, because only a developer reads further.
     */
    public function reasonFor(string $message): string
    {
        if ($this->ranOutOfMemory($message)) {
            return 'The update ran out of the ' . $this->limitText() . ' of memory that PHP lets it use, so PHP stopped it and the step changed nothing.';
        }
        if (str_contains($message, 'Maximum execution time')) {
            return 'The update ran longer than PHP lets it run, so PHP stopped it and the step changed nothing.';
        }

        return 'PHP stopped the update with an error, so the step changed nothing. PHP said: ' . $message;
    }

    /** Whether PHP's message of a fatal error says the process ran out of its memory_limit. */
    private function ranOutOfMemory(string $message): bool
    {
        return str_contains($message, 'memory size') || str_contains($message, 'memory limit');
    }

    private function report(MigrationStep $step, int $peakBytes, float $seconds): void
    {
        $category = LogCategory::forClass(self::class);
        $limit = AppMemoryProbe::parseMemoryLimit($this->memoryLimit);
        $this->logger->info(sprintf(
            'Schema step to v%d (%s) took %.2f s, and its peak heap was %s, %s.',
            $step->targetVersion(),
            $step->describe(),
            $seconds,
            self::megabytes($peakBytes),
            $limit === null ? 'with no memory_limit' : 'of the ' . $this->limitText() . ' memory_limit',
        ), $category);
        if ($limit !== null && $peakBytes * 2 > $limit) {
            $this->logger->warning(sprintf(
                'The update step %s (schema v%d) used %s of memory, more than half of the %s that PHP lets the update use. The update went on, but on a larger library this step could run out of memory and stop the update.',
                $step->describe(),
                $step->targetVersion(),
                self::megabytes($peakBytes),
                $this->limitText(),
            ), $category);
        }
    }

    /** The memory_limit as a person reads it, such as "128 MB", or "no limit". */
    private function limitText(): string
    {
        $limit = AppMemoryProbe::parseMemoryLimit($this->memoryLimit);

        return $limit === null ? 'no limit' : self::megabytes($limit);
    }

    /** A size of memory as a person reads it, such as "30 MB", written by the one formatter of sizes. */
    private static function megabytes(int $bytes): string
    {
        return (new ByteFormatter())->formatCompact($bytes);
    }
}

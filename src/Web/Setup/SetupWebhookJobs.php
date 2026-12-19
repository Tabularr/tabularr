<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Core\Utils\NameMark;
use App\Config\AppDataRoot;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;

/**
 * The record of the last run of each {@see SetupWebhookJobKind}, which the page that started it and
 * the page drawn later both read, so a person who left the page sees each app's result when they
 * come back.
 *
 * A run is a file of the runtime folder, one for each kind, because losing it loses only the words
 * of a run that already ended. Each job writes its own app's step when it ends, and every change
 * reads and writes the file under an exclusive lock, so jobs that end at once keep each other's
 * steps. A new run of a kind replaces the last one, and is refused while a job of the last one
 * still runs, so two runs never write the same app's webhook at once.
 */
final readonly class SetupWebhookJobs
{
    /**
     * How long after the save or the click a job may start and still ask its app. A job that starts
     * later ends without asking, see {@see startedTooLate()}.
     */
    public const int START_SECONDS = 60;

    /**
     * How long after its start a job that never ended reads as stopped: the longest one app's step
     * can take, {@see SetupTriggers::APP_STEP_SECONDS}, with {@see START_SECONDS} for the job's own
     * start, so a job that started in time has ended before then.
     */
    public const int STALE_SECONDS = SetupTriggers::APP_STEP_SECONDS + self::START_SECONDS;

    /** How long after the last of its apps answered a run's results still show on the page. */
    public const int RESULT_SHOWN_SECONDS = 86400;

    public function __construct(private string $runtimeDir) {}

    /** The record of the active data root. */
    public static function atDataRoot(): self
    {
        return new self(AppDataRoot::runtimeDir());
    }

    /**
     * Records a new run of `$kind` whose jobs all run, and answers it, or null while a job of the
     * last run still runs.
     *
     * @param list<SetupWebhookJob> $jobs
     * @param list<string> $off
     * @return Result<SetupWebhookRun|null>
     */
    public function begin(SetupWebhookJobKind $kind, array $jobs, int $port = 0, array $off = [], ?int $now = null): Result
    {
        $now ??= time();
        $started = null;
        $changed = $this->change($kind, function (?SetupWebhookRun $last) use ($jobs, $port, $off, $now, &$started): SetupWebhookRun {
            if ($last !== null && self::settled($last, $now)->isRunning()) {
                return $last;
            }
            $started = new SetupWebhookRun(bin2hex(random_bytes(8)), $now, $jobs, $port, $off);

            return $started;
        });

        return $changed->isFailure() ? $changed : Result::successWithNullableObject($started, SetupWebhookRun::class, $started === null ? 'A run still runs.' : 'Run recorded.', LogLevel::Debug);
    }

    /**
     * Records how one app's step of run `$runId` ended, and answers the run as it stands after it,
     * or null when the record holds another run now. `$whileLocked` gets that run before the lock is
     * let go, so what it writes elsewhere follows the steps in the order they ended.
     *
     * @param (\Closure(SetupWebhookRun): void)|null $whileLocked
     * @return Result<SetupWebhookRun|null>
     */
    public function finish(SetupWebhookJobKind $kind, string $runId, string $connectionId, string $state, string $line, ?int $now = null, ?\Closure $whileLocked = null): Result
    {
        $now ??= time();
        $after = null;
        $changed = $this->change($kind, function (?SetupWebhookRun $last) use ($runId, $connectionId, $state, $line, $now, $whileLocked, &$after): ?SetupWebhookRun {
            $job = $last?->id === $runId ? $last->job($connectionId) : null;
            if ($last === null || $job === null) {
                return $last;
            }
            $after = $last->with($job->ended($state, $line, $now));
            if ($whileLocked !== null) {
                $whileLocked($after);
            }

            return $after;
        });

        return $changed->isFailure() ? $changed : Result::successWithNullableObject($after, SetupWebhookRun::class, 'Step recorded.', LogLevel::Debug);
    }

    /**
     * The last run of `$kind`, with each job that stopped without a word read as failed, or null.
     * The record is read under a shared lock, because a job that writes it empties the file before
     * it writes the run again, and a read between the two would find no run.
     */
    public function last(SetupWebhookJobKind $kind, ?int $now = null): ?SetupWebhookRun
    {
        $path = $this->path($kind);
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return null;
        }
        $handle = @fopen($path, 'r');
        if ($handle === false) {
            return null;
        }
        try {
            $text = flock($handle, LOCK_SH) ? (string) stream_get_contents($handle) : '';
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
        $run = SetupWebhookRun::fromArray(Json::decodeObjectOrEmpty($text));

        return $run === null ? null : self::settled($run, $now ?? time());
    }

    /**
     * The last run of `$kind` while a job of it runs and for {@see RESULT_SHOWN_SECONDS} after its
     * last job ended, which is how long a page shows its results, or null.
     */
    public function shown(SetupWebhookJobKind $kind, ?int $now = null): ?SetupWebhookRun
    {
        $now ??= time();
        $run = $this->last($kind, $now);

        return $run !== null && ($run->isRunning() || $now - $run->endedAt() <= self::RESULT_SHOWN_SECONDS) ? $run : null;
    }

    /** Whether a job of the last run of `$kind` still runs. */
    public function isRunning(SetupWebhookJobKind $kind, ?int $now = null): bool
    {
        return $this->last($kind, $now)?->isRunning() ?? false;
    }

    /**
     * Whether a job that starts now started too late to ask its app. Its step can take
     * {@see SetupTriggers::APP_STEP_SECONDS}, so a job that starts more than {@see START_SECONDS}
     * late could still ask the app after the page read it as stopped and a new run asked the same
     * app beside it.
     */
    public static function startedTooLate(SetupWebhookJob $job, int $now): bool
    {
        return $now - $job->startedAt > self::START_SECONDS;
    }

    /**
     * The seconds until every job of `$run` that still runs reads as failed for running past
     * {@see STALE_SECONDS}, or 0 when none runs, so a page that waits for the run knows when to
     * read it once more if no job says it ended.
     */
    public static function secondsUntilSettled(SetupWebhookRun $run, int $now): int
    {
        $left = 0;
        foreach ($run->jobs as $job) {
            if ($job->isRunning()) {
                $left = max($left, $job->startedAt + self::STALE_SECONDS + 1 - $now);
            }
        }

        return $left;
    }

    /** The run with each job that started too long ago to still run read as failed. */
    private static function settled(SetupWebhookRun $run, int $now): SetupWebhookRun
    {
        foreach ($run->jobs as $job) {
            if ($job->isRunning() && $now - $job->startedAt > self::STALE_SECONDS) {
                $run = $run->with($job->ended(SetupWebhookJob::FAILED, sprintf(
                    'Tabularr stopped waiting for %1$s, because the job that asked %1$s ended without a result, as it does when Tabularr restarts. Try again to ask %1$s once more.',
                    $job->name,
                ), $job->startedAt + self::STALE_SECONDS));
            }
        }

        return $run;
    }

    private function path(SetupWebhookJobKind $kind): string
    {
        return rtrim($this->runtimeDir, '/\\') . '/' . $kind->fileName();
    }

    /**
     * Reads the run, changes it, and writes it back under one exclusive lock.
     *
     * @param \Closure(?SetupWebhookRun): ?SetupWebhookRun $change
     * @return Result<null>
     */
    private function change(SetupWebhookJobKind $kind, \Closure $change): Result
    {
        $path = $this->path($kind);
        $folder = dirname($path);
        if (!is_dir($folder) && !@mkdir($folder, 0750, true) && !is_dir($folder)) {
            return Result::fileSystemFailure('Could not create ' . LogText::path($folder) . NameMark::fromStars(' for the record of the webhooks *Setup* writes.'));
        }
        $handle = @fopen($path, 'c+');
        if ($handle === false) {
            return Result::fileSystemFailure(NameMark::fromStars('Could not open the record of the webhooks *Setup* writes, ') . LogText::path($path) . '.');
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                return Result::fileSystemFailure(NameMark::fromStars('Could not lock the record of the webhooks *Setup* writes, ') . LogText::path($path) . '.');
            }
            $run = $change(SetupWebhookRun::fromArray(Json::decodeObjectOrEmpty((string) stream_get_contents($handle))));
            $text = $run === null ? '' : (Json::encodeValue($run->toArray()) ?? '') . "\n";
            if (!ftruncate($handle, 0) || !rewind($handle) || ($text !== '' && fwrite($handle, $text) !== strlen($text))) {
                return Result::fileSystemFailure(NameMark::fromStars('Could not write the record of the webhooks *Setup* writes, ') . LogText::path($path) . '.');
            }
            fflush($handle);

            return Result::success(NameMark::fromStars('Recorded the webhooks *Setup* writes.'), LogLevel::Debug);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Tasks\User\Manage;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\FileUse\FileUseInspector;
use App\Library\FileUse\Probes\MtimeRecencyProbe;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Plans\ImportEntry;
use App\Tasks\Plans\ImportPlan;

/**
 * Queues Import Files, and holds an import back while a source is still being written.
 *
 * An import has no next run. A recurring task leaves a file another program is writing for
 * its next cycle, but a drop is one launch, so a file the run defers is a file nobody
 * imports. This class owns the wait instead. A launch asks the file-in-use check about every
 * source first, and when one is busy the job is queued with a start time after the file
 * settles. A run that still finds a busy file hands those entries back through
 * {@see queueDeferred()}, which queues them again with a longer wait.
 *
 * The check itself is {@see FileUseInspector}, unchanged, so the launch and the run agree on
 * what busy means. The launch asks it only when `tasks.default_check_file_use` is on, which
 * is the value an import resolves to, because the drop endpoint sends no per-run option and
 * Import Files declares no default for it.
 */
final class ImportLauncher
{
    /** The longest gap between two attempts, in seconds. */
    public const int WAIT_STEP_CEILING_SECONDS = 1800;

    /** How long an import waits for a file before it stops, in seconds. */
    public const int GIVE_UP_AFTER_SECONDS = 21600;

    /** Seconds added past the hot window, so the run never lands on its last second. */
    private const int MARGIN_SECONDS = 2;

    public function __construct(
        private readonly TaskHandler      $taskHandler,
        private readonly TaskRegistry     $taskRegistry,
        private readonly FileUseInspector $fileUseInspector,
        private readonly Config           $config,
        private readonly ResultHandler    $resultHandler,
    ) {}

    /**
     * Queues the import the drop endpoint built. It starts now when every source is settled,
     * and after the busy ones settle otherwise.
     *
     * @param array<string, mixed> $rawPlan
     * @return Result<array{job: array<mixed>, waiting: int, starts_after: string}>
     */
    public function launch(array $rawPlan, ?int $now = null): Result
    {
        $now ??= time();
        $input = [
            'task_key'       => $this->taskRegistry->keyFor(ImportFiles::class),
            'plan'           => $rawPlan,
            'trigger_source' => 'manual',
        ];

        // A plan that does not parse is launched as it is, so the launch refuses it with its
        // own message.
        $parsed = ImportPlan::fromArray($rawPlan);
        $plan = $parsed->isSuccess() ? $parsed->getValue() : null;
        $busy = $plan instanceof ImportPlan && $this->config->settingBool('tasks.default_check_file_use')
            ? $this->busyEntries($plan->entries())
            : [];
        if (!$plan instanceof ImportPlan || $busy === []) {
            return $this->launched($this->taskHandler->launch($input), 0);
        }

        $input['plan'] = $plan->toWaitingArray($plan->entries(), $now, 0);

        return $this->launched(
            $this->taskHandler->launchDelayed($input, self::waitFor($busy, 0, $now)),
            count($busy),
        );
    }

    /**
     * Queues again the entries a run deferred, after a wait that doubles each round up to
     * {@see WAIT_STEP_CEILING_SECONDS}. An import that has waited
     * {@see GIVE_UP_AFTER_SECONDS} is not queued again, and the failure says which files
     * were left where they are.
     *
     * @param list<ImportEntry>    $deferred
     * @param array<string, mixed> $options  The run's resolved options, carried to the next run.
     * @return Result<array{job: array<mixed>, waiting: int, starts_after: string}>
     */
    public function queueDeferred(ImportPlan $plan, array $deferred, array $options, ?int $now = null): Result
    {
        $now ??= time();
        if ($deferred === []) {
            return Result::noOp('No import entry was deferred.')->withCategory(LogCategory::forClass(self::class));
        }

        $waitingSince = $plan->waitingSince ?? $now;
        if ($now - $waitingSince >= self::GIVE_UP_AFTER_SECONDS) {
            return Result::fileSystemFailure(sprintf(
                "Stopped waiting after %d hours for %s that %s still being written. %s not imported:\n%s",
                intdiv(self::GIVE_UP_AFTER_SECONDS, 3600),
                CountFormatter::withNoun(count($deferred), 'file', 'files'),
                count($deferred) === 1 ? 'is' : 'are',
                count($deferred) === 1 ? 'It was' : 'They were',
                implode("\n", array_map(static fn(ImportEntry $e): string => $e->path, $deferred)),
            ), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        $round = $plan->waitRound + 1;

        return $this->launched(
            $this->taskHandler->launchDelayed([
                'task_key'       => $this->taskRegistry->keyFor(ImportFiles::class),
                'plan'           => $plan->toWaitingArray($deferred, $waitingSince, $round),
                'trigger_source' => 'manual',
                'options'        => $options,
            ], self::waitFor($deferred, $round, $now)),
            count($deferred),
        );
    }

    /**
     * Seconds to wait before the next attempt: until the newest busy file leaves the hot
     * window, or the whole window for a file busy for another reason, and never less than
     * the round's step. Round 0 is the launch, and round n waits at least the window times
     * 2^(n-1), capped at {@see WAIT_STEP_CEILING_SECONDS}.
     *
     * @param list<ImportEntry> $entries
     */
    public static function waitFor(array $entries, int $round, int $now): int
    {
        $settle = 0;
        foreach ($entries as $entry) {
            $mtime = @filemtime(WindowsLongPath::forPhp($entry->path));
            $remaining = $mtime === false ? 0 : MtimeRecencyProbe::secondsUntilSettled($mtime, $now);
            $settle = max($settle, $remaining > 0 ? $remaining : SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS);
        }

        $step = $round < 1 ? 0 : min(
            self::WAIT_STEP_CEILING_SECONDS,
            SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS * (2 ** min($round - 1, 10)),
        );

        return max($settle, $step) + self::MARGIN_SECONDS;
    }

    /**
     * The entries whose source the file-in-use check reports busy right now.
     *
     * @param list<ImportEntry> $entries
     * @return list<ImportEntry>
     */
    private function busyEntries(array $entries): array
    {
        $busy = [];
        foreach ($entries as $entry) {
            if (!is_file(WindowsLongPath::forPhp($entry->path))) {
                continue;
            }
            if ($this->fileUseInspector->inspect($entry->path)->isInUse()) {
                $busy[] = $entry;
            }
        }

        return $busy;
    }

    /**
     * @param Result<mixed> $launch
     * @return Result<array{job: array<mixed>, waiting: int, starts_after: string}>
     */
    private function launched(Result $launch, int $waiting): Result
    {
        $logged = $launch->log($this->resultHandler, __METHOD__);
        if ($logged->isFailureOrNoOp()) {
            return $logged;
        }

        $value = $logged->getValue();
        $job = is_array($value) ? $value : [];
        $startsAfter = Cast::toString($job['not_before'] ?? '');
        $message = $waiting === 0
            ? 'The import is queued.'
            : sprintf('%s %s still being written, so the import starts after %s.', CountFormatter::withNoun($waiting, 'file', 'files'), $waiting === 1 ? 'is' : 'are', $startsAfter);

        return Result::successWithArray(
            ['job' => $job, 'waiting' => $waiting, 'starts_after' => $startsAfter],
            $message,
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }
}

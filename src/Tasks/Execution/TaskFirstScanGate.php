<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryFirstScans;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Jobs\FirstScanHold;

/**
 * What a user task does on a library whose first scan has not finished: a manual launch warns
 * and runs, and a scheduled one is skipped with a warning until a later run finds the scan
 * done. The task still works there, but it reads each file first, so it runs slower, and finds
 * no Sonarr, Radarr or media server ids. A system task is never held, except a scan nobody
 * asked for, a schedule's among them, on a library whose first scan has not started, which
 * {@see scanTargets()} drops.
 * {@see TaskHandler::launch()} asks it. See docs/TASK_ENGINE.md "Before a library's first scan".
 */
class TaskFirstScanGate
{
    /**
     * The trigger sources that are skipped, which are the automatic schedule runs that
     * {@see \App\Scheduling\ScheduledTaskLauncher} starts. Run Now on the Schedules page is a
     * person asking, so it runs.
     */
    public const array SKIPPED_TRIGGERS = ['schedule', 'schedule-catchup'];

    /** The launch input asking for the notice instead of a job, which only the browser's door sets. */
    public const string NOTICE_INPUT = 'first_scan_notice';

    /** The launch input and request field that answer the notice with Run Anyway. */
    public const string ACKNOWLEDGED_INPUT = 'first_scan_acknowledged';

    public function __construct(
        private readonly LibraryFirstScans $libraryFirstScans,
        private readonly FirstScanHold $firstScanHold,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The targets a scan keeps when the folder watcher, Get Recent Changes from Managers and Servers, a connection's
     * trigger, or a schedule queued it: those of no library whose first scan has not started.
     * Any other task or source keeps them all, and so does a scan with no target, which none of
     * those queue, because a schedule's scan of every library names each library path.
     *
     * @param list<string> $targetPaths
     * @return array{list<string>, string, list<string>} The kept targets, the sentence a launch
     *         that kept none answers with, and the names of the libraries a schedule's scan
     *         left out while it kept others, which its task log then names.
     */
    public function scanTargets(TaskDefinition $definition, string $triggerSource, array $targetPaths): array
    {
        if ($definition->getScanPreset() === null || $targetPaths === [] || !FirstScanHold::holdsSource($triggerSource)) {
            return [$targetPaths, '', []];
        }
        $kept = $this->firstScanHold->foldersToScan($targetPaths, $triggerSource);
        if ($kept === []) {
            return [[], $this->firstScanHold->heldMessage($targetPaths, $triggerSource, $definition->getLabel()), []];
        }
        $leftOut = count($kept) < count($targetPaths) && FirstScanHold::isScheduledRun($triggerSource)
            ? array_column($this->firstScanHold->heldLibraries($targetPaths), 'name')
            : [];

        return [$kept, '', $leftOut];
    }

    /**
     * The libraries `$targetPaths` reach whose first scan has not finished, or none for a
     * system task. A failed read answers none, because this gate only ever warns or delays.
     *
     * @param list<string> $targetPaths
     * @return list<array{id: int, name: string}>
     */
    public function pendingLibraries(TaskDefinition $definition, array $targetPaths): array
    {
        if ($definition->isSystemTask()) {
            return [];
        }
        $pending = $this->libraryFirstScans->pendingFor($targetPaths)->log($this->resultHandler, __METHOD__);

        return $pending->isSuccess() ? $pending->getValue() : [];
    }

    /**
     * The warning that skips a scheduled run on `$pending`, or null when the run goes ahead
     * because a person started it or every library has finished its first scan.
     *
     * @param list<array{id: int, name: string}> $pending From {@see pendingLibraries()}.
     */
    public static function scheduleSkip(TaskDefinition $definition, string $triggerSource, array $pending): ?string
    {
        if ($pending === [] || !in_array($triggerSource, self::SKIPPED_TRIGGERS, true)) {
            return null;
        }

        return sprintf(
            'Skipped a scheduled run of %s: the first scan of %s has not finished. The next scheduled run tries again.',
            $definition->getLabel(),
            LibraryFirstScans::namesOf($pending),
        );
    }

    /**
     * The notice a manual launch shows before it runs, and the warning the API returns.
     *
     * @param list<array{id: int, name: string}> $libraries
     */
    public static function noticeMessage(array $libraries): string
    {
        $names = LibraryFirstScans::namesOf($libraries);

        return sprintf(
            'The first scan of %s has not finished. This task reads each file first, so it runs slower,'
            . ' and it finds no Sonarr, Radarr, Lidarr, or media server IDs.',
            $names,
        );
    }

    /**
     * The answer of a launch that asks the first-scan question and starts nothing, which the
     * browser shows before it sends the launch again with Run Anyway.
     *
     * @param list<array{id: int, name: string}> $libraries
     * @return Result<array{job_id: int, task_key: string, first_scan_notice: array{message: string, libraries: list<array{id: int, name: string}>}}>
     */
    public static function noticeAnswer(string $taskKey, array $libraries): Result
    {
        return Result::successWithArray([
            'job_id' => 0,
            'task_key' => $taskKey,
            'first_scan_notice' => [
                'message' => self::noticeMessage($libraries),
                'libraries' => $libraries,
            ],
        ], 'The launch waits for the first-scan notice to be answered.', LogLevel::Debug)->withCategory(LogCategory::forClass(TaskHandler::class));
    }
}

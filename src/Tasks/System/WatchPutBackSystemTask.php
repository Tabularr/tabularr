<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionReach;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackLedgers;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackOutcome;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackService;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use Override;

/**
 * Restore Watch History After Renames: after files took other episode numbers, waits until each media server
 * lists them and makes every file's marks those saved before the rename.
 *
 * What it logs is counts and account names. Who watched what is in the save alone.
 */
#[ReadsConnections(through: [\App\MediaServer\WatchHistory\PutBack\WatchPutBackService::class])]
final readonly class WatchPutBackSystemTask implements ExecutableTask
{
    public function __construct(
        private WatchPutBackLedgers $ledgers,
        private WatchPutBackService $service,
        private TaskDeadline $deadline,
        private ResultHandler $resultHandler,
        private ConnectionReach $reach,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        return Result::success('Input validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $stop = fn(): bool => $reporter->isCancelRequested() || $this->deadline->runLimitFailure() !== null;
        $outcomes = [];
        $problems = [];
        $notRead = $this->reach->notRead();
        foreach ($this->ledgers->waiting() as $ledger) {
            if (!$ledger->contents()->owes()) {
                $ledger->finish();
                continue;
            }
            if ($stop()) {
                $ledger->release();
                continue;
            }
            $put = $this->service->putBack(
                $ledger,
                $context->getJobId(),
                $stop,
                static fn(string $what) => $reporter->emit('running', 0, $what, null, 'info'),
                static function (): void {
                    sleep(SettingsRegistry::WATCH_PUT_BACK_LOOK_SECONDS);
                },
                $notRead,
            )->log($this->resultHandler, __METHOD__);
            if ($put->isFailure()) {
                $problems[] = ReaderMessage::of($put);
                continue;
            }
            $outcomes[] = $put->getValue();
        }
        // A ledger it did not finish waits, so the next run goes on with it.
        $stopped = $this->deadline->runLimitStop('Restore Watch History After Renames', '', self::sentence($outcomes, $problems, false));
        if ($stopped !== null) {
            return $stopped;
        }
        // The servers that did not answer lead, so the part of the line the Tasks row shows
        // before it is cut names them.
        $lead = $notRead->sentences('its watch history was not put back', 'their watch history was not put back');
        $message = $lead === '' ? self::sentence($outcomes, $problems) : trim($lead . ' ' . self::sentence($outcomes, $problems, false));
        $hasProblems = $problems !== [] || array_any($outcomes, static fn(WatchPutBackOutcome $outcome): bool => $outcome->problems !== []);
        $failed = !$notRead->isEmpty() || $hasProblems;
        $changed = array_any($outcomes, static fn(WatchPutBackOutcome $outcome): bool => $outcome->reports !== []);

        return Result::successWithObject(new SystemTaskOutcome($message, $changed, $failed, onlyOutages: $hasProblems ? null : $this->reach->onlyOutages($notRead)), $message)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The closing line, which names each server once, however many runs left it something, and
     * then says which libraries show a series in another episode order and got its marks by episode.
     *
     * @param list<WatchPutBackOutcome> $outcomes
     * @param list<string> $problems
     * @param bool $nothingSaysSo whether a line with nothing to say says that nothing was left, which
     *                            it does not after a sentence that named a server it could not read
     */
    private static function sentence(array $outcomes, array $problems, bool $nothingSaysSo = true): string
    {
        $servers = [];
        foreach (array_merge(...array_map(static fn(WatchPutBackOutcome $outcome): array => $outcome->reports, $outcomes)) as ['connection' => $key, 'server' => $name, 'report' => $report]) {
            $servers[$key] = ['name' => $name, 'report' => isset($servers[$key]) ? $servers[$key]['report']->plus($report) : $report];
        }
        $sentences = [
            ...array_map(static fn(array $server): string => $server['name'] . ': ' . WatchHistoryRestoreSystemTask::sentence($server['report'], false, true), array_values($servers)),
            ...array_values(array_unique(array_merge(...array_map(static fn(WatchPutBackOutcome $outcome): array => $outcome->notes, $outcomes)))),
            ...array_values(array_unique([...array_merge(...array_map(static fn(WatchPutBackOutcome $outcome): array => $outcome->problems, $outcomes)), ...$problems])),
            ...(array_any($outcomes, static fn(WatchPutBackOutcome $outcome): bool => $outcome->again) ? ['What is left is tried again.'] : []),
        ];

        return $sentences === [] && $nothingSaysSo ? 'No watch history was left to put back.' : implode(' ', $sentences);
    }
}

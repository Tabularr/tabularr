<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Connections\Registry\ConnectionDataClear;
use App\Connections\Registry\ConnectionDataClearOutcome;
use App\Connections\Registry\ConnectionDataClearRepository;
use App\Connections\Registry\ConnectionDataClears;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Merge\MediaTitleOwedMerges;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use Override;

/**
 * Deletes the data of every connection owed a clear, oldest first, then merges again the titles
 * that lost a source.
 *
 * It conflicts with every task that writes a connection's rows, so none of them fills what it
 * empties. A run that stops leaves the rest owed, and {@see ConnectionDataClearDuty} starts it
 * again. A clear that fails holds back no other one.
 */
class ConnectionDataClearSystemTask implements ExecutableTask
{
    /** The share of the progress bar the deletes take, with the merges after them. */
    private const int DELETE_PERCENT = 85;

    public function __construct(
        private readonly ConnectionDataClearRepository $repository,
        private readonly ConnectionDataClears $clears,
        private readonly ConnectionRegistry $connections,
        private readonly MediaTitleOwedMerges $owedMerges,
        private readonly VersionedCache $cache,
        private readonly ResultHandler $resultHandler,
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
        $rows = 0;
        $names = [];
        $seen = [];
        $failed = null;
        while (true) {
            $owed = $this->repository->owed();
            if ($owed->isFailure()) {
                return $owed;
            }
            // Read again after each clear, because another connection may be deleted meanwhile.
            $next = array_values(array_filter($owed->getValue(), static fn(ConnectionDataClear $clear): bool => !isset($seen[$clear->connectionId])));
            if ($next === [] || $reporter->isCancelRequested()) {
                break;
            }
            $clear = $next[0];
            $seen[$clear->connectionId] = true;
            // A deletion that was taken back leaves the connection in the registry, so its clear is skipped.
            if ($clear->deleted && $this->connections->getConnection($clear->configKey) !== null) {
                continue;
            }
            $cleared = $this->clear($clear, $reporter);
            if ($cleared->isFailure()) {
                $failed ??= $cleared->log($this->resultHandler, __METHOD__);
                continue;
            }
            $rows += $cleared->getValue()->rows;
            if ($cleared->getValue()->finished) {
                $names[] = $clear->name;
            }
        }
        if ($rows === 0 && $names === [] && $failed === null) {
            return $this->ended('No connection data is owed a clear.', false, LogLevel::Debug);
        }

        $merged = $reporter->isCancelRequested() ? null : $this->merge($reporter);
        $this->cache->bump(CacheNamespace::FIELD_POPULATION)->log($this->resultHandler, __METHOD__);
        foreach ([$failed, $merged] as $result) {
            if ($result !== null && $result->isFailure()) {
                return $result;
            }
        }
        // The rows deleted are the run's count, which the results bar shows.
        $count = SystemTaskCount::all($rows, 'row', 'rows', 'deleted');
        if ($names === []) {
            return $this->ended('Stopped before it finished. The next run clears the rest.', true, LogLevel::Info, $count);
        }

        return $this->ended(sprintf(
            NameMark::fromStars('Cleared %s. The space returns to the disk after *Optimize*, in ') . NameMark::of(SettingsPath::Database->value) . '.',
            ListWords::joined($names),
        ), true, LogLevel::Info, $count);
    }

    /** @return Result<int> the titles merged */
    private function merge(TaskProgressReporter $reporter): Result
    {
        $reporter->writeNextLine();
        $reporter->emit('running', self::DELETE_PERCENT, 'Merging the titles that lost a source.', null, 'info');

        return $this->owedMerges->repay(static function (int $titles) use ($reporter): bool {
            $reporter->emit('running', self::DELETE_PERCENT, sprintf('Merged %s that lost a source.', CountFormatter::withNoun($titles, 'title', 'titles')), null, 'info');

            return !$reporter->isCancelRequested();
        });
    }

    /** @return Result<ConnectionDataClearOutcome> */
    private function clear(ConnectionDataClear $clear, TaskProgressReporter $reporter): Result
    {
        $verb = $clear->deleted ? 'Deleting' : 'Clearing';
        $reporter->emit('running', 1, sprintf('%s the data of %s.', $verb, LogText::name($clear->name)), null, 'info');

        return $this->clears->run($clear, function (int $deleted, int $total) use ($clear, $verb, $reporter): bool {
            $reporter->emit(
                'running',
                $total < 1 ? 1 : max(1, min(self::DELETE_PERCENT, intdiv($deleted * self::DELETE_PERCENT, $total))),
                sprintf('%s the data of %s: %s.', $verb, LogText::name($clear->name), CountFormatter::withNoun($deleted, 'row', 'rows')),
                null,
                'info',
            );

            return !$reporter->isCancelRequested();
        });
    }

    /** @return Result<TaskOutcome|null> */
    private function ended(string $message, bool $notable, LogLevel $level, ?SystemTaskCount $count = null): Result
    {
        $outcome = new SystemTaskOutcome($message, $notable, count: $count);

        return Result::successWithObject($outcome, $outcome->terminalMessage(), $level)
            ->withCategory(LogCategory::forClass(self::class));
    }
}

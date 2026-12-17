<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\MetadataProviderDetailsSwitch;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use Override;

/**
 * Deletes the keywords, companies, ratings, and official lists of every TMDB or TheTVDB
 * connection whose Details to Keep is Standard, a range of titles at a time.
 *
 * Saving a connection that turned Detailed off queues it. It reads which connections keep
 * Standard from config.json, so a run finds every connection that still has rows to delete, and
 * a run that stops leaves the rest to the next run, or to each title's next fetch, which keeps no
 * details. It conflicts with every task that writes a connection's rows, so no fetch writes
 * details while it deletes them.
 */
class DeleteProviderDetailsSystemTask implements ExecutableTask
{
    public function __construct(
        private readonly ConnectionRegistry $connections,
        private readonly ConnectionRepository $repository,
        private readonly MetadataProviderDetailsSwitch $details,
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
        $deleted = 0;
        $names = [];
        foreach ($this->standardConnections() as $connection) {
            if ($reporter->isCancelRequested()) {
                break;
            }
            $id = $this->repository->getIdByConfigKey($connection->id)->log($this->resultHandler, __METHOD__);
            if ($id->isFailure()) {
                return $id;
            }
            // A connection the config sync has not written yet holds no rows.
            if ($id->getValue() === 0) {
                continue;
            }
            $kept = $this->details->keptRows($id->getValue());
            if ($kept->isFailure()) {
                return $kept;
            }
            $total = $kept->getValue();
            if ($total === 0) {
                continue;
            }
            $reporter->emit('running', 1, sprintf('Deleting the details %s kept.', LogText::name($connection->name)), null, 'info');
            $done = 0;
            foreach ($this->details->delete($id->getValue()) as $step) {
                if ($step->isFailure()) {
                    return $step;
                }
                $done += $step->getValue();
                $reporter->emit(
                    'running',
                    max(1, min(99, intdiv($done * 100, max(1, $total)))),
                    sprintf('Deleting the details %s kept: %s.', LogText::name($connection->name), CountFormatter::withNoun($done, 'row', 'rows')),
                    null,
                    'info',
                );
                if ($reporter->isCancelRequested()) {
                    break;
                }
            }
            $deleted += $done;
            $names[] = $connection->name;
        }
        if ($names === []) {
            return $this->ended('No connection that keeps Standard has details to delete.', false, LogLevel::Debug);
        }
        $this->cache->bump(CacheNamespace::FIELD_POPULATION)->log($this->resultHandler, __METHOD__);

        // The rows deleted are the run's count, which the results bar shows.
        return $this->ended(sprintf('Cleared the details of %s.', ListWords::joined($names)), true, LogLevel::Info, SystemTaskCount::all($deleted, 'row', 'rows', 'deleted'));
    }

    /** @return list<Connection> the connections of a type that offers Details to Keep and keep Standard */
    private function standardConnections(): array
    {
        return array_values(array_filter(
            $this->connections->getConnections(),
            static fn(Connection $connection): bool => ConnectionTypeCatalog::keepsDetails($connection->type) && !$connection->keepsDetails(),
        ));
    }

    /** @return Result<TaskOutcome|null> */
    private function ended(string $message, bool $notable, LogLevel $level, ?SystemTaskCount $count = null): Result
    {
        $outcome = new SystemTaskOutcome($message, $notable, count: $count);

        return Result::successWithObject($outcome, $outcome->terminalMessage(), $level)
            ->withCategory(LogCategory::forClass(self::class));
    }
}

<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Database\CompactedDatabase;
use App\Core\Database\DatabaseCompaction;
use App\Core\Database\DatabaseDamageHealthCheck;
use App\Core\Database\DatabaseDamageMarker;
use App\Core\Database\MainDatabase;
use App\Core\Database\PlannerStatisticsRefresher;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteFreeSpace;
use App\Core\Database\SqliteIntegrityCheck;
use App\Core\Database\WriteAheadLog;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Cleanup\SearchIndexCompactor;
use App\MediaProcessing\Metadata\Cache\MkvMergeMetadataCache;
use App\MediaProcessing\Pipeline\Contracts\DatabaseInterface;
use App\MetadataProvider\Repositories\MetadataProviderLookupSweep;
use App\Scheduling\ScheduledTaskLauncher;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\History\TaskRunHistory;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\StepStages;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use Override;

/**
 * System task that prunes stale rows and reclaims disk space across every SQLite database
 * the app maintains: the mkvmerge cache, the
 * task-run history table, the main library database and the attached runtime.db. It runs
 * through the task engine, so it can be triggered from the UI and reports progress.
 *
 * A bare `VACUUM` on the shared main connection compacts only the main library database,
 * which now includes the cache tables cache_versions and cache_folder_counts, so those need
 * no separate vacuum. runtime.db is an attached schema, so it must be vacuumed explicitly
 * through RuntimeDatabase.
 *
 * Before the vacuums it also deletes the keywords, companies, ratings, and official lists of the
 * metadata providers that no title links any more, through {@see MetadataProviderLookupSweep},
 * because a connection that keeps Detailed never runs the other sweeps, and the vacuum then
 * hands their pages back in the same run.
 *
 * The order matters. The FTS search indexes are compacted before the vacuums, and that
 * sequence is what makes the pass work. `VACUUM` reclaims only pages already on the
 * freelist, and
 * dead FTS index data is not on it, which is why this task used to report success while
 * leaving 65 MB of emptied index in the file. Compacting first moves those pages to the
 * freelist so the vacuum that follows returns them to the operating system in the same run.
 * See {@see SearchIndexCompactor}.
 *
 * `VACUUM` rewrites the file but never touches `sqlite_stat1`, so a database could come out
 * of this task compacted and still be planned from stale row counts.
 * {@see PlannerStatisticsRefresher} therefore runs last, after the prunes that changed
 * those counts, so pressing "Optimize" leaves the planner current as well as the file
 * small. It is the same service Prune History and Logs runs daily. This task exists for the
 * user who wants it now, and for the weekly `database-optimize` schedule.
 *
 * The pass starts with SQLite's `quick_check` on tabularr.db and on runtime.db, each opened
 * by itself. Damage stops it before anything writes, narrows {@see DatabaseDamageMarker} to
 * the damaged files for the Status and Events pages, and fails the task, because a vacuum or
 * a prune on a damaged file can spread the damage. A clean check of both clears the marker.
 *
 * The run of the schedule compacts a database only where that gives back a tenth of its file or
 * more, and does everything else every time, see {@see leavesAsItIs()}. While it compacts, the
 * background runner, the queue, and the calls of other apps wait, see {@see DatabaseCompaction}.
 *
 * The weekly system schedule `database-optimize`, every Monday at 00:30, and the Settings,
 * Database button are the only launchers. It is never chained off adding or removing a library,
 * a scan, a purge or a large ingest. `VACUUM` exclusive-locks the whole file, so those are the worst possible moments, and it
 * is the Plex pattern this install refuses. A source-scan test keeps the launch sites to
 * those two plus this class.
 */
class DatabaseOptimizeSystemTask implements ExecutableTask
{
    /** The main library database and runtime.db. */
    private const int DATABASES = 2;

    public function __construct(
        private readonly MkvMergeMetadataCache  $mkvMergeMetadataCache,
        private readonly TaskRunHistory         $taskRunHistory,
        private readonly MainDatabase        $mainDatabase,
        private readonly RuntimeDatabase        $runtimeDatabase,
        private readonly SearchIndexCompactor   $searchIndexCompactor,
        private readonly PlannerStatisticsRefresher $plannerStatisticsRefresher,
        private readonly LoggerInterface        $logger,
        private readonly ResultHandler          $resultHandler,
        private readonly TaskDeadline $deadline,
        private readonly SqliteIntegrityCheck   $integrityCheck,
        private readonly DatabaseDamageMarker   $damageMarker,
        private readonly MetadataProviderLookupSweep $providerLookupSweep,
        private readonly DatabaseCompaction     $compaction,
        private readonly ByteFormatter          $byteFormatter,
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
        $this->logger->debug('execute: jobId=' . $context->getJobId(), LogCategory::forClass(self::class));
        /** @var array<int, array{label: string, db: DatabaseInterface}> $caches */
        $caches = [
            ['label' => 'mkvmerge metadata cache', 'db' => $this->mkvMergeMetadataCache],
            ['label' => 'Task run history', 'db' => $this->taskRunHistory],
        ];
        $steps = StepStages::declare(['Integrity check', ...array_column($caches, 'label'), 'Provider lookup rows', 'Search indexes', 'Main library database', 'Runtime database (runtime.db)', 'Query planner statistics'], $reporter);
        $reporter->emit('running', 2, 'Checking database integrity.', null, 'info');

        $damage = $this->checkIntegrity();
        if ($damage !== null) {
            $reporter->emit('failed', 100, ReaderMessage::of($damage), null, 'error');

            return $damage;
        }

        $steps->done();
        $reporter->writeNextLine();
        $reporter->emit('running', 5, NameMark::fromStars('Starting *Optimize Databases* (prune + vacuum).'), null, 'info');

        // Five steps beyond the cache and history prunes: the sweep of the provider lookup
        // rows, the search-index compaction, the two vacuums, covering the main library
        // database that now also holds the cache tables and the attached runtime.db a bare
        // main VACUUM does not reach, and the planner statistics refresh.
        $total = count($caches) + 5;
        $completed = 0;
        $failures = [];

        foreach ($caches as $cache) {
            $stopped = $this->deadline->runLimitFailure();
            if ($stopped !== null) {
                return $stopped;
            }

            $this->logger->verbose('Optimizing ' . $cache['label'] . '...', LogCategory::forClass(self::class));
            $result = $cache['db']->optimize();
            $this->resultHandler->log($result, __METHOD__);
            if ($result->isFailure()) {
                $failures[] = $cache['label'];
            }
            self::endStep($steps, $result);

            $completed++;
            $percent = (int) (($completed / $total) * 90);
            $reporter->writeNextLine();
            $reporter->emit('running', min(90, $percent), 'Optimized ' . $cache['label'] . '.', null, 'info');
        }

        // Delete the keywords, companies, ratings, and official lists no title links any more,
        // before the vacuums, so the vacuum hands their pages back in the same run.
        $stopped = $this->deadline->runLimitFailure();
        if ($stopped !== null) {
            return $stopped;
        }

        $this->logger->verbose('Deleting unlinked provider lookup rows...', LogCategory::forClass(self::class));
        $sweepResult = $this->providerLookupSweep->run();
        $this->resultHandler->log($sweepResult, __METHOD__);
        if ($sweepResult->isFailure()) {
            $failures[] = 'Provider lookup rows';
        }
        self::endStep($steps, $sweepResult);

        $completed++;
        $reporter->writeNextLine();
        $reporter->emit('running', min(90, (int) (($completed / $total) * 90)), 'Deleted unlinked provider lookup rows.', null, 'info');

        // Every other process waits while the indexes and the databases are compacted, because
        // SQLite lets nothing else write meanwhile. See DatabaseCompaction.
        /** @var list<string> $said */
        $said = [];
        $compacted = 0;
        $stopped = $this->compaction->run(function () use ($context, $reporter, $steps, $total, &$completed, &$failures, &$said, &$compacted): ?Result {
            return $this->compactIndexes($reporter, $steps, $total, $completed, $failures)
                ?? $this->compactDatabases($context, $reporter, $steps, $total, $completed, $failures, $said, $compacted);
        });
        if ($stopped !== null) {
            return $stopped;
        }

        // Refresh the planner statistics last. `VACUUM` rewrites the file but never touches
        // `sqlite_stat1`, so without this a user who pressed "Optimize" would get a
        // compacted database still planned from whatever row counts it last recorded. It is
        // last because the prunes above are what changed those counts. See
        // {@see PlannerStatisticsRefresher}.
        $stopped = $this->deadline->runLimitFailure();
        if ($stopped !== null) {
            return $stopped;
        }

        $this->logger->verbose('Refreshing query planner statistics...', LogCategory::forClass(self::class));
        $statisticsResult = $this->plannerStatisticsRefresher->run();
        $this->resultHandler->log($statisticsResult, __METHOD__);
        if ($statisticsResult->isFailure()) {
            $failures[] = 'Query planner statistics';
        }
        self::endStep($steps, $statisticsResult);

        $completed++;
        $reporter->emit('running', min(98, (int) (($completed / $total) * 90)), 'Refreshed query planner statistics.', null, 'info');

        if ($failures !== []) {
            $message = NameMark::fromStars('*Optimize Databases* completed with failures: ') . implode(', ', $failures) . '.';
            $reporter->emit('failed', 100, $message, null, 'error');
            return Result::runtimeFailure($message)->withCategory(LogCategory::forClass(self::class));
        }

        // The databases compacted, of those there are, are the run's count, which the results bar
        // shows, and the line says what each gave back or why it was left as it is.
        $outcome = new SystemTaskOutcome(
            implode(' ', $said) . ' ' . NameMark::fromStars('*Optimize Databases* also deleted old cached rows, made the search indexes smaller, and refreshed the statistics that keep lists fast.'),
            count: new SystemTaskCount($compacted, self::DATABASES, 'database', 'databases', 'compacted'),
        );

        return Result::successWithObject($outcome, $outcome->terminalMessage())->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Compacts the FTS search indexes, before the databases. Their dead pages are not on the
     * freelist, so a vacuum alone cannot see them, and compacting first is what lets the vacuum
     * hand them back. Answers why the run stops, or null.
     *
     * @param list<string> $failures
     * @return Result<null>|null
     */
    private function compactIndexes(TaskProgressReporter $reporter, StepStages $steps, int $total, int &$completed, array &$failures): ?Result
    {
        $stopped = $this->deadline->runLimitFailure();
        if ($stopped !== null) {
            return $stopped;
        }

        $this->logger->verbose('Compacting search indexes...', LogCategory::forClass(self::class));
        $compactResult = $this->compaction->locking(CompactedDatabase::Main, fn(): Result => $this->searchIndexCompactor->compact());
        $this->resultHandler->log($compactResult, __METHOD__);
        if ($compactResult->isFailure()) {
            // A disk that ran out of room gets back what the rebuild wrote.
            WriteAheadLog::empty($this->mainDatabase->getDb(), SqliteFreeSpace::MAIN_SCHEMA);
            $failures[] = 'Search indexes';
        }
        self::endStep($steps, $compactResult);

        $completed++;
        $reporter->writeNextLine();
        $reporter->emit('running', min(90, (int) (($completed / $total) * 90)), 'Compacted search indexes. The databases are next, and other tasks, schedules, and calls of other apps wait until they are compacted.', null, 'info');

        return null;
    }

    /**
     * Compacts the main library database and the attached runtime.db, each where this run
     * compacts it: see {@see leavesAsItIs()}. Answers why the run stops, or null.
     *
     * @param list<string> $failures
     * @param list<string> $said What became of each database, a sentence each.
     * @return Result<null>|null
     */
    private function compactDatabases(TaskExecutionContext $context, TaskProgressReporter $reporter, StepStages $steps, int $total, int &$completed, array &$failures, array &$said, int &$compacted): ?Result
    {
        $main = $this->mainDatabase->getDb();

        /** @var array<int, array{label: string, name: string, schema: string, database: CompactedDatabase, run: \Closure(): Result<null>}> $vacuums */
        $vacuums = [
            ['label' => 'Main library database', 'name' => 'The main database', 'schema' => SqliteFreeSpace::MAIN_SCHEMA, 'database' => CompactedDatabase::Main, 'run' => fn(): Result => $this->mainDatabase->vacuum()],
            ['label' => 'Runtime database (runtime.db)', 'name' => 'The runtime database', 'schema' => RuntimeDatabase::SCHEMA_ALIAS, 'database' => CompactedDatabase::Runtime, 'run' => fn(): Result => $this->runtimeDatabase->vacuum($main)],
        ];

        foreach ($vacuums as $vacuum) {
            $stopped = $this->deadline->runLimitFailure();
            if ($stopped !== null) {
                return $stopped;
            }

            $free = SqliteFreeSpace::bytes($main, $vacuum['schema']);
            $size = SqliteFreeSpace::fileBytes($main, $vacuum['schema']);
            $left = self::leavesAsItIs($context, $free, $size);
            if ($left) {
                $why = sprintf('%s stays as it is, because it would give back only %s, less than a tenth of its size.', $vacuum['name'], $this->byteFormatter->formatRounded($free ?? 0));
                $said[] = $why;
                $steps->leftOut($why);
            } else {
                $this->logger->verbose('Vacuuming ' . $vacuum['label'] . '...', LogCategory::forClass(self::class));
                $vacuumResult = $this->compaction->locking($vacuum['database'], $vacuum['run']);
                $this->resultHandler->log($vacuumResult, __METHOD__);
                if ($vacuumResult->isFailure()) {
                    $failures[] = $vacuum['label'];
                } else {
                    $compacted++;
                    $gaveBack = max(0, ($size ?? 0) - (SqliteFreeSpace::fileBytes($main, $vacuum['schema']) ?? $size ?? 0));
                    $said[] = $vacuum['name'] . ($gaveBack > 0 ? ' gave ' . $this->byteFormatter->formatRounded($gaveBack) . ' back to the disk.' : ' had nothing to give back to the disk.');
                }
                self::endStep($steps, $vacuumResult);
            }

            $completed++;
            $reporter->writeNextLine();
            $reporter->emit('running', min(95, (int) (($completed / $total) * 90)), $left ? 'Left ' . $vacuum['label'] . ' as it is.' : 'Vacuumed ' . $vacuum['label'] . '.', null, 'info');
        }

        return null;
    }

    /**
     * Whether this run leaves a database as it is, because compacting it would give back too little.
     *
     * Compacting writes the whole file again and lets nothing else write meanwhile, so the weekly
     * run does it only from {@see SettingsRegistry::OPTIMIZE_COMPACT_MIN_FREE_SHARE} of the file on,
     * counted once the search indexes gave their pages back. A run a person starts, from the button,
     * Run Now, or the command line, always compacts, because that is what its name says. So does a
     * run on a database whose free space cannot be read.
     */
    private static function leavesAsItIs(TaskExecutionContext $context, ?int $freeBytes, ?int $fileBytes): bool
    {
        return in_array($context->getOrigin(), [ScheduledTaskLauncher::TRIGGER_SCHEDULE, ScheduledTaskLauncher::TRIGGER_CATCHUP], true)
            && $freeBytes !== null && $fileBytes !== null
            && $freeBytes < $fileBytes * SettingsRegistry::OPTIMIZE_COMPACT_MIN_FREE_SHARE;
    }

    /**
     * Runs `quick_check` on tabularr.db and runtime.db, each opened on a connection of its own,
     * and returns why the pass stops, or null when both are sound.
     *
     * Both files are checked even when the first is damaged or cannot be checked, so the
     * marker names each damaged file and no other, and the advice fits the file: a backup
     * repairs tabularr.db, and a start that sets runtime.db aside repairs runtime.db, which no
     * backup holds. A "malformed" answer that stops the check counts as that file's damage,
     * because the file was the only one on the connection. A file that could not be checked,
     * such as one another process holds locked, stays in the marker when the marker named it,
     * because its damage is neither found nor ruled out.
     *
     * @return Result<never>|null
     */
    private function checkIntegrity(): ?Result
    {
        $mainPath = $this->mainDatabase->getDatabasePath();
        $runtimePath = $this->runtimeDatabase->getDatabasePath();

        /** @var array<string, string> $damaged SQLite's finding by file. */
        $damaged = [];
        /** @var list<string> $unchecked The files whose check could not run, which the log explains. */
        $unchecked = [];
        foreach ([$mainPath, $runtimePath] as $path) {
            $this->logger->verbose('Checking the integrity of ' . LogText::name(basename($path)) . '...', LogCategory::forClass(self::class));
            $found = $this->integrityCheck->findDamageInFile($path)->log($this->resultHandler, __METHOD__);
            if ($found->isFailure()) {
                $unchecked[] = $path;
            } elseif ($found->getValue() !== []) {
                $damaged[$path] = implode('; ', $found->getValue());
            }
        }

        if ($damaged === [] && $unchecked === []) {
            $this->damageMarker->clear();

            return null;
        }

        $sentences = [];
        if ($damaged !== []) {
            // A check that did not run proves nothing, so the marker keeps such a file when it
            // named it, and with no damage found the marker stays as it was.
            $this->damageMarker->narrow([...$this->stillNamed($unchecked), ...array_keys($damaged)], implode('; ', $damaged));
            $names = array_map(basename(...), array_keys($damaged));
            $sentences[] = implode(' and ', $names) . (count($names) === 1 ? ' is' : ' are')
                . ' damaged. SQLite said: ' . rtrim(implode('; ', $damaged), '.') . '.';
        }
        if ($unchecked !== []) {
            $sentences[] = ($damaged === [] ? 'Tabularr' : 'Tabularr also') . ' could not check '
                . implode(' and ', array_map(basename(...), $unchecked)) . ', and the log says why.';
        }

        return Result::databaseFailure(
            NameMark::fromStars('*Optimize Databases* stopped before changing anything, because ') . implode(' ', $sentences)
            . (isset($damaged[$mainPath]) ? ' Restore a recent backup from the ' . NameMark::of(SettingsPath::Backups->value) . ' page.' : '')
            . (isset($damaged[$runtimePath]) ? ' ' . DatabaseDamageHealthCheck::RUNTIME_REPAIR : ''),
        )->withFailureReason(MessageAudience::Reader)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The files of `$paths` the damage marker names, which a narrowed marker keeps because
     * the check could not read them.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    private function stillNamed(array $paths): array
    {
        $named = array_map(PathNormalizer::onDiskKey(...), $this->damageMarker->read()['databases'] ?? []);

        return array_values(array_filter($paths, static fn(string $path): bool => in_array(PathNormalizer::onDiskKey($path), $named, true)));
    }

    /** @param Result<mixed> $result */
    private static function endStep(StepStages $steps, Result $result): void
    {
        $result->isFailure() ? $steps->failed(ReaderMessage::of($result)) : $steps->done();
    }
}

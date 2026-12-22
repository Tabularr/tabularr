<?php

declare(strict_types=1);

/*
 * This task receives directory paths and never library ids. The caller resolves the paths
 * before launching it. An empty array is refused, because this task needs a path.
 */

namespace App\Tasks\System;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\MediaInfo\Services\MediaInfoService;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\Support\TaskProgressReporter;
use Override;

/**
 * Force-refreshes mediainfo for the live files in the given target paths. It performs no
 * file discovery and no Servarr sync, only mediainfo regeneration.
 *
 * The caller, either a controller or the CLI, resolves the paths and passes them as
 * target_paths. This task never resolves a library id.
 */
class RereadMediaInfoSystemTask implements ExecutableTask
{
    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly MediaInfoService $mediainfoService,
        private readonly LoggerInterface  $logger,
        private readonly MediaInfoTaskProgressFactory $progressFactory,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        $config = $context->getConfig();
        $targetPaths = is_array($config['target_paths'] ?? null) ? $config['target_paths'] : [];

        if ($targetPaths === []) {
            $targetPaths = $context->getTargetPaths();
        }

        if ($targetPaths === []) {
            return Result::invalidArgumentFailure(
                NameMark::fromStars('This task needs a path. Add one under *Target Paths*.'),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Input validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TaskRunSummary|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $config = $context->getConfig();
        $this->logger->debug('execute: jobId=' . $context->getJobId(), LogCategory::forClass(self::class));

        $resolvedPaths = [];
        if (!empty($config['target_paths']) && is_array($config['target_paths'])) {
            /** @var array<int, string> $configTargetPaths */
            $configTargetPaths = $config['target_paths'];
            $resolvedPaths = array_values(array_filter(
                array_map(static fn(string $p): string => trim($p), $configTargetPaths),
                static fn(string $p): bool => $p !== '',
            ));
        }
        if ($resolvedPaths === []) {
            $resolvedPaths = $context->getTargetPaths();
        }

        if ($resolvedPaths === []) {
            $reporter->emit('failed', 0, 'No target paths provided.', null, 'error');
            return Result::invalidArgumentFailure(
                'No target paths.',
                LogLevel::Error,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $reporter->emit('running', 10, 'Starting MediaInfo force refresh.', null, 'info', [
            'target_paths' => $resolvedPaths,
        ]);

        $reporter->writeNextLine();
        $reporter->emit('running', MediaInfoTaskProgress::FIRST_PERCENT, 'Refreshing MediaInfo...', null, 'info');

        // The bar moves and the log gets a line as files are read, rather than both sitting
        // still for a refresh that takes hours on a large library.
        $progress = $this->progressFactory->create($reporter);

        $before = $this->monotonicClock->now();
        $stats = $this->mediainfoService->populateForLibraryForceRefresh($resolvedPaths, $progress);
        $elapsed = max(0.001, $this->monotonicClock->now() - $before);

        $this->logger->debug(sprintf('MediaInfo refresh completed. Processed %s: %d refreshed, %d skipped, and %d failed.', CountFormatter::withNoun($stats['processed'], 'file', 'files'), $stats['refreshed'], $stats['skipped'], $stats['failed']), LogCategory::forClass(self::class));

        // Map the mediainfo tally onto the six result_* buckets so the dashboard shows real
        // numbers instead of 0/0. `refreshed` means regenerated, so it lands in succeeded.
        // `skipped` means already fresh, so it lands in completed, shown as "up to date".
        // `failed` lands in failed. `total` and `processed` are the files examined. The
        // worker persists these counts and emits the single terminal event.
        // The files read again of those examined are the run's count, which the results bar shows,
        // so its line says nothing more.
        $processed = $stats['processed'];
        $count = new SystemTaskCount($stats['refreshed'], $processed, 'file', 'files', 'read again', $stats['failed']);
        $summary = new TaskRunSummary(
            total    : $processed,
            evaluated: max(0, $processed - $stats['failed']),
            failed   : $stats['failed'],
            skipped  : 0,
            changed  : $stats['refreshed'],
            closingSentence: SystemTaskOutcome::closingMessage($count, ''),
            words: $count->wording(),
        );

        return Result::successWithObject($summary, sprintf('MediaInfo refresh completed. Processed %s: %d refreshed, %d skipped, and %d failed.', CountFormatter::withNoun($stats['processed'], 'file', 'files'), $stats['refreshed'], $stats['skipped'], $stats['failed']))->withCategory(LogCategory::forClass(self::class));
    }
}

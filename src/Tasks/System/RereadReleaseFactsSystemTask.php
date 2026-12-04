<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Release\MediaFileReleaseRepository;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use Override;

/** Backfills filename-derived release facts for live media files. */
final class RereadReleaseFactsSystemTask implements ExecutableTask
{
    public function __construct(
        private readonly MediaFileReleaseRepository $repository,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        return Result::success('Input validated.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $countResult = $this->repository->backfillCandidateCount();
        $this->resultHandler->log($countResult, __METHOD__);
        if ($countResult->isFailure()) {
            return $countResult;
        }

        $total = $countResult->getValue();
        $processed = 0;
        $afterId = 0;
        $reporter->emit('running', 0, 'Reading release facts from filenames.', null, 'info');

        while (true) {
            $pageResult = $this->repository->backfillPage(
                $afterId,
                SettingsRegistry::REREAD_RELEASE_FACTS_PAGE_SIZE,
            );
            $this->resultHandler->log($pageResult, __METHOD__);
            if ($pageResult->isFailure()) {
                return $pageResult;
            }

            $rows = $pageResult->getValue();
            if ($rows === []) {
                break;
            }

            foreach ($rows as $row) {
                $afterId = $row['id'];
            }
            // One transaction per page rather than one per row. The cursor above is the
            // resume point, so a failed page is re-read rather than half-written.
            $storeResult = $this->repository->parseAndStoreBackfillPage($rows, DbClock::now());
            $this->resultHandler->log($storeResult, __METHOD__);
            if ($storeResult->isFailure()) {
                return $storeResult;
            }
            $processed += $storeResult->getValue();

            $percent = $total > 0 ? min(99, (int) (($processed / $total) * 100)) : 99;
            $reporter->emit(
                'running',
                $percent,
                sprintf('Read release facts for %s of %s.', CountFormatter::format($processed), CountFormatter::withNoun($total, 'file', 'files')),
                null,
                'info',
            );
        }

        $message = sprintf('Release facts updated for %s.', CountFormatter::withNoun($processed, 'file', 'files'));
        $this->logger->debug($message, LogCategory::forClass(self::class));

        return Result::successWithObject(new SystemTaskOutcome($message), $message, $processed > 0 ? LogLevel::Info : LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}

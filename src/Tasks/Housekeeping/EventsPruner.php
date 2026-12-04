<?php

declare(strict_types=1);

namespace App\Tasks\Housekeeping;

use App\Config\Config;
use App\Core\Events\EventRepository;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;

/**
 * Deletes `runtime.events` rows older than `events.retention_days`.
 */
class EventsPruner
{
    public function __construct(
        private readonly EventRepository $repository,
        private readonly Config $config,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * @return Result<int>
     */
    public function run(): Result
    {
        $days = $this->config->settingInt('events.retention_days');
        if ($days < 1) {
            return Result::successWithInt(0, 'Events retention is disabled.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $result = $this->repository->pruneOlderThan($days);
        $this->resultHandler->log($result, __METHOD__);
        if ($result->isFailure()) {
            return $result;
        }

        $deleted = $result->getValue();
        if ($deleted > 0) {
            $this->logger->info('Pruned ' . $deleted . ' events older than ' . $days . ' days.', LogCategory::forClass(self::class));
        }

        return Result::successWithInt($deleted, 'Events pruned.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}

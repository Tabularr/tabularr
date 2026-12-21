<?php

declare(strict_types=1);

namespace App\Auth;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;

/**
 * Deletes login attempts older than the retention window.
 *
 * It is a step of {@see \App\Tasks\System\PruneHistoryAndLogsSystemTask} rather than
 * a task of its own. The app has one recurring housekeeping task, and each new chore is
 * a constructor line there instead of another task, another schedule row and another
 * entry in Settings, Schedules.
 */
class LoginAttemptPruner
{
    public function __construct(
        private readonly LoginAttemptRepository $loginAttemptRepository,
        private readonly ResultHandler          $resultHandler,
        private readonly LoggerInterface        $logger,
    ) {}

    /**
     * Prune expired attempts.
     *
     * @return Result<int> Rows deleted.
     */
    public function prune(): Result
    {
        $result = $this->loginAttemptRepository
            ->pruneOlderThan(SettingsRegistry::LOGIN_ATTEMPT_RETENTION_DAYS)
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return $result;
        }

        $deleted = $result->getValue();
        if ($deleted > 0) {
            $this->logger->debug(sprintf(
                'Pruned %s older than %d days.',
                CountFormatter::withNoun($deleted, 'login attempt', 'login attempts'),
                SettingsRegistry::LOGIN_ATTEMPT_RETENTION_DAYS,
            ), LogCategory::forClass(self::class));
        }

        return Result::successWithInt($deleted, 'Prune complete.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}

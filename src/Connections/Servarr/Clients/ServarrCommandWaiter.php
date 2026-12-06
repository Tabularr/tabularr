<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

use App\Config\SettingsRegistry;
use App\Connections\Servarr\Models\ServarrCommand;
use App\Connections\Servarr\Models\ServarrCommandStatus;
use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaManager\MediaManagerCommandFailureReason;
use Closure;

/**
 * Waits for one Sonarr or Radarr command to finish by reading its status.
 *
 * The gap between reads doubles from
 * {@see SettingsRegistry::SERVARR_COMMAND_FIRST_POLL_SECONDS} up to
 * {@see SettingsRegistry::SERVARR_COMMAND_MAX_POLL_SECONDS}, within the
 * {@see SettingsRegistry::SERVARR_COMMAND_WAIT_SECONDS} budget, or the caller's own. A task
 * worker waits on the full budget. Edit Title waits on a web request for the refresh its Save
 * made Sonarr queue, on {@see SettingsRegistry::SERVARR_TITLE_EDIT_REFRESH_WAIT_SECONDS}. See
 * docs/MEDIA_MANAGERS.md "Rescan and rename".
 */
class ServarrCommandWaiter
{
    /** Consecutive failed reads that end the wait, so one dropped request does not. */
    private const int MAX_FAILED_READS = 3;

    /** @var Closure(): float */
    private readonly Closure $now;

    /** @var Closure(int): void */
    private readonly Closure $sleep;

    /**
     * Both seams default to the real clock and sleep, and PHP-DI leaves them at their
     * defaults, so a test passes its own and spends no time.
     *
     * @param (Closure(): float)|null $now Monotonic seconds.
     * @param (Closure(int): void)|null $sleep Sleeps for the given number of seconds.
     */
    public function __construct(
        private readonly LoggerInterface      $logger,
        private readonly ResultHandler        $resultHandler,
        private readonly ServarrCommandClient $commandClient,
        ?Closure                              $now = null,
        ?Closure                              $sleep = null,
    ) {
        $this->now = $now ?? static fn(): float => hrtime(true) / 1_000_000_000;
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    /**
     * Returns Completed when the command completes successfully. Any other end, including
     * `completed` with an `unsuccessful` result, is a command failure. A wait that ends with
     * no answer, because the command was still running at the deadline or the server stopped
     * answering, is a runtime failure logged as a warning, since the command may still finish.
     *
     * @param int|null $budgetSeconds the longest wait, or null for the task worker's budget
     * @return Result<ServarrCommandStatus>
     */
    public function wait(ServarrContext $context, ServarrCommand $command, ?int $budgetSeconds = null): Result
    {
        $budget = $budgetSeconds ?? SettingsRegistry::SERVARR_COMMAND_WAIT_SECONDS;
        $deadline = ($this->now)() + $budget;
        $interval = SettingsRegistry::SERVARR_COMMAND_FIRST_POLL_SECONDS;
        $status = $command->status;
        $unsuccessful = $command->unsuccessful;
        $failedReads = 0;

        while (!$status->isFinished()) {
            $remaining = $deadline - ($this->now)();
            if ($remaining <= 0) {
                return Result::runtimeFailure(sprintf(
                    '%s command %d (%s) was still %s after %d seconds.',
                    LogText::name($context->getConnectionName()),
                    $command->id,
                    LogText::name($command->name),
                    $status->value,
                    $budget,
                ), LogLevel::Warning);
            }

            ($this->sleep)(max(1, min($interval, (int) ceil($remaining))));
            $interval = min($interval * 2, SettingsRegistry::SERVARR_COMMAND_MAX_POLL_SECONDS);

            // A failed read is retried, so it is a notice. The read that ends the wait is
            // carried as the cause of the warning below.
            $read = $this->commandClient->get($context, $command->id);
            if ($read->isFailure()) {
                $failedReads++;
                if ($failedReads >= self::MAX_FAILED_READS) {
                    return Result::runtimeFailure(sprintf(
                        'Stopped waiting for %s command %d (%s) after %d failed status reads.',
                        LogText::name($context->getConnectionName()),
                        $command->id,
                        LogText::name($command->name),
                        $failedReads,
                    ), LogLevel::Warning)->withCause($read);
                }
                $read->withLogLevel(LogLevel::Notice)->log($this->resultHandler, __METHOD__);
                continue;
            }

            $failedReads = 0;
            $status = $read->getValue()->status;
            $unsuccessful = $read->getValue()->unsuccessful;
            $this->logger->debug('wait: command ' . $command->id . ' is ' . $status->value, LogCategory::forClass(self::class));
        }

        if ($status !== ServarrCommandStatus::Completed || $unsuccessful) {
            return Result::commandFailure(sprintf(
                '%s command %d (%s) ended as %s.',
                LogText::name($context->getConnectionName()),
                $command->id,
                LogText::name($command->name),
                $unsuccessful ? $status->value . ' with an unsuccessful result' : $status->value,
            ))->withFailureReason(MediaManagerCommandFailureReason::RanUnsuccessfully);
        }

        return Result::successWithObject($status);
    }
}

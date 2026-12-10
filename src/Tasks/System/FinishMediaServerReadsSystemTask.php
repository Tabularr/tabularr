<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Connections\Registry\ConnectionReach;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Library\Identity\ChangedRows;
use App\MediaServer\EpisodeOrders\OrderFollowUps;
use App\MediaServer\Sync\MediaServerOwedReadRunner;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use Override;

/**
 * Delegates pending media-server reads to their scoped runner, and reads again each series whose
 * new episode order a media server did not show yet when Set Episode Order set it.
 */
#[ReadsConnections]
final class FinishMediaServerReadsSystemTask implements ExecutableTask
{
    public function __construct(
        private readonly MediaServerOwedReadRunner $runner,
        private readonly ChangedRowsAnnouncer $announcer,
        private readonly OrderFollowUps $orderFollowUps,
        private readonly ConnectionReach $reach,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        return Result::success();
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $changes = new ChangedRows();
        $notRead = $this->reach->notRead();
        $titles = $this->runner->run($changes, $notRead);
        $series = $this->orderFollowUps->run($changes);
        $this->announcer->announce($context->getJobId(), $changes);
        $message = match (true) {
            $titles === 0 && $series === 0 && !$notRead->isEmpty() => 'No other media server had a title left to read.',
            $titles === 0 && $series === 0 => 'No media server has a title left to read.',
            $series === 0 => sprintf('Finished the reads the media servers had left: %s.', CountFormatter::withNoun($titles, 'title', 'titles')),
            default => sprintf(
                'Finished the reads the media servers had left: %s, and %s whose new episode order a media server had not shown yet.',
                CountFormatter::withNoun($titles, 'title', 'titles'),
                CountFormatter::withNoun($series, 'series', 'series'),
            ),
        };
        $read = $titles + $series > 0 || !$notRead->isEmpty();
        $message = trim($notRead->sentences('its titles are read on the next run', 'their titles are read on the next run') . ' ' . $message);

        return Result::successWithObject(new SystemTaskOutcome($message, $read), $message, $read ? LogLevel::Verbose : LogLevel::Debug);
    }
}

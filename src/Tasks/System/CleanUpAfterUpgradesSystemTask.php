<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashFolder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskOptionApplier;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\Support\WebhookUpgradeCleanup;

/** Removes recorded task outputs superseded by a completed media manager upgrade. */
final class CleanUpAfterUpgradesSystemTask implements ExecutableTask
{
    #[SkipReason(when: 'Another run holds the renamed file at that moment.', blocked: true)]
    public const string ANOTHER_TASK_HAS_IT = 'Another task is changing this file';

    #[SkipReason(when: 'The file changed between the check and the move, or the move did not happen.', blocked: true)]
    public const string LEFT_IN_PLACE = 'Upgrade cleanup left this file in place';

    public function __construct(
        private readonly WebhookUpgradeCleanup $cleanup,
        private readonly TaskOptionApplier $options,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** @return Result<null> */
    public function validate(TaskExecutionContext $context): Result
    {
        $config = $context->getConfig();
        $records = Json::decodeStored(Cast::toString($config['upgrades_json'] ?? null), $error);
        if (!is_array($records) || $records === [] || $context->getPrimaryPath() === null) {
            return Result::invalidArgumentFailure('Nothing was cleaned up, because the run names no upgrade. Sonarr or Radarr names the replaced files and the new file when it upgrades one.', LogLevel::Error);
        }
        return Result::success();
    }

    /** @return Result<TaskOutcome|null> */
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $config = $context->getConfig();
        $applied = $this->options->apply([], $config)->log($this->resultHandler, __METHOD__);
        if ($applied->isFailure()) {
            return $applied;
        }
        $records = Json::decodeStored(Cast::toString($config['upgrades_json'] ?? null), $error);
        if (!is_array($records)) {
            return Result::invalidJsonFailure('Could not read the files replaced by the upgrade.');
        }
        $cleaned = $this->cleanup->clean($records, $context->getJobId(), $context->getTaskKey(), TrashFolder::of(self::class))->log($this->resultHandler, __METHOD__);
        if ($cleaned->isFailure()) {
            return $cleaned;
        }
        $moved = $cleaned->getValue();
        // The files moved are the run's count, which the results bar shows, so the line says nothing more.
        $outcome = new SystemTaskOutcome('', $moved > 0, count: SystemTaskCount::all($moved, 'replaced file', 'replaced files', 'moved to the trash'));

        return Result::successWithObject($outcome, $outcome->terminalMessage());
    }
}

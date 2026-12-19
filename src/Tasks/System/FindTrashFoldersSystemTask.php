<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Utils\NameMark;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Library\Cleanup\TrashVolumeRecorder;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use Override;

/**
 * Records the volume of every trash copy that has none, through {@see TrashVolumeRecorder}.
 * The app launches it at the first start after an upgrade, so copies trashed before the
 * ledgers recorded a volume get one at once rather than at the next Clean Up Tabularr Data. Until a copy
 * has a volume, the Trash page never reads it as gone.
 */
final class FindTrashFoldersSystemTask implements ExecutableTask
{
    public function __construct(
        private readonly TrashVolumeRecorder $recorder,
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
        $reporter->emit('running', 5, 'Recording the drive each trash copy is on.', null, 'info');
        $recorded = $this->recorder->run();
        if ($recorded->isFailure()) {
            return $recorded;
        }
        /** @var array{recorded: int, waiting: int} $counts */
        $counts = $recorded->getValue();
        // The files whose drive was recorded are the run's count, which the results bar shows.
        $outcome = new SystemTaskOutcome(self::sentence($counts['recorded'], $counts['waiting']), false, count: SystemTaskCount::all($counts['recorded'], 'file', 'files', 'recorded'));

        return Result::successWithObject($outcome, $outcome->terminalMessage(), LogLevel::Verbose)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** The run's closing line: what it recorded, and what waits for its folder to answer. */
    public static function sentence(int $recorded, int $waiting): string
    {
        if ($waiting === 0) {
            return $recorded > 0 ? 'Tabularr knows the drive of each one in the trash now.' : '';
        }

        return sprintf(
            NameMark::fromStars('%s more %s for a trash folder that did not answer, and *Clean Up Tabularr Data* records %s once it does.'),
            CountFormatter::format($waiting),
            $waiting === 1 ? 'waits' : 'wait',
            $waiting === 1 ? 'it' : 'them',
        );
    }
}

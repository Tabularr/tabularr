<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\PeopleCreditRouter;
use App\Library\Identity\PeopleRepository;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use Override;

/** Rebuilds music credits from stored tags without scanning media files. */
final class RebuildMusicCreditsSystemTask implements ExecutableTask
{
    public function __construct(
        private readonly PeopleRepository $people,
        private readonly PeopleCreditRouter $router,
        private readonly ResultHandler $resultHandler,
        private readonly TaskDeadline $deadline,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        return Result::success('Music credit rebuild input validated.', LogLevel::Debug);
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        if ($reporter->isCancelRequested()) {
            return Result::noOp('Music credit rebuild canceled.', LogLevel::Info);
        }
        $reporter->emit('running', 0, 'Checking artist IDs against stored music tags.', null, 'info');
        $invalid = $this->people->invalidMusicBrainzPeople()->log($this->resultHandler, __METHOD__);
        if ($invalid->isFailure()) {
            return $invalid;
        }
        $allMusic = (bool) ($context->getConfig()['all_music'] ?? SettingsRegistry::SYSTEM_MUSIC_CREDIT_REBUILD_ALL_MUSIC);
        $scope = $this->router->rebuildTitleIds($allMusic, $invalid->getValue())->log($this->resultHandler, __METHOD__);
        if ($scope->isFailure()) {
            return $scope;
        }
        if ($reporter->isCancelRequested()) {
            return Result::noOp('Music credit rebuild canceled.', LogLevel::Info);
        }
        $stopped = $this->deadline->runLimitFailure();
        if ($stopped !== null) {
            return $stopped;
        }
        $cleared = $this->people->clearMusicBrainzIds($invalid->getValue())->log($this->resultHandler, __METHOD__);
        if ($cleared->isFailure()) {
            return $cleared;
        }
        $total = count($scope->getValue());
        $titles = $files = $before = $after = 0;
        foreach (array_chunk($scope->getValue(), SettingsRegistry::MUSIC_IDENTITY_SWEEP_BATCH_SIZE) as $batch) {
            if ($reporter->isCancelRequested()) {
                return Result::noOp('Music credit rebuild canceled. Rebuild all music titles to finish the repair.', LogLevel::Info);
            }
            $stopped = $this->deadline->runLimitFailure();
            if ($stopped !== null) {
                return $stopped;
            }
            $rebuilt = $this->router->rebuildTitles($batch)->log($this->resultHandler, __METHOD__);
            if ($rebuilt->isFailure()) {
                return $rebuilt;
            }
            $counts = $rebuilt->getValue();
            $titles += $counts['titles'];
            $files += $counts['files'];
            $before += $counts['before'];
            $after += $counts['after'];
            $reporter->systemCount($titles, $total);
            $reporter->emit(
                'running',
                min(99, (int) (100 * $titles / max(1, $total))),
                'Rebuilding the music credits.',
                null,
                'info',
            );
        }
        // The titles rebuilt are the run's count, which the results bar shows. The artist IDs, the
        // files, and the credits before and after stay in the line, because they count other things.
        $outcome = new SystemTaskOutcome(
            sprintf(
                'Cleared %s and read %s. Music credits: %s before, %s after.',
                CountFormatter::withNoun($cleared->getValue(), 'artist ID', 'artist IDs'),
                CountFormatter::withNoun($files, 'file', 'files'),
                CountFormatter::format($before),
                CountFormatter::format($after),
            ),
            count: SystemTaskCount::all($titles, 'title', 'titles', 'rebuilt'),
        );
        return Result::successWithObject($outcome, $outcome->terminalMessage());
    }
}

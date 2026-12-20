<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\TaskReport;

use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;

class BareNoOpTask extends AbstractBatchProcessor
{
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        return Result::noOp('Nothing to do.');
    }
}

class DryRunTask extends AbstractBatchProcessor
{
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        return Result::dryRunNoOp('Dry run.');
    }
}

class OutcomeTask extends AbstractBatchProcessor
{
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        if ($taskRunFile->getExtension() === 'a') {
            return Result::successWithObject(ProcessOutcome::evaluated());
        }
        if ($taskRunFile->getExtension() === 'b') {
            return Result::successWithObject((new ProcessOutcomeBuilder())->markChanged()->build());
        }
        if ($taskRunFile->getExtension() === 'c') {
            return Result::successWithObject(ProcessOutcome::skipped()->withReport(FileReport::summary('Hidden file')));
        }
        if ($taskRunFile->getExtension() === 'd') {
            return Result::successWithObject((new ProcessOutcomeBuilder())->markChanged()->report(FileReport::summary('Changed'))->build());
        }
        $builder = new ProcessOutcomeBuilder();
        $builder->markMatched();
        $builder->report(FileReport::summary('Matched'));

        return Result::successWithObject($builder->build());
    }
}

class PassthroughTask extends AbstractBatchProcessor
{
    private SharedService $service;

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $read = $this->service->read();
        if ($read->isFailure()) {
            return $read;
        }
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        return ItemResult::unchanged('Already right');
    }
}

class FailureTask extends AbstractBatchProcessor
{
    private const string CAUSE = 'Could not read the file';

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $path = $taskRunFile->getRealPath();
        return match ($taskRunFile->getExtension()) {
            'a'     => Result::commandFailure('Could not read ' . $path),
            'b'     => Result::commandFailure(self::CAUSE),
            'c'     => Result::commandFailure("Could not read the file\n" . $path),
            'd'     => Result::commandFailure(self::CAUSE . "\n" . $path),
            'e'     => Result::commandFailure(NameMark::fromStars('*Clean Subtitles* could not read the file') . "\n" . $path),
            'f'     => Result::commandFailure(NameMark::of($path) . ' could not be read'),
            default => Result::fileSystemFailure('Could not write the file'),
        };
    }
}

class BareSuccessTask extends AbstractBatchProcessor
{
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        return Result::success('Done.');
    }
}

class AllowlistedTask extends AbstractBatchProcessor
{
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        return Result::noOp('Nothing to do.');
    }
}

class StaleAllowlistTask extends AbstractBatchProcessor
{
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        return ItemResult::unchanged('Already right');
    }
}

/** Not a batch processor, so the contract does not apply to its no-op. */
class HelperOutsideTheEngine
{
    /** @return Result<never> */
    public function check(): Result
    {
        return Result::noOp('Nothing to do.');
    }
}

class NestedPassthroughTask extends AbstractBatchProcessor
{
    private SharedService $service;

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $cleaned = $this->service->clean();
        if ($cleaned->isFailureOrNoOp()) {
            if ($cleaned->isFailure()) {
                return Result::commandFailure('Could not clean the subtitles')->withCause($cleaned);
            }
            return $cleaned;
        }

        return ItemResult::unchanged('Already clean');
    }
}

/** Its own helpers word their failures, so handing one on is not a passthrough. */
class OwnHelperTask extends AbstractBatchProcessor
{
    private SharedService $service;

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $applied = $taskRunFile->getExtension() === 'mkv' ? $this->applyInPlace() : $this->applyByCopy();
        if ($applied->isFailure()) {
            return $applied;
        }

        return ItemResult::unchanged('Already right');
    }

    /** @return Result<null> */
    private function applyInPlace(): Result
    {
        $edit = $this->service->read();
        if ($edit->isFailure()) {
            return Result::commandFailure('Could not write the track titles')->withCause($edit);
        }

        return Result::success();
    }

    /** @return Result<null> */
    private function applyByCopy(): Result
    {
        $copy = $this->service->clean();
        if ($copy->isFailure()) {
            return $copy;
        }

        return Result::success();
    }
}

/** A variable also assigned from a shared service is still checked. */
class ReassignedHelperTask extends AbstractBatchProcessor
{
    private SharedService $service;

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $step = $this->check();
        if ($taskRunFile->getExtension() === 'mp4') {
            $step = $this->service->read();
        }
        if ($step->isFailure()) {
            return $step;
        }

        return ItemResult::unchanged('Already right');
    }

    /** @return Result<null> */
    private function check(): Result
    {
        return Result::success();
    }
}

/** A second claim, on the file a rename replaces, is the engine's refusal too. */
class DestinationClaimTask extends AbstractBatchProcessor
{
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $destination = $this->getFileMutationClaim();
        if ($destination !== null) {
            $claimed = $destination->acquire(7, '/library/b.srt', 5);
            if ($claimed->isFailure()) {
                return $claimed;
            }
        }

        return ItemResult::unchanged('Already right');
    }
}

/** A service outside the task, whose messages are written for the log. */
final class SharedService
{
    /** @return Result<null> */
    public function read(): Result
    {
        return Result::success();
    }

    /** @return Result<null> */
    public function clean(): Result
    {
        return Result::success();
    }
}

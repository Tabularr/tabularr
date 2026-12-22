<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\UnrecordedTrashFinder;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use Override;

/**
 * Find Unrecorded Trash Files: lists the files in the trash that no record names, which a run
 * stopped before this release could leave, and records or deletes them when the run asks.
 *
 * Listing is the default, so a run changes nothing until a person has seen the list.
 * {@see UnrecordedTrashFinder} decides what counts as the app's, and what each file becomes.
 */
final readonly class FindUnrecordedTrashSystemTask implements ExecutableTask
{
    public const string OPTION_FOUND_FILES = 'found_files';
    public const string LIST = 'list';
    public const string RECORD = 'record';
    public const string DELETE = 'delete';

    /** The sentence a run that found nothing starts with, which Settings, Trash reads. */
    public const string ALL_RECORDED = 'Every file in the trash has a record.';

    /** @var list<array{value: string, label: string}> */
    public const array CHOICES = [
        ['value' => self::LIST, 'label' => 'List Only'],
        ['value' => self::RECORD, 'label' => 'Record in Trash'],
        ['value' => self::DELETE, 'label' => 'Delete'],
    ];

    public function __construct(
        private UnrecordedTrashFinder $finder,
        private TaskDeadline $deadline,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        if (!in_array(self::choice($context), [self::LIST, self::RECORD, self::DELETE], true)) {
            return Result::invalidArgumentFailure(NameMark::fromStars('*Found Files* is *List Only*, *Record in Trash*, or *Delete*.'), LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Input validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $choice = self::choice($context);
        $roots = $this->finder->roots();
        $found = 0;
        $recorded = 0;
        $restorable = 0;
        $deleted = 0;
        $handled = 0;
        $problems = [];
        // A run that records or deletes reads its time limit only once it handled a file, because
        // listing a large trash can take longer than the limit, and a run that stopped before its
        // first file would leave its next run at the same place.
        $stop = function () use ($reporter, $choice, &$handled): bool {
            return $reporter->isCancelRequested()
                || (($choice === self::LIST || $handled > 0) && $this->deadline->runLimitFailure() !== null);
        };
        foreach ($roots['roots'] as $root) {
            if ($stop()) {
                break;
            }
            $files = $this->finder->unrecordedUnder($root)->log($this->resultHandler, __METHOD__);
            if ($files->isFailure()) {
                $problems[] = ReaderMessage::of($files);
                continue;
            }
            foreach ($files->getValue() as $path) {
                if ($stop()) {
                    break 2;
                }
                $found++;
                if ($choice === self::LIST) {
                    $this->logger->info('No record names ' . LogText::path($path) . '.', LogCategory::forClass(self::class));
                    continue;
                }
                $handled++;
                if ($choice === self::RECORD) {
                    $done = $this->finder->record($path, $root, $context->getJobId(), $context->getTaskKey())->log($this->resultHandler, __METHOD__);
                    if ($done->isFailure()) {
                        $problems[] = ReaderMessage::of($done);
                        continue;
                    }
                    $recorded++;
                    $restorable += $done->getValue() === true ? 1 : 0;
                    continue;
                }
                $done = $this->finder->delete($path, $root)->log($this->resultHandler, __METHOD__);
                if ($done->isFailure()) {
                    $problems[] = ReaderMessage::of($done);
                    continue;
                }
                $deleted += $done->getValue() === true ? 1 : 0;
            }
        }
        // A file it recorded or deleted has a record or is gone, so the next run that records or
        // deletes goes on with the rest, while a listing starts again from the first file.
        $stopped = match ($choice) {
            self::RECORD => $this->deadline->runLimitStop('Find Unrecorded Trash Files', $recorded > 0 ? 'it recorded ' . CountFormatter::withNoun($recorded, 'file', 'files') : ''),
            self::DELETE => $this->deadline->runLimitStop('Find Unrecorded Trash Files', $deleted > 0 ? 'it deleted ' . CountFormatter::withNoun($deleted, 'file', 'files') : ''),
            default      => $this->deadline->runLimitFailure(),
        };
        if ($stopped !== null) {
            return $stopped;
        }

        $message = self::sentence($choice, $found, $restorable);
        foreach ($roots['silent'] as $root) {
            $message .= ' ' . $root . ' did not answer, so it was not looked through.';
        }
        $message = trim($message . ' ' . implode(' ', array_values(array_unique($problems))));

        $outcome = new SystemTaskOutcome($message, $found > 0, $problems !== [], count: self::count($choice, $found, $recorded, $deleted));

        return Result::successWithObject($outcome, $outcome->terminalMessage())->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The run's count, which the results bar shows: the files it recorded or deleted of those it found
     * with no record, or for a run that only lists them, the files it found.
     */
    private static function count(string $choice, int $found, int $recorded, int $deleted): SystemTaskCount
    {
        return match ($choice) {
            self::RECORD => new SystemTaskCount($recorded, $found, 'file', 'files', 'recorded'),
            self::DELETE => new SystemTaskCount($deleted, $found, 'file', 'files', 'deleted'),
            default => SystemTaskCount::all($found, 'file', 'files', 'found with no record'),
        };
    }

    /** The run's line under the task's name, which leaves the count to the results bar. */
    private static function sentence(string $choice, int $found, int $restorable): string
    {
        if ($found === 0) {
            return self::ALL_RECORDED;
        }

        return match ($choice) {
            self::RECORD => NameMark::fromStars('None of them had a record before, and *Trash* lists them now.')
                . ($restorable === 0 ? '' : sprintf(
                    NameMark::fromStars(' %s of them %s the trash copy of a library file, so *Restore* can put %s back.'),
                    CountFormatter::format($restorable),
                    $restorable === 1 ? 'is' : 'are',
                    $restorable === 1 ? 'it' : 'them',
                )),
            self::DELETE => 'None of them had a record before.',
            default => NameMark::fromStars('The log names each one. A run with *Record in Trash* lists them in *Trash*, and one with *Delete* removes them.'),
        };
    }

    /** The run's Found Files choice, List Only when the launch named none. */
    private static function choice(TaskExecutionContext $context): string
    {
        $choice = trim(Cast::toString($context->getConfig()[self::OPTION_FOUND_FILES] ?? ''));

        return $choice === '' ? self::LIST : $choice;
    }
}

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
use App\Core\Utils\ResultHandler;
use App\Library\Files\UnrecordedTrashFinder;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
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
            return Result::invalidArgumentFailure('Found Files is List Only, Record in Trash, or Delete.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Input validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $choice = self::choice($context);
        $stop = fn(): bool => $reporter->isCancelRequested() || $this->deadline->runLimitFailure() !== null;
        $roots = $this->finder->roots();
        $found = 0;
        $recorded = 0;
        $restorable = 0;
        $deleted = 0;
        $problems = [];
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
        $stopped = $this->deadline->runLimitFailure();
        if ($stopped !== null) {
            return $stopped;
        }

        $message = self::sentence($choice, $found, $recorded, $restorable, $deleted);
        foreach ($roots['silent'] as $root) {
            $message .= ' ' . $root . ' did not answer, so it was not looked through.';
        }
        $message = trim($message . ' ' . implode(' ', array_values(array_unique($problems))));

        return Result::successWithObject(new SystemTaskOutcome($message, $found > 0, $problems !== []), $message)->withCategory(LogCategory::forClass(self::class));
    }

    private static function sentence(string $choice, int $found, int $recorded, int $restorable, int $deleted): string
    {
        if ($found === 0) {
            return self::ALL_RECORDED;
        }
        $files = CountFormatter::withNoun($found, 'file', 'files');

        return match ($choice) {
            self::RECORD => sprintf('%s in the trash had no record, and %d %s listed in Trash now.', $files, $recorded, $recorded === 1 ? 'is' : 'are')
                . ($restorable === 0 ? '' : sprintf(
                    ' %d of them %s the trash copy of a library file, so Restore can put %s back.',
                    $restorable,
                    $restorable === 1 ? 'is' : 'are',
                    $restorable === 1 ? 'it' : 'them',
                )),
            self::DELETE => sprintf('%s in the trash had no record, and %d %s deleted.', $files, $deleted, $deleted === 1 ? 'was' : 'were'),
            default => sprintf('%s in the trash %s no record. The log names each one. A run with Record in Trash lists them in Trash, and one with Delete removes them.', $files, $found === 1 ? 'has' : 'have'),
        };
    }

    /** The run's Found Files choice, List Only when the launch named none. */
    private static function choice(TaskExecutionContext $context): string
    {
        $choice = trim(Cast::toString($context->getConfig()[self::OPTION_FOUND_FILES] ?? ''));

        return $choice === '' ? self::LIST : $choice;
    }
}

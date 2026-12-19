<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Backup\PreUpdateBackupCompression;
use App\Backup\PreUpdateCompressionOutcome;
use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use Override;

/**
 * Compresses the backups that updates made before their first schema step, through
 * {@see PreUpdateBackupCompression}, so the work an update leaves for after its update page is a
 * task a person sees on the Tasks page.
 *
 * {@see CompressUpdateBackupsLauncher} queues it once an update has finished, and a person may
 * start it from Run Task too, as after a run they stopped. Its progress counts the bytes of the
 * copies read, because one copy of a large library takes minutes and a count of copies would
 * stand still for all of them.
 */
final class CompressUpdateBackupsSystemTask implements ExecutableTask
{
    public function __construct(
        private readonly PreUpdateBackupCompression $compression,
        private readonly Config                     $config,
        private readonly ByteFormatter              $byteFormatter,
        private readonly ResultHandler              $resultHandler,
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
        if (!$this->config->settingBool('backups.compress')) {
            $message = NameMark::fromStars('*Compress Update Backups* compressed nothing, because *Compress Backups* is off on the ') . NameMark::of(SettingsPath::Backups->value) . ' page.';

            return Result::successWithObject(new SystemTaskOutcome($message), $message)->withCategory(LogCategory::forClass(self::class));
        }

        $reporter->emit('running', 1, 'Looking for backups from before an update that are not compressed yet.', null, 'info');
        $compressed = $this->compression->compressWaiting($this->progress($reporter), static fn(): bool => $reporter->isCancelRequested())
            ->log($this->resultHandler, __METHOD__);
        if ($compressed->isFailure()) {
            return $compressed;
        }
        $outcome = $compressed->getValue();
        $closing = new SystemTaskOutcome(
            $this->sentence($outcome),
            withErrors: $outcome->failed > 0,
            count: new SystemTaskCount($outcome->compressed, $outcome->compressed + $outcome->failed + $outcome->notReached, 'update backup', 'update backups', 'compressed', $outcome->failed),
        );

        return Result::successWithObject($closing, $closing->terminalMessage())
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The run's line under the task's name, which leaves how many backups it compressed of how many
     * waited to the results bar: how much space they take now, why some failed, and that the rest
     * wait for the next run.
     */
    public function sentence(PreUpdateCompressionOutcome $outcome): string
    {
        $parts = [];
        if ($outcome->compressed > 0) {
            $parts[] = sprintf(
                'The size on disk went from %s to %s.',
                $this->byteFormatter->format($outcome->bytesBefore),
                $this->byteFormatter->format($outcome->bytesAfter),
            );
        }
        if ($outcome->failed > 0) {
            $parts[] = sprintf('The %s page says why %s stay%s as %s.', SettingsPath::Events->value, $outcome->failed === 1 ? 'one' : 'some', $outcome->failed === 1 ? 's' : '', $outcome->failed === 1 ? 'it was' : 'they were');
        }
        if ($outcome->notReached > 0) {
            $parts[] = 'The rest wait for the next run.';
        }

        return implode(' ', $parts);
    }

    /**
     * Turns the bytes read into the run's progress, from 2 to 99 percent, with a line that names
     * the copy in work. A line the run already reported is not sent again, because each piece of
     * a copy read calls this.
     *
     * @return \Closure(string, int, int, int, int): void
     */
    private function progress(TaskProgressReporter $reporter): \Closure
    {
        $last = '';

        return function (string $path, int $place, int $count, int $read, int $total) use ($reporter, &$last): void {
            $percent = 2 + (int) floor(97 * ($total > 0 ? min(1.0, $read / $total) : 0.0));
            $message = sprintf(
                'Compressing %s%s: %s of %s read.',
                basename($path),
                $count > 1 ? ' (' . $place . ' of ' . $count . ')' : '',
                $this->byteFormatter->format($read),
                $this->byteFormatter->format($total),
            );
            if ($percent . $message === $last) {
                return;
            }
            $last = $percent . $message;
            $reporter->emit('running', $percent, $message, null, 'info');
        };
    }
}

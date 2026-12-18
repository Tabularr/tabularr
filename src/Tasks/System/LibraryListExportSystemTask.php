<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Backup\LibraryList\LibraryListExport;
use App\Backup\LibraryList\LibraryListExporter;
use App\Backup\LibraryList\LibraryListRequest;
use App\Backup\LibraryList\LibraryListTrigger;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use Override;

/**
 * System task behind Export Library List on Settings, Backups. It writes the titles and files
 * of the library as of a day, with the Radarr, Sonarr and Lidarr list files.
 *
 * It is a task rather than a request, because the files list reads every file row the library
 * ever held on that day. All logic lives in {@see LibraryListExporter}.
 */
final readonly class LibraryListExportSystemTask implements ExecutableTask
{
    /** The day to list, as `Y-m-d` in the configured time zone. Blank lists today. */
    public const string OPTION_DATE = 'date';

    /** Lists only the files and titles removed since the day. */
    public const string OPTION_REMOVED_ONLY = 'removed_only';

    public function __construct(
        private LibraryListExporter $exporter,
        private ByteFormatter $byteFormatter,
        private ResultHandler $resultHandler,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        $request = $this->request($context)->log($this->resultHandler, __METHOD__);
        if ($request->isFailure()) {
            return Result::invalidArgumentFailure(ReaderMessage::of($request), LogLevel::Warning)->withCause($request)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Input validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $request = $this->request($context)->log($this->resultHandler, __METHOD__);
        if ($request->isFailure()) {
            $reporter->emit('failed', 100, ReaderMessage::of($request), null, 'error');
            return Result::invalidArgumentFailure(ReaderMessage::of($request), LogLevel::Error)->withCause($request)->withCategory(LogCategory::forClass(self::class));
        }

        $result = $this->exporter->export(
            $request->getValue(),
            static fn(int $percent, string $message) => $reporter->emit('running', $percent, $message, null, 'info'),
        )->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $reporter->emit('failed', 100, FailedRunLine::of('The library list export', 'it wrote no new list', 'Export Library List', $result), null, 'error');
            return Result::runtimeFailure(ReaderMessage::of($result))->withCause($result)->withCategory(LogCategory::forClass(self::class));
        }

        $outcome = self::outcome($result->getValue(), $this->byteFormatter);

        return Result::successWithObject($outcome, $outcome->terminalMessage())->withCategory(LogCategory::forClass(self::class));
    }

    /** The outcome of a run that wrote `$export`: its line, and the titles listed as its count. */
    public static function outcome(LibraryListExport $export, ByteFormatter $byteFormatter): SystemTaskOutcome
    {
        return new SystemTaskOutcome(self::outcomeSentence($export, $byteFormatter), count: SystemTaskCount::all($export->titles, 'title', 'titles', 'listed'));
    }

    /**
     * The line under the task's name, naming the folder because the files are found there and on
     * Settings, Backups. The titles listed are the run's count, which the results bar shows, and the
     * files of those titles stay here, because they count another thing.
     */
    public static function outcomeSentence(LibraryListExport $export, ByteFormatter $byteFormatter, bool $counted = false): string
    {
        // Back Up Database writes the list inside its own line, beside no results bar of the list,
        // so its sentence counts the titles too.
        if ($counted) {
            return sprintf(
                'Library list for %s written to %s: %s and %s, %s.',
                $export->forDate,
                $export->path,
                CountFormatter::withNoun($export->titles, 'title', 'titles'),
                CountFormatter::withNoun($export->files, 'file', 'files'),
                $byteFormatter->format($export->sizeBytes),
            );
        }

        return sprintf(
            'Wrote the library list for %s to %s, %s, with %s.',
            $export->forDate,
            $export->path,
            $byteFormatter->format($export->sizeBytes),
            CountFormatter::withNoun($export->files, 'file', 'files'),
        );
    }

    /** @return Result<LibraryListRequest> */
    private function request(TaskExecutionContext $context): Result
    {
        $config = $context->getConfig();
        $day = trim(Cast::toString($config[self::OPTION_DATE] ?? ''));
        $removedOnly = Cast::toBool($config[self::OPTION_REMOVED_ONLY] ?? false);
        $zone = $this->exporter->timezone();
        if ($day === '') {
            $day = (new \DateTimeImmutable('now', $zone))->format('Y-m-d');
        }

        return LibraryListRequest::forDay($day, $zone, time(), $removedOnly, LibraryListTrigger::Manual);
    }
}

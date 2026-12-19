<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Utils\NameMark;
use App\Config\AppDataRoot;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\CsvWriter;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\System\ViewExport\MediaViewRows;
use App\Tasks\System\ViewExport\ViewCsvFile;
use App\Tasks\System\ViewExport\ViewExportCounts;
use Override;

/**
 * Export Table View as CSV: every row of the media table view a run names, with the view's columns, in
 * its order, saved as one CSV file the run's task monitor offers for download.
 *
 * The view arrives as the table's own query string in the `view` option, which Run Task on
 * the Media page fills. The rows are the view's as the run began, each written once, and they
 * stream a block at a time, so the run holds one block in memory however large the library is.
 */
final readonly class ExportAsCsvSystemTask implements ExecutableTask
{
    /** The media table's query string: filter, sort, columns, scope and search. */
    public const string OPTION_VIEW = 'view';

    /**
     * The view's filter, sort, and columns in the words Run Task showed for them, which the Task
     * Monitor shows as the run's Table View in place of the query string. The run itself reads
     * only {@see self::OPTION_VIEW}.
     */
    public const string OPTION_VIEW_SUMMARY = 'view_summary';

    public function __construct(
        private MediaViewRows $rows,
        private ByteFormatter $byteFormatter,
        private ResultHandler $resultHandler,
        private TaskDeadline $deadline,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        if (self::view($context) === '') {
            return Result::invalidArgumentFailure(NameMark::fromStars('*Export Table View as CSV* runs from *Run Task* on the *Media Table*, which names the view to export.'), LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Input validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $view = self::view($context);
        if ($view === '') {
            return Result::invalidArgumentFailure(NameMark::fromStars('*Export Table View as CSV* needs the view to export.'), LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }
        $dir = AppDataRoot::exportsDir();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return Result::fileSystemFailure('The exports folder ' . LogText::path($dir) . ' could not be created.')->withCategory(LogCategory::forClass(self::class));
        }
        $path = ViewCsvFile::path($context->getJobId());
        $stream = @fopen($path, 'wb');
        if ($stream === false) {
            return Result::fileSystemFailure('The file ' . LogText::path($path) . ' could not be opened for writing.')->withCategory(LogCategory::forClass(self::class));
        }

        $reporter->emit('running', 1, 'Reading the view');
        $csv = new CsvWriter($stream);
        $canceled = false;
        $written = $this->rows->write($view, $csv, function (int $done, int $total) use ($reporter, &$canceled): bool {
            $canceled = $reporter->isCancelRequested();
            if ($canceled || $this->deadline->runLimitReached()) {
                return false;
            }
            $percent = $total > 0 ? min(99, max(1, intdiv($done * 100, $total))) : 50;
            $reporter->emit('running', $percent, 'Wrote ' . CountFormatter::format($done) . ' of ' . CountFormatter::withNoun($total, 'row', 'rows'));

            return true;
        })->log($this->resultHandler, __METHOD__);
        $finished = $csv->finish()->log($this->resultHandler, __METHOD__);
        fclose($stream);

        if ($written->isFailure() || $finished->isFailure()) {
            // A partial file would download as if it were the whole view.
            @unlink($path);
            if ($canceled) {
                return Result::noOp('The export was canceled.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
            }
            $stopped = $this->deadline->runLimitFailure();
            if ($stopped !== null) {
                return $stopped;
            }
            $failure = $written->isFailure() ? $written : $finished;
            return Result::runtimeFailure(NameMark::fromStars('*Export Table View as CSV* stopped: ') . ReaderMessage::of($failure))->withCause($failure)->withCategory(LogCategory::forClass(self::class));
        }

        $counts = $written->getValue();
        $outcome = new SystemTaskOutcome(
            self::outcomeSentence($counts, ViewCsvFile::name($context->getJobId()), Cast::toInt($finished->getValue()), $this->byteFormatter),
            count: SystemTaskCount::all($counts->rows, 'row', 'rows', 'saved'),
        );

        return Result::successWithObject($outcome, $outcome->terminalMessage())->withCategory(LogCategory::forClass(self::class));
    }

    /** The closing line, naming the file because the Task Monitor's download offers it under that name. */
    public static function outcomeSentence(ViewExportCounts $counts, string $fileName, int $bytes, ByteFormatter $byteFormatter): string
    {
        // The rows saved are the run's count, which the results bar shows.
        return sprintf(
            NameMark::fromStars('Wrote %s, %s.%s *Download* it from this run\'s *Task Monitor*.'),
            $fileName,
            $byteFormatter->format($bytes),
            $counts->purged === 0 ? '' : ' ' . CountFormatter::withNoun($counts->purged, 'file was', 'files were') . ' purged during the run and left out.',
        );
    }

    /** The run's view, as the media table's query string. */
    private static function view(TaskExecutionContext $context): string
    {
        return trim(Cast::toString($context->getConfig()[self::OPTION_VIEW] ?? ''));
    }
}

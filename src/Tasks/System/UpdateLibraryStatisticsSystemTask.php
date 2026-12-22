<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Progress\SimpleStageReporter;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Library\Libraries\LibraryRepository;
use App\Library\Statistics\LibraryStatisticsService;
use App\Realtime\Mercure\Events\LibraryStatsReadyEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use Override;

/**
 * System task that computes and caches library header statistics in a background
 * subprocess, so the web request never blocks on heavy aggregate queries against the
 * media_files, media_items and mediainfo_* tables.
 *
 * It scopes itself with the declared `library_id` option, so a caller can request stats
 * for a single library. {@see ALL_LIBRARIES} means every library.
 */
class UpdateLibraryStatisticsSystemTask implements ExecutableTask
{
    /**
     * The option carrying the library this run is scoped to.
     *
     * It is a declared option rather than a target path. A path names a file the task
     * works on, the launch guard refuses one that is outside every library root, and a
     * library id is neither, so encoding it as a pseudo-path had every stats launch that
     * named a library refused at the door.
     */
    public const string LIBRARY_ID_OPTION = 'library_id';

    /** The `library_id` value that scopes a run to every library. */
    public const int ALL_LIBRARIES = 0;

    public function __construct(
        private readonly LibraryStatisticsService $libraryStatisticsService,
        private readonly LoggerInterface          $logger,
        private readonly MercurePublisher         $mercurePublisher,
        private readonly LibraryRepository        $libraryRepository,
        private readonly TaskDeadline $deadline,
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
        $libraryId = $this->resolveLibraryId($context);

        // A person reads the library by the name they gave it, and a library whose name is
        // gone, as one deleted while the run waited, by its number.
        $name = $libraryId !== null ? ($this->libraryRepository->loadNameMap()[$libraryId] ?? '') : '';
        $label = match (true) {
            $libraryId === null => 'all libraries',
            $name !== ''        => 'the library ' . LogText::name($name),
            default             => 'library #' . $libraryId,
        };
        $this->logger->debug('execute: jobId=' . $context->getJobId() . ' target=' . $label, LogCategory::forClass(self::class));

        $reporter->emit('running', 10, 'Updating the statistics of ' . $label . '.', null, 'info');

        // The libraries whose statistics could not be read or saved, whose figures the Media page keeps.
        /** @var list<int> $notUpdated */
        $notUpdated = [];
        $onProgress = static function (int $completed, int $total, ?int $currentLibraryId = null, bool $saved = true) use (&$notUpdated): void {
            if (!$saved && $currentLibraryId !== null) {
                $notUpdated[] = $currentLibraryId;
            }
        };
        if ($libraryId === null) {
            // This is the second producer of a stage checklist, and the reason the contract
            // lives in App\Core\Progress rather than in the scanner. This task's steps are
            // a plain list, so it declares them with SimpleStageReporter instead of
            // deriving them from a ScanPlan. Nothing about the column, the event key, the
            // button gate or the monitor panel needed a change to accommodate it.
            //
            // There is one stage per library, named from the same `libraries` table the
            // loop walks, so a run over eight libraries shows eight rows and checks them
            // off, rather than one line whose numbers a reader has to watch to guess where
            // it is.
            $names = $this->libraryRepository->loadNameMap();
            // Captured here and used both for the declaration and for the lookup below
            // that decides which library is next. It is the same list in the same order the
            // loop walks, so the row that lights up is the row being computed.
            $libraryIds = $this->libraryStatisticsService->statisticsLibraryIds();
            $stages = SimpleStageReporter::declare(array_map(
                static fn(int $id): array => [
                    'id'    => 'library-' . $id,
                    'label' => Cast::toString($names[$id] ?? ('Library #' . $id)),
                ],
                $libraryIds,
            ));
            $reporter->setStageSnapshotProvider(static fn() => $stages->snapshot());

            // Mark the first one running before the loop starts. A checklist that only ever
            // completes rows shows the reader a list of check marks and a block of "waiting",
            // with nothing saying which library is being worked, and the library that takes
            // longest, at 138,000 files in the largest reference library, is the stretch
            // where that question is being asked. The spinner is the answer, and it
            // has to be on screen before the first library finishes rather than after.
            if ($libraryIds !== []) {
                $stages->activate('library-' . $libraryIds[0]);
            }

            // An all-libraries run loops through every library and reports progress after
            // each one, so the task chip does not appear stuck.
            $onProgress = static function (int $completed, int $total, ?int $currentLibraryId = null, bool $saved = true) use ($reporter, $stages, $libraryIds, &$notUpdated): void {
                if (!$saved && $currentLibraryId !== null) {
                    $notUpdated[] = $currentLibraryId;
                }
                if ($currentLibraryId !== null) {
                    // A library whose statistics could not be saved ends with errors, because a
                    // check mark says its figures are the ones the Media page now shows.
                    if ($saved) {
                        $stages->complete('library-' . $currentLibraryId);
                    } else {
                        $stages->completeWithErrors('library-' . $currentLibraryId, '');
                    }
                    // Hand the spinner straight to the next one. It is keyed off this
                    // library's own position rather than $completed, so the pairing
                    // survives any future change to what "completed" counts.
                    $position = array_search($currentLibraryId, $libraryIds, true);
                    $next = is_int($position) ? ($libraryIds[$position + 1] ?? null) : null;
                    if ($next !== null) {
                        $stages->activate('library-' . $next);
                    }
                }
                $percent = 10 + (int) (($completed / $total) * 85);
                $reporter->emit('running', min(95, $percent), sprintf(
                    'Computing library statistics… %d / %s',
                    $completed,
                    CountFormatter::withNoun($total, 'library', 'libraries'),
                ), null, 'info');
            };
        }

        try {
            $stats = $this->libraryStatisticsService->computeAndSave($libraryId, $onProgress, fn(): bool => $this->deadline->runLimitReached());
        } catch (\Throwable $e) {
            // Nothing the computation calls throws on purpose, because its database reads return
            // Results and the worker ends on a PHP warning, so a throw here is a fault in the
            // code, such as a TypeError. The log names its class and place to find it, Run Info
            // keeps its message, and the monitor's line says what failed in a sentence.
            $this->logger->error(sprintf(
                'The library statistics computation threw %s at %s line %d: %s',
                $e::class,
                LogText::path($e->getFile()),
                $e->getLine(),
                $e->getMessage(),
            ), LogCategory::forClass(self::class));
            $failure = Result::runtimeFailure($e->getMessage())->withCategory(LogCategory::forClass(self::class));
            $reporter->emit('failed', 0, FailedRunLine::of('Updating the library statistics', 'the Media page keeps the figures it had', 'Update Library Statistics', $failure), null, 'error');

            return $failure;
        }

        $stopped = $this->deadline->runLimitFailure();
        if ($stopped !== null) {
            return $stopped;
        }

        $titleCount = Cast::toInt($stats['title_count'] ?? 0);
        $fileCount = Cast::toInt($stats['file_count'] ?? 0);

        // The digits are grouped. This sentence is read on the dashboard, where "137055" is
        // a number the reader has to count the columns of.
        // The titles counted are the run's count, which the results bar shows, and the files stay
        // in the line, because they count another thing.
        // A library whose statistics could not be read or saved is named, and the run ends with
        // errors, because the Media page still shows the figures that library had before.
        $notUpdatedSentence = '';
        if ($notUpdated !== []) {
            $names = $this->libraryRepository->loadNameMap();
            $notUpdatedSentence = sprintf(
                ' The statistics of %s could not be updated, so the Media page keeps the figures it had for %s.',
                ListWords::joined(array_map(static fn(int $id): string => isset($names[$id]) && $names[$id] !== '' ? 'the library ' . LogText::name(Cast::toString($names[$id])) : 'library #' . $id, $notUpdated)),
                count($notUpdated) === 1 ? 'it' : 'them',
            );
        }
        $outcome = new SystemTaskOutcome(
            sprintf('Updated the statistics of %s, with %s.', $label, CountFormatter::withNoun($fileCount, 'file', 'files')) . $notUpdatedSentence,
            $notUpdated !== [],
            withErrors: $notUpdated !== [],
            count: SystemTaskCount::all($titleCount, 'title', 'titles', 'counted'),
        );
        $message = $outcome->terminalMessage();

        $this->logger->debug($message, LogCategory::forClass(self::class));

        // The Mercure publish is best-effort. A failure must not interrupt the task.
        $publishResult = $this->mercurePublisher->publishEvent(
            MercureTopics::libraryStats(),
            LibraryStatsReadyEvent::forLibrary($libraryId),
        );
        $this->logger->debug('Mercure publish result: ' . ($publishResult->isSuccess() ? 'OK' : $publishResult->getMessage()), LogCategory::forClass(self::class));

        // A recompute of a cached count. Nothing about the library changed because it
        // ran, so it stays out of the event history.
        return Result::successWithObject($outcome, $message)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The library this run is scoped to, or null for every library.
     *
     * A value that is not a positive id reads as every library, which is what the task's
     * own default carries and what a launch that names no library sends.
     */
    private function resolveLibraryId(TaskExecutionContext $context): ?int
    {
        $libraryId = Cast::toInt($context->getConfig()[self::LIBRARY_ID_OPTION] ?? self::ALL_LIBRARIES);

        return $libraryId > 0 ? $libraryId : null;
    }
}

<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Scanner\RowUpdatePublisherFactory;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaInfo\Services\SilentShareBudget;
use App\Tasks\Execution\BackgroundTaskRoom;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Jobs\ActiveLibraryScans;
use Override;

/**
 * Reads the Detailed MediaInfo of every file whose stored MediaInfo a fast read wrote, newest
 * file first, with as many reads at once as a library scan's MediaInfo reads use.
 *
 * The files go to {@see MediaInfoService::readDetailedFiles()} a batch of
 * {@see SettingsRegistry::READ_DETAILED_MEDIAINFO_ROW_BATCH} at a time, which reads them through
 * the read pool. MediaInfo Workers sets the most reads at once, and under Automatic the number
 * that reads fastest is measured as a scan measures it, so a single spinning drive that slows
 * down with more reads settles on fewer. The rows each batch read reach open pages when the
 * next batch is handed over and when the run ends.
 *
 * It is the read a fast library scan leaves for later, which docs/LIBRARY_SCAN_CONTRACT.md
 * "Detailed MediaInfo" approves. A run with no target paths is the background read: its
 * schedule starts it while files wait, it reads every such file in every library, and it ends
 * as soon as a library scan runs or waits, so the scan has the drives to itself and the next
 * run goes on where this one stopped. On a server whose memory holds one run it ends the same way
 * for another one, as {@see BackgroundTaskRoom} decides. A run with target paths is one a person started on
 * chosen files or folders, which reads those whatever the Detailed MediaInfo setting says,
 * does not stop for a scan, and tries again a file whose detailed read failed before.
 *
 * Every run gives each share the silent-share budget a library scan has,
 * {@see SettingsRegistry::SCAN_SILENT_FOLDER_LIMIT_SECONDS}, for the whole run. A share that
 * stays silent longer is given up: the file being read and every later file under it are left
 * for the next run without a read, the files elsewhere are still read, and the run's last
 * sentence names the share. The share is then recorded as silent for every process, so the
 * scans and the folder watcher leave it alone, and the schedule starts no run while every file
 * that waits is on it, until it answers again.
 */
class ReadDetailedMediaInfoSystemTask implements ExecutableTask
{
    public function __construct(
        private readonly MediaInfoRepository $mediainfoRepository,
        private readonly MediaInfoService $mediainfoService,
        private readonly ActiveLibraryScans $scans,
        private readonly BackgroundTaskRoom $room,
        private readonly RowUpdatePublisherFactory $publishers,
        private readonly ResultHandler $resultHandler,
        private readonly UnreachableRootGuard $rootGuard,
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
        $targets = self::targets($context);
        $chosen = $targets !== [];
        $listed = $this->mediainfoRepository->fastReadMediaFileIds($targets, $chosen)->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            return Result::databaseFailure(NameMark::fromStars('The files that wait for their *Detailed MediaInfo* could not be listed.'))
                ->withCategory(LogCategory::forClass(self::class))->withCause($listed);
        }
        /** @var list<int> $ids */
        $ids = $listed->getValue();
        $total = count($ids);
        if ($total === 0) {
            $message = $chosen
                ? NameMark::fromStars('No file in the chosen folders waits for its *Detailed MediaInfo*.')
                : NameMark::fromStars('No file waits for its *Detailed MediaInfo*.');

            // The run's own line, because an empty summary reads as the engine's line for a search
            // that found nothing in a chosen folder. Nothing waiting is not news for the Events page.
            $outcome = new SystemTaskOutcome($message, notable: false);

            return Result::successWithObject($outcome, $outcome->terminalMessage(), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $reporter->emit('running', MediaInfoTaskProgress::FIRST_PERCENT, sprintf(NameMark::fromStars('Reading the *Detailed MediaInfo* of %s.'), CountFormatter::withNoun($total, 'file', 'files')), null, 'info');
        $publisher = $this->publishers->create((string) $context->getJobId());
        $shares = new SilentShareBudget();
        $read = $failed = $left = $done = 0;
        $stopped = '';

        $batches = array_chunk($ids, SettingsRegistry::READ_DETAILED_MEDIAINFO_ROW_BATCH);
        $nextBatch = 0;
        $nextFiles = function () use (&$batches, &$nextBatch, &$done, &$left, $publisher): array {
            // The rows the batch before read reach open pages before the next batch is read.
            $publisher->flush();
            while (isset($batches[$nextBatch])) {
                $batch = $batches[$nextBatch];
                unset($batches[$nextBatch]);
                $nextBatch++;
                $paths = [];
                foreach ($this->mediainfoRepository->getLiveMediaFilesByIds($batch) as $row) {
                    $paths[(int) $row['id']] = (string) $row['file_path'];
                }
                $files = [];
                foreach ($batch as $id) {
                    if (!isset($paths[$id])) {
                        // The file left the library since the list was read.
                        $done++;
                        $left++;
                        continue;
                    }
                    $files[$id] = $paths[$id];
                }
                if ($files !== []) {
                    return $files;
                }
            }

            return [];
        };
        $stopRequested = function () use ($reporter, $chosen, $context, &$stopped): bool {
            if ($stopped === '' && $reporter->isCancelRequested()) {
                $stopped = 'canceled';
            }
            if ($stopped === '' && !$chosen && $this->scanIsActive()) {
                $stopped = 'scan';
            }
            if ($stopped === '' && $this->room->mustEnd($context->getTaskKey(), (int) $context->getJobId(), $context->getOrigin())) {
                $stopped = 'memory';
            }

            return $stopped !== '';
        };
        $onRead = function (int $id, string $path, Result $result) use ($reporter, $shares, $publisher, $total, &$done, &$read, &$failed, &$left): void {
            $done++;
            if ($result->isFailure() && $shares->holds($path)) {
                // The share stopped answering for its whole budget, during this read or an
                // earlier one, so the file is left for the next run, and the share is named
                // once at the end.
                $result->withLogLevel(LogLevel::Verbose)->log($this->resultHandler, __METHOD__);
                $shares->defer($path);
                $left++;
            } elseif ($result->isFileNotFoundFailure()) {
                // The file was renamed, moved, or deleted since the scan, and it stays in the
                // library until the next scan finds that, which no folder watcher hastens on a
                // network share. It is no failure of this run, and a failure here would end
                // every run of the schedule until that scan with an error.
                $result->withLogLevel(LogLevel::Info)->log($this->resultHandler, __METHOD__);
                $left++;
            } else {
                $result->log($this->resultHandler, __METHOD__);
                if ($result->isFailure()) {
                    $failed++;
                } elseif ($result->getValue() === true) {
                    $read++;
                    $publisher->publishFileUpdated($id);
                } else {
                    $left++;
                }
            }
            $reporter->systemCount($done, $total);
            $reporter->emit('running', MediaInfoTaskProgress::percent($done, $total), sprintf(
                NameMark::fromStars('Reading the *Detailed MediaInfo*, %s.'),
                $this->mediainfoService->detailedReadsNote(),
            ), $path, 'info');
        };

        $ran = $this->mediainfoService->readDetailedFiles($nextFiles, $total, $shares, $onRead, $stopRequested)->log($this->resultHandler, __METHOD__);
        $publisher->flush();
        if ($ran->isFailure()) {
            return $ran;
        }
        // A share given up stays given up for every process, also when the run was then stopped.
        foreach ($shares->givenUpShares() as $share) {
            $this->rootGuard->recordSilentShare($share, SettingsRegistry::SCAN_SILENT_FOLDER_LIMIT_SECONDS);
        }

        $counts = sprintf(
            '%s read, %s failed, and %s left as they are',
            CountFormatter::format($read),
            CountFormatter::format($failed),
            CountFormatter::format($left),
        );
        if ($stopped === 'canceled') {
            $reporter->emit('canceled', 100, NameMark::fromStars('*Read Detailed MediaInfo* was canceled: ') . $counts . '.', null, 'info');

            return Result::noOp('Canceled by user.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
        }
        // The files read of those the run reached, and those that failed, are its count, which the
        // results bar shows, so the line says only what else happened: a pause, the files left as
        // they are, and the shares that did not answer.
        $message = trim(match ($stopped) {
            'scan' => 'Paused for a library scan. The next run goes on after the scan. ',
            'memory' => BackgroundTaskRoom::PAUSED . ' ',
            default => '',
        }
            . ($left === 0 ? '' : ($left === 1 ? 'The other was left as it was.' : 'The others were left as they were.')));
        $silent = $shares->silentShareSentences();
        if ($silent !== []) {
            $message .= ' ' . implode(' ', $silent);
            // The Events page names the share too, as it does when a scan gives one up.
            Result::success(implode(' ', $silent), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
        }

        $count = new SystemTaskCount($read, $done, 'file', 'files', 'read', $failed);

        return Result::successWithObject(new TaskRunSummary(
            total    : $done,
            evaluated: max(0, $done - $failed),
            failed   : $failed,
            skipped  : 0,
            changed  : $read,
            // The counts alone would read as a finished run, also when a scan paused this one.
            closingSentence: SystemTaskOutcome::closingMessage($count, $message),
            words: $count->wording(),
        ), SystemTaskOutcome::closingMessage($count, $message))->withCategory(LogCategory::forClass(self::class));
    }

    /** Whether a library scan runs or waits. A question that fails counts as no scan, and is logged. */
    private function scanIsActive(): bool
    {
        $active = $this->scans->any()->log($this->resultHandler, __METHOD__);

        return $active->isSuccess() && $active->getValue() === true;
    }

    /**
     * The folders and files the run was started on, or none for the background read.
     *
     * @return list<string>
     */
    private static function targets(TaskExecutionContext $context): array
    {
        $config = $context->getConfig();
        $paths = is_array($config['target_paths'] ?? null) && $config['target_paths'] !== []
            ? $config['target_paths']
            : $context->getTargetPaths();

        return array_values(array_filter(
            array_map(static fn(mixed $path): string => trim(Cast::toString($path)), $paths),
            static fn(string $path): bool => $path !== '',
        ));
    }
}

<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Core\Logging\LogCategory;
use App\Core\Logging\Logger;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Utils\ArrayUtils;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\Library\FileUse\FileUseCause;
use App\Tasks\Batch\Models\FileSource;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Logging\BatchLogPresenter;

/**
 * Human-readable run reporting for a batch job: the start banner of configured options, the
 * end summary of per-disposition counts and elapsed time, and the end-of-run folder-count
 * cache invalidation.
 *
 * Stateless. It reads the run's injected Config and ProcessState.
 */
class BatchRunReporter
{
    /** How many targets the run header names before it counts the rest. */
    private const int LISTED_TARGETS = 5;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly RunOptions                      $runOptions,
        private readonly Logger                          $logger,
        private readonly ArrayUtils                      $arrayUtils,
        private readonly ProcessState                    $processState,
        private readonly BatchLogPresenter               $presenter,
    ) {}

    /**
     * Print the run banner: targets, include and exclude filters, and effective options.
     * `$source` is where the run's files come from, as {@see BatchFileDiscoverer::source()}
     * names it, so the banner says what the run used rather than what was asked for.
     */
    public function displayScriptStart(string $source): void
    {
        if (!$this->runOptions->isShowProgress()) {
            return;
        }

        $this->logger->info('-------------------------------');

        $files = $this->runOptions->getFiles();
        if ($files !== []) {
            $this->logger->info('Starting File(s) Scan: ' . CountFormatter::withNoun(count($files), 'file', 'files'));
            $this->logger->info(self::listedTargets($files));
        }

        $directories = $this->runOptions->getDirectories();
        if ($directories !== []) {
            $this->logger->info('Starting Folder Scan: ' . CountFormatter::withNoun(count($directories), 'folder', 'folders'));
            $this->logger->info(self::listedTargets($directories));
        }

        $this->logger->info('');
        if ($this->runOptions->getIncludePaths()) {
            $this->logger->info('Include Paths: ' . implode(", ", array_map(LogText::path(...), $this->runOptions->getIncludePaths())));
        }
        if ($this->runOptions->getExcludePaths()) {
            $this->logger->info('Exclude Paths: ' . implode(", ", array_map(LogText::path(...), $this->runOptions->getExcludePaths())));
        }
        if ($this->runOptions->getIncludeFilenames()) {
            $this->logger->info('Include Filenames: ' . implode(", ", array_map(LogText::name(...), $this->runOptions->getIncludeFilenames())));
        }
        if ($this->runOptions->getExcludeFilenames()) {
            $this->logger->info('Exclude Filenames: ' . implode(", ", array_map(LogText::name(...), $this->runOptions->getExcludeFilenames())));
        }
        if ($this->runOptions->getIncludeExtensions()) {
            $this->logger->info('Include Extensions: ' . implode(", ", $this->runOptions->getIncludeExtensions()));
        }
        if ($this->runOptions->getExcludeExtensions()) {
            $this->logger->info('Exclude Extensions: ' . implode(", ", $this->runOptions->getExcludeExtensions()));
        }

        if (!$this->arrayUtils->isArrayReallyEmpty($this->runOptions->getFilters())) {
            $this->logger->info('Filters: ' . implode(", ", $this->runOptions->getFilters()));
        }

        if ($this->runOptions->isDryRun()) {
            $this->logger->info('Dry-Run: true');
        }
        if ($this->runOptions->isSkipProcessed()) {
            $this->logger->info('Skip Processed: true');
        }

        $this->logger->info($this->sourceLine($source));
        if (!$this->runOptions->isRemoveTempTracks()) {
            $this->logger->info('Remove Temporary Tracks: false');
        }
        if ($this->runOptions->isIgnoreErrors()) {
            $this->logger->info('Ignore Errors: true');
        }
        if (!$this->runOptions->isSkipHidden()) {
            $this->logger->info('Skip Hidden: false');
        }
        if (!$this->runOptions->isWriteLogFile()) {
            $this->logger->info('Write to Log File: false');
        }
        $this->logger->info('-------------------------------');
    }

    /**
     * The banner line naming where the run's files come from, and why: named files, the File
     * List Source a retry kept from the run it retries or a real run kept from its dry run, the
     * run's File List Source choice, or Automatic for the way the run started.
     */
    private function sourceLine(string $source): string
    {
        $name = match ($source) {
            SearchMode::QUERY => FileSource::label(FileSource::DATABASE) . ", through the task's query",
            SearchMode::DATABASE => FileSource::label(FileSource::DATABASE),
            default => FileSource::label(FileSource::DISK),
        };
        $chosen = FileSource::normalize($this->runOptions->getFileSource()) ?? FileSource::AUTOMATIC;
        $reason = match (true) {
            $source === SearchMode::FILESYSTEM && $this->runOptions->getFiles() !== [] => 'named files are always read from disk',
            $chosen !== FileSource::AUTOMATIC && $this->runOptions->getRetriedJobId() !== null => 'kept from run #' . $this->runOptions->getRetriedJobId() . ', which this run retries',
            $chosen !== FileSource::AUTOMATIC && $this->runOptions->getRealRunOfJobId() !== null => 'kept from dry run #' . $this->runOptions->getRealRunOfJobId() . ', which this run runs for real',
            $chosen !== FileSource::AUTOMATIC => 'chosen for this run',
            $this->runOptions->walksWhereTheLibraryLacksFiles() => 'Automatic, because a folder of the run is outside every library or its library has not finished its first scan',
            FileSource::effective($this->runOptions) === FileSource::DISK => 'Automatic, because a trigger or another app started the run',
            default => 'Automatic, as the task chooses for a run a person or a schedule started',
        };

        return 'File List Source: ' . $name . ' (' . $reason . ')';
    }

    /**
     * Print the end-of-run summary line: per-disposition counts and the monotonic elapsed
     * time.
     */
    public function displayScriptEnd(float $codeStart): void
    {
        if (!$this->runOptions->isShowProgress()) {
            return;
        }

        $this->presenter->setShowItemPath(false);

        $this->logger->closeProgress();

        $this->logger->info(['', 'Finished.']);

        $msg = 'Results: (' . $this->thousands($this->processState->getTotalItems()) . ' Total Files) ';
        $msg .= '(' . $this->thousands($this->processState->getTotalEvaluated()) . ' Checked) ';
        if ($this->processState->getTotalSkipped()) {
            $msg .= '(' . $this->thousands($this->processState->getTotalSkipped()) . ' Skipped) ';
        }
        if ($this->processState->getTotalMatched()) {
            $msg .= '(' . $this->thousands($this->processState->getTotalMatched()) . ' Matches) ';
        }
        if ($this->processState->getTotalChanged()) {
            $msg .= '(' . $this->thousands($this->processState->getTotalChanged()) . ' Changed) ';
        }
        if ($this->processState->getTotalWouldChange()) {
            $msg .= '(' . $this->thousands($this->processState->getTotalWouldChange()) . ' Would Change) ';
        }
        if ($this->processState->getTotalFailed()) {
            $msg .= '(' . $this->thousands($this->processState->getTotalFailed()) . ' Error) ';
        }

        if ($this->runOptions->isDryRun()) {
            $msg .= '(DRY RUN) ';
        }
        $msg .= '(' . $this->formatElapsedTime($codeStart) . ')';
        $this->logger->info($msg);
        if ($this->processState->getTotalDeferred() > 0) {
            // A task that queued its deferred files again by itself leaves nothing for a person
            // to do, so the line is only information then.
            $this->logger->log(
                $this->processState->deferredRetried() ? LogLevel::Info : LogLevel::Notice,
                'Deferred: ' . FileUseCause::formatCounts($this->processState->getDeferredCauses()) . '.',
                LogCategory::forClass(self::class),
            );
        }
        $brokenHardLinks = $this->processState->getBrokenHardLinks();
        if ($brokenHardLinks > 0) {
            // The other names keep the original bytes, so every copy is space the run added.
            $this->logger->notice(sprintf(
                'Hard links broken: %s. The new %s %s.',
                $this->thousands($brokenHardLinks),
                $brokenHardLinks === 1 ? 'copy takes' : 'copies take',
                (new ByteFormatter())->format($this->processState->getBrokenHardLinkBytes()),
            ), LogCategory::forClass(self::class));
        }
    }

    /**
     * The first {@see self::LISTED_TARGETS} targets, one per line, and a count of the rest.
     *
     * @param array<string> $targets
     * @return list<string>
     */
    private static function listedTargets(array $targets): array
    {
        $listed = array_slice(array_values($targets), 0, self::LISTED_TARGETS);
        $rest = count($targets) - count($listed);

        return $rest > 0 ? [...$listed, '…and ' . CountFormatter::format($rest) . ' more'] : $listed;
    }

    private function thousands(int $int): string
    {
        return CountFormatter::format($int);
    }

    private function formatElapsedTime(float $startTime): string
    {
        $endTime = $this->monotonicClock->now();
        $elapsed = $endTime - $startTime;

        if ($elapsed < 60) {
            $value = round($elapsed, 3);
            return $value . ' secs';
        }
        if ($elapsed < 3600) {
            $value = round($elapsed / 60, 2);
            return $value . ' mins';
        }
        $value = round($elapsed / 3600, 2);
        return $value . ' hours';
    }
}

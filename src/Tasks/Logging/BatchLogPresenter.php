<?php

declare(strict_types=1);

namespace App\Tasks\Logging;

use App\Core\Logging\Logger;
use App\Core\Logging\LogText;
use App\Core\ScriptTaskApi;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\ProcessState;

/**
 * Owns the batch task-log presentation: the title and season section headers and the
 * per-file `File (n/m): path` banner. It composes them into plain strings and pushes them
 * through {@see Logger::setPendingPreamble()}, which keeps TaskRunFile and ProcessState
 * knowledge out of the Core Logger.
 *
 * It is a per-process DI singleton, and one process runs many task runs, because the worker
 * drains a queue and batch tasks run in-process. The per-run mutable state, the section
 * first-flags and the banner switch, is therefore zeroed by {@see beginRun()}, which
 * {@see \App\Tasks\Batch\Processors\BatchProcessor::run()} calls once per run.
 *
 * A section header emits lazily before the first item of a section, and each later item
 * emits its own banner, so the header and the first item's banner are mutually exclusive.
 * `beginItem()` is driven from the per-item processing loop, so the banner names the item
 * being processed rather than the last preprocessed one.
 */
#[ScriptTaskApi('The task log\'s title, season, and file headers.')]
final class BatchLogPresenter
{
    private const string HEADER_SEPARATOR = '--------------------------------------------------------------------------';

    private ?string $titleHeader = null;
    private ?string $seasonHeader = null;
    private bool $isFirstTitle = true;
    private bool $isFirstSeason = true;
    private bool $showItemPath = true;

    public function __construct(
        private readonly Logger $logger,
        private readonly ProcessState $processState,
    ) {}

    /**
     * Zero the per-run presentation state at the start of a batch run.
     *
     * Banner visibility is per-run state a task sets in `beforeBatch()`. A run that
     * inherits a `setShowItemPath(false)` from the previous run on this process shows
     * no file names at all.
     */
    public function beginRun(): void
    {
        $this->showItemPath = true;
        $this->clearSectionContext();
    }

    public function beginTitleSection(string $title): void
    {
        $this->titleHeader = $title;
        $this->seasonHeader = null;
        $this->isFirstTitle = true;
        $this->isFirstSeason = false;
    }

    public function beginSeasonSection(string $title, ?string $season): void
    {
        $this->titleHeader = $title;
        $this->seasonHeader = $season;
        $this->isFirstTitle = true;
        $this->isFirstSeason = ($season !== null && $season !== '');
    }

    /**
     * Announce the item about to be processed. Composes the preamble that the next
     * log line will emit: the section header once (before the first item), otherwise
     * this item's own `File (n/m): path` banner.
     */
    public function beginItem(TaskRunFile $item): void
    {
        $sectionLines = $this->consumeSectionHeader();
        if ($sectionLines !== []) {
            // The section header stands in for this first item's banner, so the two are
            // mutually exclusive.
            $this->logger->setPendingPreamble($sectionLines);
            return;
        }

        if (!$this->showItemPath) {
            return;
        }

        $status = $this->processState->getCurrentItemNumber() . '/' . $this->processState->getTotalItems();
        $this->logger->setPendingPreamble($this->headerLines('File (' . $status . '): ' . $item->getRealPath()));
    }

    /**
     * End the current section: reset the header state and drop any unconsumed preamble.
     * There is no TaskRunFile reference to release, because the presenter composes the banner
     * on the spot and retains no item, so nothing pins its database-identity closure against
     * the collector.
     */
    public function clearSectionContext(): void
    {
        $this->titleHeader = null;
        $this->seasonHeader = null;
        $this->isFirstTitle = true;
        $this->isFirstSeason = true;
        $this->logger->clearPendingPreamble();
    }

    public function setShowItemPath(bool $value): void
    {
        $this->showItemPath = $value;
    }

    /**
     * Print a file path as a standalone "File: <path>" line. It is the manual counterpart to
     * the automatic per-file banner that setShowItemPath(false) suppresses, and a find task
     * uses it to name a file only on a hit.
     */
    public function infoFilePath(string $filePath): void
    {
        $this->logger->info('File: ' . LogText::path($filePath));
    }

    /**
     * The section header to emit before the first item of a section, consuming the
     * first-flag so it is emitted exactly once. A season label folds in the title.
     *
     * @return list<string>
     */
    private function consumeSectionHeader(): array
    {
        if ($this->isFirstSeason && $this->seasonHeader !== null && $this->seasonHeader !== '') {
            $label = ($this->titleHeader !== null && $this->titleHeader !== '')
                ? $this->titleHeader . ' - ' . $this->seasonHeader
                : $this->seasonHeader;
            $this->isFirstSeason = false;
            $this->isFirstTitle = false;
            return $this->headerLines($label);
        }

        if ($this->isFirstTitle && $this->titleHeader !== null && $this->titleHeader !== '') {
            $this->isFirstTitle = false;
            return $this->headerLines($this->titleHeader);
        }

        return [];
    }

    /**
     * @return list<string>
     */
    private function headerLines(string $label): array
    {
        return [self::HEADER_SEPARATOR, $label, self::HEADER_SEPARATOR];
    }
}

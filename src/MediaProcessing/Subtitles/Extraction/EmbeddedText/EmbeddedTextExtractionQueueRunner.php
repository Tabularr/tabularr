<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\Core\Utils\ResultHandler;
use App\Library\Contracts\LibraryScanActivity;

/**
 * Drains queued videos while holding one operating-system worker slot.
 *
 * Before each video it asks whether a library scan runs or waits, and while one does it takes only
 * the requests a person waits on, so the extractions Read New Subtitles started wait for the scan
 * as the run's own reads do. A worker that finds only those left ends, and the next run of Read
 * New Subtitles asks for them again after the scan.
 */
final class EmbeddedTextExtractionQueueRunner
{
    public function __construct(
        private readonly EmbeddedTextExtractionQueue $queue,
        private readonly EmbeddedTextExtractionRunner $runner,
        private readonly LibraryScanActivity $scans,
        private readonly ResultHandler $resultHandler,
    ) {}

    public function run(int $slot): int
    {
        $handle = $this->queue->claim($slot);
        if ($handle === null) {
            return EmbeddedTextExtractionRunner::EXIT_OK;
        }
        try {
            while (($entry = $this->queue->next($slot, $handle, !$this->scanRuns())) !== null) {
                $this->runner->run($entry);
            }
            return EmbeddedTextExtractionRunner::EXIT_OK;
        } finally {
            if (is_resource($handle)) {
                $this->queue->release($slot, $handle);
            }
        }
    }

    /** Whether a library scan runs or waits. A failed answer counts as none, so nothing waits on a broken read. */
    private function scanRuns(): bool
    {
        $active = $this->scans->any()->log($this->resultHandler, __METHOD__);

        return $active->isSuccess() && $active->getValue() === true;
    }
}

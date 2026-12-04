<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\EmbeddedText;

/** Drains queued videos while holding one operating-system worker slot. */
final class EmbeddedTextExtractionQueueRunner
{
    public function __construct(private readonly EmbeddedTextExtractionQueue $queue, private readonly EmbeddedTextExtractionRunner $runner) {}

    public function run(int $slot): int
    {
        $handle = $this->queue->claim($slot);
        if ($handle === null) {
            return EmbeddedTextExtractionRunner::EXIT_OK;
        }
        try {
            while (($entry = $this->queue->next($slot, $handle)) !== null) {
                $this->runner->run($entry);
            }
            return EmbeddedTextExtractionRunner::EXIT_OK;
        } finally {
            if (is_resource($handle)) {
                $this->queue->release($slot, $handle);
            }
        }
    }
}

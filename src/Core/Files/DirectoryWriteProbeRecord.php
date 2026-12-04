<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * One stored row of {@see DirectoryWriteProbeRepository}: what the last probe of this
 * directory saw, and which process first saw it answer that way.
 *
 * {@see self::$probedBy} is the script name rather than a pid, because the useful question
 * about a stale row is which entry point wrote it. A row written by `background-runner` and
 * a row written by `web` answer different things about when the directory became true.
 */
final readonly class DirectoryWriteProbeRecord
{
    public function __construct(
        public string           $path,
        public WriteProbeKind   $kind,
        public WriteProbeStatus $status,
        public string           $detail,
        public string           $probedAt,
        public string           $probedBy,
    ) {}

    public function isWritable(): bool
    {
        return $this->status === WriteProbeStatus::Writable;
    }
}

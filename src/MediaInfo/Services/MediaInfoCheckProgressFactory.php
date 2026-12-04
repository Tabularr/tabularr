<?php

declare(strict_types=1);

namespace App\MediaInfo\Services;

use App\Core\Logging\LoggerInterface;
use App\Core\Progress\NullWorkProgress;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\MonotonicClock;

/**
 * Builds the per-run {@see MediaInfoCheckProgress}, which keeps when it last wrote a line and
 * so is never a container singleton.
 */
final class MediaInfoCheckProgressFactory
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly MonotonicClock $monotonicClock,
    ) {}

    /** A run's progress, which passes every count on to `$forward`. */
    public function create(WorkProgressListener $forward = new NullWorkProgress()): MediaInfoCheckProgress
    {
        return new MediaInfoCheckProgress($this->logger, $this->monotonicClock, $forward);
    }
}

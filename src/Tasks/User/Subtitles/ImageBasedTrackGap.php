<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

/**
 * Why one image-based subtitle track cannot be read: its kind, the line that names the track and
 * its cause, the step a person takes about it, or '', and the language or the container the
 * task's reason names.
 */
final readonly class ImageBasedTrackGap
{
    public function __construct(
        public ImageBasedTrackGapKind $kind,
        public string $line,
        public string $step = '',
        public string $language = '',
        public string $container = '',
    ) {}
}

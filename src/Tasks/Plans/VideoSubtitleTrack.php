<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

/**
 * One embedded text track a {@see VideoSubtitleEntry} changes, named by its stream order and,
 * when the container has one, its unique id. A task refuses a track whose unique id no
 * longer sits at that stream order.
 */
final readonly class VideoSubtitleTrack
{
    /** @param array<string, 'keep'|'remove'> $lineOverrides keyed by `CleanCueIdentity` */
    public function __construct(
        public int     $streamOrder,
        public ?string $uniqueId,
        public array   $lineOverrides,
    ) {}
}

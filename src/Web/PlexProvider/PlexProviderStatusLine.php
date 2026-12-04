<?php

declare(strict_types=1);

namespace App\Web\PlexProvider;

use App\Web\Presenters\StatusTone;

/** One sentence on a Plex server and the provider, with the time its words hold a place for. */
final readonly class PlexProviderStatusLine
{
    /** Where a line's text holds the time. */
    public const string TIME = '{time}';

    /** @param bool $steps Whether Add It Manually stands beside the line. */
    public function __construct(
        public StatusTone $tone,
        public string $text,
        public int $time = 0,
        public bool $steps = false,
    ) {}
}

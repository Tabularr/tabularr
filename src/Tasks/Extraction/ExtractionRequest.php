<?php

declare(strict_types=1);

namespace App\Tasks\Extraction;

use App\Tasks\TrackSelection\TrackSelectionRule;

/** Holds one run's selection, destination and extraction choices. */
final readonly class ExtractionRequest
{
    /**
     * @param list<string> $languages
     * @param list<string> $codecs
     */
    public function __construct(
        public bool $video,
        public ExtractionPlacement $placement,
        public bool $overwrite,
        public bool $chapters,
        public array $languages = [],
        public array $codecs = [],
        public bool $commentary = false,
        public TrackSelectionRule $tracks = new TrackSelectionRule(),
    ) {}
}

<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/**
 * A quality a media manager connection offers, with the release facts it stands for.
 *
 * The adapter works out every field. `key` is the value the Release Info dialog posts, and a
 * write looks the connection's own quality up by it.
 */
final readonly class MediaManagerQualityChoice
{
    public function __construct(
        public string  $key,
        public string  $label,
        public ?string $source,
        public ?int    $resolution,
        public string  $qualityName,
    ) {}

    /** @return array{source: ?string, resolution: ?int, quality_name: string} the release fields this quality sets */
    public function releasePatch(): array
    {
        return ['source' => $this->source, 'resolution' => $this->resolution, 'quality_name' => $this->qualityName];
    }
}

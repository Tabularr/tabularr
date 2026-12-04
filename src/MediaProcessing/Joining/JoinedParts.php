<?php

declare(strict_types=1);

namespace App\MediaProcessing\Joining;

/**
 * Parts joined into one temp file that is not installed yet.
 *
 * `$warnings` holds mkvmerge's own warnings, such as two parts whose codec data differs. `$leftOut`
 * names the tracks of a part mkvmerge left out, or is ''.
 */
final readonly class JoinedParts
{
    /**
     * @param list<float> $starts Where each part starts in the joined file, in seconds.
     * @param list<string> $warnings
     */
    public function __construct(
        public string $tempPath,
        public array  $starts,
        public float  $durationSeconds,
        public array  $warnings,
        public string $leftOut = '',
    ) {}

    /** The length of the part at this index, in seconds. */
    public function lengthOf(int $index): float
    {
        return max(0.0, ($this->starts[$index + 1] ?? $this->durationSeconds) - ($this->starts[$index] ?? 0.0));
    }
}

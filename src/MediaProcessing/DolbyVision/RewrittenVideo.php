<?php

declare(strict_types=1);

namespace App\MediaProcessing\DolbyVision;

/**
 * A new copy of a video that {@see DolbyVisionRewriter} wrote in the `.tmp` folder beside the
 * original, with what dovi_tool read from the RPUs of the original and of the copy when it
 * converted them, and null for both when it removed them.
 */
final readonly class RewrittenVideo
{
    public function __construct(
        public string $path,
        public ?DoviToolSummary $converted,
        public ?DoviToolSummary $original = null,
    ) {}
}

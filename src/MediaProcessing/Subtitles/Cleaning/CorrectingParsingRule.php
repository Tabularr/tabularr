<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cleaning;

use App\Core\Models\Result;
use App\MediaProcessing\Subtitles\Parsing\SubtitleParsingRule;
use App\MediaProcessing\Subtitles\SubtitleFile;

/**
 * Parses with another rule, then applies a fixed set of {@see CueTextCorrection}s.
 *
 * The converters and the SRT trimmer read through it, so they write the text they wrote when
 * the SRT parser made every correction itself. A later clean of the same lines skips them.
 */
final readonly class CorrectingParsingRule implements SubtitleParsingRule
{
    /** @param list<CueTextCorrection> $corrections */
    public function __construct(
        private SubtitleParsingRule $inner,
        private CueTextCorrector $corrector,
        private array $corrections,
    ) {}

    /** @return Result<mixed> */
    #[\Override]
    public function parseFile(SubtitleFile $subtitleFile): Result
    {
        $parsed = $this->inner->parseFile($subtitleFile);
        if ($parsed->isFailure()) {
            return $parsed;
        }

        $this->corrector->correctFile($subtitleFile, $this->corrections);

        return $parsed;
    }
}

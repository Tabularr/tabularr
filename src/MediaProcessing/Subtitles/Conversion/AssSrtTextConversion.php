<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Conversion;

use App\Core\Models\Result;

/** Converted subtitle bytes and the cue changes that produced them. */
final readonly class AssSrtTextConversion
{
    public function __construct(public string $text, public AssSrtConversion $conversion) {}

    /**
     * The workflow skips a track without a substantive change.
     * @return Result<string>
     */
    public function trackResult(): Result
    {
        return $this->conversion->changed() ? Result::successWithString($this->text) : Result::noOp('No ASS tags');
    }
}

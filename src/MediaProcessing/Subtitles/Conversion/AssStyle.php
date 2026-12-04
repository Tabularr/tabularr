<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Conversion;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;

/** The single style written into an ASS file converted from SRT. */
final readonly class AssStyle
{
    public function __construct(
        public string $font = 'Arial',
        public int $size = 52,
        public string $textColor = '#FFFFFF',
        public float $outline = 2.5,
        public float $shadow = 1.0,
        public int $bottomMargin = 40,
    ) {}

    /** @param array<string, mixed> $options
     * @return Result<self>
     */
    public static function fromOptions(array $options): Result
    {
        $style = new self(
            Cast::toString($options['font'] ?? 'Arial'),
            Cast::toInt($options['size'] ?? 52),
            Cast::toString($options['text_color'] ?? '#FFFFFF'),
            Cast::toFloat($options['outline'] ?? 2.5),
            Cast::toFloat($options['shadow'] ?? 1.0),
            Cast::toInt($options['bottom_margin'] ?? 40),
        );
        if (!preg_match('/^[\p{L}\p{N} ._-]{1,80}$/u', $style->font)
            || $style->size < 8 || $style->size > 120
            || !preg_match('/^#[0-9a-fA-F]{6}$/', $style->textColor)
            || $style->outline < 0 || $style->outline > 20
            || $style->shadow < 0 || $style->shadow > 20
            || $style->bottomMargin < 0 || $style->bottomMargin > 300) {
            return Result::invalidArgumentFailure('The ASS style has an invalid value.', LogLevel::Error);
        }

        return Result::successWithObject($style);
    }
}

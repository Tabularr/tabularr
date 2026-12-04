<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cover;

/**
 * The one style of a cover script: the font, the opaque box and its position.
 *
 * Sizes are in the script's unset space, {@see SCRIPT_HEIGHT} rows high, and Box Padding is
 * the outline width `BorderStyle 3` draws around the text. Colors are `#RRGGBB`. The bounds
 * are constants, so the cover task's schema states the ranges {@see isValid()} checks.
 */
final readonly class CoverBoxStyle
{
    /** The height renderers give a script that sets no `PlayResY`. */
    public const int SCRIPT_HEIGHT = 288;

    public const float FONT_SIZE_MAX = 200.0;

    public const float BOX_PADDING_MAX = 50.0;

    /** A font name with no comma, which would end the style line's field. */
    public const string FONT_PATTERN = '/^[\p{L}\p{N} ._-]{1,80}$/u';

    public const string COLOR_PATTERN = '/^#[0-9a-fA-F]{6}$/';

    public function __construct(
        public string $font = 'Arial',
        public float $fontSize = 20.0,
        public bool $bold = true,
        public float $boxPadding = 3.0,
        public string $boxColor = '#000000',
        public int $boxOpacity = 100,
        public string $textColor = '#FFFFFF',
        public int $bottomMargin = 26,
    ) {}

    /** Whether every value fits the ASS style line and its range. */
    public function isValid(): bool
    {
        return preg_match(self::FONT_PATTERN, $this->font) === 1
            && $this->fontSize > 0 && $this->fontSize <= self::FONT_SIZE_MAX
            && $this->boxPadding >= 0 && $this->boxPadding <= self::BOX_PADDING_MAX
            && preg_match(self::COLOR_PATTERN, $this->boxColor) === 1
            && $this->boxOpacity >= 0 && $this->boxOpacity <= 100
            && preg_match(self::COLOR_PATTERN, $this->textColor) === 1
            && $this->bottomMargin >= 0 && $this->bottomMargin <= self::SCRIPT_HEIGHT;
    }
}

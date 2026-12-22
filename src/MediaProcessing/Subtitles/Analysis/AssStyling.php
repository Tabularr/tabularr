<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Analysis;

/**
 * What an ASS script holds that SRT cannot show, as {@see AssSubtitleAnalyzer} finds it.
 *
 * A styled case is a script Convert ASS Subtitles to SRT Tracks skips unless its `convert_styled` option is
 * on. `NoEvents` is not styled: the script has nothing to convert, and the task reports it
 * as empty.
 */
enum AssStyling: string
{
    case Plain = 'plain';
    case NoEvents = 'no_events';
    case NonStandardTags = 'non_standard_tags';
    case PositionedOverlap = 'positioned_overlap';
    case NonDefaultStyles = 'non_default_styles';

    public function isStyled(): bool
    {
        return $this !== self::Plain && $this !== self::NoEvents;
    }

    /** What the script holds, as a sentence a person reads. */
    public function description(): string
    {
        return match ($this) {
            self::Plain => 'The track holds plain dialogue.',
            self::NoEvents => 'The track holds no dialogue lines.',
            self::NonStandardTags => 'The track uses ASS effects SRT has no form for.',
            self::PositionedOverlap => 'The track places lines on screen, and some show at once.',
            self::NonDefaultStyles => 'The track uses its own fonts, colors, or margins.',
        };
    }
}

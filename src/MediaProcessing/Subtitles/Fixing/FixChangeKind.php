<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

/** The kind of change a fix made to a cue, as the Fix preview counts them. */
enum FixChangeKind: string
{
    case Merged = 'merged';
    case Split = 'split';
    case Wrapped = 'wrapped';
    case Moved = 'moved';
    case Retimed = 'retimed';
    case Rewritten = 'rewritten';
    case Cleaned = 'cleaned';
    case Removed = 'removed';

    public function label(): string
    {
        return match ($this) {
            self::Merged => 'Merged',
            self::Split => 'Split',
            self::Wrapped => 'Wrapped',
            self::Moved => 'Moved',
            self::Retimed => 'Retimed',
            self::Rewritten => 'Rewritten',
            self::Cleaned => 'Cleaned',
            self::Removed => 'Removed',
        };
    }
}

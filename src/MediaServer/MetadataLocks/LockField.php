<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

use App\Core\Utils\CountFormatter;

/** A field of a media server's item that a lock holds. */
enum LockField: string
{
    case Title = 'title';
    case Summary = 'summary';

    /** The field's name for several of them, as "summaries". */
    public function plural(): string
    {
        return match ($this) {
            self::Title   => 'titles',
            self::Summary => 'summaries',
        };
    }

    /** How many of them, as in "52 titles". */
    public function counted(int $count): string
    {
        return match ($this) {
            self::Title   => CountFormatter::withNoun($count, 'title', 'titles'),
            self::Summary => CountFormatter::withNoun($count, 'summary', 'summaries'),
        };
    }
}

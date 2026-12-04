<?php

declare(strict_types=1);

namespace App\Web\Config;

/**
 * Where a command's keys work, which decides whether two commands may share a key.
 *
 * A global command runs on every page, so it overlaps every scope. Two commands in the same
 * page scope overlap each other, and commands in two different page scopes never meet. A
 * builder's keys run only while a builder is in front, where the media table's keys stand down.
 */
enum KeyboardShortcutScope: string
{
    case Global = 'global';
    case MediaTable = 'media-table';
    case Builder = 'builder';

    /** Whether one key bound in both scopes would reach both commands. */
    public function overlaps(self $other): bool
    {
        return $this === $other || in_array(self::Global, [$this, $other], true);
    }
}

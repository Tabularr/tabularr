<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Naming;

/**
 * The role a Label change gives a subtitle: forced, default or neither.
 *
 * The three are exclusive, because a player shows a forced subtitle on its own and a
 * default one in place of the user's choice, so one subtitle is never both. Keep leaves both
 * marks as they are.
 */
enum SubtitleRoleChoice: string
{
    case Keep = 'keep';
    case None = 'none';
    case Forced = 'forced';
    case Default = 'default';

    /** The forced mark after the change, given the mark now. */
    public function forced(bool $now): bool
    {
        return $this === self::Keep ? $now : $this === self::Forced;
    }

    /** The default mark after the change, given the mark now. */
    public function default(bool $now): bool
    {
        return $this === self::Keep ? $now : $this === self::Default;
    }
}

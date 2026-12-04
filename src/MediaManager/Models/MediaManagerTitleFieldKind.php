<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/** The control a {@see MediaManagerTitleField} renders as, which also fixes its value's type. */
enum MediaManagerTitleFieldKind: string
{
    /** A checkbox whose value is a bool. */
    case Toggle = 'toggle';

    /** A select whose value is one option's value. */
    case Choice = 'choice';

    /** Read-only text holding the media manager's path, changed through Move Title. */
    case Path = 'path';

    /** Read-only tag tokens whose value lists tag ids, changed through Edit Title Tags. */
    case Tags = 'tags';

    /** Whether a patch may carry a field of this kind. */
    public function isWritable(): bool
    {
        return $this === self::Toggle || $this === self::Choice;
    }
}

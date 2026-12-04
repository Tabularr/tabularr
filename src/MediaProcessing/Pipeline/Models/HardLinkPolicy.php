<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Models;

/**
 * What an in-place edit does to a file with more than one name, the stored values of
 * `tasks.hard_link_policy`.
 *
 * An edit where the file stands changes every name it has, so a torrent client seeding
 * through another name would serve bytes that fail their piece hashes.
 */
enum HardLinkPolicy: string
{
    /** The file gets a copy of its own first, and the other names keep the original. */
    case Copy = 'copy';

    /** The file is deferred and counted as hard-linked. */
    case Skip = 'skip';

    /** The file is edited where it stands, and every name sees the change. */
    case InPlace = 'in_place';

    /** The stored value as a case, or `Copy` for a value no case spells. */
    public static function fromStored(string $value): self
    {
        return self::tryFrom(trim($value)) ?? self::Copy;
    }
}

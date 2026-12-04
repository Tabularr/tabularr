<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\InvalidUtf8;
use App\Core\Utils\MountMapResolver;

/**
 * The unit a folder's file system counts one file name in, against the
 * {@see FittedFileName::MAX_LENGTH} it holds.
 *
 * NTFS and the other file systems of a local Windows drive count UTF-16 units, and ext4, XFS,
 * Btrfs, and APFS count UTF-8 bytes. A Windows host that writes to a network share counts bytes
 * too, because the server behind a Samba share often keeps its names on ext4, which refuses a
 * name of more than 255 bytes that NTFS would hold. {@see NetworkShareLookup::nameLengthUnit()}
 * picks the unit for a folder.
 */
enum NameLengthUnit: string
{
    case Utf16Units = 'utf16-units';
    case Bytes = 'bytes';

    /**
     * The length of `$name` in this unit. A name that is not UTF-8 text is counted in bytes in
     * either unit, because only a Linux file system holds one and bytes are what it counts.
     */
    public function length(string $name): int
    {
        return $this === self::Utf16Units && !InvalidUtf8::isIn($name) ? MountMapResolver::utf16Length($name) : strlen($name);
    }

    /** `$length` with the noun of this unit, such as "262 bytes" or "262 characters". */
    public function measure(int $length): string
    {
        return $this === self::Utf16Units
            ? CountFormatter::withNoun($length, 'character', 'characters')
            : CountFormatter::withNoun($length, 'byte', 'bytes');
    }
}

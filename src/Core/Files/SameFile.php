<?php

declare(strict_types=1);

namespace App\Core\Files;

/** Whether an open handle is the file a path names, so a link swapped in between changes nothing. */
final class SameFile
{
    private const int TYPE_MASK = 0o170000;

    private const int REGULAR = 0o100000;

    private function __construct() {}

    /**
     * Whether the stat of an open handle and the stat of a path are of one regular file.
     *
     * @param array<array-key, int> $opened
     * @param array<array-key, int> $named
     */
    public static function isRegular(array $opened, array $named): bool
    {
        return ($opened['mode'] & self::TYPE_MASK) === self::REGULAR
            && ($named['mode'] & self::TYPE_MASK) === self::REGULAR
            && $named['dev'] === $opened['dev']
            && $named['ino'] === $opened['ino'];
    }
}

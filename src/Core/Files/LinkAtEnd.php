<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Utils\PathNormalizer;

/**
 * Whether a path ends in a link, judged from two real paths rather than from `is_link()`.
 *
 * A file ends in a link when its real path is not its folder's real path and its own name.
 * Each real path is a single answer, so a link swapped in or out between two questions cannot
 * make a file elsewhere read as a plain one. Asking `is_link()` beside `realpath()` did that.
 */
final class LinkAtEnd
{
    private function __construct() {}

    /**
     * Whether `$path`, whose real path is `$realPath` and whose folder's real path is
     * `$realFolder`, ends in a link. A folder with no real path counts as one.
     */
    public static function of(string $path, string $realPath, mixed $realFolder): bool
    {
        if (!is_string($realFolder) || $realFolder === '') {
            return true;
        }
        $name = basename(PathNormalizer::toUnix($path));

        return !PathNormalizer::equalsOnDisk($realPath, PathNormalizer::join($realFolder, $name));
    }
}

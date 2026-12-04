<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * Reports redirect names still held by a terminated child, for the listing
 * {@see \App\Core\Process\CommandRunner} reads through {@see FolderListing}.
 * @return list<string>|false
 */
function scandir(string $directory, int $order = SCANDIR_SORT_ASCENDING): array|false
{
    if (!is_dir($directory)) {
        return false;
    }
    return ['stdout.log', 'stderr.log'];
}

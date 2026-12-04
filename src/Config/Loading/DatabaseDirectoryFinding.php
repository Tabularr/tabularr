<?php

declare(strict_types=1);

namespace App\Config\Loading;

/**
 * What {@see DatabaseDirectoryPreflight} found out about where the databases are about to
 * be opened: the filesystem type, whether it is fatal, and the sentence to print.
 *
 * The message is built once, here, rather than at each of the three places that report it
 * (the container's first boot step, the boot-time directory gate, and the Status health
 * row). They report it to different audiences through different channels, and the one
 * thing they must not do is describe the same mount differently.
 */
final readonly class DatabaseDirectoryFinding
{
    public function __construct(
        public bool   $refuses,
        public string $filesystemType,
        public string $directory,
        public string $message,
    ) {}
}

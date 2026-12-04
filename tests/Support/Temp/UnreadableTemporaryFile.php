<?php

declare(strict_types=1);

namespace Tests\Support\Temp;

/** Reports a temporary file's stat metadata without read permission bits. */
final class UnreadableTemporaryFile
{
    public mixed $context;

    /** @return array<int|string, int>|false */
    public function url_stat(string $path, int $flags): array|false
    {
        $stat = @stat(substr($path, strlen('unreadabletest://')));
        if ($stat === false) {
            return false;
        }
        $stat['mode'] &= ~0444;
        $stat[2] = $stat['mode'];

        return $stat;
    }
}

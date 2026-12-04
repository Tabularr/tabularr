<?php

declare(strict_types=1);

namespace App\Web\Security;

/**
 * A signing key kept as a file under the runtime directory, shared by every worker.
 *
 * The file holds 64 hex characters and is created once, with `x` mode, so two workers that
 * race to create it both end up signing with the one that won. Losing the file only voids
 * what was signed with it.
 */
final readonly class RuntimeKeyFile
{
    public function __construct(
        private string $path,
    ) {}

    /** The key, created on first use when `$create`, or null when it cannot be had. */
    public function key(bool $create): ?string
    {
        $key = @file_get_contents($this->path);
        if (is_string($key) && strlen($key) === 64) {
            return $key;
        }
        if (!$create) {
            return null;
        }

        $fresh = bin2hex(random_bytes(32));
        if (!is_dir(dirname($this->path))) {
            @mkdir(dirname($this->path), 0700, true);
        }
        $handle = @fopen($this->path, 'x');
        if ($handle === false) {
            // Another worker wrote it first, so its key is the one everything is signed with.
            $written = @file_get_contents($this->path);

            return is_string($written) && strlen($written) === 64 ? $written : null;
        }
        fwrite($handle, $fresh);
        fclose($handle);
        @chmod($this->path, 0600);

        return $fresh;
    }
}

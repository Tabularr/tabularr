<?php

declare(strict_types=1);

/**
 * Makes a write probe's read back fail inside `App\Core\Files`, as a share that lets an account
 * create and write files and not read them does.
 *
 * A test requires it in a process of its own, because a function defined in a namespace stays
 * for the rest of the process. It takes every parameter of PHP's own `file_get_contents()` and
 * passes each one on, because `DiskOps` reads with an offset and a length in the same
 * namespace, and PHPStan resolves that call to this function.
 */

namespace App\Core\Files {
    /**
     * @param resource|null $context
     * @param int<0, max>|null $length
     */
    function file_get_contents(string $path, bool $use_include_path = false, $context = null, int $offset = 0, ?int $length = null): string|false
    {
        if (str_contains($path, '.write-probe-')) {
            return false;
        }

        return \file_get_contents($path, $use_include_path, $context, $offset, $length);
    }
}

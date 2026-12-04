<?php

namespace App\Feature;

final class Checker
{
    public function check(string $path): bool
    {
        return is_writable($path)
            || \is_writable($path)
            || is_writeable($path);
    }
}

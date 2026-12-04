<?php

namespace App\Core\Process;

function allowed(string $path): bool
{
    return is_writable($path);
}

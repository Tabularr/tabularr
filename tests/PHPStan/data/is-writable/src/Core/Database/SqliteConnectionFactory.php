<?php

namespace App\Core\Database;

function allowed(string $path): bool
{
    return is_writable($path);
}

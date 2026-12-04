<?php

function outside(string $path): bool
{
    return is_writable($path) && is_readable($path);
}

<?php

declare(strict_types=1);

namespace App\Core\Logging;

use App\Core\ScriptTaskApi;

/** Derives the category from a class identity without repeating its short name. */
#[ScriptTaskApi('A Result names its category.')]
final class LogCategory
{
    private function __construct() {}

    /** @param class-string $class */
    public static function forClass(string $class): string
    {
        $separator = strrpos($class, '\\');

        return $separator === false ? $class : substr($class, $separator + 1);
    }
}

<?php

declare(strict_types=1);

namespace App\Core\Logging;

/**
 * Declares labels for the presentation role of a console message.
 * A category identifies the producing class or a shared diagnostic channel.
 */
final class ConsoleLabel
{
    public const string CLEANED_COPY = 'CLEANED COPY';
    public const string CONVERTED_COPY = 'CONVERTED COPY';
    public const string ORIGINAL_COPY = 'ORIGINAL COPY';
    public const string ORIGINAL_LEFT_IN_PLACE = 'ORIGINAL LEFT IN PLACE';
    public const string SUCCESS = 'SUCCESS';
    public const string TO_RESTORE = 'TO RESTORE';

    private function __construct() {}
}

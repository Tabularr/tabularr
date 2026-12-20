<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/**
 * A connection the monitor holds unavailable: when it became unavailable, and the failure its
 * latest probe returned, which is '' when none was recorded.
 */
final readonly class ConnectionOutage
{
    public function __construct(
        public string $since,
        public string $failure,
    ) {}

    /** A probe's failure message as a sentence a status line can carry, with its final stop. */
    public static function reason(string $message): string
    {
        $message = trim($message);
        if ($message === '' || in_array(substr($message, -1), ['.', '!', '?'], true)) {
            return $message;
        }

        return $message . '.';
    }
}

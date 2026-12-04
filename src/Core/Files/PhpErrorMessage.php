<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * The reason PHP recorded for the file call that just failed.
 *
 * The `function(arguments):` prefix PHP puts in front of its own message is dropped, because
 * the caller knows which call it made. A path in it may hold parentheses. What is left reads like
 * "Failed to open stream: Permission denied". A caller whose call can fail without a message
 * clears the last error first, so an older message is not reported as this call's.
 */
final class PhpErrorMessage
{
    /** The last recorded message without its prefix, or the fallback when there is none. */
    public static function last(string $fallback): string
    {
        return self::of((string) (error_get_last()['message'] ?? ''), $fallback);
    }

    /** A message PHP raised without its prefix, or the fallback when it is blank. */
    public static function of(string $message, string $fallback): string
    {
        $message = trim($message);
        if ($message === '') {
            return $fallback;
        }

        return (string) preg_replace('/^\w+\(.*\): /s', '', $message);
    }
}

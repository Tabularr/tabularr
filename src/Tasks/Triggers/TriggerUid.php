<?php

declare(strict_types=1);

namespace App\Tasks\Triggers;

/**
 * The portable id of a trigger, `triggers.uid`, which its hook URL names. It is 32 lowercase hex
 * characters from 16 random bytes, never changes once written, and a settings import keeps it, so
 * the URL another app holds fires the same trigger on a new installation.
 */
final class TriggerUid
{
    public static function generate(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** Whether `$uid` has the shape {@see generate()} writes. */
    public static function isValid(string $uid): bool
    {
        return preg_match('/^[0-9a-f]{32}$/D', $uid) === 1;
    }
}

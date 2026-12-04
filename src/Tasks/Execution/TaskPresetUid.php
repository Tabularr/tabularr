<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

/**
 * The portable id of a task preset, `task_presets.uid`, which is 32 lowercase hex characters
 * from 16 random bytes. A settings bundle matches presets on it, so a rename breaks no link
 * between installations. A uid never changes once written.
 */
final class TaskPresetUid
{
    /** A new uid for a preset this installation writes. */
    public static function generate(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** Whether $uid has the shape {@see generate()} writes. */
    public static function isValid(string $uid): bool
    {
        return preg_match('/^[0-9a-f]{32}$/D', $uid) === 1;
    }
}

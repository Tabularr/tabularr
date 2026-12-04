<?php

declare(strict_types=1);

namespace Tests\Support;

use Tests\Support\Temp\TemporaryDirectory;

/**
 * A path in the system temporary directory that no file occupies, and the sweep for it.
 *
 * `tempnam()` is the obvious source of one and the wrong source whenever the caller appends
 * a suffix. It creates the file it names, so `tempnam(...) . '.json'` leaves that file
 * behind for a tearDown that only knows the suffixed path. Windows caps a prefix at 65,535
 * names, and the call that meets the cap costs 22 s and raises a notice.
 */
final class UnusedTempPath
{
    public static function with(string $prefix, string $suffix = ''): string
    {
        // The directory is new, so the one name in it is free without looking.
        return TemporaryDirectory::create(trim($prefix, '-_') ?: 'unused') . '/' . $prefix . $suffix;
    }

    /**
     * Remove $path and every file beside it whose name begins with it.
     *
     * A config store writes its lock, its replacement and its atomic temp next to the
     * document under names the caller does not choose, so a tearDown naming them one by one
     * leaks whichever one it has not heard of. The path carries this test's own random
     * segment, so nothing else can match it.
     */
    public static function sweep(string $path): void
    {
        foreach (glob($path . '*') ?: [] as $found) {
            if (is_file($found)) {
                unlink($found);
            }
        }
    }
}

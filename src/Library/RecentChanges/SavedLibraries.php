<?php

declare(strict_types=1);

namespace App\Library\RecentChanges;

/**
 * A media server that saved most of what it holds again, as Jellyfin and Emby do after their own
 * full refresh, and the libraries it saved items of.
 *
 * Reading such a server's changes one by one reads its whole holding in parts, and on 2026-11-28
 * every run read Jellyfin for 20 to 40 minutes and never caught up. A feed that finds the
 * changes it would give hold more than half of what the server holds answers with this instead,
 * and the run reads each of these libraries once.
 */
final readonly class SavedLibraries
{
    /**
     * @param int $saved how many items the server saved since the moment of the read
     * @param int $held how many items the server holds
     * @param array<string, list<string>> $folders each library the server saved items of, by its
     *        name, with the folders the server reads it from, in the server's own paths
     */
    public function __construct(
        public int $saved,
        public int $held,
        public array $folders,
    ) {}

    /**
     * Whether `$saved` of `$held` items is more than half of what a server holds, the share past
     * which reading each library once costs less than reading each change.
     */
    public static function mostOf(int $saved, int $held): bool
    {
        return $held > 0 && $saved * 2 > $held;
    }
}

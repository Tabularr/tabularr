<?php

declare(strict_types=1);

namespace App\Core\Database;

/**
 * The allowlisted side: a caller whose files are not media.
 *
 *  This one is the reason the allowlist exists rather than a blanket ban. A database swap
 * depends on `rename()` never becoming a copy: a copy writes into the inode every open
 * SQLite connection is still holding, while a rename swaps the directory entry and leaves
 * the old inode intact for the readers that have it open. Routing it through a media-aware
 * engine would be the wrong tool at the wrong layer.
 */
class FakeSqliteFileSwap
{
    public function swapIntoPlace(string $stagingPath, string $databasePath): bool
    {
        return @rename($stagingPath, $databasePath);
    }
}

namespace App\Core\Files;

/** The engine itself: it is where the raw calls are supposed to live. */
class FakeFileTransfer
{
    public function moveIntoPlace(string $staging, string $destination): bool
    {
        return @rename($staging, $destination);
    }
}

namespace Tests\Fixture;

/** Outside `App\` entirely. The rule is scoped to application code. */
class FakeOutsideTheAppNamespace
{
    public function move(string $from, string $to): bool
    {
        return rename($from, $to);
    }
}

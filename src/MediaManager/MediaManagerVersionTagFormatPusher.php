<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;

/**
 * Creates the custom formats that keep a version tag in the file names a media manager writes.
 *
 * {@see MediaManagerVersionTagFormatPushers} holds one service per type that renames by custom
 * format, and Version Tag settings push through every service.
 */
interface MediaManagerVersionTagFormatPusher extends ConnectionPort
{
    /**
     * Creates `{prefix}v1` through `v{count}` on every usable connection of the served types.
     * A null prefix or count reads the saved setting. A failure means nothing was pushed.
     *
     * @return Result<list<array{connectionName: string, type: string, created: int, alreadyPresent: int, repaired: int, failed: int, createdNames: list<string>, alreadyPresentNames: list<string>, repairedNames: list<string>, failedNames: list<string>, message: string}>>
     */
    public function push(?string $prefix = null, ?int $count = null): Result;
}

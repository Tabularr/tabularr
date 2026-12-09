<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;

/**
 * Refreshes the filename layout the app keeps for a media manager type from the type's own
 * naming settings.
 *
 * {@see MediaManagerFilenameLayoutSources} holds one service per type that has a filename
 * layout. Maintenance and a connection save refresh it, and Version Tag settings read it.
 */
interface MediaManagerFilenameLayoutSource extends ConnectionPort
{
    /**
     * Reads the layout from the first usable connection of the type, and stores nothing.
     *
     * @param string $type A type of {@see types()}.
     * @return Result<array{layout: string, connectionName: string, warning: string}>
     */
    public function fetch(string $type): Result;

    /**
     * The connection a pull of the type's layout reads when its source setting is Automatic,
     * or null when the source is Manual or no usable connection of the type exists, so a task
     * can leave out a connection the connection monitor holds unavailable before it asks.
     *
     * @param string $type A type of {@see types()}.
     */
    public function automaticConnection(string $type): ?Connection;

    /**
     * Pulls and stores the layout when its source setting is Automatic. A no-op means the
     * source is Manual or no usable connection of the type exists.
     *
     * @param string $type A type of {@see types()}.
     * @return Result<array{layout: string, connectionName: string, warning: string}|null>
     */
    public function pullIfAutomatic(string $type): Result;
}

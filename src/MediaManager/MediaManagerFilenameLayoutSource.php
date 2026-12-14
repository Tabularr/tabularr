<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;

/**
 * Refreshes the naming formats the app keeps for a media manager type from the type's own
 * naming settings: its file formats, the first of which is the filename layout the version tag
 * reads, and its folder formats.
 *
 * {@see MediaManagerFilenameLayoutSources} holds one service per type that has a filename
 * layout. Maintenance and a connection save refresh it, and Version Tag settings read it.
 */
interface MediaManagerFilenameLayoutSource extends ConnectionPort
{
    /**
     * Reads the naming formats from the first usable connection of the type, and stores nothing.
     * `layout` is its Standard format, and `formats` holds every format by its field in the
     * media manager's answer, as `seriesFolderFormat`.
     *
     * @param string $type A type of {@see types()}.
     * @return Result<array{layout: string, connectionName: string, warning: string, formats: array<string, string>}>
     */
    public function fetch(string $type): Result;

    /**
     * The connection a pull of the type's formats reads when one of their source settings is
     * Automatic, or null when every one is Manual or no usable connection of the type exists, so a task
     * can leave out a connection the connection monitor holds unavailable before it asks.
     *
     * @param string $type A type of {@see types()}.
     */
    public function automaticConnection(string $type): ?Connection;

    /**
     * Pulls the type's formats and stores each whose source setting is Automatic. A no-op means
     * every source is Manual or no usable connection of the type exists.
     *
     * @param string $type A type of {@see types()}.
     * @return Result<array{layout: string, connectionName: string, warning: string, formats: array<string, string>}|null>
     */
    public function pullIfAutomatic(string $type): Result;
}

<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;
use App\Library\Release\ReleaseFacts;
use App\MediaManager\Models\MediaManagerReleaseChange;
use App\MediaManager\Models\MediaManagerReleaseSelection;
use App\MediaManager\Models\MediaManagerReleaseTarget;

/**
 * Reads and writes the release facts a media manager holds for a file.
 *
 * {@see MediaManagerReleaseEditors} holds one service per type whose files can be edited, and
 * {@see MediaManagerReleases} routes each file and target to it.
 */
interface MediaManagerReleaseEditor extends ConnectionPort
{
    /**
     * Verifies each file against its media manager record.
     *
     * A file the editor cannot verify is unavailable with the reason. `connectedIds` lists the
     * files a connection was asked about.
     *
     * @param array<int, string> $paths media file id => path
     */
    public function inspect(array $paths): MediaManagerReleaseSelection;

    /**
     * Builds the write that carries the changed fields of the edited facts to the target.
     *
     * @param list<string> $changed
     * @return Result<MediaManagerReleaseChange>
     */
    public function prepare(MediaManagerReleaseTarget $target, ReleaseFacts $facts, array $changed): Result;

    /**
     * Sends each change to its target's media manager and refreshes the stored snapshot.
     *
     * @param array<int, MediaManagerReleaseChange> $changes media file id => change
     * @return array{updated: list<int>, failed: array<int, string>}
     */
    public function update(MediaManagerReleaseSelection $selection, array $changes): array;
}

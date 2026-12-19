<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

/**
 * The subtitle tracks runs wrote into copies of videos that wait in Staged Files, which Edit
 * Subtitles lists with each video so a person corrects one in its Edit step before accepting it.
 *
 * The inventory asks through this port because Staged Files belongs to the task engine above it,
 * which implements it, as CODING_STANDARDS "Layers" says.
 */
interface WaitingVideoTracks
{
    /**
     * The tracks of the waiting copies of these videos, by video id.
     *
     * @param list<int> $videoIds
     * @return array<int, list<WaitingVideoTrack>>
     */
    public function forVideos(array $videoIds): array;

    /**
     * The tracks of the copy that waits at this path, or none when no copy waits there.
     *
     * @return list<WaitingVideoTrack>
     */
    public function at(string $path): array;
}

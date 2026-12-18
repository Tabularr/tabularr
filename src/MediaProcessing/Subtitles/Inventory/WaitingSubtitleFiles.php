<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

/**
 * The subtitle files that wait in Staged Files beside their videos, which Edit Subtitles lists with
 * each video so a person corrects one in its Edit step before accepting it.
 *
 * The inventory asks through this port because Staged Files belongs to the task engine above it,
 * which implements it, as CODING_STANDARDS "Layers" says.
 */
interface WaitingSubtitleFiles
{
    /**
     * The waiting subtitle files of these videos, by video id.
     *
     * @param list<int> $videoIds
     * @return array<int, list<WaitingSubtitleFile>>
     */
    public function forVideos(array $videoIds): array;

    /** The waiting subtitle file whose bytes are at this path, or null when none waits there. */
    public function at(string $path): ?WaitingSubtitleFile;
}

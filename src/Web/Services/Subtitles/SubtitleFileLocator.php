<?php

declare(strict_types=1);

namespace App\Web\Services\Subtitles;

use App\MediaProcessing\Subtitles\Inventory\WaitingSubtitleFiles;
use App\Tasks\Staging\StagedOutputLocator;
use App\Web\Http\Response;
use App\Web\Services\Files\PlayableFileLocator;

/**
 * Where a subtitle's file is read: a video and a file beside it inside a library, held to the
 * rule every file serve follows, and an SRT file that waits in Staged Files where its row says it
 * waits.
 *
 * A waiting file is in the `.tmp` folder beside its video while Working File Location is Beside
 * the File, which is inside the library, and in the Custom Folder's `.tmp` folder otherwise, which
 * is often outside every library. The library rule refuses such a file, so a file it refuses for
 * being outside every library is read only when a waiting row in the database names that exact
 * path, and then from the real path {@see StagedOutputLocator::waitingPath()} finds, which refuses
 * a link at the file or at its folder. A path a request sends is never enough on its own.
 */
final readonly class SubtitleFileLocator
{
    public function __construct(
        private PlayableFileLocator $files,
        private WaitingSubtitleFiles $waitingFiles,
        private StagedOutputLocator $stagedOutputs,
    ) {}

    /**
     * The real path of a video, by its media file id, as {@see PlayableFileLocator::locate()}
     * finds it.
     *
     * @return Response|non-empty-string
     */
    public function locate(int $mediaFileId, string $context): Response|string
    {
        return $this->files->locate($mediaFileId, $context);
    }

    /**
     * The real path of an external subtitle file, or the refusal of the library rule when the
     * file is outside every library and no waiting row names it.
     *
     * @return Response|non-empty-string
     */
    public function locatePath(string $path, string $context): Response|string
    {
        $located = $this->files->locatePath($path, $context);
        if (!$located instanceof Response || $located->getStatusCode() !== 403) {
            return $located;
        }
        $waiting = $this->waitingFiles->at($path);
        $realPath = $waiting === null ? null : $this->stagedOutputs->waitingPath($waiting->stagedId, $waiting->path);

        return is_string($realPath) && $realPath !== '' ? $realPath : $located;
    }
}

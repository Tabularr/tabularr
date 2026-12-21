<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Core\Files\MoveNotice;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\MediaServer\Notify\MediaServerNotifier;
use App\Tasks\Execution\Models\TaskDefinition;

/**
 * What the run open in this process holds: each title folder it takes files from or puts files into,
 * written to {@see JobHeldFolderRepository} just before the disk changes, so a library scan leaves the
 * folder until the run is done with it.
 *
 * Only a run whose task renames, moves, or deletes the files it is given holds folders, as
 * {@see TaskDefinition::movesFiles()} says. A task that puts a new version of a file in its place, as
 * a conversion does, leaves the file at its path or beside it in one step, and its run over a library
 * takes days, so it holds none. A folder is written once for each run, because the run of a whole
 * library moves many files of each title.
 *
 * Sonarr and Radarr rename files themselves when a task asks them to, so such a task names the
 * folders through {@see holdTitle()}. A write that fails is logged and the move goes on, because a
 * scan that meets the folder then costs less than a move that stops.
 *
 * Each move of a run whose task moves or renames files is also told to
 * {@see MediaServerNotifier::movingFiles()} before the disk changes, so a run that is stopped before
 * it asks connections to rescan still has the media servers asked about what it moved. It is the
 * notifier rather than the broadcaster, because the broadcaster reaches Sonarr and Radarr, whose
 * services move files through {@see \App\Core\Files\FileTransfer}, which tells this hold.
 */
class RunFolderHold implements MoveNotice
{
    private int $jobId = 0;

    /** @var array<string, string> The folders written down, by their key. */
    private array $held = [];

    /** @var array<string, true> The keys of the folders whose files went to another title, or came from one. */
    private array $crossed = [];

    /** Whether the open run's task moves or renames files, whose moves the broadcaster writes down. */
    private bool $tellsMoves = false;

    public function __construct(
        private readonly JobHeldFolderRepository $folders,
        private readonly TitlePathResolver $titlePaths,
        private readonly ResultHandler $resultHandler,
        /** Optional for the tests that hold folders alone, and the container names it. */
        private readonly ?MediaServerNotifier $notifier = null,
    ) {}

    /** Opens the run `$jobId`, which holds folders from here on when its task moves files. */
    public function begin(int $jobId, TaskDefinition $definition): void
    {
        $this->end();
        $this->jobId = $definition->movesFiles() ? $jobId : 0;
        $this->tellsMoves = $definition->movesOrRenamesFiles();
    }

    /** Closes the open run in this process. Its rows stay until the scans they are owed are queued. */
    public function end(): void
    {
        $this->jobId = 0;
        $this->held = [];
        $this->crossed = [];
        $this->tellsMoves = false;
    }

    #[\Override]
    public function beforeFileMove(?string $source, string $destination, bool $byMediaManager = false): void
    {
        if ($this->jobId < 1) {
            return;
        }
        if ($this->tellsMoves && $source !== null) {
            $this->notifier?->movingFiles($source, $destination, false, $byMediaManager);
        }
        $from = $source === null ? '' : $this->titlePaths->getTitlePath($source);
        $to = $this->titlePaths->getTitlePath($destination);
        $this->hold($from);
        $this->hold($to);
        if ($from !== $to && $from !== '' && $to !== '') {
            $this->crossed[PathHolds::waitKey($from)] = true;
            $this->crossed[PathHolds::waitKey($to)] = true;
        }
    }

    #[\Override]
    public function beforeFolderMove(string $source, string $destination, bool $byMediaManager = false): void
    {
        if ($this->jobId < 1) {
            return;
        }
        if ($this->tellsMoves) {
            $this->notifier?->movingFiles($source, $destination, true, $byMediaManager);
        }
        foreach ([$source, $destination] as $folder) {
            $this->holdFolder($folder);
        }
    }

    /**
     * Writes the title folders of a batch's moves down for the media servers before the first file moves. The
     * folders are held as each file moves, as {@see beforeFileMove()} holds them, so a file the batch does
     * not reach holds nothing.
     */
    #[\Override]
    public function beforeFileMovesAhead(array $moves): void
    {
        if ($this->jobId > 0 && $this->tellsMoves) {
            $this->notifier?->movingFilesAhead($moves);
        }
    }

    /** Holds the title folder at or above `$folder`, or the folder itself where it holds titles. */
    public function holdTitle(string $folder): void
    {
        if ($this->jobId > 0) {
            $this->holdFolder($folder);
        }
    }

    /**
     * The folder of a title the run has finished, where a library scan may read it now, or null. It may
     * once every file the run takes from the title is done and none went to another title or came from
     * one. A title whose folder moves gets its new folder in the database at the end of the run, and
     * Sonarr and Radarr are told then, so a scan that read it earlier would make a second title of it.
     */
    public function finishedTitle(string $titlePath): ?string
    {
        $key = PathHolds::waitKey($titlePath);
        if ($this->jobId < 1 || !isset($this->held[$key]) || isset($this->crossed[$key])) {
            return null;
        }
        $folder = $this->held[$key];
        unset($this->held[$key]);

        return $folder;
    }

    /** The open run, or 0. */
    public function jobId(): int
    {
        return $this->jobId;
    }

    private function holdFolder(string $folder): void
    {
        $folder = PathNormalizer::normalize($folder);
        $title = $this->titlePaths->getTitlePath($folder . '/.');
        // A folder outside every library holds no file a scan reads.
        if ($title === '') {
            return;
        }
        $held = $this->titlePaths->isTitleOrBelowPath($folder) ? $title : $folder;
        $this->hold($held);
        $this->crossed[PathHolds::waitKey($held)] = true;
    }

    private function hold(string $folder): void
    {
        $key = PathHolds::waitKey($folder);
        if ($key === '' || isset($this->held[$key])) {
            return;
        }
        if ($this->folders->hold($this->jobId, $folder)->log($this->resultHandler, __METHOD__)->isSuccess()) {
            $this->held[$key] = $folder;
        }
    }
}

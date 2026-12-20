<?php

declare(strict_types=1);

namespace App\Tasks\Facts;

use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Models\Result;
use App\Core\ScriptTaskApi;
use App\MediaManager\MediaManagerFileReaders;
use App\MediaManager\MediaManagerNoItemReason;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\MediaManagerPathRouter;

/**
 * What the media manager that covers a title, Sonarr or Radarr, records about its files.
 *
 * Each read asks the media manager live. The answers are strings, lists and arrays, so no
 * connection, port or model reaches a script task.
 *
 * Inside a task's run, a media manager that did not answer, or that the connection monitor holds
 * unavailable, is asked nothing more, and the run's ConnectionsNotRead names it once in the run's
 * message, so a task that reads through this class marks itself `#[ReadsConnections]` with this
 * class in `through` and needs nothing of its own.
 */
#[ScriptTaskApi("What Sonarr or Radarr records about a title's files.")]
final readonly class MediaManagerFiles
{
    public function __construct(
        private MediaManagerPathRouter   $router,
        private MediaManagerFileReaders  $readers,
        private MediaManagerPathContexts $pathContexts,
        /** The run's watch of its connections. Optional for the tests that build this class without one, and the container names it. */
        private ?ConnectionRunWatch      $runWatch = null,
    ) {}

    /** The name of the media manager connection that covers the path, or null when none does. */
    public function managerName(string $path): ?string
    {
        return $this->pathContexts->contextFor($path)?->displayName();
    }

    /**
     * Whether the media manager that covers the path is a connection the run could not read, which
     * the run's message names. A file that failed for that reason alone says so in its report with
     * {@see \App\Tasks\Batch\Results\FileReport::causedByConnection()}.
     */
    public function runCouldNotRead(string $path): bool
    {
        $manager = $this->pathContexts->contextFor($path);

        return $manager !== null && $this->runWatch?->couldNotRead($manager->connectionKey) === true;
    }

    /**
     * The paths of the files the media manager tracks for the title, relative to the title
     * folder when it reports them so. A title it does not hold is a no-op, which carries
     * `MediaManagerNoItemReason` for a copy it holds at another folder, and a folder with no
     * id or a server that did not answer is a failure. A path no media manager covers answers
     * an empty list.
     *
     * @return Result<list<string>>
     */
    public function knownFilePaths(string $titlePath): Result
    {
        return $this->router->serviceFor($this->readers, $titlePath, 'getKnownFilePathsByTitlePath')
            ?->knownFilePaths($titlePath) ?? Result::successWithArray([]);
    }

    /**
     * Whether an answer of {@see knownFilePaths()} is the media manager's refusal of a copy in
     * a second root folder, whose item it holds at another folder. The message names that folder.
     *
     * @param Result<list<string>> $known
     */
    public function heldElsewhere(Result $known): bool
    {
        return $known->isNoOp() && $known->getFailureReason() === MediaManagerNoItemReason::HeldAtAnotherFolder;
    }

    /**
     * Each tracked file's custom format score with its breakdown, by the file's path, or null
     * when no media manager covers the title or it could not be asked.
     *
     * @return array<string, array{totalScore: int, breakdown: array<int, array{id: int, name: string, score: int}>}>|null
     */
    public function fileFormatScores(string $titlePath): ?array
    {
        return $this->router->serviceFor($this->readers, $titlePath, 'getEpisodeFilesCustomFormatScores')
            ?->fileFormatScores($titlePath);
    }

    /**
     * Whether the title's quality profile lets the media manager upgrade a file, and the custom
     * format score at which upgrades stop, or null when the profile could not be read.
     *
     * @return array{upgrade_allowed: bool, cutoff_format_score: int}|null
     */
    public function qualityCutoff(string $titlePath): ?array
    {
        $cutoff = $this->router->serviceFor($this->readers, $titlePath, 'getQualityProfile')?->qualityCutoff($titlePath);
        if ($cutoff === null) {
            return null;
        }

        return ['upgrade_allowed' => $cutoff->upgradeAllowed, 'cutoff_format_score' => $cutoff->cutoffFormatScore];
    }
}

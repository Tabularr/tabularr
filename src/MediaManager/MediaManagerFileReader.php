<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;
use App\MediaManager\Models\MediaManagerQualityCutoff;

/**
 * Reads what a media manager knows about a title's files: which it tracks, and how their
 * custom formats score.
 *
 * {@see MediaManagerFileReaders} holds one service per type. Each read asks the media manager
 * live.
 */
interface MediaManagerFileReader extends ConnectionPort
{
    /**
     * The paths of the files the media manager tracks for the title. A path is relative to the
     * title folder when the media manager reports it so, and absolute otherwise. A title the
     * media manager does not hold is a no-op, and a folder with no id or a server that did
     * not answer is a failure, so neither reads as a title with no files. The no-op of a copy
     * the media manager holds at another folder carries {@see MediaManagerNoItemReason}.
     *
     * @return Result<list<string>>
     */
    public function knownFilePaths(string $titlePath): Result;

    /**
     * Each tracked file's custom format score with its breakdown, by the file's path, or null
     * when the media manager could not be asked.
     *
     * @return array<string, array{totalScore: int, breakdown: array<int, array{id: int, name: string, score: int}>}>|null
     */
    public function fileFormatScores(string $titlePath): ?array;

    /**
     * The release group the media manager records for each file of the title the path belongs
     * to, read in one request, keyed by the file's path relative to the title folder when the
     * media manager reports one and by its full path otherwise. A file it records no group for
     * has an empty string, and null means the media manager could not be asked or does not hold
     * the title. The path is the title folder or a file inside it.
     *
     * @return array<string, string>|null
     */
    public function fileReleaseGroups(string $path): ?array;

    /** What the title's quality profile says about upgrades, or null when it could not be read. */
    public function qualityCutoff(string $titlePath): ?MediaManagerQualityCutoff;
}

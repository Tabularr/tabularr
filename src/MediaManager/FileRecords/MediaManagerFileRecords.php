<?php

declare(strict_types=1);

namespace App\MediaManager\FileRecords;

use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;

/**
 * Reads what a media manager records for the files of a title, and gives files it knows under new names
 * their records again: the episode, the movie, or the tracks, and the quality, revision, languages,
 * release group, and edition.
 *
 * {@see MediaManagerFileRecordPorts} holds one service per type, and {@see KeptFileRecords} decides when.
 */
interface MediaManagerFileRecords extends ConnectionPort
{
    /**
     * The records of the title at `$titlePath`. A no-op means that the media manager holds no such
     * title, and a failure that it did not answer.
     *
     * @return Result<TitleFileRecords>
     */
    public function read(string $titlePath): Result;

    /**
     * Gives each file of one title folder its record at its new path. What the new file name states of a
     * release group, language, quality, revision, or edition counts as the media manager reads it, and
     * the rest stays the file's own. A record that a person or the media manager changed since the rename
     * is left as it is.
     *
     * It asks for no library scan. A failure says why in its message, as it reads after "because", such as
     * "Lab Sonarr did not answer", and means that the caller calls it again later with the same files.
     *
     * It answers with what the record of each file was before its rename and what it is now, by the file's new
     * path, for the files that have the record the rename gave them, so Undo Rename can give the earlier one back.
     *
     * @param non-empty-list<OwedFileRecord> $files
     * @return Result<array<string, RecordBeforeRename>>
     */
    public function putBack(string $titlePath, array $files): Result;
}

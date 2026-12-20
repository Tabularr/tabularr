<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Library\ValueObjects\LeftFolder;

/**
 * The outcome of FileChangeClassifier::classify().
 *
 * It carries the classification type and the data the caller needs to finish processing: the
 * ScannedFile, the matched live row for a rename, move, relink or update, the restored id for a
 * restore, and the reason for a file it could not stat.
 */
final readonly class FileClassification
{
    /**
     * @param array{media_file_id: int, file_path: string, title_path?: string, media_item_id?: int, edge_hash?: string, replaced?: bool}|null $matchedLive
     * @param array{media_file_id: int, file_path: string, title_path?: string, media_item_id?: int, edge_hash?: string, replaced?: bool}|null $cameFrom
     */
    private function __construct(
        public FileClass    $class,
        public ?ScannedFile $scannedFile = null,
        public ?array       $matchedLive = null,
        public ?int         $restoredId = null,
        /** The row the file had at another path, where a changed file at this one is that file. */
        public ?array       $cameFrom = null,
        public ?LeftFolder  $leftFolder = null,
        public string       $reason = '',
    ) {}

    /** A file the walk found and could not stat, with why, for the line the caller logs. */
    public static function unreadable(string $reason = ''): self
    {
        return new self(FileClass::Unreadable, reason: $reason);
    }

    /**
     * A file whose row the database did not answer about, with the database's words. The scan
     * leaves its row as it is and marks nothing missing, so the next scan asks again.
     */
    public static function unanswered(string $reason): self
    {
        return new self(FileClass::Unanswered, reason: $reason);
    }

    /** A file of a trade of names that is not finished, whose row the run or the finisher moves. */
    public static function inTrade(): self
    {
        return new self(FileClass::InTrade);
    }

    /** A file in a folder a running run takes files from or puts files into, which the scan leaves as it is. */
    public static function held(LeftFolder $folder): self
    {
        return new self(FileClass::Held, leftFolder: $folder);
    }

    public static function fastPath(): self
    {
        return new self(FileClass::FastPath);
    }

    public static function restored(ScannedFile $scannedFile, int $restoredId): self
    {
        return new self(FileClass::Restored, $scannedFile, null, $restoredId);
    }

    /**
     * @param array{media_file_id: int, file_path: string, title_path?: string, media_item_id?: int, edge_hash?: string, replaced?: bool} $matchedLive
     */
    public static function renamed(ScannedFile $scannedFile, array $matchedLive): self
    {
        return new self(FileClass::Renamed, $scannedFile, $matchedLive);
    }

    /**
     * @param array{media_file_id: int, file_path: string, title_path?: string, media_item_id?: int, edge_hash?: string, replaced?: bool} $matchedLive
     */
    public static function moved(ScannedFile $scannedFile, array $matchedLive): self
    {
        return new self(FileClass::Moved, $scannedFile, $matchedLive);
    }

    /**
     * The same file path and the same file on disk, where only the resolved title_path
     * changed, as a title_depth fix does. It relinks media_item_id and soft-deletes nothing.
     *
     * @param array{media_file_id: int, file_path: string, title_path?: string, media_item_id?: int, edge_hash?: string, replaced?: bool} $matchedLive
     */
    public static function relinked(ScannedFile $scannedFile, array $matchedLive): self
    {
        return new self(FileClass::Relinked, $scannedFile, $matchedLive);
    }

    /**
     * The same path as a live row, where the file's size or modification time changed. The row
     * is soft-deleted as changed and the file gets a new row, which is the next version. Where the
     * bytes are those of a file that was at another path, as after two files swapped their names, the
     * file is that one, whose row is `$cameFrom`, and it goes on with its own versions.
     *
     * @param array{media_file_id: int, file_path: string, title_path?: string, media_item_id?: int, edge_hash?: string, replaced?: bool} $matchedLive
     * @param array{media_file_id: int, file_path: string, title_path?: string, media_item_id?: int, edge_hash?: string, replaced?: bool}|null $cameFrom
     */
    public static function changed(ScannedFile $scannedFile, array $matchedLive, ?array $cameFrom = null): self
    {
        return new self(FileClass::Changed, $scannedFile, $matchedLive, cameFrom: $cameFrom);
    }

    public static function newFile(ScannedFile $scannedFile): self
    {
        return new self(FileClass::New, $scannedFile);
    }
}

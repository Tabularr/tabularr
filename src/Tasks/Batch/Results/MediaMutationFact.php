<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

use App\Core\Utils\PathNormalizer;

/**
 * A typed, post-persistence record of one durable media mutation
 * {@see \App\Tasks\Batch\Processors\OutputFileReconciler} applied to an item.
 *
 * It is the single authority the row-mutation layer maps to a browser
 * {@see \App\Realtime\RowMutation\RowAction}, so a media mutation is never rediscovered
 * afterwards by scanning `task_file_history` status strings. The reconciler knows which
 * transition it applied and records it here, so a fact always corresponds to a verified
 * database and media change.
 *
 * A fact is produced only for a persisted change, never for an evaluated no-effect,
 * matched, would-change, skipped or failed item. Each fact carries its
 * {@see MediaMutationKind}, saying what changed, plus the media_file ids the change
 * touched:
 *
 *  - `sourceMediaFileId` is the pre-existing row soft-deleted by this mutation, or null
 *    for a pure add with no predecessor. An independent add cut from another file of the
 *    item names that file, which the same mutation retired, as a split's part subtitle names
 *    the multi-episode subtitle it was cut from.
 *  - `newMediaFileIds` are the rows the mutation produced, or `[]` for a pure removal such
 *    as a trash or a consumed file.
 *  - `madeFromMediaFileId` is set on an add, and names the file of the run that made it.
 *  - `subtitleIds` and `subtitlePartIds` are set on a split only: the subtitle files of the source
 *    that went to the trash with it, and the subtitle files the split cut for the parts, which
 *    the split's event keeps so a Restore of the source can undo both.
 *  - `leftFolder` is the folder the file was in, set when the file left it, and `newFolder` the
 *    folder it is in now, set when that is another folder of a library. An open Media Table
 *    reads them to find the folder rows whose files the change took or brought.
 */
final readonly class MediaMutationFact
{
    /**
     * @param int[] $newMediaFileIds
     * @param list<int> $subtitleIds
     * @param list<int> $subtitlePartIds
     */
    private function __construct(
        public MediaMutationKind $kind,
        public ?int              $sourceMediaFileId,
        public array             $newMediaFileIds,
        public array             $subtitleIds = [],
        public array             $subtitlePartIds = [],
        public ?int              $madeFromMediaFileId = null,
        public ?string           $leftFolder = null,
        public ?string           $newFolder = null,
    ) {}

    /**
     * The same fact naming the file of the run that made its new rows, which is how the task
     * monitor's row for that file finds an added output, such as an extracted track, to preview.
     */
    public function madeFrom(?int $mediaFileId): self
    {
        return new self($this->kind, $this->sourceMediaFileId, $this->newMediaFileIds, $this->subtitleIds, $this->subtitlePartIds, $mediaFileId !== null && $mediaFileId > 0 ? $mediaFileId : null, $this->leftFolder, $this->newFolder);
    }

    /** Content rewritten in place. The row keeps its path and takes a fresh media_file id. */
    public static function contentReplaced(int $sourceMediaFileId, int $newMediaFileId): self
    {
        return new self(MediaMutationKind::ContentReplaced, $sourceMediaFileId, [$newMediaFileId]);
    }

    /** The file renamed within its folder, with or without its content rewritten. */
    public static function renamed(int $sourceMediaFileId, int $newMediaFileId): self
    {
        return new self(MediaMutationKind::Renamed, $sourceMediaFileId, [$newMediaFileId]);
    }

    /** File moved to a different directory within the library. */
    public static function moved(int $sourceMediaFileId, int $newMediaFileId, ?string $leftFolder = null, ?string $newFolder = null): self
    {
        return new self(MediaMutationKind::Moved, $sourceMediaFileId, [$newMediaFileId], leftFolder: $leftFolder, newFolder: $newFolder);
    }

    /**
     * A file moved to a folder no library holds, so its row went and no row took its place.
     */
    public static function movedOutOfEveryLibrary(int $sourceMediaFileId, string $fromPath): self
    {
        return new self(MediaMutationKind::Moved, $sourceMediaFileId, [], leftFolder: self::folderOf($fromPath));
    }

    /** A file given a new path: renamed when it stays in its folder, and moved otherwise. */
    public static function relocated(int $sourceMediaFileId, int $newMediaFileId, string $fromPath, string $toPath): self
    {
        return PathNormalizer::sameFolder($fromPath, $toPath)
            ? self::renamed($sourceMediaFileId, $newMediaFileId)
            : self::moved($sourceMediaFileId, $newMediaFileId, self::folderOf($fromPath), self::folderOf($toPath));
    }

    /** The folder of a file as the library holds it in `media_files.directory`. */
    private static function folderOf(string $path): string
    {
        return dirname(PathNormalizer::normalize($path));
    }

    /** Source file removed to trash, soft-deleted with no successor. */
    public static function trashed(int $sourceMediaFileId, ?string $fromPath = null): self
    {
        return new self(MediaMutationKind::Trashed, $sourceMediaFileId, [], leftFolder: $fromPath === null ? null : self::folderOf($fromPath));
    }

    /** An auxiliary file the item absorbed was removed, such as an embedded subtitle. */
    public static function auxConsumed(int $sourceMediaFileId, ?string $fromPath = null): self
    {
        return new self(MediaMutationKind::AuxConsumed, $sourceMediaFileId, [], leftFolder: $fromPath === null ? null : self::folderOf($fromPath));
    }

    /** A sidecar output added under the source's media identity, such as an extracted subtitle. */
    public static function sidecarAdded(int $newMediaFileId): self
    {
        return new self(MediaMutationKind::SidecarAdded, null, [$newMediaFileId]);
    }

    /**
     * An independent media output added with its own durable identity. `$cutFromMediaFileId` is
     * the file it was cut from, such as the multi-episode subtitle a part's subtitle was cut from,
     * and null for a file made from nothing the library held.
     */
    public static function independentAdded(int $newMediaFileId, ?int $cutFromMediaFileId = null): self
    {
        return new self(MediaMutationKind::IndependentAdded, $cutFromMediaFileId, [$newMediaFileId]);
    }

    /**
     * One source consumed into multiple independent outputs, such as a multi-episode file
     * split into per-episode files. The source row is removed and the new rows inserted in
     * one atomic add-remove-many. `$subtitleIds` are the source's subtitle files that went to the
     * trash with it, and `$subtitlePartIds` the subtitle files cut for the parts.
     *
     * @param int[] $newMediaFileIds
     * @param int[] $subtitleIds
     * @param int[] $subtitlePartIds
     */
    public static function splitIntoIndependent(int $sourceMediaFileId, array $newMediaFileIds, array $subtitleIds = [], array $subtitlePartIds = []): self
    {
        return new self(
            MediaMutationKind::SplitIntoIndependent,
            $sourceMediaFileId,
            array_values($newMediaFileIds),
            array_values($subtitleIds),
            array_values($subtitlePartIds),
        );
    }
}

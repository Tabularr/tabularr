<?php

declare(strict_types=1);

namespace App\MediaManager;

/**
 * Tells the media managers that own a changed path about a file operation that finished on
 * disk and in the database.
 *
 * An implementation acts only on the paths its own connections cover, and a service it cannot
 * reach never fails the file operation.
 */
interface MediaManagerChangeSink
{
    /**
     * Opens a run, whose changes the media managers hear of as each batch ends, except a rescan of
     * a whole root folder, which waits for {@see endRun()} and is sent once however many changes
     * asked for it.
     */
    public function beginRun(): void;

    /** Closes the run and sends what it held for its end. */
    public function endRun(): void;

    /**
     * Waits until the services that track these title folders can take a move without a
     * refresh pass undoing it, and returns what {@see afterMoveOrRename()} needs to repair
     * one that began during the move. Without `$updateMediaManager` it waits for nothing.
     *
     * @param list<string> $titlePaths
     */
    public function beforeTitleFolderMove(array $titlePaths, bool $updateMediaManager): TitleMoveWatch;

    /**
     * @param list<array{kind: string, oldPath: string, newPath: string}>|PathChanges $pathChanges the changes, whose
     *     files may come a page at a time, as the end of a large move gives them; each title is asked once for all pages
     * @param bool $updateMediaManager Whether the services are told. The local title-folder identity is updated either way.
     * @param TitleMoveWatch|null $watch What {@see beforeTitleFolderMove()} returned, or null when the move took none.
     */
    public function afterMoveOrRename(array|PathChanges $pathChanges, bool $updateMediaManager, ?TitleMoveWatch $watch = null): void;

    /** @param list<string> $destinationPaths */
    public function afterCopy(array $destinationPaths): void;

    /** @param list<string> $paths */
    public function afterInPlaceChange(array $paths): void;

    /** @param list<string> $paths */
    public function afterDelete(array $paths): void;
}

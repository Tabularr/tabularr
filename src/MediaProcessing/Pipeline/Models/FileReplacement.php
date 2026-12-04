<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Models;

use App\Library\Rename\SidecarMove;

/**
 * Immutable record of a single in-place file mutation: the on-disk path the file had
 * before the install and the path it has afterwards. The sole sanctioned install choke
 * point, {@see \App\MediaProcessing\Pipeline\Services\FileInstaller}, produces it and records
 * it on the {@see TaskRunFile}, so the batch orchestrator,
 * {@see \App\Tasks\Batch\Processors\OutputFileReconciler}, derives the database identity
 * transition from a fact rather than from a task-declared path that may be stale.
 *
 * `installedPath` equals `originalPath` when renaming is disabled, where the content
 * changed and the filename did not, and `renamed` is the flag for that comparison.
 * `trashPath` is where the original was moved for an install-a-new-version swap, or the
 * pre-edit copy kept for an in-place edit, and null for a bare rename-in-place that trashed
 * nothing. `sidecarMoves` are the sidecars the install renamed to follow the new name, and the
 * reconciler moves each tracked one's row. `requestedPath` is the path the install asked for
 * when {@see \App\Core\Files\LongNamePolicy} shortened it, and null otherwise.
 */
final readonly class FileReplacement
{
    /** @param list<SidecarMove> $sidecarMoves */
    public function __construct(
        public string  $originalPath,
        public string  $installedPath,
        public ?string $trashPath,
        public bool    $renamed,
        public array   $sidecarMoves = [],
        public ?string $requestedPath = null,
    ) {}

    /**
     * Build a replacement, deriving `renamed` from whether the install changed the on-disk
     * path. It is the single construction helper the installer uses.
     *
     * @param list<SidecarMove> $sidecarMoves
     */
    public static function make(string $originalPath, string $installedPath, ?string $trashPath, array $sidecarMoves = [], ?string $requestedPath = null): self
    {
        return new self(
            originalPath : $originalPath,
            installedPath: $installedPath,
            trashPath    : $trashPath,
            renamed      : $installedPath !== $originalPath,
            sidecarMoves : $sidecarMoves,
            requestedPath: $requestedPath === $installedPath ? null : $requestedPath,
        );
    }

    /**
     * Collapse two successive replacements on the same file into one record holding the
     * first origin and the latest installed path. Two of them arise from multi-pass
     * processing within one processItem(), such as a remux followed by a subtitle embed.
     *
     * The first trash path wins, because it is the one that pairs with the `originalPath`
     * this record keeps: pass 1 trashed the pristine input and pass 2 trashed pass 1's
     * intermediate output. Preferring the later path gives a record whose `originalPath`
     * and `trashPath` describe different files, so an undo of the collapsed change restores
     * the intermediate rather than the input.
     */
    public function chainedWith(self $next): self
    {
        return new self(
            originalPath : $this->originalPath,
            installedPath: $next->installedPath,
            trashPath    : $this->trashPath ?? $next->trashPath,
            renamed      : $next->installedPath !== $this->originalPath,
            sidecarMoves : self::chainedMoves($this->sidecarMoves, $next->sidecarMoves),
            requestedPath: $next->requestedPath ?? $this->requestedPath,
        );
    }

    /**
     * The sidecar moves of two passes, where a sidecar the second pass moved again is one move
     * from its first path to its last.
     *
     * @param list<SidecarMove> $first
     * @param list<SidecarMove> $next
     * @return list<SidecarMove>
     */
    private static function chainedMoves(array $first, array $next): array
    {
        $moves = $first;
        foreach ($next as $move) {
            foreach ($moves as $index => $earlier) {
                if ($earlier->newPath === $move->oldPath) {
                    $moves[$index] = new SidecarMove($earlier->oldPath, $move->newPath);
                    continue 2;
                }
            }
            $moves[] = $move;
        }

        return $moves;
    }
}

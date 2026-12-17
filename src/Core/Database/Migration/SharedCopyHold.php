<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

/**
 * Says whether this process's code is held on the shared database copy it opens, as
 * {@see SharedCopyGuard} decides it, so the sync of a data root's config.json writes nothing into
 * that copy from a held start, and whether a person's save of the connections or the libraries is
 * refused there.
 *
 * A held start that the guard lets open the copy, at its own schema, still reads its own data
 * root's config.json, and another data root that names the copy's folder in `db_dir` lists its own
 * libraries and connections there. Synced into the copy, they would replace the main checkout's,
 * so the copy's libraries and connections come from the main checkout's data root alone. The
 * answer is read again at each question, because `tools/preview-server.php` can write a marker
 * while a process runs, and costs at most two reads of a small file and one `file_exists()`.
 */
final readonly class SharedCopyHold
{
    public function __construct(
        private string $dataRoot,
        private string $codeRoot,
        private string $databasePath,
    ) {}

    /** Whether this code is held on the copy at the database path, so nothing from its data root's config.json goes into it. */
    public function holdsThisCode(): bool
    {
        return SharedCopyGuard::holds($this->dataRoot, $this->codeRoot, $this->databasePath);
    }

    /**
     * Whether a save of the connections or the libraries is refused, because this code is held on
     * the copy and its data root holds no marker of its own. Such a root names another root's copy,
     * so a save would write this root's connections and libraries into it. The main checkout's
     * data root holds the marker as the copy's folder does, so a worktree's preview there saves
     * into a config.json and a copy that belong together, and an install, with no marker anywhere,
     * is never held.
     */
    public function refusesSaves(): bool
    {
        return $this->holdsThisCode() && SharedCopyGuard::markerIn($this->dataRoot) === null;
    }

    /** The database this process opens, which the copy is when the hold applies. */
    public function databasePath(): string
    {
        return $this->databasePath;
    }
}

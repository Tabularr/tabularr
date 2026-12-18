<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

/**
 * Whether this process's data root opens another data root's shared database copy, as
 * {@see SharedCopyGuard::namesAnotherRootsCopy()} decides it: the copy's folder holds the
 * shared-copy marker and this data root holds none, because its config.json names that folder in
 * `db_dir`.
 *
 * Such a start reads and saves the copy's own libraries and connections, but it imports nothing of
 * its own data root into the copy, neither its config.json nor its copy of the libraries and the
 * connections, and it starts no background runner, so only the copy's own data root runs one on
 * the copy. The answer is read again at each question, because `tools/preview-server.php` can
 * write a marker while a process runs, and it costs two `is_file()` calls.
 */
final readonly class OtherRootsCopy
{
    public function __construct(
        private string $dataRoot,
        private string $databasePath,
    ) {}

    public function applies(): bool
    {
        return SharedCopyGuard::namesAnotherRootsCopy($this->dataRoot, $this->databasePath);
    }
}

<?php

declare(strict_types=1);

namespace App\Web\Setup;

/**
 * A folder as a connection names it, and the path this machine gives it.
 *
 * `$local` is the folder the connection's path mappings translate it to. A missing folder keeps
 * that translation, which is the folder itself when no mapping applies.
 */
final readonly class ResolvedFolder
{
    public function __construct(
        public string      $folder,
        public string      $local,
        public FolderState $state,
    ) {}
}

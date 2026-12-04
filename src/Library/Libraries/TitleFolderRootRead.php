<?php

declare(strict_types=1);

namespace App\Library\Libraries;

/**
 * One connection's last read of its root folders, as {@see TitleFolderEvidenceRepository}
 * stores it. `$rootFolders` are local paths, `$titleDepth` is how many folders below a root the
 * connection keeps a title, and `$itemLabel` is the plural of its items, such as `series`.
 */
final readonly class TitleFolderRootRead
{
    /**
     * @param list<string> $rootFolders
     */
    public function __construct(
        public string $connectionKey,
        public string $connectionName,
        public string $itemLabel,
        public int    $titleDepth,
        public array  $rootFolders,
        public string $readAt,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\Library\Merge;

use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Core\Models\Result;

/**
 * Owes a merge of every title a connection holds before its type changes, so it runs before the
 * purges that delete the rows naming them.
 */
final readonly class TypeChangeOwedMerges implements ConnectionTypeChangePurge
{
    public function __construct(private MediaTitleOwedMergeRepository $owed) {}

    public function purgeConnection(int $connectionId): Result
    {
        return $this->owed->oweConnection($connectionId);
    }
}

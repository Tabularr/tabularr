<?php

declare(strict_types=1);

namespace Tests\Support\MediaServer;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\MediaServer\Repositories\MediaServerLeftFolderRepository;

/** A record of the folders titles left that holds none, for a sync test that is about something else. */
final class NoLeftFolders extends MediaServerLeftFolderRepository
{
    public function __construct() {}

    #[\Override]
    public function unseen(int $connectionId): Result
    {
        return Result::successWithArray([], 'No folder is left.', LogLevel::Debug);
    }
}

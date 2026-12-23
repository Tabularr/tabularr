<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Files\FileTransfer;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Services\MatroskaHeaderKeeper;

/** Builds a real {@see MatroskaHeaderKeeper}, which writes to the files a test gives it. */
final class MatroskaHeaderKeeperFactory
{
    public static function create(?FileTransfer $fileTransfer = null): MatroskaHeaderKeeper
    {
        $logger = FileTransferFactory::silentLogger();

        return new MatroskaHeaderKeeper($fileTransfer ?? FileTransferFactory::sameDevice(), $logger, new ResultHandler($logger));
    }
}

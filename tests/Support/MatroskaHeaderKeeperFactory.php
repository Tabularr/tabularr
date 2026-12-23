<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Files\FileTransfer;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaProcessing\Pipeline\Services\KeptHeaderFiles;
use App\MediaProcessing\Pipeline\Services\MatroskaHeaderKeeper;

/** Builds a real {@see MatroskaHeaderKeeper}, which writes to the files a test gives it. */
final class MatroskaHeaderKeeperFactory
{
    /**
     * @param (\Closure(int): mixed)|null $pause Stands in for the wait before another try, and is given its microseconds.
     * @param string|null $keptIn The folder of the files that outlive the process. None can be made without one.
     */
    public static function create(?FileTransfer $fileTransfer = null, ?MonotonicClock $clock = null, ?\Closure $pause = null, ?string $keptIn = null, ?LoggerInterface $logger = null): MatroskaHeaderKeeper
    {
        $logger ??= FileTransferFactory::silentLogger();

        return new MatroskaHeaderKeeper($fileTransfer ?? FileTransferFactory::sameDevice(), $logger, new ResultHandler($logger), $clock ?? new SystemMonotonicClock(), new KeptHeaderFiles($keptIn ?? __FILE__ . '/none'), $pause);
    }
}

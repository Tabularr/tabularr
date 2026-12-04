<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Models\LogLevel;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileLifecycleRepository;

/**
 * Fills the empty edge hash of a live row whose file is unchanged.
 *
 * The file's size and modification time are read from the disk before and after the hash, and
 * both must equal the row's, so a file replaced while it is read never gives its hash to the
 * row of the old bytes. A failed read is logged at debug, because the same file is tried again
 * at each scan.
 */
class EdgeHashFiller
{
    public function __construct(
        private readonly EdgeHashProcessor            $edgeHashProcessor,
        private readonly MediaFileLifecycleRepository $mediaFileLifecycleRepository,
        private readonly ResultHandler                $resultHandler,
    ) {}

    public function fill(int $mediaFileId, string $filePath, int $fileSize, int $fileMtime): EdgeHashFill
    {
        if (!self::stillMatches($filePath, $fileSize, $fileMtime)) {
            return EdgeHashFill::Changed;
        }

        $hash = $this->edgeHashProcessor->calculate($filePath);
        if ($hash->isFailure()) {
            $hash = $hash->withLogLevel(LogLevel::Debug);
        }
        $this->resultHandler->log($hash, __METHOD__);

        if (!self::stillMatches($filePath, $fileSize, $fileMtime)) {
            return EdgeHashFill::Changed;
        }
        if ($hash->isFailure()) {
            return EdgeHashFill::Unreadable;
        }

        $written = $this->mediaFileLifecycleRepository
            ->fillEmptyEdgeHash($mediaFileId, $fileSize, $fileMtime, $hash->getValue())
            ->log($this->resultHandler, __METHOD__);

        return !$written->isFailure() && $written->getValue() > 0 ? EdgeHashFill::Filled : EdgeHashFill::NotWritten;
    }

    /** @phpstan-impure The file may be replaced between two calls. */
    private static function stillMatches(string $filePath, int $fileSize, int $fileMtime): bool
    {
        $phpPath = WindowsLongPath::forPhp($filePath);
        clearstatcache(true, $phpPath);
        $stat = @stat($phpPath);

        return $stat !== false && $stat['size'] === $fileSize && $stat['mtime'] === $fileMtime;
    }
}

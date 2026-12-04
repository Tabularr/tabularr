<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Models\LogLevel;
use App\Core\Utils\ResultHandler;

/**
 * The edge hash a new `media_files` row carries, or null when the file cannot be read.
 *
 * Every write that inserts a row for a file outside a scan stamps it here, because a row with
 * no edge hash cannot be matched when the file is later moved outside the app. A failed read is
 * logged at notice, as the scan logs it, because a file nobody can read takes MediaInfo's
 * unreadable verdict, and that warning is its one Events row. The next scan tries it again.
 */
class EdgeHashReader
{
    public function __construct(
        private readonly EdgeHashProcessor $edgeHashProcessor,
        private readonly ResultHandler     $resultHandler,
    ) {}

    public function forFile(string $filePath): ?string
    {
        $hashResult = $this->edgeHashProcessor->calculate($filePath);
        if ($hashResult->isFailure()) {
            $hashResult = $hashResult->withLogLevel(LogLevel::Notice);
        }
        $this->resultHandler->log($hashResult, __METHOD__);

        return $hashResult->isFailure() ? null : $hashResult->getValue();
    }
}

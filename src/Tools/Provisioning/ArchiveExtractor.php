<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

use App\Core\Models\Result;

/**
 * Unpacks a downloaded archive into a directory.
 *
 * An interface so that {@see ToolInstaller}'s own behavior can be tested without a 7-Zip
 * subprocess, a shipped binary and a temp tree. A fake extractor keeps the installer's tests
 * about verifying, staging, activating, marking and sweeping, and leaves
 * {@see SevenZipExtractor} to prove the subprocess contract against real archives.
 */
interface ArchiveExtractor
{
    /**
     * Extract every entry of `$archivePath` into `$destinationDir`, which the caller has
     * already created.
     *
     * Implementations preserve the archive's internal directory structure, because the
     * caller strips the wrapper directory afterwards by path and cannot do that once the
     * extractor has flattened it.
     *
     * @return Result<null> Success when the destination holds the archive's contents.
     */
    public function extract(string $archivePath, string $destinationDir): Result;
}

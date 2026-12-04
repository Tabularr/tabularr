<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

use App\Core\Models\Result;

/**
 * Fetches one pinned artifact to a local path.
 *
 * Separate from {@see ToolInstaller} so the installer's tests, which cover staging,
 * activation, idempotence and cleanup, run without a network and without a 34 MB transfer.
 */
interface ToolDownloader
{
    /**
     * Download `$download` to `$destinationPath`.
     *
     * Implementations write to the given path only on success. A partial transfer must not
     * be left behind under that name, because the caller's next step is to hash it and a
     * truncated file that hashes wrong reports a dropped connection confusingly.
     *
     * `$onProgress` receives `(bytesReceived, bytesExpected)` so a long download can report
     * itself while it runs. It may be called very frequently, and throttling is the caller's
     * business.
     *
     * @param null|callable(int, int): void $onProgress
     * @return Result<null>
     */
    public function download(ToolDownload $download, string $destinationPath, ?callable $onProgress = null): Result;
}

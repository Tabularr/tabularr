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
     * Downloads `$download` to `$destinationPath`, going on at the end of the file that is there.
     *
     * A server that does not go on with the file, or that offers another one, gives the whole file
     * from its start. On a failure the file keeps what arrived, for the next call. The caller checks
     * the size and the SHA-256 of the file, because nothing here trusts the bytes of an earlier try.
     *
     * `$onProgress` receives `(bytesReceived, bytesExpected)` so a long download can report
     * itself while it runs. It may be called very frequently, and throttling is the caller's
     * business.
     *
     * @param null|callable(int, int): void $onProgress
     * @return Result<bool|null> True when the file was continued rather than downloaded from its start.
     */
    public function download(ToolDownload $download, string $destinationPath, ?callable $onProgress = null): Result;
}

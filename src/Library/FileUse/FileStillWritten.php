<?php

declare(strict_types=1);

namespace App\Library\FileUse;

use App\Core\Process\WindowsLongPath;
use App\Library\FileUse\Probes\MtimeRecencyProbe;

/**
 * Whether a file a library scan found new or changed is still being written, which a scan asks
 * before it gives the file a row, so a copy in flight keeps the row it had, or gets none yet.
 *
 * It asks the check a task asks, {@see MtimeRecencyProbe}, under the same File Use Checks
 * settings, and takes only its proof of a write: an end that will not decode, a file that grew
 * while its end was read, or a modified time ahead of the server's clock, which a share whose
 * clock runs ahead gives a copy in flight. A file merely modified in the last two minutes is read,
 * because the folder watcher's scan follows the last write of a copy by seconds, and a file whose
 * copy ended then would wait for a scan nothing starts. Who uses the file is no question for a
 * scan, which only reads it.
 */
final class FileStillWritten
{
    public function __construct(private readonly MtimeRecencyProbe $probe) {}

    /**
     * The verdict that the file is still being written, or null when nothing proves it is.
     *
     * @param string $path Absolute path of a file the caller has just found on disk.
     */
    public function check(string $path): ?FileUseVerdict
    {
        $verdict = $this->probe->probe($path);
        if (!$verdict->isInUse()) {
            return null;
        }
        if ($verdict->cause === FileUseCause::IncompleteTail) {
            return $verdict;
        }
        // The probe's stat of the file is in PHP's stat cache, so this reads nothing again.
        $mtime = @filemtime(WindowsLongPath::forPhp($path));

        return $mtime !== false && MtimeRecencyProbe::isAhead($mtime, time()) ? $verdict : null;
    }
}

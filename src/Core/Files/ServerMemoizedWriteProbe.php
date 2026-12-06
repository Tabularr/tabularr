<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Lifecycle\ServerProcessMemo;

/**
 * The write probe that a boot runs on every request, which under `php -S` asks a folder only until
 * it says yes.
 *
 * A FrankenPHP worker probes the app's folders and the session folder once, when it boots, and
 * keeps the answer for its life. `php -S` boots on every request, and each probe writes, syncs,
 * reads back, and deletes a file, which an antivirus that watches the temp folder makes slow. So
 * under `php -S` a yes is kept in {@see ServerProcessMemo} for the later requests of the same
 * server, which then get the same yes without a write. Any other answer is asked again on the next
 * request, as a worker asks it again only when it boots, because a full disk or a share that went
 * away can come back. Outside `php -S` every probe writes, as before.
 */
class ServerMemoizedWriteProbe extends DirectoryWriteProbe
{
    private readonly ServerProcessMemo $memo;

    public function __construct(?ServerProcessMemo $memo = null)
    {
        $this->memo = $memo ?? ServerProcessMemo::forThisProcess();
    }

    public function probe(string $directory, bool $requireOwnership = false): WriteProbeResult
    {
        $key = 'writable:' . ($requireOwnership ? 'owned:' : '') . rtrim($directory, '/\\');
        if ($this->memo->get($key) === '1') {
            return WriteProbeResult::writable(0);
        }
        $result = $this->probeByWriting($directory, $requireOwnership);
        if ($result->isWritable()) {
            $this->memo->put($key, '1');
        }

        return $result;
    }

    /** The probe that writes, which a test replaces to count how often a folder is written to. */
    protected function probeByWriting(string $directory, bool $requireOwnership): WriteProbeResult
    {
        return parent::probe($directory, $requireOwnership);
    }
}

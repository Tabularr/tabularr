<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Config\AppDataRoot;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * The last host a loopback visitor asked for that is not this computer's own, in this server process.
 *
 * {@see NetworkAccessGuard} records it from {@see LoopbackRelay}, and
 * {@see LoopbackRelayHealthCheck} reads it. It is a file under the runtime directory because
 * every FrankenPHP worker thread has its own objects, and the background runner reads it for
 * health notifications. A sighting from an earlier server process does not count, so a
 * restart clears it.
 */
final readonly class LoopbackRelaySighting
{
    /** The file name under the runtime directory. */
    public const string FILE_NAME = AppDataRoot::LOOPBACK_RELAY;

    public function __construct(
        private string $path,
        /**
         * The web server's launch, which threads of one FrankenPHP process share and the
         * background runner it started names too. {@see \App\Core\Process\ServerProcess::launchKey()}
         */
        private string $launch,
    ) {}

    /** Records the host. The file is written only when the process or the host changes. */
    public function record(string $host): void
    {
        if ($host === '' || $this->hostSeenByThisProcess() === $host) {
            return;
        }

        $encoded = Json::encodeValue(['launch' => $this->launch, 'host' => $host]);
        if ($encoded === null) {
            return;
        }

        // A sighting that cannot be written costs the health row, never the request.
        if (@file_put_contents($this->path, $encoded, LOCK_EX) === false) {
            @mkdir(dirname($this->path), 0775, true);
            @file_put_contents($this->path, $encoded, LOCK_EX);
        }
    }

    /** The host this server process last saw asked for through a relay on this computer, or null. */
    public function hostSeenByThisProcess(): ?string
    {
        $raw = @file_get_contents($this->path);
        if ($raw === false) {
            return null;
        }

        $fields = Json::decodeObjectOrEmpty($raw);
        $host = Cast::toString($fields['host'] ?? '');
        if (Cast::toString($fields['launch'] ?? '') !== $this->launch || $host === '') {
            return null;
        }

        return $host;
    }
}

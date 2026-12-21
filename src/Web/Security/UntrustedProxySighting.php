<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Config\AppDataRoot;
use App\Core\Net\IpRange;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * The last local peer that sent a forwarded header without being in `security_trusted_proxies`.
 *
 * {@see NetworkAccessGuard} records it, and {@see UntrustedProxyHealthCheck} reads it. It is
 * a file under the runtime directory because every FrankenPHP worker thread has its own
 * objects, and the background runner reads it for health notifications. The file names the
 * server process that wrote it, and a sighting from an earlier process does not count, so a
 * restart clears it.
 */
final readonly class UntrustedProxySighting
{
    /** The file name under the runtime directory. */
    public const string FILE_NAME = AppDataRoot::UNTRUSTED_PROXY;

    public function __construct(
        private string $path,
        /**
         * The web server's launch, which threads of one FrankenPHP process share and the
         * background runner it started names too. {@see \App\Core\Process\ServerProcess::launchKey()}
         */
        private string $launch,
    ) {}

    /**
     * Records the peer when it is local and relayed a request nobody listed it for.
     *
     * A remote peer is left out, because a scanner sending its own `X-Forwarded-For` is not
     * a proxy in front of the app. The file is written only when the process or the peer
     * changes, so a proxy relaying every request costs one small read per request.
     */
    public function record(ClientAddress $client): void
    {
        if (!$client->forwardedByUntrustedPeer || !IpRange::isLocal($client->peerIp)) {
            return;
        }

        if ($this->peerSeenByThisProcess() === $client->peerIp) {
            return;
        }

        $encoded = Json::encodeValue(['launch' => $this->launch, 'peer' => $client->peerIp]);
        if ($encoded === null) {
            return;
        }

        // A sighting that cannot be written costs the health row, never the request.
        if (@file_put_contents($this->path, $encoded, LOCK_EX) === false) {
            @mkdir(dirname($this->path), 0775, true);
            @file_put_contents($this->path, $encoded, LOCK_EX);
        }
    }

    /** The peer this server process last saw relaying without being trusted, or null. */
    public function peerSeenByThisProcess(): ?string
    {
        $raw = @file_get_contents($this->path);
        if ($raw === false) {
            return null;
        }

        $fields = Json::decodeObjectOrEmpty($raw);
        $peer = Cast::toString($fields['peer'] ?? '');
        if (Cast::toString($fields['launch'] ?? '') !== $this->launch || $peer === '') {
            return null;
        }

        return $peer;
    }
}

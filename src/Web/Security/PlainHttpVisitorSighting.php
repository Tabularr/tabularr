<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Config\AppDataRoot;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * The last visitor from outside the local network this server process served over plain HTTP.
 *
 * {@see NetworkAccessGuard} records it, and {@see PlainHttpVisitorsHealthCheck} reads it. It
 * is a file under the runtime directory because every FrankenPHP worker thread has its own
 * objects, and the background runner reads it for health notifications. The file names the
 * server process that wrote it, and a sighting from an earlier process does not count, so a
 * restart clears it.
 */
final readonly class PlainHttpVisitorSighting
{
    /** The file name under the runtime directory. */
    public const string FILE_NAME = AppDataRoot::PLAIN_HTTP_VISITOR;

    public function __construct(
        private string $path,
        /**
         * The web server's launch, which threads of one FrankenPHP process share and the
         * background runner it started names too. {@see \App\Core\Process\ServerProcess::launchKey()}
         */
        private string $launch,
    ) {}

    /**
     * Records the visitor's address. The file is written only when the process or the address
     * changes, so a visitor's every request costs one small read.
     */
    public function record(string $address): void
    {
        if ($address === '' || $this->addressSeenByThisProcess() === $address) {
            return;
        }

        $encoded = Json::encodeValue(['launch' => $this->launch, 'address' => $address]);
        if ($encoded === null) {
            return;
        }

        // A sighting that cannot be written costs the health row, never the request.
        if (@file_put_contents($this->path, $encoded, LOCK_EX) === false) {
            @mkdir(dirname($this->path), 0775, true);
            @file_put_contents($this->path, $encoded, LOCK_EX);
        }
    }

    /** The address this server process last served over plain HTTP from outside, or null. */
    public function addressSeenByThisProcess(): ?string
    {
        $raw = @file_get_contents($this->path);
        if ($raw === false) {
            return null;
        }

        $fields = Json::decodeObjectOrEmpty($raw);
        $address = Cast::toString($fields['address'] ?? '');
        if (Cast::toString($fields['launch'] ?? '') !== $this->launch || $address === '') {
            return null;
        }

        return $address;
    }
}

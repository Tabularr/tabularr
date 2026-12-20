<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

use App\Core\Models\Result;
use Closure;

/**
 * The requests one connection's client builds for a batch of changes. Each closure sends one
 * request, logs its own result, and gives that result back, or null where it sent nothing.
 *
 * `now` is sent in order, and a key that is a string names the request. Each request of `atRunEnd`
 * is sent once, after the last file of the run, however many batches named its key.
 * `serverAnswered` is false when the server did not answer what the requests are made from.
 *
 * `coveredBy` names, for a request of `now` that is a library scan of one folder, the key of the
 * `atRunEnd` library scan of the whole library that also reaches the folder, so a run that passes
 * {@see \App\Config\SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP} folders sends that one scan
 * at its end in place of the rest. `atRunEnd` holds that scan's closure under the key only when the
 * batch needs it anyway, and {@see MediaServerNotifyClient::atRunEnd()} makes it from the key.
 *
 * `waitsForListing` names the requests of `atRunEnd` that each wait for the server to list a moved
 * title at its new folder before they are sent, as Plex's metadata refresh of a moved title does,
 * so the run's end can say how many titles wait while it waits.
 *
 * `leftOut` is true when {@see LibraryFolderGuard} left a request out of the batch.
 */
final readonly class MediaServerRequests
{
    /**
     * @param array<array-key, Closure(): (Result<mixed>|null)> $now
     * @param array<string, Closure(): (Result<mixed>|null)> $atRunEnd
     * @param array<string, string> $coveredBy
     * @param list<string> $waitsForListing
     */
    public function __construct(
        public array $now,
        public array $atRunEnd = [],
        public bool $serverAnswered = true,
        public array $coveredBy = [],
        public array $waitsForListing = [],
        public bool $leftOut = false,
    ) {}
}

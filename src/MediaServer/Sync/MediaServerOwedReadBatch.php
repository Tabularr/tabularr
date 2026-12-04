<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\MediaServer\MediaServerService;
use App\MediaServer\Repositories\MediaServerOwedReadRepository;

/**
 * The pending media-server reads a scan takes on, and the title paths each connection reads
 * for them. A connection reads only its own rows' titles, so one server's owed reads never
 * widen another's scope. See {@see MediaServerOwedReads}.
 *
 * @phpstan-import-type OwedRead from MediaServerOwedReadRepository
 * @phpstan-import-type MovedLibraryWait from MediaServerOwedReadRepository
 */
final readonly class MediaServerOwedReadBatch
{
    /**
     * @param list<OwedRead> $rows
     * @param array<string, array<string, list<string>>> $titlePaths keyed by
     *        {@see MediaServerService} value, then by connection config key
     * @param string $readAt When the rows were taken, before any server was read for them.
     * @param list<MovedLibraryWait> $libraryRows The rows waiting on a library scan that join the
     *        scope and are settled once their connection was read: those whose library the server
     *        has scanned or changed since, and, on a connection whose change feed the scan read up
     *        to the present, those whose title the feed named. Each carries the library's mark now.
     * @param list<MovedLibraryWait> $heldLibraryRows The rows waiting on a library scan whose library
     *        has not moved, with its mark now, which join the scope only when a change feed read up
     *        to the present names their title, see {@see MediaServerOwedReads::heedFeeds()}.
     * @param list<MovedLibraryWait> $unreadLibraryRows The rows of a connection whose change feed
     *        the scan read up to the present, whose library moved, and whose title the feed did not
     *        name. They join no scope, because the server saved no item of their title, and the
     *        settle counts the server's scan for each with no read.
     */
    public function __construct(
        public array $rows,
        public array $titlePaths,
        public string $readAt = '',
        public array $libraryRows = [],
        public array $heldLibraryRows = [],
        public array $unreadLibraryRows = [],
    ) {}

    public static function empty(): self
    {
        return new self([], []);
    }

    /**
     * The title paths each connection of the service reads, keyed by connection config key.
     *
     * @return array<string, list<string>>
     */
    public function titlePathsByConnection(MediaServerService $service): array
    {
        return $this->titlePaths[$service->value] ?? [];
    }
}

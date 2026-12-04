<?php

declare(strict_types=1);

namespace App\Library\Scanner\Parallel;

use App\Core\Utils\Cast;
use App\MediaServer\Support\MediaServerSyncStats;

/**
 * What a media server pass read of each connection, by config key, in a form a lane's summary
 * carries to the scan that started it: the folders of the server libraries it read, how many
 * pages failed, and the folders of the libraries those pages lie in, or null when a failed page
 * lies in no one library. The scan's settle needs it to close a first fill only where a server
 * library was read, and to keep open the library whose read failed, as it does for a pass in its
 * own process. See {@see \App\MediaServer\Sync\MediaServerScanFill::afterReads()}.
 *
 * @phpstan-type ConnectionRead array{read: list<string>, pagesFailed: int, failedFolders: list<string>|null}
 */
final readonly class LaneServerReads
{
    /** @param array<string, ConnectionRead> $byConnection */
    public function __construct(public array $byConnection = []) {}

    /** @param array<array-key, MediaServerSyncStats> $statsByConnection */
    public static function fromStats(array $statsByConnection): self
    {
        $reads = [];
        foreach ($statsByConnection as $key => $stats) {
            $reads[(string) $key] = ['read' => $stats->readFolders(), 'pagesFailed' => $stats->getPagesFailed(), 'failedFolders' => $stats->failedFolders()];
        }

        return new self($reads);
    }

    /** @return array<string, ConnectionRead> */
    public function toArray(): array
    {
        return $this->byConnection;
    }

    /** The reads a lane's summary carried, and none for a summary that carried none or a malformed value. */
    public static function fromArray(mixed $value): self
    {
        if (!is_array($value)) {
            return new self();
        }
        $reads = [];
        foreach ($value as $key => $read) {
            if (!is_array($read)) {
                continue;
            }
            $failed = $read['failedFolders'] ?? null;
            $reads[(string) $key] = [
                'read' => self::strings($read['read'] ?? null),
                'pagesFailed' => Cast::toInt($read['pagesFailed'] ?? 0),
                'failedFolders' => is_array($failed) ? self::strings($failed) : null,
            ];
        }

        return new self($reads);
    }

    /** @return list<string> */
    private static function strings(mixed $value): array
    {
        return is_array($value) ? array_values(array_map(Cast::toString(...), $value)) : [];
    }
}

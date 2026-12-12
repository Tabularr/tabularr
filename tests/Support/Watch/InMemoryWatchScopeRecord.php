<?php

declare(strict_types=1);

namespace Tests\Support\Watch;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Library\Watch\WatchPathMeasure;
use App\Library\Watch\WatchPathState;
use App\Library\Watch\WatchScopeRecord;

/**
 * A {@see WatchScopeRecord} held in memory, with the same rules the table follows: a measured
 * path is written, another configured path becomes Off, and a path no library holds is removed.
 */
final class InMemoryWatchScopeRecord extends WatchScopeRecord
{
    /** @var array<string, WatchPathMeasure> */
    public array $rows = [];

    /** How many fills were recorded. */
    public int $records = 0;

    /** When set, {@see read()} fails with this message, as a runtime database that cannot be read does. */
    public ?string $readFailure = null;

    public function __construct() {}

    #[\Override]
    public function record(array $measured, array $configuredPaths): Result
    {
        $this->records++;
        $written = [];
        foreach ($measured as $measure) {
            $this->rows[$measure->path] = $measure;
            $written[$measure->path] = true;
        }
        $configured = array_fill_keys(array_map(PathNormalizer::normalize(...), $configuredPaths), true);
        foreach ($this->rows as $path => $row) {
            if (isset($written[$path])) {
                continue;
            }
            if (!isset($configured[PathNormalizer::normalize($path)])) {
                unset($this->rows[$path]);
                continue;
            }
            $this->rows[$path] = new WatchPathMeasure($path, WatchPathState::Off, $row->directories, $row->complete, $row->limit, $row->measuredAt);
        }

        return Result::success('Recorded.', LogLevel::Debug);
    }

    #[\Override]
    public function read(): Result
    {
        if ($this->readFailure !== null) {
            return Result::databaseFailure($this->readFailure);
        }

        return Result::successWithArray($this->rows, 'Read.', LogLevel::Debug);
    }

    /** The state of one path, or null when it has no row. */
    public function stateOf(string $path): ?WatchPathState
    {
        return ($this->rows[$path] ?? null)?->state;
    }
}

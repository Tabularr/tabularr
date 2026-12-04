<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

use App\Connections\Registry\ConnectionDataPurge;
use App\Connections\Registry\ConnectionRows;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Deletes what a subtitle manager connection stored about the subtitles it downloaded, when the
 * connection is deleted or a person chooses Clear Data, as docs/CONNECTIONS.md "Deleting a
 * connection's data" asks of every domain.
 */
final readonly class SubtitleDownloadDataPurge implements ConnectionDataPurge
{
    private const int CHUNK = 1000;

    public function __construct(private ConnectionRows $rows) {}

    public function clear(int $connectionId): \Generator
    {
        yield from $this->rows->delete('media_subtitle_downloads', $connectionId, self::CHUNK);
    }

    /**
     * A person misses none of these, because the subtitles stay and the subtitle manager keeps
     * its own history, which a new connection reads again.
     */
    public function countData(int $connectionId): Result
    {
        return Result::successWithArray([], 'No counted data.', LogLevel::Debug);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Support\MediaInfo;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\MediaInfo\History\MediaInfoHistory;
use App\MediaInfo\History\MediaInfoSnapshot;

/**
 * A {@see MediaInfoHistory} that records which versions it was asked to keep and forget,
 * and touches no database.
 *
 * It extends rather than mocks, so PHPUnit never has to invent the final `Result` a stubbed
 * method returns. A test appends its own entries to `$calls` to check that a snapshot comes
 * before the purge that deletes what it copies.
 */
final class RecordingMediaInfoHistory extends MediaInfoHistory
{
    /** @var list<int> */
    public array $kept = [];

    /** @var list<int> */
    public array $forgotten = [];

    /** @var list<string> */
    public array $calls = [];

    public function __construct() {}

    public function keepReplaced(int $mediaFileId): Result
    {
        $this->kept[] = $mediaFileId;
        $this->calls[] = 'keep:' . $mediaFileId;

        return Result::successWithBool(true, '', LogLevel::Debug);
    }

    /** @return Result<MediaInfoSnapshot|null> */
    public function find(int $mediaFileId): Result
    {
        return Result::success('', LogLevel::Debug);
    }

    public function forgetLive(int $mediaFileId): Result
    {
        $this->forgotten[] = $mediaFileId;
        $this->calls[] = 'forget:' . $mediaFileId;

        return Result::successWithInt(1, '', LogLevel::Debug);
    }

    public function retentionDays(): int
    {
        return 90;
    }
}

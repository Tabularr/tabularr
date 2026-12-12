<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\MediaInfo\Database\MediaInfoRepository;
use PHPUnit\Framework\MockObject\Stub;

/**
 * Makes a stubbed {@see MediaInfoRepository} answer that every file holds a detailed read, for a
 * test of the Edit Tracks launch planner that is not about fast reads. The planner asks whether a
 * file's row is a fast read, and a stub cannot make up the answer, because a Result is final.
 */
final class StoredDetailedReads
{
    public static function on(MediaInfoRepository $repository): MediaInfoRepository
    {
        if ($repository instanceof Stub) {
            $repository->method('fastReadTracks')->willReturn(Result::success('The file holds no fast read.', LogLevel::Debug));
        }

        return $repository;
    }
}

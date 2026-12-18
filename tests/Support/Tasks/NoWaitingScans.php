<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Tasks\Jobs\JoinedScan;
use App\Tasks\Jobs\QueuedScanJoin;
use App\Tasks\Jobs\ScanFoldersOwedRepository;

/**
 * The folders scans owe for a test whose launches never meet a waiting scan: no launch joins one,
 * a queued scan keeps its own target paths, and a worker finds none to take. A test of joins,
 * intake, or the worker's take builds the real repository over the schema instead.
 */
final class NoWaitingScans extends ScanFoldersOwedRepository
{
    /** The parent's database and services are never reached, because every method it would use is replaced here. */
    public function __construct() {}

    public function addToWaitingScan(QueuedScanJoin $join): Result
    {
        return Result::successWithObject(new JoinedScan(), 'No scan waits in this test.', LogLevel::Debug);
    }

    public function findOrQueueWaitingScan(QueuedScanJoin $join, \Closure $queue): Result
    {
        $made = $queue();

        return $made->isFailureOrNoOp() ? $made : Result::successWithObject(new JoinedScan($made->getValue(), queued: true), 'The scan keeps its own folders in this test.', LogLevel::Debug);
    }

    public function addAutomaticFolders(array $paths, string $source = 'watch', array $watchedFiles = [], array $feedItemIds = []): Result
    {
        return Result::successWithInt(0, 'No scan waits in this test.', LogLevel::Debug);
    }

    public function holdFoldersOf(int $jobId, string $source): Result
    {
        return Result::successWithBool(false, 'The scan keeps its own folders in this test.', LogLevel::Debug);
    }

    public function takeForRun(int $jobId): Result
    {
        return Result::successWithNullableInt(null, 'The scan keeps its own folders in this test.', LogLevel::Debug);
    }
}

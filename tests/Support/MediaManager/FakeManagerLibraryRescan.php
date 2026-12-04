<?php

declare(strict_types=1);

namespace Tests\Support\MediaManager;

use App\Connections\Registry\Connection;
use App\Core\Models\Result;
use App\MediaManager\MediaManagerLibraryRescan;

/** `fakemanager`'s library rescan, which records the connections it was asked to rescan. */
final class FakeManagerLibraryRescan implements MediaManagerLibraryRescan
{
    /** @var list<string> */
    public array $rescanned = [];

    public function types(): array
    {
        return [FakeManager::TYPE];
    }

    public function rescanLibrary(Connection $connection): Result
    {
        $this->rescanned[] = $connection->id;

        return Result::successWithString('album');
    }

    public function runningMove(Connection $connection): Result
    {
        return Result::successWithString('');
    }
}

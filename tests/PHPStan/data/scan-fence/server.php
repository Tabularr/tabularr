<?php

declare(strict_types=1);

namespace App\Fixture\ScanFence\Server;

use App\Fixture\ScanFence\Scanner\Fence;
use App\Fixture\ScanFence\Scanner\Paths;

class Sync
{
    /** @param list<string> $titlePaths */
    public function readPaths(array $titlePaths): void {}

    public function readFenced(Paths $titlePaths): void {}

    public function readOwed(string $type, Fence $fence, bool $preferBulkPathLookup = false): void {}

    public function readWithOptionalFence(?Fence $fence = null): void {}

    /** @param list<int> $ids */
    public function countThings(array $ids): void {}

    public function readFolder(string $folder): void {}

    /** @param list<string> $folders */
    public function allowedPaths(array $folders): void {}

    /** @param list<string>|null $roots */
    public static function fromRoots(?array $roots): void {}
}

final class Request
{
    /** @param list<string> $pendingTitlePaths */
    public function __construct(public array $pendingTitlePaths = []) {}
}
